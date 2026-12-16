<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * System Logs' export: it holds what the page showed (the same filters as the list), and filtered to "reassigned" (a
 * secretary or admin handing an inquiry to another agent) it is a hand-over log: who did it, from which agent to which, why
 * and from where. Admins only.
 */
class ActivityLogExportTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 06:00', 'UTC'));
        $this->createExecutiveReportTables();

        Schema::dropIfExists('audits');
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->longText('old_values')->nullable();
            $table->longText('new_values')->nullable();
            $table->text('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            $table->string('category', 64)->nullable();
            $table->string('source', 64)->nullable();
            $table->string('client', 16)->nullable();
            $table->string('device_platform', 16)->nullable();
            $table->string('subject_label')->nullable();
            $table->string('user_role', 32)->nullable();
            $table->string('user_name', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });

        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
        $this->id['bea'] = $this->makeUser(self::ADMIN, ['name' => 'Bea Secretary']);
        $this->id['ana'] = $this->makeUser(self::AGENT, ['name' => 'Ana Active']);
        $this->id['ivan'] = $this->makeUser(self::AGENT, ['name' => 'Ivan Idle']);

        // A hand-over written now: names kept as values, with where it was done from and a bulk batch.
        $this->log('reassigned', 'secretary_reassign', 'inquiries', 'Bea Secretary passed the inquiry on One Oasis from Ivan Idle to Ana Active (inactive agent) · bulk action a1b2c3', [
            'old' => ['agent' => 'Ivan Idle', 'agent_user_id' => $this->id['ivan']],
            'new' => ['agent' => 'Ana Active', 'agent_user_id' => $this->id['ana'], 'reasons' => 'inactive agent', 'listing' => 'One Oasis', 'batch' => 'a1b2c3d4-0000-0000-0000-000000000000'],
            'ip' => '203.177.12.10', 'ua' => 'Mozilla/5.0 Chrome/131.0', 'conversation' => 77, 'user' => $this->id['bea'], 'role' => 'admin',
        ]);
        // One written before names were kept: only the ids are in the values.
        $this->log('reassigned', 'secretary_reassign', 'inquiries', 'Bea Secretary passed the inquiry from Ana Active to Ivan Idle (no reply 24h)', [
            'old' => ['agent_user_id' => $this->id['ana']],
            'new' => ['agent_user_id' => $this->id['ivan']],
            'conversation' => 78, 'user' => $this->id['bea'], 'role' => 'admin',
        ]);
        // Other things in the log.
        $this->log('updated', 'admin_status_dropdown', 'agents', 'The Boss changed an agent\'s status', ['conversation' => null, 'user' => $this->id['admin'], 'role' => 'admin']);
        $this->log('created', null, 'listings', 'A listing was created', ['conversation' => null, 'user' => $this->id['ana'], 'role' => 'agent']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $o */
    private function log(string $event, ?string $source, string $category, string $description, array $o): void
    {
        DB::table('audits')->insert([
            'event' => $event, 'source' => $source, 'category' => $category, 'description' => $description,
            'user_id' => $o['user'] ?? null, 'user_type' => User::class, 'user_role' => $o['role'] ?? null,
            'user_name' => isset($o['user']) ? DB::table('users')->where('id', $o['user'])->value('name') : null,
            'auditable_type' => isset($o['conversation']) ? 'App\\Models\\Conversation' : null, 'auditable_id' => $o['conversation'] ?? null,
            'subject_label' => 'One Oasis',
            'old_values' => isset($o['old']) ? json_encode($o['old']) : null, 'new_values' => isset($o['new']) ? json_encode($o['new']) : null,
            'ip_address' => $o['ip'] ?? null, 'user_agent' => $o['ua'] ?? null,
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::query()->findOrFail($this->id[$who]), 'sanctum');
    }

    /** @return list<list<string>> the rows of the CSV, header first */
    private function csv(array $query): array
    {
        $response = $this->get('/api/activity-logs/export?'.http_build_query($query + ['format' => 'csv']))->assertOk();
        $lines = array_filter(explode("\n", trim($response->streamedContent())));

        return array_map('str_getcsv', array_values($lines));
    }

    public function test_the_export_holds_what_the_filters_say_not_the_whole_log(): void
    {
        $this->as('admin');

        $all = $this->csv([]);
        $this->assertCount(5, $all, 'no filter: the header and the four rows');

        $this->assertCount(3, $this->csv(['category' => 'inquiries']), 'header and the two hand-overs');
        $this->assertCount(2, $this->csv(['source' => 'admin_status_dropdown']));
        $this->assertCount(2, $this->csv(['search' => 'a listing was created']));
        $this->assertCount(2, $this->csv(['role' => 'agent']), 'what a person of that role did');
        $this->assertCount(1, $this->csv(['search' => 'nothing says this']));
    }

    public function test_filtered_to_reassigned_it_is_a_hand_over_log_with_both_agents_and_where_it_was_done_from(): void
    {
        $this->as('admin');

        $rows = $this->csv(['event' => 'reassigned']);

        $this->assertSame(['id', 'when_manila', 'reassigned_by', 'role', 'from_agent', 'to_agent', 'listing', 'reasons', 'bulk_batch', 'conversation_id', 'ip_address', 'browser'], $rows[0]);
        $this->assertCount(3, $rows);

        $new = array_combine($rows[0], $rows[1]);
        $this->assertSame('2026-12-16 14:00:00', $new['when_manila']);
        $this->assertSame('Bea Secretary', $new['reassigned_by']);
        $this->assertSame('Ivan Idle', $new['from_agent']);
        $this->assertSame('Ana Active', $new['to_agent']);
        $this->assertSame('One Oasis', $new['listing']);
        $this->assertSame('inactive agent', $new['reasons']);
        $this->assertSame('a1b2c3', $new['bulk_batch']);
        $this->assertSame('77', $new['conversation_id']);
        $this->assertSame('203.177.12.10', $new['ip_address']);
        $this->assertSame('Mozilla/5.0 Chrome/131.0', $new['browser']);

        $old = array_combine($rows[0], $rows[2]);
        $this->assertSame('Ana Active', $old['from_agent'], 'a row from before names were kept is filled from the agents');
        $this->assertSame('Ivan Idle', $old['to_agent']);
        $this->assertSame('', $old['bulk_batch']);
        $this->assertSame('', $old['ip_address'], 'not made up for old rows');
    }

    public function test_the_migration_gives_old_hand_over_rows_the_new_event_and_touches_nothing_else(): void
    {
        // The two hand-overs of setUp are already "reassigned": make them the old kind, and add look-alikes.
        DB::table('audits')->where('source', 'secretary_reassign')->update(['event' => 'updated']);
        $this->log('updated', 'admin_status_dropdown', 'agents', 'Not a hand-over', ['conversation' => null]);
        $this->log('created', 'secretary_reassign', 'inquiries', 'Same source, other event', ['conversation' => null]);

        $migration = require database_path('migrations/2026_12_16_000001_mark_inquiry_reassignment_audits.php');
        $migration->up();
        $migration->up(); // safe to run again

        $this->assertSame(2, DB::table('audits')->where('source', 'secretary_reassign')->where('event', 'reassigned')->count());
        $this->assertSame(1, DB::table('audits')->where('source', 'secretary_reassign')->where('event', 'created')->count());
        $this->assertSame(2, DB::table('audits')->where('event', 'updated')->count(), 'the status change and the first look-alike');

        $migration->down();
        $this->assertSame(0, DB::table('audits')->where('event', 'reassigned')->count());
    }

    public function test_json_keeps_its_shape_and_only_an_admin_may_export(): void
    {
        $this->as('admin');
        $json = json_decode($this->get('/api/activity-logs/export?format=json&event=reassigned')->assertOk()->streamedContent(), true);
        $this->assertCount(2, $json);
        $this->assertSame('reassigned', $json[0]['event']);

        $this->as('ana');
        $this->get('/api/activity-logs/export?format=csv&event=reassigned')->assertForbidden();
    }
}
