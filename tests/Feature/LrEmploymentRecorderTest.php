<?php

namespace Tests\Feature;

use App\Services\LeuterioreRealty\LrEmploymentRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesLrTeamColumns;
use Tests\TestCase;

/**
 * LrEmploymentRecorder::record — how an LR answer is written down, and above
 * all when `lr_employment_changed_at` moves. That timestamp is what lets an
 * admin's decision stick (agents:apply-lr-status holds an agent an admin
 * touched AFTER LR last changed its mind), so it must only ever advance when
 * the value in the row really changes.
 *
 * In-memory sqlite; no LR involved.
 */
class LrEmploymentRecorderTest extends TestCase
{
    use CreatesAuthTables, CreatesLrTeamColumns;

    private int $agentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        $userId = DB::table('users')->insertGetId([
            'name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'role_id' => 1,
        ]);
        $this->agentId = DB::table('agents')->insertGetId([
            'user_id' => $userId, 'first_name' => 'A', 'last_name' => 'B', 'status' => 'active',
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ]);
        Carbon::setTestNow('2026-11-18 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(): object
    {
        return DB::table('agents')->where('id', $this->agentId)->first();
    }

    private function found(string $status): array
    {
        return ['result' => 'found', 'status' => $status];
    }

    private function record(array $lookup): void
    {
        (new LrEmploymentRecorder)->record($this->agentId, $lookup);
    }

    private function at(string $when): void
    {
        Carbon::setTestNow($when);
    }

    public function test_the_first_observation_records_the_value_and_leaves_changed_at_null(): void
    {
        $this->record($this->found('inactive'));

        $row = $this->row();
        $this->assertSame('found', $row->lr_employment_lookup);
        $this->assertSame('inactive', $row->lr_employment_status);
        $this->assertSame('2026-11-18 10:00:00', $row->lr_employment_checked_at);
        $this->assertNull($row->lr_employment_changed_at, 'an admin decision made before the sync existed must still count');
    }

    public function test_a_different_value_moves_changed_at(): void
    {
        $this->record($this->found('active'));
        $this->at('2026-11-20 08:00:00');

        $this->record($this->found('terminated'));

        $this->assertSame('terminated', $this->row()->lr_employment_status);
        $this->assertSame('2026-11-20 08:00:00', $this->row()->lr_employment_changed_at);
    }

    public function test_the_same_value_again_never_moves_changed_at_whoever_asks(): void
    {
        // The sync records X's new value on Monday; on Wednesday the apply
        // command, working from a snapshot it read before Monday, records the
        // SAME value. Deciding "did it change?" from that stale snapshot would
        // re-advance changed_at past an admin override made on Tuesday and
        // un-hold the agent. The comparison is made against the row itself.
        $this->record($this->found('active'));
        $this->at('2026-11-23 09:00:00');
        $this->record($this->found('inactive'));
        $this->at('2026-11-25 09:00:00');

        $this->record($this->found('inactive'));
        $this->record($this->found('inactive'));

        $this->assertSame('2026-11-23 09:00:00', $this->row()->lr_employment_changed_at);
        $this->assertSame('2026-11-25 09:00:00', $this->row()->lr_employment_checked_at, 'checked_at still advances');
    }

    public function test_lr_having_no_status_and_then_setting_one_is_a_change_and_so_is_the_way_back(): void
    {
        $this->record($this->found(''));
        $this->assertNull($this->row()->lr_employment_changed_at);

        $this->at('2026-11-19 10:00:00');
        $this->record($this->found('inactive'));
        $this->assertSame('2026-11-19 10:00:00', $this->row()->lr_employment_changed_at);

        $this->at('2026-11-20 10:00:00');
        $this->record($this->found(''));
        $this->assertSame('2026-11-20 10:00:00', $this->row()->lr_employment_changed_at);
    }

    public function test_a_miss_or_an_error_keeps_what_we_knew_and_only_restamps_the_lookup(): void
    {
        $this->record($this->found('inactive'));
        $this->at('2026-11-21 10:00:00');

        $this->record(['result' => 'not_found', 'status' => null]);
        $row = $this->row();
        $this->assertSame('not_found', $row->lr_employment_lookup);
        $this->assertSame('inactive', $row->lr_employment_status, 'an outage or a miss must not erase the last good value');
        $this->assertNull($row->lr_employment_changed_at);
        $this->assertSame('2026-11-21 10:00:00', $row->lr_employment_checked_at);

        $this->record(['result' => 'error', 'status' => null]);
        $this->assertSame('error', $this->row()->lr_employment_lookup);
        $this->assertSame('inactive', $this->row()->lr_employment_status);
    }

    public function test_recording_touches_no_audit_row_and_not_updated_at(): void
    {
        $this->record($this->found('active'));
        $this->record($this->found('terminated'));

        $this->assertSame('2026-01-01 00:00:00', $this->row()->updated_at, 'agent pages and sitemaps read updated_at');
        $this->assertSame(0, DB::table('audits')->count());
        $this->assertSame('active', $this->row()->status, 'and agents.status is never touched here');
    }

    // ── the team LR names ───────────────────────────────────────────────────

    private function foundWithTeam(string $name, ?int $id = null, bool $leader = false, string $status = 'active'): array
    {
        return ['result' => 'found', 'status' => $status, 'team' => ['id' => $id, 'name' => $name, 'is_leader' => $leader]];
    }

    public function test_the_team_is_recorded_with_the_employment_and_the_first_observation_leaves_changed_at_null(): void
    {
        $this->createLrTeamColumns();

        $this->record($this->foundWithTeam('LR Fantastic', 42, true));

        $row = $this->row();
        $this->assertSame('active', $row->lr_employment_status);
        $this->assertSame(42, (int) $row->lr_team_id);
        $this->assertSame('LR Fantastic', $row->lr_team_name);
        $this->assertSame(1, (int) $row->lr_is_leader);
        $this->assertNull($row->lr_team_changed_at, 'a team an admin set by hand before the sync existed must still count');
    }

    public function test_a_different_team_or_leader_flag_moves_changed_at_and_the_same_answer_does_not(): void
    {
        $this->createLrTeamColumns();
        $this->record($this->foundWithTeam('LR Fantastic', 42));

        $this->at('2026-11-20 08:00:00');
        $this->record($this->foundWithTeam('G-Force', 43));
        $this->assertSame('2026-11-20 08:00:00', $this->row()->lr_team_changed_at, 'another team');

        $this->at('2026-11-21 08:00:00');
        $this->record($this->foundWithTeam('G-Force', 43));
        $this->assertSame('2026-11-20 08:00:00', $this->row()->lr_team_changed_at, 'the same answer again, whoever asks');

        $this->at('2026-11-22 08:00:00');
        $this->record($this->foundWithTeam('G-Force', 43, true));
        $this->assertSame('2026-11-22 08:00:00', $this->row()->lr_team_changed_at, 'a new leader flag');

        // The same team, no longer its leader: LR took the flag away.
        $this->at('2026-11-22 20:00:00');
        $this->record($this->foundWithTeam('G-Force', 43, false));
        $this->assertSame('2026-11-22 20:00:00', $this->row()->lr_team_changed_at, 'a leader flag taken away');
        $this->assertSame(0, (int) $this->row()->lr_is_leader);

        $this->at('2026-11-23 08:00:00');
        $this->record($this->foundWithTeam('', null));
        $this->assertSame('2026-11-23 08:00:00', $this->row()->lr_team_changed_at, 'LR having no team any more');
        $this->assertSame('', $this->row()->lr_team_name);
        $this->assertNull($this->row()->lr_team_id);
        $this->assertSame(0, (int) $this->row()->lr_is_leader);
    }

    public function test_a_rename_under_the_same_lr_id_is_the_same_team_and_a_name_change_without_ids_is_not(): void
    {
        $this->createLrTeamColumns();
        $this->record($this->foundWithTeam('LR Fantastic', 42));

        $this->at('2026-11-20 08:00:00');
        $this->record($this->foundWithTeam('LR Fantastic Four', 42));
        $this->assertNull($this->row()->lr_team_changed_at, 'same id, new name: LR renamed the team, the agent did not move');

        // Without an id to compare, the name is all there is — case aside.
        $this->record($this->foundWithTeam('lr fantastic four'));
        $this->assertNull($this->row()->lr_team_changed_at);

        $this->at('2026-11-21 08:00:00');
        $this->record($this->foundWithTeam('Eagle Team'));
        $this->assertSame('2026-11-21 08:00:00', $this->row()->lr_team_changed_at);
    }

    public function test_a_miss_or_an_error_leaves_the_team_as_it_was(): void
    {
        $this->createLrTeamColumns();
        $this->record($this->foundWithTeam('LR Fantastic', 42, true));
        $this->at('2026-11-21 10:00:00');

        $this->record(['result' => 'not_found', 'status' => null]);
        $this->record(['result' => 'error', 'status' => null, 'team' => null]);

        $row = $this->row();
        $this->assertSame('LR Fantastic', $row->lr_team_name);
        $this->assertSame(1, (int) $row->lr_is_leader);
        $this->assertNull($row->lr_team_changed_at);
    }

    public function test_a_found_answer_without_a_team_key_leaves_the_team_alone(): void
    {
        $this->createLrTeamColumns();
        $this->record($this->foundWithTeam('LR Fantastic', 42));

        // The shape the old callers pass: status only.
        $this->record(['result' => 'found', 'status' => 'inactive']);

        $this->assertSame('inactive', $this->row()->lr_employment_status);
        $this->assertSame('LR Fantastic', $this->row()->lr_team_name);
    }

    public function test_before_the_migration_the_employment_is_recorded_and_the_team_is_skipped(): void
    {
        // No createLrTeamColumns(): agents has no lr_team_* columns, as on a server where the migration has not run yet.
        $this->record($this->foundWithTeam('LR Fantastic', 42, true, 'terminated'));

        $this->assertSame('terminated', $this->row()->lr_employment_status);
        $this->assertSame('found', $this->row()->lr_employment_lookup);
    }

    public function test_a_failing_team_write_never_stops_the_employment_record(): void
    {
        $this->createLrTeamColumns();
        Log::spy();

        // The columns are there when the check is made, then the table refuses the write (a column dropped meanwhile).
        Schema::table('agents', fn ($table) => $table->dropColumn('lr_is_leader'));

        $this->record($this->foundWithTeam('LR Fantastic', 42, true, 'inactive'));

        $this->assertSame('inactive', $this->row()->lr_employment_status, 'the status is recorded whatever happens to the team');
        Log::shouldHaveReceived('warning')->once();
    }
}
