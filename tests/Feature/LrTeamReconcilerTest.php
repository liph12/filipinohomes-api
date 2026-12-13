<?php

namespace Tests\Feature;

use App\Models\TeamAgent;
use App\Models\User;
use App\Services\LeuterioreRealty\LrTeamReconciler as R;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesLrTeamColumns;
use Tests\TestCase;

/**
 * LrTeamReconciler — comparing the team Leuterio Realty has an agent on (what the status sync RECORDED) with the team FH
 * has them on, and applying a difference. It never asks LR anything, so every case here is plain rows.
 *
 * The rules under test (they are the reason this class exists): one row per agent, updated in place; an admin's choice
 * sticks until LR's own answer changes; a team has one leader and replacing one needs LR's word; and some differences are
 * only ever REPORTED. Names are matched in PHP after normalising, because MySQL's collation ignores case and SQLite's
 * does not.
 *
 * In-memory sqlite, the real migration for the new columns.
 */
class LrTeamReconcilerTest extends TestCase
{
    use CreatesAuthTables, CreatesLrTeamColumns;

    private R $reconciler;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->createAuthTables();
        $this->createLrTeamColumns();

        // The CLI does this first; owen-it reads it when a model boots, so start the models again in this process.
        config(['audit.console' => true]);
        Model::clearBootedModels();

        $this->reconciler = new R;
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

    /**
     * An agent LR knows (found, asked an hour ago) and has on `$team` — or on no team when `$team` is ''. Pass
     * `lookup => null` for an agent never asked.
     *
     * @param  array<string, mixed>  $lr  overrides for the agents row
     */
    private function agent(string $email, ?string $team = '', array $lr = [], string $role = 'agent'): int
    {
        $userId = DB::table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => 'x', 'role_id' => $this->role($role)]);

        $record = $team === null ? [] : [
            'lr_employment_lookup' => 'found',
            'lr_employment_status' => 'active',
            'lr_employment_checked_at' => now()->subHour(),
            'lr_team_name' => $team,
        ];

        return DB::table('agents')->insertGetId($lr + $record + [
            'user_id' => $userId, 'first_name' => ucfirst(strtok($email, '@')), 'last_name' => 'Test', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** LR says `$team` (and leader or not) — shorthand over agent(). */
    private function lrAgent(string $email, string $team, bool $leader = false, array $extra = []): int
    {
        return $this->agent($email, $team, ['lr_is_leader' => $leader] + $extra);
    }

    private function row(int $agentId): array
    {
        $row = $this->reconciler->classify($agentId);
        $this->assertNotNull($row);

        return $row;
    }

    private function outcome(int $agentId): string
    {
        return $this->row($agentId)['outcome'];
    }

    private function rows(int $agentId)
    {
        return DB::table('team_agents')->where('agent_id', $agentId)->orderBy('id')->get();
    }

    // ── in sync, join, move ────────────────────────────────────────────────

    public function test_an_agent_on_the_team_lr_names_is_in_sync(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');
        $this->membership($agent, $team);

        $row = $this->row($agent);

        $this->assertSame(R::IN_SYNC, $row['outcome']);
        $this->assertSame($team, $row['fh_team']['id']);
        $this->assertSame('LR Fantastic', $row['lr_team']['name']);
        $this->assertFalse($row['held']);
    }

    public function test_an_agent_with_no_membership_joins_the_team_lr_names(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');

        $row = $this->row($agent);

        $this->assertSame(R::JOIN, $row['outcome']);
        $this->assertNull($row['fh_team']);
        $this->assertSame(['id' => $team, 'name' => 'LR Fantastic'], $row['target']);
    }

    public function test_an_agent_on_another_team_moves_and_the_one_row_is_updated_in_place(): void
    {
        $old = $this->fhTeam('Old Team');
        $new = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');
        $rowId = $this->membership($agent, $old);

        $this->assertSame(R::MOVE, $this->outcome($agent));

        $result = $this->reconciler->apply($agent, R::MOVE);

        $this->assertTrue($result['applied']);
        $rows = $this->rows($agent);
        $this->assertCount(1, $rows, 'no second row: screens disagree about which row counts');
        $this->assertSame($rowId, (int) $rows[0]->id);
        $this->assertSame($new, (int) $rows[0]->team_id);
        $this->assertSame('active', $rows[0]->status);
        $this->assertSame(R::IN_SYNC, $this->outcome($agent));
    }

    public function test_an_inactive_membership_on_the_right_team_is_a_join_that_switches_it_on(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');
        $this->membership($agent, $team, false, 'inactive');

        $this->assertSame(R::JOIN, $this->outcome($agent));

        $this->reconciler->apply($agent, R::JOIN);

        $this->assertSame('active', $this->rows($agent)[0]->status);
        $this->assertCount(1, $this->rows($agent));
    }

    // ── finding the FH team ────────────────────────────────────────────────

    public function test_names_are_matched_after_trimming_collapsing_spaces_and_lowercasing(): void
    {
        $team = $this->fhTeam("LR Champ\n");
        $a = $this->lrAgent('a@example.test', '  lr   CHAMP ');

        $row = $this->row($a);

        $this->assertSame(R::JOIN, $row['outcome']);
        $this->assertSame($team, $row['target']['id'], 'a trailing line break in FH is not a different team');
        $this->assertSame('lr champ', R::normalize("  LR \t Champ\n"));
    }

    public function test_prefixes_are_never_stripped(): void
    {
        $this->fhTeam('LR Realty Masters');
        $agent = $this->lrAgent('a@example.test', 'Realty Masters');

        $this->assertSame(R::LR_TEAM_UNKNOWN, $this->outcome($agent), '"Realty Masters" is not "LR Realty Masters"');
    }

    public function test_lr_s_team_id_beats_the_name(): void
    {
        $renamedInFh = $this->fhTeam('Eagle Team', 'active', 7);
        $this->fhTeam('Team 8');
        $agent = $this->lrAgent('a@example.test', 'Team 8', false, ['lr_team_id' => 7]);

        $row = $this->row($agent);

        $this->assertSame(R::JOIN, $row['outcome']);
        $this->assertSame($renamedInFh, $row['target']['id'], 'the id says which team, the name is only what LR calls it today');
    }

    public function test_an_unlinked_id_falls_back_to_the_name(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic', false, ['lr_team_id' => 99]);

        $this->assertSame($team, $this->row($agent)['target']['id']);
    }

    public function test_a_team_fh_does_not_have_is_unknown(): void
    {
        $agent = $this->lrAgent('a@example.test', 'Brand New Team');

        $row = $this->row($agent);

        $this->assertSame(R::LR_TEAM_UNKNOWN, $row['outcome']);
        $this->assertNull($row['target']);
    }

    public function test_a_team_that_is_only_resigned_or_inactive_is_closed_and_an_active_one_with_the_name_wins(): void
    {
        $this->fhTeam('Gone Team', 'resigned');
        $this->fhTeam('Paused Team', 'inactive');
        $this->fhTeam('Twin Team', 'resigned');
        $active = $this->fhTeam('Twin Team', 'active');

        $this->assertSame(R::LR_TEAM_CLOSED, $this->outcome($this->lrAgent('a@example.test', 'Gone Team')));
        $this->assertSame(R::LR_TEAM_CLOSED, $this->outcome($this->lrAgent('b@example.test', 'Paused Team')));

        $twin = $this->row($this->lrAgent('c@example.test', 'Twin Team'));
        $this->assertSame(R::JOIN, $twin['outcome']);
        $this->assertSame($active, $twin['target']['id']);
    }

    public function test_several_active_teams_with_the_name_are_ambiguous_and_nothing_is_applied(): void
    {
        $this->fhTeam('Same Name');
        $this->fhTeam('same  name');
        $agent = $this->lrAgent('a@example.test', 'Same Name');

        $this->assertSame(R::AMBIGUOUS_TEAM, $this->outcome($agent));
        $this->assertSame('not_applicable', $this->reconciler->apply($agent, R::AMBIGUOUS_TEAM)['reason']);
        $this->assertCount(0, $this->rows($agent));
    }

    public function test_lr_having_the_agent_on_no_team(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $withTeam = $this->agent('a@example.test', '');
        $this->membership($withTeam, $team);
        $without = $this->agent('b@example.test', '');

        $this->assertSame(R::LR_NO_TEAM, $this->outcome($withTeam), 'reported, never applied: most agents are not in LR under their address');
        $this->assertSame(R::IN_SYNC, $this->outcome($without));
        $this->assertSame('not_applicable', $this->reconciler->apply($withTeam, R::LR_NO_TEAM)['reason']);
        $this->assertCount(1, $this->rows($withTeam));
    }

    // ── what is known about the agent ──────────────────────────────────────

    public function test_agents_lr_does_not_know_or_has_not_answered_for_are_not_compared(): void
    {
        $this->fhTeam('LR Fantastic');

        $notFound = $this->agent('a@example.test', null, ['lr_employment_lookup' => 'not_found', 'lr_employment_checked_at' => now()]);
        $never = $this->agent('b@example.test', null);
        // Found, but before the team columns existed: nothing recorded about the team yet.
        $noTeamYet = $this->agent('c@example.test', null, ['lr_employment_lookup' => 'found', 'lr_employment_status' => 'active', 'lr_employment_checked_at' => now()]);
        // The last lookup FAILED: what was recorded before is not trusted until LR answers again.
        $failed = $this->agent('d@example.test', 'LR Fantastic', ['lr_employment_lookup' => 'error']);

        $this->assertSame(R::NOT_IN_LR, $this->outcome($notFound));
        $this->assertSame(R::NOT_CHECKED, $this->outcome($never));
        $this->assertSame(R::NOT_CHECKED, $this->outcome($noTeamYet));
        $this->assertSame(R::NOT_CHECKED, $this->outcome($failed));
        $this->assertNull($this->row($noTeamYet)['lr_team']);
    }

    public function test_a_record_older_than_the_limit_is_stale_and_never_applied(): void
    {
        $this->fhTeam('LR Fantastic');
        $fresh = $this->lrAgent('a@example.test', 'LR Fantastic', false, ['lr_employment_checked_at' => now()->subDays(7)]);
        $old = $this->lrAgent('b@example.test', 'LR Fantastic', false, ['lr_employment_checked_at' => now()->subDays(9)]);

        $this->assertSame(R::JOIN, $this->outcome($fresh));
        $this->assertSame(R::STALE, $this->outcome($old));
        $this->assertSame('not_applicable', $this->reconciler->apply($old, R::STALE)['reason']);
        $this->assertSame('changed', $this->reconciler->apply($old, R::JOIN)['reason']);
        $this->assertCount(0, $this->rows($old));
    }

    public function test_more_than_one_membership_row_is_reported_and_left_to_a_person(): void
    {
        $a = $this->fhTeam('Alpha');
        $b = $this->fhTeam('Bravo');
        $target = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');
        $this->membership($agent, $b);
        $this->membership($agent, $a);

        $row = $this->row($agent);

        $this->assertSame(R::MULTI_TEAM, $row['outcome']);
        $this->assertSame(2, $row['fh_rows']);
        $this->assertSame($a, $row['fh_team']['id'], 'shows the team the reports count: the lowest active team id');
        $this->assertSame($target, $row['target']['id']);
        $this->assertSame('not_applicable', $this->reconciler->apply($agent, R::MULTI_TEAM)['reason']);
        $this->assertCount(2, $this->rows($agent));
    }

    // ── an admin's choice sticks ───────────────────────────────────────────

    public function test_an_admin_s_choice_after_lr_last_changed_holds_the_agent(): void
    {
        $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic', false, [
            'lr_team_changed_at' => now()->subDays(3),
            'team_admin_set_at' => now()->subDay(),
        ]);

        $row = $this->row($agent);

        $this->assertSame(R::HELD, $row['outcome']);
        $this->assertTrue($row['held']);
        $this->assertSame(R::JOIN, $row['wanted'], 'what LR would otherwise lead to stays visible');
        $this->assertSame('held', $this->reconciler->apply($agent, R::JOIN)['reason']);
        $this->assertCount(0, $this->rows($agent));
    }

    public function test_a_choice_made_before_the_first_observation_holds_too(): void
    {
        $this->fhTeam('LR Fantastic');
        // LR's answer has never CHANGED (changed_at null): any earlier admin choice still counts.
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic', false, ['team_admin_set_at' => now()->subDays(30)]);

        $this->assertSame(R::HELD, $this->outcome($agent));
    }

    public function test_lr_changing_its_mind_after_the_admin_gives_the_agent_back(): void
    {
        $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic', false, [
            'team_admin_set_at' => now()->subDays(3),
            'lr_team_changed_at' => now()->subDay(),
        ]);

        $row = $this->row($agent);

        $this->assertSame(R::JOIN, $row['outcome']);
        $this->assertFalse($row['held']);
    }

    public function test_an_agent_in_sync_that_an_admin_touched_is_still_in_sync_and_release_gives_them_back(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');
        $this->membership($agent, $team);

        $this->reconciler->markAdminSet($agent);
        $this->assertNotNull(DB::table('agents')->where('id', $agent)->value('team_admin_set_at'));
        $this->assertSame(R::IN_SYNC, $this->outcome($agent), 'a hold only matters when there is a difference');

        DB::table('team_agents')->where('agent_id', $agent)->delete();
        $this->assertSame(R::HELD, $this->outcome($agent));

        $this->reconciler->release($agent);
        $this->assertNull(DB::table('agents')->where('id', $agent)->value('team_admin_set_at'));
        $this->assertSame(R::JOIN, $this->outcome($agent));
    }

    // ── leaders ────────────────────────────────────────────────────────────

    public function test_lr_says_leader_and_the_team_has_none_is_leader_on(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic', true);
        $this->membership($agent, $team);

        $this->assertSame(R::LEADER_ON, $this->outcome($agent));

        $this->reconciler->apply($agent, R::LEADER_ON);

        $this->assertSame(1, (int) $this->rows($agent)[0]->is_leader);
        $this->assertSame(R::IN_SYNC, $this->outcome($agent));
    }

    public function test_a_new_leader_replaces_an_incumbent_only_when_lr_says_the_incumbent_does_not_lead(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $incumbent = $this->lrAgent('old@example.test', 'LR Fantastic', false);
        $this->membership($incumbent, $team, true);
        $new = $this->lrAgent('new@example.test', 'LR Fantastic', true);
        $this->membership($new, $team);

        $row = $this->row($new);

        $this->assertSame(R::LEADER_CHANGE, $row['outcome']);
        $this->assertSame($incumbent, $row['displaces']['agent_id']);

        $this->assertTrue($this->reconciler->apply($new, R::LEADER_CHANGE)['applied']);

        $this->assertSame(0, (int) $this->rows($incumbent)[0]->is_leader);
        $this->assertSame(1, (int) $this->rows($new)[0]->is_leader);
        $this->assertSame(1, DB::table('team_agents')->where('team_id', $team)->where('is_leader', true)->count(), 'one leader per team');
    }

    public function test_a_leader_swap_is_a_conflict_when_lr_is_silent_or_agrees_with_the_incumbent(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $new = $this->lrAgent('new@example.test', 'LR Fantastic', true);
        $this->membership($new, $team);

        // The incumbent is not in LR: "LR is silent" is not "not a leader" (58% of agents are unmatched).
        $silent = $this->agent('silent@example.test', null, ['lr_employment_lookup' => 'not_found', 'lr_employment_checked_at' => now()]);
        $silentRow = $this->membership($silent, $team, true);
        $this->assertSame(R::LEADER_CONFLICT, $this->outcome($new));
        $this->assertSame('not_applicable', $this->reconciler->apply($new, R::LEADER_CONFLICT)['reason']);
        DB::table('team_agents')->where('id', $silentRow)->delete();

        // The incumbent is also a leader of this team in LR.
        $both = $this->lrAgent('both@example.test', 'LR Fantastic', true);
        $bothRow = $this->membership($both, $team, true);
        $this->assertSame(R::LEADER_CONFLICT, $this->outcome($new));
        DB::table('team_agents')->where('id', $bothRow)->delete();

        // The incumbent's own record is stale.
        $stale = $this->lrAgent('stale@example.test', 'LR Fantastic', false, ['lr_employment_checked_at' => now()->subDays(12)]);
        $staleRow = $this->membership($stale, $team, true);
        $this->assertSame(R::LEADER_CONFLICT, $this->outcome($new));
        DB::table('team_agents')->where('id', $staleRow)->delete();

        // An admin made the incumbent the leader after LR last changed.
        $held = $this->lrAgent('held@example.test', 'LR Fantastic', false, ['lr_team_changed_at' => now()->subDays(5), 'team_admin_set_at' => now()->subDay()]);
        $this->membership($held, $team, true);
        $this->assertSame(R::LEADER_CONFLICT, $this->outcome($new));
    }

    public function test_a_leader_of_another_team_in_lr_does_not_lead_this_one(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $this->fhTeam('G-Force');
        $incumbent = $this->lrAgent('old@example.test', 'G-Force', true);
        $this->membership($incumbent, $team, true);
        $new = $this->lrAgent('new@example.test', 'LR Fantastic', true);
        $this->membership($new, $team);

        $this->assertSame(R::LEADER_CHANGE, $this->outcome($new), 'LR has the incumbent leading G-Force, not this team');
    }

    public function test_two_leaders_in_fh_is_never_swapped_automatically(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        foreach (['x', 'y'] as $who) {
            $this->membership($this->lrAgent($who.'@example.test', 'LR Fantastic', false), $team, true);
        }
        $new = $this->lrAgent('new@example.test', 'LR Fantastic', true);
        $this->membership($new, $team);

        $this->assertSame(R::LEADER_CONFLICT, $this->outcome($new));
    }

    public function test_fh_says_leader_and_lr_does_not_is_leader_off(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic', false);
        $this->membership($agent, $team, true);

        $this->assertSame(R::LEADER_OFF, $this->outcome($agent));

        $this->reconciler->apply($agent, R::LEADER_OFF);

        $this->assertSame(0, (int) $this->rows($agent)[0]->is_leader);
    }

    public function test_joining_as_a_leader_only_when_that_leaves_the_team_one_leader(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $this->membership($this->lrAgent('boss@example.test', 'LR Fantastic', true), $team, true);
        $arriving = $this->lrAgent('new@example.test', 'LR Fantastic', true);
        $free = $this->fhTeam('Free Team');
        $alone = $this->lrAgent('alone@example.test', 'Free Team', true);

        $this->reconciler->apply($arriving, R::JOIN);
        $this->reconciler->apply($alone, R::JOIN);

        $this->assertSame(0, (int) $this->rows($arriving)[0]->is_leader, 'joins as a member; the leader question is its own line next time');
        $this->assertSame(1, (int) $this->rows($alone)[0]->is_leader, 'an empty team gets the leader LR names');
        $this->assertSame(1, DB::table('team_agents')->where('team_id', $team)->where('is_leader', true)->count());
        $this->assertSame(1, DB::table('team_agents')->where('team_id', $free)->where('is_leader', true)->count());
        $this->assertSame(R::LEADER_CONFLICT, $this->outcome($arriving));
    }

    // ── apply: re-checking, and what it records ────────────────────────────

    public function test_apply_writes_an_audit_row_under_the_source_and_says_what_happened(): void
    {
        $old = $this->fhTeam('Old Team');
        $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');
        $this->membership($agent, $old);

        $this->reconciler->apply($agent, R::MOVE, null, new User);

        $audit = DB::table('audits')->where('auditable_type', TeamAgent::class)->where('source', 'lr_team_sync')->first();
        $this->assertNotNull($audit, 'the CLI switches audit.console on before this runs');
        $this->assertSame('LR team: A Test moved from Old Team to LR Fantastic', $audit->description);
    }

    public function test_a_caller_that_saw_something_else_is_skipped_not_forced(): void
    {
        $other = $this->fhTeam('Other Team');
        $this->fhTeam('LR Fantastic');
        $agent = $this->lrAgent('a@example.test', 'LR Fantastic');
        $this->membership($agent, $other);

        // The report said "join" (no membership); an admin has since put the agent on Other Team.
        $this->assertSame('changed', $this->reconciler->apply($agent, R::JOIN)['reason']);
        // The report said they were on a different team.
        $this->assertSame('changed', $this->reconciler->apply($agent, R::MOVE, ['fh_team_id' => $other + 50])['reason']);
        // LR's answer changed after the report.
        $this->assertSame('changed', $this->reconciler->apply($agent, R::MOVE, ['lr_team_name' => 'G-Force'])['reason']);
        $this->assertSame('changed', $this->reconciler->apply($agent, R::MOVE, ['lr_is_leader' => true])['reason']);
        $this->assertSame($other, (int) $this->rows($agent)[0]->team_id, 'nothing was changed');

        // Shown what is true: it goes through, names compared the way the rules compare them.
        $this->assertTrue($this->reconciler->apply($agent, R::MOVE, ['fh_team_id' => $other, 'lr_team_name' => '  lr FANTASTIC ', 'lr_is_leader' => false])['applied']);
    }

    public function test_apply_refuses_what_it_should_not_touch(): void
    {
        $this->fhTeam('LR Fantastic');
        $secretary = $this->lrAgent('sec@example.test', 'LR Fantastic', false, []);
        DB::table('users')->where('email', 'sec@example.test')->update(['role_id' => $this->role('secretary')]);

        $this->assertSame('not_agent', $this->reconciler->apply($secretary, R::JOIN)['reason']);
        $this->assertSame('gone', $this->reconciler->apply(9999, R::JOIN)['reason']);
        $this->assertNull($this->reconciler->classify(9999));

        $removed = $this->lrAgent('gone@example.test', 'LR Fantastic');
        DB::table('agents')->where('id', $removed)->update(['deleted_at' => now()]);
        $this->assertSame('gone', $this->reconciler->apply($removed, R::JOIN)['reason']);
        $this->assertCount(0, DB::table('team_agents')->get());
    }

    public function test_the_additive_rule_is_join_move_and_a_first_leader_only(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $other = $this->fhTeam('Other Team');

        $off = $this->lrAgent('off@example.test', 'LR Fantastic', false);
        $this->membership($off, $team, true);
        $this->assertSame('not_additive', $this->reconciler->apply($off, R::LEADER_OFF, null, null, 'lr_team_signin', additive: true)['reason']);
        $this->assertSame(1, (int) $this->rows($off)[0]->is_leader, 'sign-in never takes a leader flag away');

        $incumbent = $this->lrAgent('inc@example.test', 'Nowhere', false);
        $this->membership($incumbent, $team, true);
        $new = $this->lrAgent('new@example.test', 'LR Fantastic', true);
        $this->membership($new, $team);
        $this->assertSame('not_additive', $this->reconciler->apply($new, R::LEADER_CHANGE, null, null, 'lr_team_signin', additive: true)['reason']);

        // A leader moving would leave their team without one.
        $leader = $this->lrAgent('lead@example.test', 'Other Team', false);
        $this->membership($leader, $team, true);
        $this->assertSame('leads_current_team', $this->reconciler->apply($leader, R::MOVE, null, null, 'lr_team_signin', additive: true)['reason']);
        $this->assertSame($team, (int) $this->rows($leader)[0]->team_id);

        // A membership somebody switched off stays off at sign-in.
        $paused = $this->lrAgent('paused@example.test', 'LR Fantastic');
        $this->membership($paused, $team, false, 'inactive');
        $this->assertSame('inactive_membership', $this->reconciler->apply($paused, R::JOIN, null, null, 'lr_team_signin', additive: true)['reason']);

        // What it does do.
        $joiner = $this->lrAgent('join@example.test', 'Other Team');
        $this->assertTrue($this->reconciler->apply($joiner, R::JOIN, null, null, 'lr_team_signin', additive: true)['applied']);
        $mover = $this->lrAgent('move@example.test', 'Other Team');
        $this->membership($mover, $team);
        $this->assertTrue($this->reconciler->apply($mover, R::MOVE, null, null, 'lr_team_signin', additive: true)['applied']);
        $this->assertSame($other, (int) $this->rows($mover)[0]->team_id);
    }

    // ── reports ────────────────────────────────────────────────────────────

    public function test_counts_have_every_outcome_and_add_up_to_the_roster(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $this->membership($this->lrAgent('sync@example.test', 'LR Fantastic'), $team);
        $this->lrAgent('join@example.test', 'LR Fantastic');
        $this->lrAgent('unknown@example.test', 'Nope');
        $this->agent('never@example.test', null);
        // Staff are not part of the roster.
        $this->lrAgent('boss@example.test', 'LR Fantastic', false, []);
        DB::table('users')->where('email', 'boss@example.test')->update(['role_id' => $this->role('admin')]);

        $counts = $this->reconciler->counts();

        $this->assertSame(R::OUTCOMES, array_keys($counts));
        $this->assertSame(4, array_sum($counts));
        $this->assertSame(1, $counts[R::IN_SYNC]);
        $this->assertSame(1, $counts[R::JOIN]);
        $this->assertSame(1, $counts[R::LR_TEAM_UNKNOWN]);
        $this->assertSame(1, $counts[R::NOT_CHECKED]);
    }

    public function test_the_tiles_count_what_lr_said_about_the_roster(): void
    {
        $this->agent('a@example.test', '');
        $this->agent('b@example.test', '');
        $this->agent('c@example.test', null, ['lr_employment_lookup' => 'not_found']);
        $this->agent('d@example.test', null, ['lr_employment_lookup' => 'error']);
        $this->agent('e@example.test', null);
        $this->agent('f@example.test', null, ['lr_employment_lookup' => 'found'], 'secretary');

        $this->assertSame(['found' => 2, 'not_found' => 1, 'error' => 1, 'never' => 1], $this->reconciler->tiles());
    }

    public function test_the_differences_list_filters_searches_and_pages(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $this->membership($this->lrAgent('ok@example.test', 'LR Fantastic'), $team);
        $ana = $this->lrAgent('ana@example.test', 'LR Fantastic');
        $ben = $this->lrAgent('ben@example.test', 'Nope Team');
        $held = $this->lrAgent('held@example.test', 'LR Fantastic', false, ['team_admin_set_at' => now()]);

        $all = $this->reconciler->differences();
        $this->assertSame(3, $all['total'], 'a difference is anything that is not in sync, not in LR, not checked or stale');
        $this->assertSame([R::JOIN, R::LR_TEAM_UNKNOWN, R::HELD], array_column($all['data'], 'outcome'), 'applicable first');

        $this->assertSame([$ana], array_column($this->reconciler->differences(['outcome' => 'join'])['data'], 'agent_id'));
        $this->assertSame([$ana, $held], array_column($this->reconciler->differences(['outcome' => [R::JOIN, R::HELD]])['data'], 'agent_id'));
        $this->assertSame([$ben], array_column($this->reconciler->differences(['q' => 'NOPE'])['data'], 'agent_id'), 'searched in the LR team name, case aside');
        $this->assertSame([$ana], array_column($this->reconciler->differences(['q' => 'ana@'])['data'], 'agent_id'));
        $this->assertSame([$held], array_column($this->reconciler->differences(['held' => true])['data'], 'agent_id'));
        $this->assertSame([$ana, $ben], array_column($this->reconciler->differences(['held' => false])['data'], 'agent_id'));
        $this->assertSame(1, $this->reconciler->differences(['outcome' => R::IN_SYNC])['total'], 'an outcome can be asked for by name');

        $page = $this->reconciler->differences([], 2, 2);
        $this->assertSame(2, $page['page']);
        $this->assertSame(2, $page['last_page']);
        $this->assertSame([$held], array_column($page['data'], 'agent_id'));
    }

    public function test_unknown_lr_teams_are_listed_with_how_many_agents_name_them(): void
    {
        $this->lrAgent('a@example.test', 'Brand New');
        $this->lrAgent('b@example.test', 'brand   new');
        $this->lrAgent('c@example.test', 'Another One', false, ['lr_team_id' => 5]);
        $this->lrAgent('d@example.test', 'Another One', false, ['lr_team_id' => 5]);
        $this->lrAgent('e@example.test', 'Another One', false, ['lr_team_id' => 5]);
        $this->lrAgent('f@example.test', 'Lonely');

        $unknown = $this->reconciler->unknownTeams();

        $this->assertSame([['name' => 'Another One', 'lr_team_id' => 5, 'agents' => 3], ['name' => 'Brand New', 'lr_team_id' => null, 'agents' => 2], ['name' => 'Lonely', 'lr_team_id' => null, 'agents' => 1]], $unknown);
    }

    public function test_duplicate_active_team_names_are_found_after_normalising(): void
    {
        $a = $this->fhTeam('LR Aces');
        $b = $this->fhTeam('lr  aces ');
        $this->fhTeam('LR Aces', 'resigned');
        $this->fhTeam('Solo Team');

        $this->assertSame([['name' => 'lr aces', 'teams' => [['id' => $a, 'name' => 'LR Aces'], ['id' => $b, 'name' => 'lr  aces ']]]], $this->reconciler->duplicateTeamNames());
    }

    // ── before the migration ───────────────────────────────────────────────

    public function test_before_the_migration_it_says_so_and_changes_nothing(): void
    {
        Schema::table('agents', fn ($table) => $table->dropColumn(['lr_team_id', 'lr_team_name', 'lr_is_leader', 'lr_team_changed_at', 'team_admin_set_at']));
        Schema::table('teams', function ($table) {
            $table->dropIndex('teams_lr_team_id_idx');
            $table->dropColumn('lr_team_id');
        });
        app()->forgetInstance('lr_teams.schema_ready');

        $reconciler = new R;

        $this->assertFalse($reconciler->ready());
        $this->assertNull($reconciler->classify(1));
        $this->assertCount(0, $reconciler->all());
        $this->assertSame('not_ready', $reconciler->apply(1, R::JOIN)['reason']);
        $reconciler->markAdminSet(1);
        $this->assertSame(['found' => 0, 'not_found' => 0, 'error' => 0, 'never' => 0], $reconciler->tiles(), 'the tiles need no team column');
    }

    public function test_the_migration_can_be_run_again_and_taken_back(): void
    {
        $migration = require database_path('migrations/2026_12_13_000006_add_lr_team_to_agents_and_teams.php');

        $migration->up(); // a second run (the first was in setUp) is harmless: every column is guarded
        $this->assertTrue(Schema::hasColumn('agents', 'lr_team_name'));

        $migration->down();
        foreach (['lr_team_id', 'lr_team_name', 'lr_is_leader', 'lr_team_changed_at', 'team_admin_set_at'] as $column) {
            $this->assertFalse(Schema::hasColumn('agents', $column), $column);
        }
        $this->assertFalse(Schema::hasColumn('teams', 'lr_team_id'));
        $this->assertTrue(Schema::hasColumn('agents', 'lr_employment_status'), 'what was there before stays');

        $migration->down(); // and taking it back twice is harmless too
        $migration->up();
        $this->assertTrue(Schema::hasColumn('teams', 'lr_team_id'));
    }
}
