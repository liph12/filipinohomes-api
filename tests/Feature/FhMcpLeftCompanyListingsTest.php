<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Setting;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesCompanyEventTables;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * People who have left Filipino Homes (LeftCompany: resigned, terminated, or a removed agent profile) are absent from
 * what fh_listings, team_listings, fh_events and fh_event_prepare answer. Inactive agents have not left and stay.
 *
 * The fixture is the Executive Report's (today Nov 10, 2026, 2 PM in Manila): a1 leads Alpha (a1 and a2); a2 holds L3,
 * L8 and L10; a4 holds L6; a5 is inactive. Here a2 resigns and a4's profile is removed (soft-deleted, still an agent).
 */
class FhMcpLeftCompanyListingsTest extends TestCase
{
    use CreatesCompanyEventTables;
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $leaderKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        config(['audit.console' => true]);
        $this->createExecutiveReportTables();

        foreach ([
            '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
            '2026_11_24_000002_add_who_to_mcp_keys_table.php',
            '2026_11_24_000003_let_mcp_keys_be_permanent.php',
            '2026_10_22_000001_create_listing_view_days_table.php',
            '2026_11_11_000002_create_inquiry_ai_replies.php',
            '2026_12_03_000001_create_mcp_pending_actions_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $this->createCompanyEventTables();
        $this->addTheColumnsTheFixtureLeavesOut();

        $this->id = $this->seedExecutiveScenario();
        $this->id['u2'] = (int) DB::table('agents')->where('id', $this->id['a2'])->value('user_id');
        $this->id['u4'] = (int) DB::table('agents')->where('id', $this->id['a4'])->value('user_id');
        $this->id['u5'] = (int) DB::table('agents')->where('id', $this->id['a5'])->value('user_id');
        $this->id['L_inactive'] = $this->makeListing($this->id['a5'], ['city' => 10, 'name' => 'Inactive Agent House']);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        // Views in the last 30 days for one listing of each kind of agent.
        foreach (['L1' => 9, 'L3' => 8, 'L8' => 7, 'L6' => 6, 'L_inactive' => 5] as $listing => $views) {
            DB::table('listing_view_days')->insert(['date' => '2026-11-09', 'listing_id' => $this->id[$listing], 'views' => $views]);
        }

        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->leaderKey = $this->keyFor($this->id['u1']);

        Setting::set(Capability::Records->key(), 'on');
        CapabilitySwitch::set(Capability::Actions, CapabilitySwitch::ON);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function addTheColumnsTheFixtureLeavesOut(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->text('audit_notes')->nullable();
            $table->text('audit_checklist')->nullable();
            $table->text('agent_edited_fields')->nullable();
            $table->unsignedBigInteger('audited_by')->nullable();
            $table->timestamp('re_submitted_at')->nullable();
            $table->unsignedBigInteger('clicks')->default(0);
        });
        Schema::table('properties', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->text('amenities')->nullable();
            $table->string('turnover_status')->nullable();
            $table->unsignedBigInteger('furnishing_id')->nullable();
            $table->text('ats_remarks')->nullable();
        });
        Schema::table('property_attributes', function (Blueprint $table) {
            $table->unsignedInteger('bedroom_count')->default(0);
            $table->unsignedInteger('bathroom_count')->default(0);
            $table->unsignedInteger('garage_count')->default(0);
        });
        Schema::create('furnishings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('amenities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
        });
        DB::table('categories')->insert(['id' => 4, 'name' => 'Assume Balance']);
    }

    /** a2 resigns; a4's agent profile is removed while the account is still an agent. */
    private function peopleLeave(): void
    {
        DB::table('agents')->where('id', $this->id['a2'])->update(['status' => 'resigned']);
        DB::table('agents')->where('id', $this->id['a4'])->update(['deleted_at' => now()]);
    }

    private function keyFor(int $userId): string
    {
        return McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
    }

    private function rpc(string $method, array $params, string $key): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-06-18',
            'Authorization' => 'Bearer '.$key,
        ]);
    }

    /** @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null} */
    private function tool(string $tool, array $arguments, string $key): array
    {
        $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $key);
        $text = (string) $response->json('result.content.0.text');

        return ['rpc_error' => $response->json('error.message'), 'is_error' => (bool) $response->json('result.isError'), 'text' => $text, 'data' => json_decode($text, true)];
    }

    /** @return array<string, mixed> */
    private function ok(string $tool, array $arguments, string $key): array
    {
        $answer = $this->tool($tool, $arguments, $key);
        $this->assertNull($answer['rpc_error'], (string) $answer['rpc_error']);
        $this->assertFalse($answer['is_error'], $answer['text']);

        return $answer['data'];
    }

    /** What the tool says for a refusal, with the asked-for id taken out so two refusals can be compared. */
    private function refusal(string $tool, array $arguments, string $key, int $id): string
    {
        $answer = $this->tool($tool, $arguments, $key);
        $this->assertTrue($answer['is_error'] || $answer['rpc_error'] !== null, 'refused: '.$answer['text']);

        return str_replace((string) $id, '#', (string) ($answer['rpc_error'] ?? $answer['text']));
    }

    private function makeEvent(string $title, int $createdBy, array $more = []): int
    {
        return DB::table('company_events')->insertGetId($more + [
            'title' => $title, 'slug' => str($title)->slug()->toString(), 'place' => 'Cebu Office', 'starts_at' => '2026-12-05 10:00:00', 'timezone' => 'Asia/Manila',
            'status' => 'active', 'is_public' => 0, 'registration_open' => 0, 'capacity' => 50, 'created_by' => $createdBy, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── fh_listings ─────────────────────────────────────────────────────────

    public function test_fh_listings_answers_a_left_agents_listing_like_one_that_does_not_exist(): void
    {
        // Before anyone leaves, both listings are answered in full.
        $this->assertSame($this->id['L3'], $this->ok('fh_listings', ['listing_id' => $this->id['L3']], $this->adminKey)['id']);
        $this->assertSame($this->id['L6'], $this->ok('fh_listings', ['listing_id' => $this->id['L6']], $this->adminKey)['id']);

        $this->peopleLeave();

        $unknown = $this->refusal('fh_listings', ['listing_id' => 987654], $this->adminKey, 987654);
        $this->assertSame($unknown, $this->refusal('fh_listings', ['listing_id' => $this->id['L3']], $this->adminKey, $this->id['L3']), 'resigned');
        $this->assertSame($unknown, $this->refusal('fh_listings', ['listing_id' => $this->id['L6']], $this->adminKey, $this->id['L6']), 'removed');

        // Someone inactive has not left.
        $inactive = $this->ok('fh_listings', ['listing_id' => $this->id['L_inactive']], $this->adminKey);
        $this->assertSame('inactive', $inactive['agent']['status']);
        $this->assertSame($this->id['L1'], $this->ok('fh_listings', ['listing_id' => $this->id['L1']], $this->adminKey)['id']);
    }

    public function test_a_ranking_leaves_left_agents_out_of_its_rows_and_its_total_and_their_id_answers_like_an_unknown_one(): void
    {
        $before = $this->ok('fh_listings', ['rank' => 'most_viewed', 'days' => 30], $this->adminKey);
        $this->assertSame([$this->id['L1'], $this->id['L3'], $this->id['L8'], $this->id['L6'], $this->id['L_inactive']], array_column($before['rows'], 'id'));

        $this->peopleLeave();

        $after = $this->ok('fh_listings', ['rank' => 'most_viewed', 'days' => 30, 'per_page' => 1], $this->adminKey);
        $this->assertSame(2, $after['paging']['total'], 'the count leaves them out too, so the pages are not short');
        $this->assertSame(2, $after['paging']['last_page']);
        $this->assertSame([$this->id['L1']], array_column($after['rows'], 'id'));
        $second = $this->ok('fh_listings', ['rank' => 'most_viewed', 'days' => 30, 'per_page' => 1, 'page' => 2], $this->adminKey);
        $this->assertSame([$this->id['L_inactive']], array_column($second['rows'], 'id'));
        $this->assertSame(2, $second['rows'][0]['position']);

        // A left agent's id narrows to nothing, as an id nobody has does.
        $unknown = $this->ok('fh_listings', ['rank' => 'most_viewed', 'days' => 30, 'agent_id' => 987654], $this->adminKey);
        foreach (['a2', 'a4'] as $agent) {
            $left = $this->ok('fh_listings', ['rank' => 'most_viewed', 'days' => 30, 'agent_id' => $this->id[$agent]], $this->adminKey);
            $this->assertSame([], $left['rows']);
            $this->assertSame(0, $left['paging']['total']);
            $this->assertSame($unknown['note'], $left['note']);
        }

        $this->assertSame([$this->id['L_inactive']], array_column($this->ok('fh_listings', ['rank' => 'most_viewed', 'days' => 30, 'agent_id' => $this->id['a5']], $this->adminKey)['rows'], 'id'));
    }

    // ── team_listings ───────────────────────────────────────────────────────

    public function test_team_listings_leaves_out_a_member_who_resigned(): void
    {
        $before = $this->ok('team_listings', ['needs' => 'all', 'per_page' => 25], $this->leaderKey);
        $this->assertContains($this->id['L3'], array_column($before['rows'], 'id'));

        $this->peopleLeave();

        $after = $this->ok('team_listings', ['needs' => 'all', 'per_page' => 25], $this->leaderKey);
        $ids = array_column($after['rows'], 'id');
        sort($ids);
        $mine = [$this->id['L1'], $this->id['L2'], $this->id['L9']];
        sort($mine);

        $this->assertSame($mine, $ids, 'only a1\'s listings: none of a2\'s');
        $this->assertSame(3, $after['paging']['total']);
        $this->assertSame(3, $after['summary']['listings']);
        $this->assertNotContains($this->id['a2'], array_column($after['by_agent']['members'] ?? [], 'id'));
        $this->assertStringNotContainsString('Agent '.$this->id['u2'], json_encode($after));

        // Asked for by id, a2's listing answers like one that is not the team's.
        $unknown = $this->refusal('team_listings', ['listing_id' => 987654], $this->leaderKey, 987654);
        $this->assertSame($unknown, $this->refusal('team_listings', ['listing_id' => $this->id['L3']], $this->leaderKey, $this->id['L3']));
    }

    // ── fh_events and fh_event_prepare ──────────────────────────────────────

    public function test_fh_events_hides_a_resigned_agents_event_and_keeps_company_events_and_an_inactive_agents(): void
    {
        $company = $this->makeEvent('Company Summit', $this->id['admin']);
        $resigned = $this->makeEvent('Resigned Open House', $this->id['u2'], ['agent_id' => $this->id['a2'], 'placement' => 'own_page']);
        $removed = $this->makeEvent('Removed Open House', $this->id['u4'], ['agent_id' => $this->id['a4'], 'placement' => 'own_page']);
        $inactive = $this->makeEvent('Inactive Open House', $this->id['u5'], ['agent_id' => $this->id['a5'], 'placement' => 'own_page']);

        $this->peopleLeave();

        $events = $this->ok('fh_events', [], $this->adminKey);
        $ids = array_column($events['events'], 'id');
        sort($ids);
        $this->assertSame([$company, $inactive], $ids);
        $this->assertSame(2, $events['count']);
        $this->assertStringNotContainsString('Resigned Open House', json_encode($events));

        // Asked for by id: the same as an event that is not there.
        $this->assertSame(0, $this->ok('fh_events', ['event_id' => $resigned], $this->adminKey)['count']);
        $this->assertSame(0, $this->ok('fh_events', ['event_id' => $removed], $this->adminKey)['count']);
        $this->assertSame(1, $this->ok('fh_events', ['event_id' => $inactive], $this->adminKey)['count']);

        // Preparing a change, or a cover photo: refused like an unknown event.
        $unknown = $this->refusal('fh_event_prepare', ['event_id' => 987654, 'title' => 'New'], $this->adminKey, 987654);
        $this->assertSame($unknown, $this->refusal('fh_event_prepare', ['event_id' => $resigned, 'title' => 'New'], $this->adminKey, $resigned));
        $this->assertSame(
            $this->refusal('event_cover_upload_link', ['event_id' => 987654], $this->adminKey, 987654),
            $this->refusal('event_cover_upload_link', ['event_id' => $resigned], $this->adminKey, $resigned),
        );

        $prepared = $this->tool('fh_event_prepare', ['event_id' => $inactive, 'title' => 'Renamed'], $this->adminKey);
        $this->assertFalse($prepared['is_error'], $prepared['text']);
        $this->assertNull($prepared['rpc_error']);
    }
}
