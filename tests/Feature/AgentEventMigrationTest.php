<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The migration that gives company events an agent and a placement (2026_12_07_000001): what it backfills, and that it can be undone.
 * Run against the in-memory test database only; it is never run against a real one from here.
 */
class AgentEventMigrationTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private function migration(string $file): object
    {
        return require database_path('migrations/'.$file);
    }

    /** The company events tables as they were before this migration. */
    private function tablesBefore(): void
    {
        $this->createExecutiveReportTables();

        foreach (['2026_09_07_000001_create_company_events_tables.php', '2026_09_15_000001_add_public_page_and_registrations_to_company_events.php', '2026_12_06_000001_add_days_video_pin_and_fields_to_company_events.php'] as $file) {
            $this->migration($file)->up();
        }
    }

    private function event(string $title, ?int $createdBy): int
    {
        return (int) DB::table('company_events')->insertGetId([
            'title' => $title, 'slug' => str($title)->slug()->toString(), 'place' => 'Cebu', 'starts_at' => '2026-12-05 10:00:00', 'timezone' => 'Asia/Manila',
            'status' => 'active', 'created_by' => $createdBy, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_it_backfills_the_events_agents_made_as_agent_events_on_both_and_leaves_company_events_alone(): void
    {
        $this->tablesBefore();
        $admin = $this->makeUser(self::ADMIN);
        [$agentId, $agentUser] = $this->makeAgent();
        $client = $this->makeUser(self::CLIENT);

        $mine = $this->event('Agent Event', $agentUser);
        $company = $this->event('Company Event', $admin);
        $clients = $this->event('Client Event', $client);
        $orphan = $this->event('Nobody Event', null);

        $this->migration('2026_12_07_000001_add_agent_and_placement_to_company_events.php')->up();

        $row = fn (int $id): object => DB::table('company_events')->find($id);
        $this->assertSame([$agentId, 'both'], [(int) $row($mine)->agent_id, $row($mine)->placement]);

        foreach ([$company, $clients, $orphan] as $id) {
            $this->assertNull($row($id)->agent_id);
            $this->assertNull($row($id)->placement);
        }
    }

    public function test_a_user_with_a_deleted_agent_row_and_an_active_one_gets_the_active_one(): void
    {
        $this->tablesBefore();
        [$old, $user] = $this->makeAgent();
        DB::table('agents')->where('id', $old)->update(['deleted_at' => now()]);
        $active = (int) DB::table('agents')->insertGetId(['user_id' => $user, 'first_name' => 'Juan', 'last_name' => 'Cruz', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertGreaterThan($old, $active, 'the deleted row has the lower id, which is what MIN(id) would have picked');

        $event = $this->event('Open House', $user);
        $this->migration('2026_12_07_000001_add_agent_and_placement_to_company_events.php')->up();

        $this->assertSame($active, (int) DB::table('company_events')->find($event)->agent_id);

        // Two rows that are both deleted, or both active: one of them (the lowest), and the event is still backfilled once.
        [$a, $other] = $this->makeAgent();
        $b = (int) DB::table('agents')->insertGetId(['user_id' => $other, 'first_name' => 'Ana', 'last_name' => 'Cruz', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $second = $this->event('Second', $other);
        DB::table('company_events')->where('id', $second)->update(['agent_id' => null, 'placement' => null]);
        $this->migration('2026_12_07_000001_add_agent_and_placement_to_company_events.php')->down();
        $this->migration('2026_12_07_000001_add_agent_and_placement_to_company_events.php')->up();
        $this->assertSame($a, (int) DB::table('company_events')->find($second)->agent_id);
        $this->assertGreaterThan($a, $b);
    }

    public function test_it_can_be_undone(): void
    {
        $this->tablesBefore();
        $this->migration('2026_12_07_000001_add_agent_and_placement_to_company_events.php')->up();
        $this->assertTrue(Schema::hasColumns('company_events', ['agent_id', 'placement']));

        $this->migration('2026_12_07_000001_add_agent_and_placement_to_company_events.php')->down();

        $this->assertFalse(Schema::hasColumn('company_events', 'agent_id'));
        $this->assertFalse(Schema::hasColumn('company_events', 'placement'));
        $this->assertTrue(Schema::hasColumns('company_events', ['title', 'slug', 'status', 'created_by', 'event_days']), 'the rest of the table is as it was');
    }
}
