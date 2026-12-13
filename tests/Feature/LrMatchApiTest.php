<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LeuterioreRealty\LrTeamReconciler as R;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesLrTeamColumns;
use Tests\Concerns\FakesLrAgentStatus;
use Tests\TestCase;

/**
 * The admin "LR Match" API: the report of what Leuterio Realty says about each agent's team, applying a difference (one
 * row at a time or a page of them), the teams LR names that FH lacks, the agents LR does not know by their address, and
 * linking an address after LR confirmed it.
 *
 * LR is faked (nothing reaches the real one); the new columns come from the real migration. Admin routes: a signed-in
 * non-admin gets 403.
 */
class LrMatchApiTest extends TestCase
{
    use CreatesAuthTables, CreatesLrTeamColumns, FakesLrAgentStatus;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->createAuthTables();
        $this->createLrTeamColumns();

        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->string('visibility')->default('public');
            $table->timestamps();
            $table->softDeletes();
        });

        // The CLI turns this on before any model boots; owen-it reads it when a model boots, so start them again.
        config(['audit.console' => true]);
        Model::clearBootedModels();

        $this->admin = $this->person('boss@example.test', 'admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Model::clearBootedModels();

        parent::tearDown();
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    private function role(string $name): int
    {
        return DB::table('roles')->where('name', $name)->value('id') ?? DB::table('roles')->insertGetId(['name' => $name]);
    }

    private function person(string $email, string $role): int
    {
        return DB::table('users')->insertGetId(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => 'x', 'role_id' => $this->role($role)]);
    }

    /** An agent LR knows (found, asked an hour ago) and has on `$team`; `$team = null` = never asked. */
    private function agent(string $email, ?string $team = '', array $extra = [], string $role = 'agent'): int
    {
        $userId = $this->person($email, $role);

        $record = $team === null ? [] : [
            'lr_employment_lookup' => 'found', 'lr_employment_status' => 'active',
            'lr_employment_checked_at' => now()->subHour(), 'lr_team_name' => $team,
        ];

        return DB::table('agents')->insertGetId($extra + $record + [
            'user_id' => $userId, 'first_name' => ucfirst(strtok($email, '@')), 'last_name' => 'Test', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function asAdmin(): void
    {
        $this->as($this->admin);
    }

    /** A join (no membership, LR names an FH team), a move, a leader_on, and a held one: four different lines. */
    private function roster(): array
    {
        $alpha = $this->fhTeam('LR Alpha');
        $beta = $this->fhTeam('LR Beta');

        $join = $this->agent('join@example.test', 'LR Alpha');
        $move = $this->agent('move@example.test', 'LR Alpha');
        $this->membership($move, $beta);
        $lead = $this->agent('lead@example.test', 'LR Beta', ['lr_is_leader' => true]);
        $this->membership($lead, $beta);
        $held = $this->agent('held@example.test', 'LR Alpha', ['lr_team_changed_at' => now()->subDay(), 'team_admin_set_at' => now()]);
        $this->membership($held, $beta);

        return compact('alpha', 'beta', 'join', 'move', 'lead', 'held');
    }

    private function item(array $row, string $outcome): array
    {
        return [
            'agent_id' => $row['agent_id'],
            'outcome' => $outcome,
            'expect' => ['fh_team_id' => $row['fh_team']['id'] ?? null, 'lr_team_name' => $row['lr_team']['name'] ?? null, 'lr_is_leader' => $row['lr_team']['is_leader'] ?? null],
        ];
    }

    private function apply(array $items): TestResponse
    {
        return $this->postJson('/api/admin/lr-match/apply', ['items' => $items]);
    }

    private function differences(array $query = []): TestResponse
    {
        return $this->getJson('/api/admin/lr-match/differences?'.http_build_query($query));
    }

    // ── who may ────────────────────────────────────────────────────────────

    public function test_only_an_admin_reaches_any_of_it(): void
    {
        $agent = $this->agent('plain@example.test', 'LR Alpha');
        $agentUser = (int) DB::table('agents')->where('id', $agent)->value('user_id');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/lr-match/summary')->assertUnauthorized();

        $this->as($agentUser);

        foreach (['summary', 'differences', 'unknown-teams', 'not-found'] as $path) {
            $this->getJson("/api/admin/lr-match/{$path}")->assertForbidden();
        }

        $this->postJson('/api/admin/lr-match/apply', ['items' => [['agent_id' => $agent, 'outcome' => 'join']]])->assertForbidden();
        $this->postJson('/api/admin/lr-match/teams', ['name' => 'Nope'])->assertForbidden();
        $this->postJson("/api/admin/lr-match/agents/{$agent}/lr-email", ['lr_email' => 'x@example.test'])->assertForbidden();
        $this->postJson("/api/admin/lr-match/agents/{$agent}/release")->assertForbidden();
    }

    // ── the summary ────────────────────────────────────────────────────────

    public function test_the_summary_counts_what_lr_said_and_each_outcome(): void
    {
        $ids = $this->roster();
        $this->agent('lost@example.test', null, ['lr_employment_lookup' => 'not_found', 'lr_employment_checked_at' => now()->subHour()]);
        $this->agent('never@example.test', null);
        $this->fhTeam('Twin');
        $this->fhTeam('  twin ');

        $this->asAdmin();
        $json = $this->getJson('/api/admin/lr-match/summary')->assertOk()->json();

        $this->assertTrue($json['ready']);
        $this->assertSame(['found' => 4, 'not_found' => 1, 'error' => 0, 'never' => 1], $json['tiles']);
        $this->assertSame(1, $json['outcomes'][R::JOIN]);
        $this->assertSame(1, $json['outcomes'][R::MOVE]);
        $this->assertSame(1, $json['outcomes'][R::LEADER_ON]);
        $this->assertSame(1, $json['outcomes'][R::HELD]);
        $this->assertSame('twin', $json['duplicate_names'][0]['name']);
        $this->assertNotNull($json['last_checked_at']);
        $this->assertNotNull($ids['join']);
    }

    public function test_before_the_migration_the_summary_says_so_and_still_gives_the_tiles(): void
    {
        // The server before the migration has been run: undo it with its own down().
        (require database_path('migrations/2026_12_13_000006_add_lr_team_to_agents_and_teams.php'))->down();

        $agent = $this->agent('a@example.test', null, ['lr_employment_lookup' => 'found', 'lr_employment_checked_at' => now()]);
        $this->asAdmin();

        $json = $this->getJson('/api/admin/lr-match/summary')->assertOk()->json();
        $this->assertFalse($json['ready']);
        $this->assertSame(1, $json['tiles']['found']);
        $this->assertSame([], $json['outcomes']);

        $this->differences()->assertOk()->assertJsonPath('ready', false)->assertJsonPath('data', []);
        $this->getJson('/api/admin/lr-match/unknown-teams')->assertOk()->assertJsonPath('ready', false);
        $this->apply([['agent_id' => $agent, 'outcome' => 'join']])->assertStatus(503);
        $this->postJson('/api/admin/lr-match/teams', ['name' => 'Whatever'])->assertStatus(503);
        $this->postJson("/api/admin/lr-match/agents/{$agent}/release")->assertStatus(503);
    }

    // ── the differences ────────────────────────────────────────────────────

    public function test_the_differences_filter_by_outcome_search_and_hold_and_page(): void
    {
        $ids = $this->roster();
        $this->asAdmin();

        // Everything that differs, the ones to apply first.
        $all = $this->differences()->assertOk()->json();
        $this->assertSame(4, $all['total']);
        $this->assertSame([R::JOIN, R::MOVE, R::LEADER_ON, R::HELD], array_column($all['data'], 'outcome'));

        $this->assertSame([$ids['move']], array_column($this->differences(['outcome' => 'move'])->json('data'), 'agent_id'));
        $this->assertSame(2, $this->differences(['outcome' => 'join,move'])->json('total'));
        $this->assertSame([$ids['held']], array_column($this->differences(['held' => 1])->json('data'), 'agent_id'));
        $this->assertSame(3, $this->differences(['held' => 0])->json('total'));
        $this->assertSame([$ids['join']], array_column($this->differences(['q' => 'JOIN@'])->json('data'), 'agent_id'));

        $first = $this->differences(['per_page' => 5])->json();
        $this->assertSame(1, $first['last_page']);

        $this->differences(['outcome' => 'nonsense'])->assertStatus(422);
        $this->differences(['per_page' => 500])->assertStatus(422);
    }

    public function test_a_difference_row_carries_what_the_page_needs_to_show_and_send_back(): void
    {
        $ids = $this->roster();
        $this->asAdmin();

        $row = collect($this->differences(['outcome' => 'move'])->json('data'))->first();

        $this->assertSame($ids['move'], $row['agent_id']);
        $this->assertSame('LR Beta', $row['fh_team']['name']);
        $this->assertSame('LR Alpha', $row['lr_team']['name']);
        $this->assertSame('LR Alpha', $row['target']['name']);
        $this->assertFalse($row['held']);
        $this->assertNotNull($row['checked_at']);
    }

    // ── applying ───────────────────────────────────────────────────────────

    public function test_apply_does_what_the_page_showed_and_audits_it(): void
    {
        $ids = $this->roster();
        $this->asAdmin();
        $rows = collect($this->differences()->json('data'))->keyBy('agent_id');

        $response = $this->apply([
            $this->item($rows[$ids['join']], R::JOIN),
            $this->item($rows[$ids['move']], R::MOVE),
            $this->item($rows[$ids['lead']], R::LEADER_ON),
        ])->assertOk();

        $this->assertEqualsCanonicalizing([$ids['join'], $ids['move'], $ids['lead']], $response->json('applied'));
        $this->assertSame([], $response->json('skipped'));
        $response->assertJsonPath('message', '3 applied.');

        $this->assertSame($ids['alpha'], (int) DB::table('team_agents')->where('agent_id', $ids['join'])->value('team_id'));
        $this->assertSame($ids['alpha'], (int) DB::table('team_agents')->where('agent_id', $ids['move'])->value('team_id'));
        $this->assertSame(1, (int) DB::table('team_agents')->where('agent_id', $ids['lead'])->value('is_leader'));
        $this->assertSame(1, DB::table('team_agents')->where('agent_id', $ids['move'])->count()); // moved in place, not added to

        $this->assertGreaterThanOrEqual(3, DB::table('audits')->where('source', R::SOURCE)->count());
    }

    public function test_apply_skips_what_changed_or_is_held_and_still_does_the_rest(): void
    {
        $ids = $this->roster();
        $this->asAdmin();
        $rows = collect($this->differences()->json('data'))->keyBy('agent_id');

        // Somebody moved this agent after the page was drawn.
        DB::table('team_agents')->where('agent_id', $ids['move'])->update(['team_id' => $ids['alpha']]);

        $response = $this->apply([
            $this->item($rows[$ids['move']], R::MOVE),
            $this->item($rows[$ids['join']], R::JOIN),
            ['agent_id' => $ids['held'], 'outcome' => R::MOVE],
            ['agent_id' => 987654, 'outcome' => R::JOIN],
        ])->assertOk();

        $this->assertSame([$ids['join']], $response->json('applied'));
        $skipped = collect($response->json('skipped'))->pluck('reason', 'agent_id')->all();
        $this->assertSame('changed', $skipped[$ids['move']]);
        $this->assertSame('held', $skipped[$ids['held']]);
        $this->assertSame('gone', $skipped[987654]);
        $response->assertJsonPath('message', '1 applied, 3 skipped.');
    }

    public function test_apply_refuses_a_stale_expectation(): void
    {
        $ids = $this->roster();
        $this->asAdmin();
        $row = collect($this->differences(['outcome' => 'join'])->json('data'))->first();

        // LR changed its mind since the page was drawn: what the admin saw is not what is recorded.
        DB::table('agents')->where('id', $ids['join'])->update(['lr_team_name' => 'LR Beta']);

        $item = $this->item($row, R::JOIN);
        $result = $this->apply([$item])->assertOk();

        $this->assertSame([], $result->json('applied'));
        $this->assertSame('changed', $result->json('skipped.0.reason'));
        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $ids['join'])->count());
    }

    public function test_apply_takes_at_most_twenty_five_and_only_applicable_outcomes(): void
    {
        $ids = $this->roster();
        $this->asAdmin();

        $this->apply(array_fill(0, 26, ['agent_id' => $ids['join'], 'outcome' => 'join']))->assertStatus(422);
        $this->apply([])->assertStatus(422);
        $this->apply([['agent_id' => $ids['join'], 'outcome' => 'in_sync']])->assertStatus(422);
        $this->apply([['agent_id' => $ids['join'], 'outcome' => 'leader_conflict']])->assertStatus(422);

        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $ids['join'])->count());
    }

    // ── teams LR names that FH lacks ───────────────────────────────────────

    public function test_the_unknown_teams_are_listed_with_how_many_agents_name_them(): void
    {
        $this->fhTeam('LR Alpha');
        $this->agent('a@example.test', 'Ghost Squad');
        $this->agent('b@example.test', 'Ghost Squad');
        $this->agent('c@example.test', 'Phantom');
        $this->asAdmin();

        $data = $this->getJson('/api/admin/lr-match/unknown-teams')->assertOk()->json('data');

        $this->assertSame(['Ghost Squad' => 2, 'Phantom' => 1], collect($data)->pluck('agents', 'name')->all());
    }

    public function test_a_missing_team_can_be_created_with_lrs_name_and_id_and_picks_up_its_agents(): void
    {
        $this->agent('a@example.test', 'Ghost  Squad');
        $this->asAdmin();

        $response = $this->postJson('/api/admin/lr-match/teams', ['name' => ' Ghost  Squad ', 'lr_team_id' => 77])->assertCreated();

        $response->assertJsonPath('team.name', 'Ghost Squad')->assertJsonPath('team.status', 'active')->assertJsonPath('team.lr_team_id', 77);
        $response->assertJsonPath('agents_waiting', 1);
        $this->assertSame(1, DB::table('teams')->where('name', 'Ghost Squad')->where('lr_team_id', 77)->count());
        $this->assertSame(1, DB::table('audits')->where('source', 'lr_match_team')->count());

        // The agent is now a join, no longer "FH lacks the team".
        $this->assertSame(R::JOIN, collect($this->differences()->json('data'))->first()['outcome']);
    }

    public function test_a_team_is_not_created_twice_and_an_lr_id_belongs_to_one_team(): void
    {
        $this->fhTeam('Ghost Squad');
        $other = $this->fhTeam('Other', lrTeamId: 5);
        $this->asAdmin();

        $this->postJson('/api/admin/lr-match/teams', ['name' => '  ghost   SQUAD'])->assertStatus(422);
        $this->postJson('/api/admin/lr-match/teams', ['name' => 'Brand New', 'lr_team_id' => 5])->assertStatus(422);
        $this->postJson('/api/admin/lr-match/teams', [])->assertStatus(422);
        $this->assertSame(1, DB::table('teams')->whereRaw('LOWER(TRIM(name)) = ?', ['ghost squad'])->count());

        // Same id on the same team it is already on is fine (linking again changes nothing).
        $this->postJson('/api/admin/lr-match/teams', ['link_team_id' => $other, 'lr_team_id' => 5])->assertCreated();
    }

    public function test_a_team_ik_can_be_linked_by_lr_id_and_never_gets_renamed(): void
    {
        $team = $this->fhTeam('FH Name');
        $this->agent('a@example.test', 'Their Name');
        $this->asAdmin();

        // Without LR's id there is nothing to link by.
        $this->postJson('/api/admin/lr-match/teams', ['link_team_id' => $team])->assertStatus(422);

        $this->postJson('/api/admin/lr-match/teams', ['link_team_id' => $team, 'lr_team_id' => 9])->assertCreated()->assertJsonPath('team.name', 'FH Name');

        $this->assertSame('FH Name', DB::table('teams')->where('id', $team)->value('name'));
        $this->assertSame(9, (int) DB::table('teams')->where('id', $team)->value('lr_team_id'));
        $this->assertSame(1, DB::table('audits')->where('source', 'lr_match_team')->count());
    }

    // ── agents LR does not know ────────────────────────────────────────────

    public function test_the_agents_lr_does_not_know_come_with_the_most_listings_first(): void
    {
        $few = $this->agent('few@example.test', null, ['lr_employment_lookup' => 'not_found']);
        $many = $this->agent('many@example.test', null, ['lr_employment_lookup' => 'not_found']);
        $none = $this->agent('none@example.test', null, ['lr_employment_lookup' => 'not_found']);
        $this->agent('found@example.test', 'LR Alpha');
        $this->agent('gone@example.test', null, ['lr_employment_lookup' => 'not_found', 'status' => 'resigned']);
        $this->agent('admin2@example.test', null, ['lr_employment_lookup' => 'not_found'], 'admin');

        foreach ([[$many, 3, 'public'], [$many, 1, 'private'], [$few, 1, 'public']] as [$agent, $n, $visibility]) {
            for ($i = 0; $i < $n; $i++) {
                DB::table('listings')->insert(['agent_id' => $agent, 'visibility' => $visibility, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $this->asAdmin();
        $json = $this->getJson('/api/admin/lr-match/not-found')->assertOk()->json();

        $this->assertSame([$many, $few, $none], array_column($json['data'], 'agent_id'));
        $this->assertSame([3, 1, 0], array_column($json['data'], 'listings'));
        $this->assertSame(3, $json['meta']['total']);
        $this->assertSame('Many Test', $json['data'][0]['name']);

        $this->assertSame([$few], array_column($this->getJson('/api/admin/lr-match/not-found?q=few')->json('data'), 'agent_id'));
    }

    // ── an address LR confirmed ────────────────────────────────────────────

    private function lrAnswers(array $byAddress): void
    {
        $this->lr($byAddress);
    }

    private function lrKnows(string $name = "Ana\nCruz"): \Closure
    {
        return fn (string $email) => Http::response([
            'id' => 1, 'email' => $email, 'status' => 'active', 'name' => $name,
            'team' => ['isleader' => 1, 'sales_team' => ['id' => 4, 'teamname' => 'LR Alpha']],
        ], 200, ['X-RateLimit-Remaining' => '50']);
    }

    private function linkRequest(int $agent, string $email, bool $confirm): TestResponse
    {
        return $this->postJson("/api/admin/lr-match/agents/{$agent}/lr-email", ['lr_email' => $email, 'confirm' => $confirm]);
    }

    public function test_checking_an_address_says_what_lr_has_and_writes_nothing(): void
    {
        $agent = $this->agent('ana@example.test', null, ['lr_employment_lookup' => 'not_found']);
        $this->lrAnswers(['ana.lr@example.test' => $this->lrKnows()]);
        $this->asAdmin();

        $json = $this->linkRequest($agent, ' Ana.LR@Example.test ', false)->assertOk()->json();

        $this->assertTrue($json['found']);
        $this->assertTrue($json['available']);
        $this->assertSame('Ana Cruz', $json['lr_name']);
        $this->assertSame('active', $json['status']);
        $this->assertSame(['id' => 4, 'name' => 'LR Alpha', 'is_leader' => true], $json['team']);

        $this->assertNull(DB::table('agents')->where('id', $agent)->value('lr_email'));
        $this->assertSame('not_found', DB::table('agents')->where('id', $agent)->value('lr_employment_lookup'));
        $this->assertSame(['ana.lr@example.test'], $this->asked());
    }

    public function test_confirming_links_the_address_resets_the_record_and_leaves_an_audit_row(): void
    {
        $agent = $this->agent('ana@example.test', 'Old Team', ['lr_employment_lookup' => 'not_found', 'lr_is_leader' => true]);
        $this->lrAnswers(['ana.lr@example.test' => $this->lrKnows()]);
        $this->asAdmin();

        $this->linkRequest($agent, 'ana.lr@example.test', true)->assertOk()->assertJsonPath('lr_email', 'ana.lr@example.test');

        $row = DB::table('agents')->where('id', $agent)->first();
        $this->assertSame('ana.lr@example.test', $row->lr_email);
        // The next sync asks LR about the new address, and the team that belonged to the old lookup is gone.
        $this->assertNull($row->lr_employment_lookup);
        $this->assertNull($row->lr_employment_checked_at);
        $this->assertNull($row->lr_team_name);
        $this->assertSame(1, DB::table('audits')->where('source', 'lr_match_email')->where('auditable_id', $agent)->count());
    }

    public function test_an_address_lr_does_not_know_is_never_linked(): void
    {
        $agent = $this->agent('ana@example.test', null, ['lr_employment_lookup' => 'not_found']);
        $this->lrAnswers([]);
        $this->asAdmin();

        $this->linkRequest($agent, 'nobody@example.test', false)->assertOk()->assertJsonPath('found', false)->assertJsonPath('available', true);
        $this->linkRequest($agent, 'nobody@example.test', true)->assertStatus(422);

        $this->assertNull(DB::table('agents')->where('id', $agent)->value('lr_email'));
        $this->assertSame(0, DB::table('audits')->where('source', 'lr_match_email')->count());
    }

    public function test_an_address_somebody_holds_is_refused_without_asking_lr(): void
    {
        $agent = $this->agent('ana@example.test', null, ['lr_employment_lookup' => 'not_found']);
        $this->agent('holder@example.test', 'LR Alpha', ['lr_email' => 'taken@example.test']);
        $this->person('login@example.test', 'client');

        Http::preventStrayRequests();
        Http::fake();
        $this->asAdmin();

        $held = $this->linkRequest($agent, 'taken@example.test', false)->assertOk()->json();
        $this->assertFalse($held['available']);
        $this->assertNull($held['found']);
        $this->assertStringContainsString('another agent', $held['reason']);

        $this->linkRequest($agent, 'login@example.test', false)->assertOk()->assertJsonPath('available', false);
        $this->linkRequest($agent, 'ana@example.test', false)->assertOk()->assertJsonPath('available', false); // their own sign-in email
        $this->linkRequest($agent, 'taken@example.test', true)->assertStatus(422);

        Http::assertNothingSent();
        $this->assertNull(DB::table('agents')->where('id', $agent)->value('lr_email'));
    }

    public function test_an_lr_outage_is_a_retry_not_a_no(): void
    {
        $agent = $this->agent('ana@example.test', null, ['lr_employment_lookup' => 'not_found']);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response('oops', 500));
        $this->asAdmin();

        $this->linkRequest($agent, 'ana.lr@example.test', false)->assertStatus(503);
        $this->linkRequest($agent, 'ana.lr@example.test', true)->assertStatus(503);

        $this->assertNull(DB::table('agents')->where('id', $agent)->value('lr_email'));
    }

    public function test_only_an_agent_is_matched(): void
    {
        $secretary = $this->agent('sec@example.test', null, [], 'secretary');
        $this->lrAnswers(['sec.lr@example.test' => $this->lrKnows()]);
        $this->asAdmin();

        $this->linkRequest($secretary, 'sec.lr@example.test', false)->assertStatus(422);
        Http::assertNothingSent();
    }

    // ── releasing a hold ───────────────────────────────────────────────────

    public function test_releasing_gives_the_agent_back_to_lr(): void
    {
        $ids = $this->roster();
        $this->asAdmin();

        $this->assertSame(R::HELD, collect($this->differences(['held' => 1])->json('data'))->first()['outcome']);

        $response = $this->postJson("/api/admin/lr-match/agents/{$ids['held']}/release")->assertOk();

        $this->assertNull(DB::table('agents')->where('id', $ids['held'])->value('team_admin_set_at'));
        $this->assertSame(R::MOVE, $response->json('row.outcome'));
        $this->assertSame(0, $this->differences(['held' => 1])->json('total'));
    }
}
