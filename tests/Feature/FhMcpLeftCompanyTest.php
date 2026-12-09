<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Agent;
use App\Models\Listing;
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
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * People who have left Filipino Homes (LeftCompany: resigned, terminated, or a removed agent profile) are absent from
 * what fh_agents, fh_find, fh_activity, fh_inquiries, fh_leads, team_roster and fh_agent_status_prepare answer. Inactive
 * agents have not left and stay.
 *
 * The fixture is the Executive Report's (today Nov 10, 2026, 2 PM in Manila): a1 leads Alpha (a1 and a2); a2 holds L3,
 * L8 and L10; a4 holds L6; a5 is inactive. Here a2 resigns and a4's profile is removed (soft-deleted, still an agent).
 */
class FhMcpLeftCompanyTest extends TestCase
{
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
        $this->createExecutiveReportTables();

        foreach ([
            '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
            '2026_11_24_000002_add_who_to_mcp_keys_table.php',
            '2026_11_24_000003_let_mcp_keys_be_permanent.php',
            '2026_11_20_000001_create_reactivation_requests_table.php',
            '2026_05_19_000001_add_attachments_to_messages_table.php',
            '2026_11_11_000002_create_inquiry_ai_replies.php',
            '2026_12_03_000001_create_mcp_pending_actions_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $this->addTheColumnsTheFixtureLeavesOut();

        $this->id = $this->seedExecutiveScenario();
        foreach (['a2' => 'u2', 'a4' => 'u4', 'a5' => 'u5'] as $agent => $user) {
            $this->id[$user] = (int) DB::table('agents')->where('id', $this->id[$agent])->value('user_id');
        }
        $this->id['L_inactive'] = $this->makeListing($this->id['a5'], ['city' => 10, 'name' => 'Inactive Agent House']);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->leaderKey = $this->keyFor($this->id['u1']);

        Setting::set(Capability::Records->key(), 'on');
        Setting::set(Capability::More->key(), 'on');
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
        Schema::table('users', function (Blueprint $table) {
            $table->string('mobile_no')->nullable();
        });
        Schema::table('agents', function (Blueprint $table) {
            $table->string('middle_name')->nullable();
            $table->string('mobile_no')->nullable();
            $table->string('whats_app_no')->nullable();
        });
        Schema::table('client_briefs', function (Blueprint $table) {
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('budget')->nullable();
            $table->string('contact_time')->nullable();
            $table->text('message')->nullable();
            $table->text('profile')->nullable();
        });
        Schema::create('conversation_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id');
            $table->timestamp('last_read_at')->nullable();
            $table->timestamps();
        });
        // A System Logs row has more columns than the report's fixture keeps.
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
            $table->string('subject_label')->nullable();
            $table->string('user_role', 32)->nullable();
            $table->string('user_name', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });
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

    /** @return list<int> */
    private function agentIds(array $answer): array
    {
        return array_map(fn (array $row): int => (int) $row['id'], $answer['agents'] ?? $answer['results']);
    }

    // ── fh_agents ───────────────────────────────────────────────────────────

    public function test_fh_agents_leaves_out_a_resigned_and_a_removed_agent_but_shows_an_inactive_one(): void
    {
        $before = $this->ok('fh_agents', ['per_page' => 25], $this->adminKey);
        $this->assertContains($this->id['a2'], $this->agentIds($before));
        $this->assertSame($this->id['a2'], $this->ok('fh_agents', ['agent_id' => $this->id['a2']], $this->adminKey)['agent']['id']);

        $this->peopleLeave();

        $after = $this->ok('fh_agents', ['per_page' => 25], $this->adminKey);
        $this->assertNotContains($this->id['a2'], $this->agentIds($after), 'resigned');
        $this->assertNotContains($this->id['a4'], $this->agentIds($after), 'removed');
        $this->assertContains($this->id['a5'], $this->agentIds($after), 'inactive has not left');
        $this->assertSame(count($before['agents']) - 2, $after['paging']['total']);
        $this->assertSame(['active', 'inactive', 'deactivated'], array_keys($after['status_counts']), 'no count of people who left');
        $this->assertStringNotContainsString('Agent '.$this->id['u2'], json_encode($after));

        // One agent in full: someone who left answers like an id that is not there.
        $unknown = $this->refusal('fh_agents', ['agent_id' => 987654], $this->adminKey, 987654);
        $this->assertSame($unknown, $this->refusal('fh_agents', ['agent_id' => $this->id['a2']], $this->adminKey, $this->id['a2']), 'resigned');
        $this->assertSame($unknown, $this->refusal('fh_agents', ['agent_id' => $this->id['a4']], $this->adminKey, $this->id['a4']), 'removed');
        $this->assertSame('inactive', $this->ok('fh_agents', ['agent_id' => $this->id['a5']], $this->adminKey)['agent']['status']);

        // Nor can a status only they have be asked for.
        $this->assertTrue($this->tool('fh_agents', ['status' => 'resigned'], $this->adminKey)['is_error']);
        $this->assertTrue($this->tool('fh_agents', ['status' => 'terminated'], $this->adminKey)['is_error']);

        // A terminated agent has left too.
        DB::table('agents')->where('id', $this->id['a3'])->update(['status' => 'terminated']);
        $this->assertNotContains($this->id['a3'], $this->agentIds($this->ok('fh_agents', ['per_page' => 25], $this->adminKey)));
    }

    // ── fh_find ─────────────────────────────────────────────────────────────

    public function test_fh_find_does_not_find_people_who_left_or_their_listings_and_team_places(): void
    {
        $code = (string) DB::table('listings')->where('id', $this->id['L3'])->value('code');
        $removedCode = (string) DB::table('listings')->where('id', $this->id['L6'])->value('code');
        $inactiveCode = (string) DB::table('listings')->where('id', $this->id['L_inactive'])->value('code');

        $this->assertContains($this->id['a2'], $this->agentIds($this->ok('fh_find', ['kind' => 'agent', 'text' => 'Agent'], $this->adminKey)));
        $this->assertSame([$this->id['L3']], array_column($this->ok('fh_find', ['kind' => 'listing', 'text' => $code], $this->adminKey)['results'], 'id'));
        $this->assertSame(2, collect($this->ok('fh_find', ['kind' => 'team', 'text' => 'Alpha'], $this->adminKey)['results'])->firstWhere('id', $this->id['alpha'])['members']);

        $this->peopleLeave();

        $agents = $this->agentIds($this->ok('fh_find', ['kind' => 'agent', 'text' => 'Agent'], $this->adminKey));
        $this->assertNotContains($this->id['a2'], $agents, 'resigned');
        $this->assertNotContains($this->id['a4'], $agents, 'removed');
        $this->assertContains($this->id['a5'], $agents, 'inactive has not left');

        $this->assertSame([], $this->ok('fh_find', ['kind' => 'listing', 'text' => $code], $this->adminKey)['results'], 'a resigned agent\'s listing');
        $this->assertSame([], $this->ok('fh_find', ['kind' => 'listing', 'text' => $removedCode], $this->adminKey)['results'], 'a removed agent\'s listing');
        $this->assertSame([$this->id['L_inactive']], array_column($this->ok('fh_find', ['kind' => 'listing', 'text' => $inactiveCode], $this->adminKey)['results'], 'id'));

        // Alpha's roster is a1 alone now: a2's place is still open, but a2 has left.
        $alpha = collect($this->ok('fh_find', ['kind' => 'team', 'text' => 'Alpha'], $this->adminKey)['results'])->firstWhere('id', $this->id['alpha']);
        $this->assertSame(1, $alpha['members']);
        $this->assertStringNotContainsString('Agent '.$this->id['u2'], (string) $alpha['leader']);
    }

    // ── fh_activity ─────────────────────────────────────────────────────────

    public function test_fh_activity_hides_what_people_who_left_did_and_what_is_about_them(): void
    {
        $row = fn (array $row): int => DB::table('audits')->insertGetId($row + [
            'event' => 'updated', 'category' => 'listings', 'created_at' => $this->utc('2026-11-10 09:00'), 'updated_at' => $this->utc('2026-11-10 09:00'),
        ]);

        $byAdmin = $row(['user_id' => $this->id['admin'], 'user_role' => 'admin', 'user_name' => 'The Boss', 'auditable_type' => Listing::class, 'auditable_id' => $this->id['L1'], 'subject_label' => 'Listing One']);
        $byLeaver = $row(['user_id' => $this->id['u2'], 'user_role' => 'agent', 'user_name' => 'Agent Leaver', 'auditable_type' => Listing::class, 'auditable_id' => $this->id['L1'], 'subject_label' => 'Listing One']);
        $aboutAgent = $row(['user_id' => $this->id['admin'], 'user_role' => 'admin', 'user_name' => 'The Boss', 'category' => 'agents', 'auditable_type' => Agent::class, 'auditable_id' => $this->id['a4'], 'subject_label' => 'Removed Person']);
        $aboutUser = $row(['user_id' => $this->id['admin'], 'user_role' => 'admin', 'user_name' => 'The Boss', 'category' => 'users', 'auditable_type' => User::class, 'auditable_id' => $this->id['u2'], 'subject_label' => 'Resigned Person']);
        $aboutListing = $row(['user_id' => $this->id['admin'], 'user_role' => 'admin', 'user_name' => 'The Boss', 'auditable_type' => Listing::class, 'auditable_id' => $this->id['L3'], 'subject_label' => 'Leaver Listing']);
        $aboutInactive = $row(['user_id' => $this->id['u5'], 'user_role' => 'agent', 'user_name' => 'Inactive Person', 'auditable_type' => Agent::class, 'auditable_id' => $this->id['a5'], 'subject_label' => 'Inactive Person']);
        $nobody = $row(['user_id' => null, 'description' => 'A scheduled job ran', 'auditable_type' => null, 'auditable_id' => null]);

        $mine = [$byAdmin, $byLeaver, $aboutAgent, $aboutUser, $aboutListing, $aboutInactive, $nobody];
        $ids = fn (): array => array_values(array_intersect(array_column($this->ok('fh_activity', ['per_page' => 25, 'include_system' => true], $this->adminKey)['rows'], 'id'), $mine));
        $this->assertEqualsCanonicalizing($mine, $ids());
        $total = $this->ok('fh_activity', ['per_page' => 25, 'include_system' => true], $this->adminKey)['paging']['total'];

        $this->peopleLeave();

        $answer = $this->ok('fh_activity', ['per_page' => 25, 'include_system' => true], $this->adminKey);
        $this->assertEqualsCanonicalizing([$byAdmin, $aboutInactive, $nobody], array_values(array_intersect(array_column($answer['rows'], 'id'), $mine)));
        $this->assertSame($total - 4, $answer['paging']['total'], 'not counted either');
        foreach (['Agent Leaver', 'Removed Person', 'Resigned Person', 'Leaver Listing'] as $name) {
            $this->assertStringNotContainsString($name, json_encode($answer), $name);
        }

        // Asked for by name or by record, they are not there either.
        $this->assertSame([], $this->ok('fh_activity', ['who' => 'Leaver'], $this->adminKey)['rows']);
        $this->assertSame([], $this->ok('fh_activity', ['subject_type' => 'Agent', 'subject_id' => $this->id['a4']], $this->adminKey)['rows']);
    }

    // ── fh_inquiries ────────────────────────────────────────────────────────

    public function test_fh_inquiries_hides_an_inquiry_for_someone_who_left_in_both_queues_and_its_thread(): void
    {
        // On a1's listing, but assigned to a2: waiting for approval, and accepted with no reply. And one to the inactive a5.
        $pending = $this->makeInquiry($this->id['L1'], $this->id['c4'], '2026-11-10 09:00', ['status' => 'pending', 'agent_user_id' => $this->id['u2']], [[$this->id['c4'], '2026-11-10 09:00']]);
        $unanswered = $this->makeInquiry($this->id['L1'], $this->id['c4'], '2026-11-10 10:00', ['agent_user_id' => $this->id['u2'], 'reviewed_at' => $this->utc('2026-11-10 10:30')], [[$this->id['c4'], '2026-11-10 10:00']]);
        $inactive = $this->makeInquiry($this->id['L_inactive'], $this->id['c3'], '2026-11-10 11:00', ['agent_user_id' => $this->id['u5'], 'reviewed_at' => $this->utc('2026-11-10 11:30')], [[$this->id['c3'], '2026-11-10 11:00']]);

        $chats = fn (string $queue): array => array_column($this->ok('fh_inquiries', ['queue' => $queue, 'per_page' => 25], $this->adminKey)['rows'], 'chat_id');
        $this->assertContains($pending, $chats('pending_approval'));
        $this->assertContains($unanswered, $chats('unanswered'));

        $this->peopleLeave();

        $pendingNow = $this->ok('fh_inquiries', ['queue' => 'pending_approval', 'per_page' => 25], $this->adminKey);
        $this->assertNotContains($pending, array_column($pendingNow['rows'], 'chat_id'), 'assigned to a resigned agent');
        $unansweredNow = $this->ok('fh_inquiries', ['queue' => 'unanswered', 'per_page' => 25], $this->adminKey);
        $this->assertNotContains($unanswered, array_column($unansweredNow['rows'], 'chat_id'), 'assigned to a resigned agent');
        $this->assertContains($inactive, array_column($unansweredNow['rows'], 'chat_id'), 'an inactive agent has not left');
        $this->assertSame(count($unansweredNow['rows']), $unansweredNow['paging']['total']);
        $this->assertStringNotContainsString('Agent '.$this->id['u2'], json_encode([$pendingNow, $unansweredNow]));

        // The thread answers like one that is not there, and the agent id like an unknown one.
        foreach ([$pending, $unanswered] as $chat) {
            $answer = $this->tool('fh_inquiries', ['chat_id' => $chat], $this->adminKey);
            $this->assertTrue($answer['is_error']);
            $this->assertSame('No listing inquiry has that chat_id.', $answer['text']);
        }
        $unknown = $this->refusal('fh_inquiries', ['agent_id' => 987654], $this->adminKey, 987654);
        $this->assertSame($unknown, $this->refusal('fh_inquiries', ['agent_id' => $this->id['a2']], $this->adminKey, $this->id['a2']));
    }

    public function test_someone_who_left_and_had_inquired_is_not_named(): void
    {
        // a4 asked about a1's listing, as agents sometimes do; nobody has answered.
        $chat = $this->makeInquiry($this->id['L1'], $this->id['u4'], '2026-11-10 09:00', ['agent_user_id' => $this->id['u1'], 'reviewed_at' => $this->utc('2026-11-10 09:30')], [[$this->id['u4'], '2026-11-10 09:00']]);
        $name = 'Agent '.$this->id['u4'];
        $row = fn (): array => collect($this->ok('fh_inquiries', ['queue' => 'unanswered', 'per_page' => 25], $this->adminKey)['rows'])->firstWhere('chat_id', $chat);
        $this->assertSame($name, $row()['client']['name']);

        $this->peopleLeave();

        // The inquiry is a1's, so it stays; who asked is not said.
        $this->assertSame(['name' => 'Former member', 'role' => null], $row()['client']);
        $thread = $this->ok('fh_inquiries', ['chat_id' => $chat], $this->adminKey);
        $this->assertSame('Former member', $thread['client']['name']);
        $this->assertStringNotContainsString($name, json_encode($thread));
    }

    // ── fh_leads ────────────────────────────────────────────────────────────

    public function test_fh_leads_leaves_out_a_lead_through_the_link_of_someone_who_left(): void
    {
        $leaver = $this->makeBrief($this->id['a2'], '2026-11-09 12:00', 'buyer', 'Bob Leaver Client');
        $ids = fn (): array => array_column($this->ok('fh_leads', ['days' => 30, 'per_page' => 25], $this->adminKey)['leads'], 'id');
        $this->assertContains($leaver, $ids());

        $this->peopleLeave();

        $answer = $this->ok('fh_leads', ['days' => 30, 'per_page' => 25], $this->adminKey);
        $this->assertNotContains($leaver, array_column($answer['leads'], 'id'));
        $this->assertSame(count($answer['leads']), $answer['counts']['buyers'] + $answer['counts']['sellers']);
        $this->assertTrue($this->tool('fh_leads', ['brief_id' => $leaver], $this->adminKey)['is_error']);
        $this->assertTrue($this->tool('fh_leads', ['agent_id' => $this->id['a2']], $this->adminKey)['is_error']);
    }

    // ── team_roster ─────────────────────────────────────────────────────────

    public function test_team_roster_leaves_out_a_member_who_resigned(): void
    {
        $members = fn (): array => array_column(collect($this->ok('team_roster', [], $this->leaderKey)['teams'])->firstWhere('team_id', $this->id['alpha'])['members'], 'agent_id');
        $this->assertEqualsCanonicalizing([$this->id['a1'], $this->id['a2']], $members());

        $this->peopleLeave();

        $this->assertSame([$this->id['a1']], $members());
    }

    // ── fh_agent_status_prepare ─────────────────────────────────────────────

    public function test_fh_agent_status_prepare_refuses_someone_who_left_like_an_unknown_agent(): void
    {
        $this->peopleLeave();

        $unknown = $this->refusal('fh_agent_status_prepare', ['agent_id' => 987654, 'status' => 'active'], $this->adminKey, 987654);
        $this->assertSame($unknown, $this->refusal('fh_agent_status_prepare', ['agent_id' => $this->id['a2'], 'status' => 'active'], $this->adminKey, $this->id['a2']), 'resigned');
        $this->assertSame($unknown, $this->refusal('fh_agent_status_prepare', ['agent_id' => $this->id['a4'], 'status' => 'active'], $this->adminKey, $this->id['a4']), 'removed');
        $this->assertSame(0, DB::table('mcp_pending_actions')->count(), 'nothing was prepared');

        // An inactive agent has not left: their change is prepared.
        $answer = $this->ok('fh_agent_status_prepare', ['agent_id' => $this->id['a5'], 'status' => 'active'], $this->adminKey);
        $this->assertSame('inactive', $answer['agent_status']['now']);
    }
}
