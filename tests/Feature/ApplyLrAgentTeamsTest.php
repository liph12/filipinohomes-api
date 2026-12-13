<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesLrTeamColumns;
use Tests\TestCase;

/**
 * agents:apply-lr-teams — the reviewed way to match teams and leaders to Leuterio Realty. A report unless --force, and
 * --force is always an explicit, reviewed batch: named kinds, a reviewed list (or a small limit), each agent re-checked
 * just before. It asks LR nothing (Http::preventStrayRequests proves it).
 *
 * In-memory sqlite; the real migration for the columns.
 */
class ApplyLrAgentTeamsTest extends TestCase
{
    use CreatesAuthTables, CreatesLrTeamColumns;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->createAuthTables();
        $this->createLrTeamColumns();
        Http::fake(); // recording: the command must never reach LR, and that is checked, not assumed
        Model::clearBootedModels();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            File::delete($file);
        }
        Carbon::setTestNow();
        Model::clearBootedModels();

        parent::tearDown();
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    private function role(string $name): int
    {
        return DB::table('roles')->where('name', $name)->value('id') ?? DB::table('roles')->insertGetId(['name' => $name]);
    }

    /** An agent LR has on `$team` (found, asked an hour ago). */
    private function agent(string $email, string $team, bool $leader = false, array $extra = [], string $first = 'Agent'): int
    {
        $userId = DB::table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => 'x', 'role_id' => $this->role('agent')]);

        return DB::table('agents')->insertGetId($extra + [
            'user_id' => $userId, 'first_name' => $first, 'last_name' => 'Test', 'status' => 'active',
            'lr_employment_lookup' => 'found', 'lr_employment_status' => 'active', 'lr_employment_checked_at' => now()->subHour(),
            'lr_team_name' => $team, 'lr_is_leader' => $leader, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{0: int, 1: string} exit code, output */
    private function run_(array $args = []): array
    {
        $code = Artisan::call('agents:apply-lr-teams', $args);

        return [$code, Artisan::output()];
    }

    private function csv(array $ids): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lrteams');
        $this->files[] = $path;
        file_put_contents($path, "agent_id,name\n".implode("\n", array_map(fn ($id) => "{$id},x", $ids))."\n");

        return $path;
    }

    private function memberships(): int
    {
        return DB::table('team_agents')->count();
    }

    // ── the report ─────────────────────────────────────────────────────────

    public function test_a_report_counts_everything_and_writes_nothing(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $this->fhTeam('LR Aces');
        $this->fhTeam('lr  aces');
        $joiner = $this->agent('join@example.test', 'LR Fantastic');
        $this->agent('unknown@example.test', 'Brand New');
        $this->agent('unknown2@example.test', 'Brand New');
        $this->agent('ambiguous@example.test', 'LR Aces');
        $inSync = $this->agent('sync@example.test', 'LR Fantastic');
        $this->membership($inSync, $team);

        [$code, $out] = $this->run_();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('join', $out);
        $this->assertMatchesRegularExpression('/join\s+1/', $out);
        $this->assertMatchesRegularExpression('/lr_team_unknown[^\n]*\s2\n/', $out);
        $this->assertMatchesRegularExpression('/ambiguous_team[^\n]*\s1\n/', $out);
        $this->assertStringContainsString('In sync 1', $out);
        $this->assertStringContainsString('Brand New', $out);
        $this->assertStringContainsString('2 agents', $out);
        $this->assertStringContainsString('Active FH teams that share a name (1)', $out);
        $this->assertStringContainsString('Dry run — nothing was changed.', $out);
        $this->assertSame(1, $this->memberships(), 'only the one that was there');
        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $joiner)->count());
        $this->assertSame(0, DB::table('audits')->count());
        Http::assertNothingSent();
    }

    public function test_the_scheduled_run_prints_no_email_addresses_but_the_csv_does(): void
    {
        $this->fhTeam('LR Fantastic');
        $this->agent('secret.person@example.test', 'LR Fantastic');

        // The scheduler has no terminal: --no-interaction. A person at one gets a sample table with the addresses.
        [, $out] = $this->run_(['--no-interaction' => true]);
        $this->assertStringNotContainsString('secret.person@example.test', $out);
        $this->assertStringContainsString('Leuterio Realty knows', $out);

        [, $terminal] = $this->run_();
        $this->assertStringContainsString('secret.person@example.test', $terminal);

        [, $csv] = $this->run_(['--csv' => true]);
        $this->assertStringContainsString('secret.person@example.test', $csv);
    }

    public function test_the_csv_lists_the_differences_and_neutralises_formulas(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $this->agent('ok@example.test', 'LR Fantastic', false, [], 'Fine');
        $this->agent('evil@example.test', 'LR Fantastic', false, [], '=HYPERLINK("x")');
        $inSync = $this->agent('sync@example.test', 'LR Fantastic');
        $this->membership($inSync, $team);

        [$code, $csv] = $this->run_(['--csv' => true]);

        $this->assertSame(0, $code);
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertSame('agent_id,name,email,outcome,fh_team,lr_team,fh_leader,lr_leader,held,replaces_leader,lr_checked_at', $lines[0]);
        $this->assertCount(3, $lines, 'the header and the two joins: the agent in sync is not a difference');
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    public function test_the_same_options_on_a_report_preview_the_batch(): void
    {
        $this->fhTeam('LR Fantastic');
        $a = $this->agent('a@example.test', 'LR Fantastic');
        $b = $this->agent('b@example.test', 'LR Fantastic');
        $this->agent('c@example.test', 'LR Fantastic');

        [, $out] = $this->run_(['--only' => 'join', '--from-csv' => $this->csv([$a, $b, 4242]), '--exclude' => (string) $b]);

        $this->assertStringContainsString('what --force would apply with these options: 1 agent (join 1)', $out);
        $this->assertStringContainsString('1 id from the reviewed list is not a difference of that kind and would be ignored', $out);
        $this->assertSame(0, $this->memberships());
    }

    public function test_before_the_migration_it_waits_and_exits_cleanly(): void
    {
        Schema::table('agents', fn ($table) => $table->dropColumn(['lr_team_id', 'lr_team_name', 'lr_is_leader', 'lr_team_changed_at', 'team_admin_set_at']));
        Schema::table('teams', function ($table) {
            $table->dropIndex('teams_lr_team_id_idx');
            $table->dropColumn('lr_team_id');
        });
        app()->forgetInstance('lr_teams.schema_ready');

        [$code, $out] = $this->run_();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Waiting for a database update', $out);

        [$code, $out] = $this->run_(['--force' => true, '--only' => 'join', '--limit' => '5']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Waiting for a database update', $out);
    }

    // ── --force ────────────────────────────────────────────────────────────

    public function test_force_refuses_without_a_named_kind_and_without_a_reviewed_list_or_limit(): void
    {
        $this->fhTeam('LR Fantastic');
        $agent = $this->agent('a@example.test', 'LR Fantastic');

        [$code, $out] = $this->run_(['--force' => true, '--limit' => '5']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--force needs --only=', $out);

        [$code, $out] = $this->run_(['--force' => true, '--only' => 'join']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--force needs the reviewed list', $out);

        [$code, $out] = $this->run_(['--force' => true, '--only' => 'join', '--limit' => '51']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--limit above 50 needs the reviewed list', $out);

        [$code] = $this->run_(['--force' => true, '--only' => 'join', '--from-csv' => $this->csv([$agent]), '--csv' => true]);
        $this->assertSame(1, $code, '--csv is the report\'s');

        $this->assertSame(0, $this->memberships());
    }

    public function test_options_are_validated(): void
    {
        [$code, $out] = $this->run_(['--only' => 'join,teleport']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("Unknown --only 'teleport'", $out);

        [$code] = $this->run_(['--limit' => 'abc']);
        $this->assertSame(1, $code);

        [$code, $out] = $this->run_(['--from-csv' => '/no/such/file.csv']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('missing, unreadable, or has no agent ids', $out);
    }

    public function test_force_applies_only_the_named_kind_from_the_reviewed_list_and_audits_it(): void
    {
        $old = $this->fhTeam('Old Team');
        $this->fhTeam('LR Fantastic');
        $joiner = $this->agent('join@example.test', 'LR Fantastic', false, [], 'Joan');
        $mover = $this->agent('move@example.test', 'LR Fantastic');
        $this->membership($mover, $old);
        $left = $this->agent('left@example.test', 'LR Fantastic');

        [$code, $out] = $this->run_(['--force' => true, '--only' => 'join', '--from-csv' => $this->csv([$joiner, $mover])]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Changed 1 agent (join 1)', $out);
        $this->assertStringContainsString('1 id from the reviewed list is not a difference of that kind', $out);
        $this->assertSame(1, DB::table('team_agents')->where('agent_id', $joiner)->count(), 'on the list and the kind');
        $this->assertSame($old, (int) DB::table('team_agents')->where('agent_id', $mover)->value('team_id'), 'on the list, but a move was not asked for');
        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $left)->count(), 'not on the list');
        $audit = DB::table('audits')->where('source', 'lr_team_sync')->first();
        $this->assertNotNull($audit, 'audit.console is switched on by the command itself');
        $this->assertSame('LR team: Joan Test joined LR Fantastic', $audit->description);
    }

    public function test_force_with_a_small_limit_takes_the_first_agents_and_exclude_holds_back(): void
    {
        $this->fhTeam('LR Fantastic');
        $a = $this->agent('a@example.test', 'LR Fantastic');
        $b = $this->agent('b@example.test', 'LR Fantastic');
        $c = $this->agent('c@example.test', 'LR Fantastic');

        $this->run_(['--force' => true, '--only' => 'join,move', '--exclude' => (string) $a, '--limit' => '1']);

        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $a)->count());
        $this->assertSame(1, DB::table('team_agents')->where('agent_id', $b)->count());
        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $c)->count());
    }

    public function test_held_agents_and_the_reported_only_kinds_are_never_applied(): void
    {
        $team = $this->fhTeam('LR Fantastic');
        $held = $this->agent('held@example.test', 'LR Fantastic', false, ['team_admin_set_at' => now()]);
        $conflictLeader = $this->agent('boss@example.test', 'LR Fantastic', false);
        $this->membership($conflictLeader, $team, true);
        $wannabe = $this->agent('new@example.test', 'LR Fantastic', true, ['lr_employment_lookup' => 'found']);
        $this->membership($wannabe, $team);
        DB::table('agents')->where('id', $conflictLeader)->update(['lr_employment_lookup' => 'not_found']);

        $this->run_(['--force' => true, '--only' => 'join,move,leader_on,leader_change,leader_off', '--from-csv' => $this->csv([$held, $wannabe])]);

        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $held)->count(), 'an admin set it');
        $this->assertSame(0, (int) DB::table('team_agents')->where('agent_id', $wannabe)->value('is_leader'), 'a conflict is for a person');
        $this->assertSame(1, (int) DB::table('team_agents')->where('agent_id', $conflictLeader)->value('is_leader'));
    }

    public function test_a_list_reviewed_earlier_cannot_apply_what_no_longer_holds(): void
    {
        $other = $this->fhTeam('Other Team');
        $this->fhTeam('LR Fantastic');
        $agent = $this->agent('a@example.test', 'LR Fantastic');
        $list = $this->csv([$agent]);

        // The list was made when they had no team; an admin has since put them on Other Team.
        $this->membership($agent, $other);

        [, $out] = $this->run_(['--force' => true, '--only' => 'join', '--from-csv' => $list]);

        $this->assertStringContainsString('Changed 0 agents', $out);
        $this->assertSame($other, (int) DB::table('team_agents')->where('agent_id', $agent)->value('team_id'));
    }

    public function test_a_record_older_than_the_limit_is_not_applied_and_lr_is_never_asked(): void
    {
        $this->fhTeam('LR Fantastic');
        $stale = $this->agent('old@example.test', 'LR Fantastic', false, ['lr_employment_checked_at' => now()->subDays(9)]);

        [, $out] = $this->run_(['--force' => true, '--only' => 'join', '--from-csv' => $this->csv([$stale])]);

        $this->assertStringContainsString('Changed 0 agents', $out);
        $this->assertSame(0, $this->memberships());
        Http::assertNothingSent();
    }

    public function test_one_agent_failing_does_not_stop_the_rest(): void
    {
        $this->fhTeam('LR Fantastic');
        $a = $this->agent('a@example.test', 'LR Fantastic');
        $b = $this->agent('b@example.test', 'LR Fantastic');
        // The first agent's membership insert is refused by a table-level trigger-like failure: a unique key on agent_id.
        DB::statement('CREATE UNIQUE INDEX team_agents_agent_unique ON team_agents (agent_id)');
        $this->membership($a, $this->fhTeam('Blocker'), false, 'inactive');
        DB::table('team_agents')->where('agent_id', $a)->delete();
        DB::statement('CREATE TRIGGER fail_a BEFORE INSERT ON team_agents WHEN NEW.agent_id = '.$a." BEGIN SELECT RAISE(ABORT, 'refused'); END");

        [$code, $out] = $this->run_(['--force' => true, '--only' => 'join', '--from-csv' => $this->csv([$a, $b])]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('failed 1', $out);
        $this->assertSame(1, DB::table('team_agents')->where('agent_id', $b)->count());
        Http::assertNothingSent();
    }
}
