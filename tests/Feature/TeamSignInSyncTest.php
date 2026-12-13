<?php

namespace Tests\Feature;

use App\Models\TeamAgent;
use App\Models\User;
use App\Services\LeuterioreRealty\LrTeamReconciler;
use App\Services\LeuterioreRealty\TeamSyncService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesLrTeamColumns;
use Tests\Concerns\FakesLrAgentStatus;
use Tests\TestCase;

/**
 * Sign-in and the team: TeamSyncService, the sign-in caller of LrTeamReconciler.
 *
 * What sign-in may do is small on purpose (config lr_teams.signin = additive): join, move (one membership, not held, not a
 * leader leaving their team) and become a team's FIRST leader. It never takes a leader's flag away and never replaces a
 * leader — the old sync did both without a word. It runs after the response, asks LR only when the stored record is over
 * a day old, and can never fail a sign-in.
 *
 * Every LR request is faked and `preventStrayRequests` is on; in-memory sqlite.
 */
class TeamSignInSyncTest extends TestCase
{
    use CreatesAuthTables, CreatesLrTeamColumns, FakesLrAgentStatus;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->createAuthTables();
        $this->createLrTeamColumns();
        config(['audit.console' => true]);
        Model::clearBootedModels();
        $this->withoutDefer();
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

    /** @return array{0: User, 1: int} the user and their agent id; `$record` are agents columns */
    private function person(string $email, array $record = [], string $role = 'agent'): array
    {
        $userId = DB::table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => Hash::make('secret-pass'), 'role_id' => $this->role($role)]);
        $agentId = DB::table('agents')->insertGetId($record + [
            'user_id' => $userId, 'first_name' => 'Ana', 'last_name' => 'Test', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [User::findOrFail($userId), $agentId];
    }

    /** What the status sync recorded `$hours` ago: LR has the agent on `$team`. */
    private function recorded(string $team, bool $leader = false, int $hours = 1, array $extra = []): array
    {
        return $extra + [
            'lr_employment_lookup' => 'found', 'lr_employment_status' => 'active', 'lr_employment_checked_at' => now()->subHours($hours),
            'lr_team_name' => $team, 'lr_is_leader' => $leader,
        ];
    }

    private function sync(User $user, bool $askLr = false): string
    {
        return (new TeamSyncService)->reconcile($user, $askLr);
    }

    private function rows(int $agentId)
    {
        return DB::table('team_agents')->where('agent_id', $agentId)->orderBy('id')->get();
    }

    // ── what it may do ─────────────────────────────────────────────────────

    public function test_it_joins_the_team_lr_names_and_audits_it_as_a_sign_in(): void
    {
        Http::preventStrayRequests();
        $team = $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('a@example.test', $this->recorded('LR Fantastic'));

        $this->assertSame('applied:join', $this->sync($user));

        $this->assertSame($team, (int) $this->rows($agent)[0]->team_id);
        $this->assertSame('lr_team_signin', DB::table('audits')->where('auditable_type', TeamAgent::class)->value('source'));
    }

    public function test_it_moves_an_agent_with_one_membership_and_keeps_that_row(): void
    {
        $old = $this->fhTeam('Old Team');
        $new = $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('a@example.test', $this->recorded('LR Fantastic'));
        $row = $this->membership($agent, $old);

        $this->assertSame('applied:move', $this->sync($user));

        $this->assertCount(1, $this->rows($agent));
        $this->assertSame($row, (int) $this->rows($agent)[0]->id);
        $this->assertSame($new, (int) $this->rows($agent)[0]->team_id);
    }

    public function test_it_makes_an_agent_the_leader_only_when_the_team_has_none(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('lead@example.test', $this->recorded('LR Fantastic', true));
        $this->membership($agent, $team);

        $this->assertSame('applied:leader_on', $this->sync($user));
        $this->assertSame(1, (int) $this->rows($agent)[0]->is_leader);
    }

    public function test_an_agent_who_arrives_as_leader_to_a_team_that_has_one_joins_as_a_member(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        [, $boss] = $this->person('boss@example.test', $this->recorded('LR Fantastic', true));
        $this->membership($boss, $team, true);
        [$user, $agent] = $this->person('new@example.test', $this->recorded('LR Fantastic', true));

        $this->assertSame('applied:join', $this->sync($user));

        $this->assertSame(0, (int) $this->rows($agent)[0]->is_leader);
        $this->assertSame(1, (int) $this->rows($boss)[0]->is_leader, 'the incumbent keeps the team');
        $this->assertSame(1, DB::table('team_agents')->where('team_id', $team)->where('is_leader', true)->count());
    }

    // ── what it never does ─────────────────────────────────────────────────

    public function test_it_never_takes_a_leader_flag_away_or_replaces_a_leader(): void
    {
        $team = $this->fhTeam('LR Fantastic');

        // LR says "not a leader" for someone FH has leading: the old sync stripped it silently at sign-in.
        [$demoted, $demotedAgent] = $this->person('demoted@example.test', $this->recorded('LR Fantastic', false));
        $this->membership($demotedAgent, $team, true);
        $this->assertSame('nothing:leader_off', $this->sync($demoted));
        $this->assertSame(1, (int) $this->rows($demotedAgent)[0]->is_leader);

        // LR says a new leader while FH has one LR does not contradict.
        [$rival, $rivalAgent] = $this->person('rival@example.test', $this->recorded('LR Fantastic', true));
        $this->membership($rivalAgent, $team);
        $this->assertContains($this->sync($rival), ['nothing:leader_change', 'nothing:leader_conflict']);
        $this->assertSame(0, (int) $this->rows($rivalAgent)[0]->is_leader);
        $this->assertSame(1, (int) $this->rows($demotedAgent)[0]->is_leader);
    }

    public function test_a_leader_is_not_moved_off_the_team_they_lead(): void
    {
        $led = $this->fhTeam('Led Team');
        $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('lead@example.test', $this->recorded('LR Fantastic'));
        $this->membership($agent, $led, true);

        $this->assertSame('skipped:leads_current_team', $this->sync($user));
        $this->assertSame($led, (int) $this->rows($agent)[0]->team_id);
    }

    public function test_an_admins_choice_is_respected_and_so_is_a_membership_somebody_switched_off(): void
    {
        $team = $this->fhTeam('LR Fantastic');

        [$held, $heldAgent] = $this->person('held@example.test', $this->recorded('LR Fantastic', false, 1, ['team_admin_set_at' => now()->subMinutes(5)]));
        $this->assertSame('nothing:held', $this->sync($held));
        $this->assertCount(0, $this->rows($heldAgent));

        [$paused, $pausedAgent] = $this->person('paused@example.test', $this->recorded('LR Fantastic'));
        $this->membership($pausedAgent, $team, false, 'inactive');
        $this->assertSame('skipped:inactive_membership', $this->sync($paused));
        $this->assertSame('inactive', $this->rows($pausedAgent)[0]->status);
    }

    public function test_anything_that_is_only_ever_reported_is_left_alone(): void
    {
        $this->fhTeam('Closed Team', 'resigned');
        [$closed] = $this->person('closed@example.test', $this->recorded('Closed Team'));
        [$unknown] = $this->person('unknown@example.test', $this->recorded('No Such Team'));
        [$noTeam, $noTeamAgent] = $this->person('noteam@example.test', $this->recorded(''));
        $this->membership($noTeamAgent, $this->fhTeam('Their Team'));

        $this->assertSame('nothing:lr_team_closed', $this->sync($closed));
        $this->assertSame('nothing:lr_team_unknown', $this->sync($unknown));
        $this->assertSame('nothing:lr_no_team', $this->sync($noTeam));
        $this->assertCount(1, DB::table('team_agents')->get());
    }

    public function test_the_off_setting_changes_nothing_and_asks_nobody(): void
    {
        $this->lr([]); // recording, so "never asked" is provable: a forbidden request would only be swallowed as an error
        config(['lr_teams.signin' => 'off']);
        $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('a@example.test', $this->recorded('LR Fantastic', false, 50));

        $this->assertSame('off', $this->sync($user, true));

        $this->assertCount(0, $this->rows($agent));
        Http::assertNothingSent();
    }

    public function test_a_user_without_an_agent_profile_is_ignored(): void
    {
        $this->lr([]); // recording, so "never asked" is provable: a forbidden request would only be swallowed as an error
        [$user] = $this->person('client@example.test', [], 'client');
        DB::table('agents')->where('user_id', $user->id)->delete();

        $this->assertSame('no_agent', $this->sync($user, true));
        Http::assertNothingSent();
    }

    // ── asking LR, and when not to ─────────────────────────────────────────

    public function test_lr_is_not_asked_when_the_record_is_under_a_day_old(): void
    {
        $this->lr([]); // recording, so "never asked" is provable: a forbidden request would only be swallowed as an error
        $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('a@example.test', $this->recorded('LR Fantastic', false, 23));

        $this->assertSame('applied:join', $this->sync($user, true));

        Http::assertNothingSent();
        $this->assertCount(1, $this->rows($agent));
    }

    public function test_an_old_record_is_refreshed_from_lr_first_and_the_new_answer_is_what_is_applied(): void
    {
        $fresh = $this->fhTeam('G-Force');
        $this->fhTeam('LR Fantastic');
        // The record says LR Fantastic, two days old; LR now says G-Force.
        [$user, $agent] = $this->person('a@example.test', $this->recorded('LR Fantastic', false, 48));
        $this->lr(['a@example.test' => $this->lrHit('active', team: ['name' => 'G-Force', 'id' => 9])]);

        $this->assertSame('applied:join', $this->sync($user, true));

        $this->assertSame(['a@example.test'], $this->asked());
        $row = DB::table('agents')->where('id', $agent)->first();
        $this->assertSame('G-Force', $row->lr_team_name, 'written down like any lookup');
        $this->assertSame(9, (int) $row->lr_team_id);
        $this->assertSame('2026-12-13 10:00:00', $row->lr_employment_checked_at);
        $this->assertSame($fresh, (int) $this->rows($agent)[0]->team_id);
    }

    public function test_an_agent_never_asked_is_asked_by_their_lr_email_when_they_have_one(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('login@example.test', ['lr_email' => 'work@lr.example.test']);
        $this->lr(['work@lr.example.test' => $this->lrHit('active', team: ['name' => 'LR Fantastic'])]);

        $this->assertSame('applied:join', $this->sync($user, true));

        $this->assertSame(['work@lr.example.test'], $this->asked());
        $this->assertSame($team, (int) $this->rows($agent)[0]->team_id);
    }

    public function test_an_address_another_agent_holds_as_their_lr_email_is_not_asked_about(): void
    {
        $this->lr([]); // recording, so "never asked" is provable: a forbidden request would only be swallowed as an error
        $this->fhTeam('LR Fantastic');
        $this->person('someone@example.test', ['lr_email' => 'shared@example.test']);
        [$user, $agent] = $this->person('shared@example.test');

        $this->assertSame('nothing:not_checked', $this->sync($user, true));

        Http::assertNothingSent();
        $this->assertCount(0, $this->rows($agent));
    }

    public function test_a_failed_lookup_is_not_recorded_and_the_stored_record_is_used(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('a@example.test', $this->recorded('LR Fantastic', false, 48));
        $this->lr(['a@example.test' => Http::response('', 500)]);

        $this->assertSame('applied:join', $this->sync($user, true));

        $row = DB::table('agents')->where('id', $agent)->first();
        $this->assertSame('found', $row->lr_employment_lookup, 'one timeout must not overwrite a good answer');
        $this->assertSame($team, (int) $this->rows($agent)[0]->team_id);
    }

    public function test_an_agent_lr_does_not_know_is_recorded_as_such_and_nothing_changes(): void
    {
        $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('stranger@example.test');
        $this->lr([]);

        $this->assertSame('nothing:not_in_lr', $this->sync($user, true));

        $this->assertSame('not_found', DB::table('agents')->where('id', $agent)->value('lr_employment_lookup'));
        $this->assertCount(0, $this->rows($agent));
    }

    // ── the callers ────────────────────────────────────────────────────────

    public function test_a_password_sign_in_reconciles_from_the_record_and_never_asks_lr(): void
    {
        $this->lr([]); // recording, so "never asked" is provable: a forbidden request would only be swallowed as an error
        $team = $this->fhTeam('LR Fantastic');
        // A record two days old: an OTP sign-in would ask LR; a password sign-in must not.
        [, $agent] = $this->person('a@example.test', $this->recorded('LR Fantastic', false, 48));

        $this->postJson('/api/login', ['email' => 'a@example.test', 'password' => 'secret-pass'])->assertOk();

        Http::assertNothingSent();
        $this->assertSame($team, (int) $this->rows($agent)[0]->team_id);
    }

    public function test_the_otp_and_google_entry_asks_lr_after_the_response_through_defer(): void
    {
        $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('a@example.test');
        $this->lr(['a@example.test' => $this->lrHit('active', team: ['name' => 'LR Fantastic'])]);

        (new TeamSyncService)->syncForUser($user);

        $this->assertSame(['a@example.test'], $this->asked());
        $this->assertCount(1, $this->rows($agent));
    }

    public function test_a_failure_anywhere_is_logged_and_never_reaches_the_sign_in(): void
    {
        $this->mock(LrTeamReconciler::class, fn ($mock) => $mock->shouldReceive('ready')->andThrow(new \RuntimeException('boom')));
        [$user] = $this->person('a@example.test', $this->recorded('LR Fantastic'));

        $this->assertSame('failed', $this->sync($user));

        $this->postJson('/api/login', ['email' => 'a@example.test', 'password' => 'secret-pass'])->assertOk();
    }

    // ── before the migration has run ───────────────────────────────────────

    private function withoutTeamColumns(): void
    {
        Schema::table('agents', fn ($table) => $table->dropColumn(['lr_team_id', 'lr_team_name', 'lr_is_leader', 'lr_team_changed_at', 'team_admin_set_at']));
        Schema::table('teams', function ($table) {
            $table->dropIndex('teams_lr_team_id_idx');
            $table->dropColumn('lr_team_id');
        });
        app()->forgetInstance('lr_teams.schema_ready');
    }

    public function test_before_the_migration_an_agent_with_no_team_still_joins_the_one_team_lr_names(): void
    {
        $this->withoutTeamColumns();
        $team = $this->fhTeam('LR Fantastic');
        [$user, $agent] = $this->person('a@example.test');
        $this->lr(['a@example.test' => $this->lrHit('active', team: ['name' => 'lr  fantastic', 'leader' => true])]);

        $this->assertSame('legacy:joined', $this->sync($user, true));

        $this->assertSame($team, (int) $this->rows($agent)[0]->team_id);
        $this->assertSame(1, (int) $this->rows($agent)[0]->is_leader, 'the team had none');
    }

    public function test_before_the_migration_it_changes_nothing_else_and_never_errors(): void
    {
        $this->withoutTeamColumns();
        $old = $this->fhTeam('Old Team');
        $this->fhTeam('LR Fantastic');
        $this->fhTeam('Twin');
        $this->fhTeam('twin');
        [$onTeam, $onTeamAgent] = $this->person('a@example.test');
        $this->membership($onTeamAgent, $old);
        [$twin] = $this->person('twin@example.test');
        [$none] = $this->person('none@example.test');
        $this->lr([
            'a@example.test' => $this->lrHit('active', team: ['name' => 'LR Fantastic']),
            'twin@example.test' => $this->lrHit('active', team: ['name' => 'Twin']),
            'none@example.test' => $this->lrHit('active'),
        ]);

        $this->assertSame('legacy:nothing', $this->sync($onTeam, true), 'a move waits for the migration');
        $this->assertSame('legacy:no_team', $this->sync($twin, true), 'two teams answer to the name');
        $this->assertSame('legacy:nothing', $this->sync($none, true), 'LR names no team');
        $this->assertSame($old, (int) $this->rows($onTeamAgent)[0]->team_id);
        $this->assertSame('active', DB::table('agents')->where('user_id', $onTeam->id)->value('lr_employment_status'), 'the employment is still recorded');
    }

    public function test_before_the_migration_a_password_sign_in_just_works(): void
    {
        $this->withoutTeamColumns();
        Http::preventStrayRequests();
        $this->fhTeam('LR Fantastic');
        $this->person('a@example.test');

        $this->postJson('/api/login', ['email' => 'a@example.test', 'password' => 'secret-pass'])->assertOk();
    }
}
