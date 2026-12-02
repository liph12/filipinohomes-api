<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Agent;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\Agent\AgentStatusChanger;
use App\Services\Agent\AgentStatusEffects;
use App\Services\Agent\AgentStatusRefused;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * fh_agent_status_prepare and the agent_status change behind it: Claude prepares one agent's status for an admin, who
 * confirms it on the website. The tool only saves a waiting change; the confirm runs the Agents page's own service as
 * the admin. Through the real MCP endpoint for the tool and the website's own endpoints for the person.
 */
class FhAgentStatusPrepareTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    private const SITE = 'https://example.test';

    private const TOOL = 'fh_agent_status_prepare';

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $agentKey;

    private string $leaderKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        // The audit trail is not written from the console by default, which is where a test runs.
        config(['fhmcp.consent_url' => self::SITE.'/connect/claude', 'audit.console' => true]);
        $this->createExecutiveReportTables();

        foreach ([
            '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
            '2026_11_24_000002_add_who_to_mcp_keys_table.php',
            '2026_11_24_000003_let_mcp_keys_be_permanent.php',
            '2026_12_03_000001_create_mcp_pending_actions_table.php',
            '2026_05_19_000001_add_attachments_to_messages_table.php',
            '2026_11_11_000002_create_inquiry_ai_replies.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        Schema::table('agents', function (Blueprint $table) {
            $table->string('middle_name')->nullable();
        });

        Schema::dropIfExists('audits');
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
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

        $this->seedPeople();
        CapabilitySwitch::set(Capability::Actions, 'on');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * An admin (who has an agent profile of their own, and so does a second admin), Maria Santos (an active agent seen two
     * days ago, with three public listings, a private one, a removed one, two inquiries nobody has answered, one that was
     * answered and one still waiting for approval), Pedro Reyes (away for sixty days, no listings), an ordinary agent and
     * a team leader.
     */
    private function seedPeople(): void
    {
        $ago = fn (int $days): array => ['last_online_at' => now()->subDays($days)->format('Y-m-d H:i:s')];

        [$this->id['boss_agent'], $this->id['boss']] = $this->makeAgent(['first_name' => 'The', 'last_name' => 'Boss'], ['name' => 'The Boss', 'email' => 'boss@example.com'], self::ADMIN);
        [$this->id['admin2_agent'], $this->id['admin2']] = $this->makeAgent(['first_name' => 'Second', 'last_name' => 'Admin'], ['name' => 'Second Admin'], self::ADMIN);
        [$this->id['maria'], $this->id['maria_user']] = $this->makeAgent(['first_name' => 'Maria', 'last_name' => 'Santos'], ['name' => 'Maria Santos'] + $ago(2));
        [$this->id['pedro'], $this->id['pedro_user']] = $this->makeAgent(['first_name' => 'Pedro', 'last_name' => 'Reyes'], ['name' => 'Pedro Reyes'] + $ago(60));
        [$this->id['plain'], $this->id['plain_user']] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Lim'], ['name' => 'Ana Lim'] + $ago(1));
        [$this->id['leader'], $this->id['leader_user']] = $this->makeAgent(['first_name' => 'Lito', 'last_name' => 'Cruz'], ['name' => 'Lito Cruz'] + $ago(1));
        $this->makeTeam('Alpha', [$this->id['leader']], $this->id['leader']);

        foreach (range(1, 3) as $n) {
            $this->makeListing($this->id['maria']);
        }

        $this->makeListing($this->id['maria'], ['visibility' => 'private']);
        DB::table('listings')->where('id', $this->makeListing($this->id['maria']))->update(['deleted_at' => now()]);

        $client = $this->makeUser(self::CLIENT, ['name' => 'Some Client']);
        $listing = $this->makeListing($this->id['pedro'], ['visibility' => 'private']);
        $mine = DB::table('listings')->where('agent_id', $this->id['maria'])->value('id');

        $this->makeInquiry($mine, $client, '2026-12-01 10:00', ['agent_user_id' => $this->id['maria_user']]);
        $this->makeInquiry($mine, $client, '2026-12-02 10:00', ['agent_user_id' => $this->id['maria_user']]);
        $this->makeInquiry($mine, $client, '2026-12-02 11:00', ['agent_user_id' => $this->id['maria_user']], [[$this->id['maria_user'], '2026-12-02 12:00', 'Hello, how can I help?']]);
        $this->makeInquiry($mine, $client, '2026-12-02 12:00', ['agent_user_id' => $this->id['maria_user'], 'status' => 'pending']);
        $this->makeInquiry($listing, $client, '2026-12-02 12:00', ['agent_user_id' => $this->id['pedro_user']], [[$this->id['pedro_user'], '2026-12-02 12:30', 'Replied']]);

        $this->adminKey = $this->keyFor($this->id['boss']);
        $this->agentKey = $this->keyFor($this->id['plain_user']);
        $this->leaderKey = $this->keyFor($this->id['leader_user']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function keyFor(int $userId): string
    {
        return McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
    }

    private function rpc(string $method, array $params = [], ?string $key = null): TestResponse
    {
        // Each call is its own request: no one stays signed in from the one before.
        $this->app['auth']->forgetGuards();

        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'];

        if ($key !== null) {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $headers);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null}
     */
    private function tool(array $arguments, ?string $key = null, string $name = self::TOOL): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments], $key ?? $this->adminKey);
        $text = (string) $response->json('result.content.0.text');

        return ['rpc_error' => $response->json('error.message'), 'is_error' => (bool) $response->json('result.isError'), 'text' => $text, 'data' => json_decode($text, true)];
    }

    /** @return list<array<string, mixed>> */
    private function toolsListedFor(string $key): array
    {
        return $this->rpc('tools/list', [], $key)->json('result.tools');
    }

    private function listed(string $key): bool
    {
        return in_array(self::TOOL, array_column($this->toolsListedFor($key), 'name'), true);
    }

    /** Claude prepares the change (as the admin) and the row it saved comes back. */
    private function prepared(string $agent, string $status): McpPendingAction
    {
        $answer = $this->tool(['agent_id' => $this->id[$agent], 'status' => $status]);
        $this->assertFalse($answer['is_error'], $answer['text']);

        return McpPendingAction::query()->where('record_id', $this->id[$agent])->orderByDesc('id')->firstOrFail();
    }

    /** @return array<string, mixed> what the confirm page is given for the person */
    private function page(McpPendingAction $action, string $as = 'boss'): array
    {
        Sanctum::actingAs(User::query()->findOrFail($this->id[$as]));

        return $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk()->json('data');
    }

    private function confirm(McpPendingAction $action, ?string $version, string $as = 'boss'): TestResponse
    {
        Sanctum::actingAs(User::query()->findOrFail($this->id[$as]));

        return $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm', $version === null ? [] : ['version' => $version]);
    }

    private function statusOf(string $agent): string
    {
        return (string) DB::table('agents')->where('id', $this->id[$agent])->value('status');
    }

    /** Every audit row of an agent (the move of the Changes switch is audited too, and is not one). */
    private function agentAudits(): int
    {
        return DB::table('audits')->where('auditable_type', Agent::class)->count();
    }

    private function auditsOf(string $agent): int
    {
        return DB::table('audits')->where('auditable_type', Agent::class)->where('auditable_id', $this->id[$agent])->count();
    }

    private function effects(int $times): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->times($times));
    }

    // ── Who is offered it ───────────────────────────────────────────────────

    public function test_it_is_neither_listed_nor_callable_while_the_changes_switch_is_off(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'off');

        $this->assertFalse($this->listed($this->adminKey));

        $call = $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['agent_id' => $this->id['maria'], 'status' => 'inactive']], $this->adminKey);

        $this->assertNotNull($call->json('error'), 'the call is refused outright');
        $this->assertNull($call->json('result'));
        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('denied', DB::table('mcp_calls')->where('tool', self::TOOL)->value('outcome'));
        $this->assertSame('active', $this->statusOf('maria'));
    }

    public function test_an_admin_is_offered_it_when_the_switch_is_on_and_when_it_is_admins_only(): void
    {
        foreach (['on', 'admins'] as $mode) {
            CapabilitySwitch::set(Capability::Actions, $mode);

            $this->assertTrue($this->listed($this->adminKey), $mode);
        }
    }

    public function test_an_agent_and_a_team_leader_never_see_it_whatever_the_switch_says(): void
    {
        foreach (['on', 'admins'] as $mode) {
            CapabilitySwitch::set(Capability::Actions, $mode);

            foreach ([$this->agentKey, $this->leaderKey] as $key) {
                $this->assertFalse($this->listed($key), $mode);
            }
        }

        CapabilitySwitch::set(Capability::Actions, 'on');

        foreach ([$this->agentKey, $this->leaderKey] as $key) {
            $call = $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['agent_id' => $this->id['maria'], 'status' => 'inactive']], $key);

            $this->assertNotNull($call->json('error'));
            $this->assertNull($call->json('result'));
        }

        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('active', $this->statusOf('maria'));
    }

    public function test_a_call_by_someone_who_is_not_offered_it_is_on_record_as_denied_under_the_tools_name(): void
    {
        $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['agent_id' => $this->id['maria'], 'status' => 'inactive']], $this->agentKey);
        $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['agent_id' => $this->id['maria'], 'status' => 'inactive']], $this->leaderKey);

        $this->assertSame(['denied', 'denied'], DB::table('mcp_calls')->where('tool', self::TOOL)->orderBy('id')->pluck('outcome')->all());
    }

    public function test_the_tool_says_what_it_is_and_takes_one_agent_and_one_status(): void
    {
        $tool = collect($this->toolsListedFor($this->adminKey))->firstWhere('name', self::TOOL);

        $this->assertSame('Filipino Homes: prepare an agent\'s status change (confirmed on the website)', $tool['title']);
        $this->assertSame(['agent_id', 'status'], array_keys($tool['inputSchema']['properties']));
        $this->assertEqualsCanonicalizing(['agent_id', 'status'], $tool['inputSchema']['required']);
        $this->assertSame(Agent::STATUSES, $tool['inputSchema']['properties']['status']['enum']);
        $this->assertFalse($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertFalse($tool['annotations']['openWorldHint']);
        $this->assertStringContainsString('only prepares', $tool['description']);
        $this->assertStringContainsString('nothing changes until the admin', $tool['description']);
        $this->assertStringNotContainsString('I will', $tool['description']);
        $this->assertDoesNotMatchRegularExpression('/(create|update|delete|drop|truncate|insert|exec|run|sql|shell|write|remove|send|query|command)/i', $tool['name']);
    }

    // ── What it refuses, before anything is saved ───────────────────────────

    public function test_it_refuses_what_the_dropdown_would_refuse_and_saves_nothing(): void
    {
        foreach ([
            ['unknown agent', 999999, 'inactive', 'That agent could not be found.'],
            ['an admin', $this->id['admin2_agent'], 'inactive', 'is an admin'],
            ['the admin\'s own profile', $this->id['boss_agent'], 'inactive', 'your own agent profile'],
            ['the status they have', $this->id['maria'], 'active', 'Maria Santos is already Active.'],
            ['deactivated for an agent seen two days ago', $this->id['maria'], 'deactivated', 'active within the last 45 days'],
        ] as [$case, $agentId, $status, $message]) {
            $answer = $this->tool(['agent_id' => $agentId, 'status' => $status]);

            $this->assertTrue($answer['is_error'], $case);
            $this->assertStringContainsString($message, $answer['text'], $case);
            $this->assertStringContainsString('Nothing was prepared.', $answer['text'], $case);
            $this->assertSame('refused', DB::table('mcp_calls')->where('tool', self::TOOL)->orderByDesc('id')->value('outcome'), $case);
        }

        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('active', $this->statusOf('maria'));
        $this->assertSame(0, $this->agentAudits(), 'an agent was not audited');
    }

    public function test_it_refuses_a_status_that_is_not_one_of_the_five_and_a_call_without_an_agent(): void
    {
        foreach ([['agent_id' => $this->id['maria'], 'status' => 'fired'], ['status' => 'inactive'], ['agent_id' => $this->id['maria']], ['agent_id' => 0, 'status' => 'inactive']] as $arguments) {
            $this->assertTrue($this->tool($arguments)['is_error'], json_encode($arguments));
        }

        $this->assertSame(0, McpPendingAction::query()->count());
    }

    // ── What it saves ───────────────────────────────────────────────────────

    public function test_it_saves_one_waiting_change_and_changes_nothing_on_the_agent(): void
    {
        $before = (array) DB::table('agents')->where('id', $this->id['maria'])->first();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update(?:\s+or\s+\w+)?|delete\s+from|replace\s+into)\s+[`"\[]?(\w+)/i', $query->sql, $target) === 1) {
                $writes[] = $target[1];
            }
        });

        $answer = $this->tool(['agent_id' => $this->id['maria'], 'status' => 'inactive']);

        $this->assertFalse($answer['is_error'], $answer['text']);
        $row = McpPendingAction::query()->sole();
        $data = $answer['data'];

        $this->assertSame('pending', $row->status);
        $this->assertSame('agent_status', $row->kind);
        $this->assertSame('agent', $row->record_type);
        $this->assertSame($this->id['maria'], $row->record_id);
        $this->assertSame(['status' => 'inactive'], $row->payload);
        $this->assertSame($this->id['boss'], $row->user_id);
        $this->assertSame('admin', $row->role);
        $this->assertSame(64, strlen((string) $row->fingerprint));

        $this->assertSame('waiting_for_the_person_to_confirm', $data['status']);
        $this->assertSame('Set Maria Santos to Inactive', $data['title']);
        $this->assertSame(self::SITE.'/connect/action?id='.$row->public_id, $data['open_this_link_to_confirm']);
        $this->assertStringContainsString('Nothing has changed yet', $data['note']);
        $this->assertSame(['id' => $this->id['maria'], 'name' => 'Maria Santos', 'page' => self::SITE.'/admin/agents/'.$this->id['maria']], $data['agent']);
        $this->assertSame(['now' => 'active', 'after_confirm' => 'inactive'], $data['agent_status']);
        $this->assertSame(3, $data['public_listings_now']);
        $this->assertSame(2, $data['inquiries_without_a_reply']);
        $this->assertContains('3 public listings leave the public website and search engines. The listings themselves are not changed.', $data['the_page_will_say']);

        $this->assertSame($before, (array) DB::table('agents')->where('id', $this->id['maria'])->first(), 'the agent is untouched');
        $this->assertSame(0, $this->agentAudits(), 'an agent was not audited');

        foreach ($writes as $table) {
            $this->assertContains($table, ['mcp_pending_actions', 'mcp_calls', 'mcp_keys'], 'a call wrote somewhere it should not');
        }

        $this->assertContains('mcp_pending_actions', $writes);
    }

    public function test_a_newer_change_for_the_same_agent_replaces_the_one_before_and_other_agents_are_left_alone(): void
    {
        $first = $this->prepared('maria', 'inactive');
        $other = $this->prepared('pedro', 'resigned');
        $second = $this->prepared('maria', 'terminated');

        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);
        $this->assertSame('pending', $second->fresh()->status);
        $this->assertSame(['status' => 'terminated'], $second->payload);
        $this->assertSame(3, McpPendingAction::query()->count());
    }

    // ── What the person is shown, from live data ────────────────────────────

    public function test_the_confirm_page_shows_the_change_the_agent_and_what_follows_counted_from_the_records(): void
    {
        $action = $this->prepared('maria', 'inactive');
        $page = $this->page($action);
        $preview = $page['preview'];

        $this->assertSame('Set Maria Santos to Inactive', $page['title']);
        $this->assertSame('/connect/action?id='.$action->public_id, $page['open_path']);
        $this->assertSame('Set Maria Santos to Inactive', $preview['summary']);
        $this->assertSame(['type' => 'agent', 'label' => 'Maria Santos', 'link' => self::SITE.'/admin/agents/'.$this->id['maria']], $preview['record']);
        $this->assertSame([['label' => 'Status', 'before' => 'Active', 'after' => 'Inactive']], $preview['changes']);
        $this->assertSame('Set to Inactive', $preview['confirm_label']);
        $this->assertNull($preview['blocked']);
        $this->assertTrue($page['can_confirm']);
        $this->assertFalse($page['changed_since_prepared']);
        $this->assertSame([
            'They can still sign in, but only to see why the account is switched off: nothing else on the dashboard works.',
            '3 public listings leave the public website and search engines. The listings themselves are not changed.',
            'Their public profile leaves the agents directory.',
            '2 listing inquiries to them have no reply yet, and they cannot answer while the account is switched off.',
            'Setting them back to Active reverses it.',
        ], $preview['consequences']);
    }

    public function test_the_consequences_follow_the_direction_of_the_change(): void
    {
        // Back on: the listings come back.
        DB::table('agents')->where('id', $this->id['maria'])->update(['status' => 'inactive']);
        $lines = $this->page($this->prepared('maria', 'active'))['preview']['consequences'];
        $this->assertSame(['They can use the dashboard again.', '3 public listings go live again on the public website and search engines.', 'Their public profile returns to the agents directory.'], $lines);

        // Off to off: only the status changes.
        $lines = $this->page($this->prepared('maria', 'resigned'))['preview']['consequences'];
        $this->assertSame(['They stay switched off, with no dashboard and no public listings. Only the status changes.', 'Setting them back to Active reverses it.'], $lines);

        // An agent with nothing public has nothing to hide; terminated and deactivated each say what they are.
        $lines = $this->page($this->prepared('pedro', 'terminated'))['preview']['consequences'];
        $this->assertContains('Pedro Reyes has no public listings, so nothing is hidden.', $lines);
        $this->assertContains('Terminated is for an agent whose engagement has ended. For a temporary block, use Inactive.', $lines);

        $lines = $this->page($this->prepared('pedro', 'deactivated'))['preview']['consequences'];
        $this->assertContains('They can ask to be reactivated; an admin accepts or declines it under Reactivation Requests.', $lines);
    }

    public function test_the_listing_and_inquiry_counts_are_the_agent_pages_own_and_a_single_one_reads_in_the_singular(): void
    {
        DB::table('listings')->where('agent_id', $this->id['maria'])->where('visibility', 'public')->whereNull('deleted_at')->orderBy('id')->limit(2)->update(['deleted_at' => now()]);
        DB::table('conversations')->where('agent_user_id', $this->id['maria_user'])->where('status', 'accepted')->orderBy('id')->limit(1)->update(['deleted_at' => now()]);

        $lines = $this->page($this->prepared('maria', 'inactive'))['preview']['consequences'];

        $this->assertContains('1 public listing leaves the public website and search engines. The listings themselves are not changed.', $lines);
        $this->assertContains('1 listing inquiry to them has no reply yet, and they cannot answer while the account is switched off.', $lines);
    }

    public function test_a_page_that_moves_only_in_its_counts_is_not_shown_as_changed(): void
    {
        $action = $this->prepared('maria', 'inactive');
        $first = $this->page($action);

        $this->makeListing($this->id['maria']);
        $this->makeInquiry((int) DB::table('listings')->where('agent_id', $this->id['maria'])->value('id'), $this->makeUser(self::CLIENT), '2026-12-03 09:00', ['agent_user_id' => $this->id['maria_user']]);
        $second = $this->page($action);

        $this->assertSame($first['version'], $second['version']);
        $this->assertFalse($second['changed_since_prepared']);
        $this->assertContains('4 public listings leave the public website and search engines. The listings themselves are not changed.', $second['preview']['consequences']);
        $this->assertContains('3 listing inquiries to them have no reply yet, and they cannot answer while the account is switched off.', $second['preview']['consequences']);
    }

    public function test_the_list_names_the_agent_as_the_agents_page_does(): void
    {
        DB::table('agents')->where('id', $this->id['pedro'])->update(['middle_name' => 'Dela']);
        $this->prepared('pedro', 'deactivated');

        Sanctum::actingAs(User::query()->findOrFail($this->id['boss']));
        $row = $this->getJson('/api/mcp/actions')->assertOk()->json('data.0');

        $this->assertSame('Set Pedro Dela Reyes to Deactivated', $row['title']);
    }

    // ── Confirming it, end to end ───────────────────────────────────────────

    public function test_confirming_sets_the_status_like_the_dropdown_and_the_audit_says_who_and_how(): void
    {
        $this->effects(1);
        $action = $this->prepared('maria', 'inactive');
        $version = $this->page($action)['version'];

        $this->confirm($action, $version)
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.result.message', 'Maria Santos is now Inactive.')
            ->assertJsonPath('data.result.link', self::SITE.'/admin/agents/'.$this->id['maria']);

        $this->assertSame('inactive', $this->statusOf('maria'));
        $this->assertSame('done', $action->fresh()->status);
        $this->assertSame(1, $this->auditsOf('maria'));

        $audit = DB::table('audits')->where('auditable_type', Agent::class)->where('auditable_id', $this->id['maria'])->first();
        $this->assertSame('ai_action', $audit->tags);
        $this->assertSame('admin_status_dropdown', $audit->source, 'the source the sync and the dropdown share');
        $this->assertSame('agents', $audit->category);
        $this->assertSame($this->id['boss'], (int) $audit->user_id, 'the audit is the person who pressed the button');
        $this->assertSame(['status' => 'active'], json_decode($audit->old_values, true));
        $this->assertSame(['status' => 'inactive'], json_decode($audit->new_values, true));
        $this->assertStringContainsString('Status: active → inactive', $audit->description);
        $this->assertStringContainsString('Done through Claude and confirmed by the person on the website (action '.$action->public_id.')', $audit->description);
    }

    public function test_a_second_press_does_nothing_more(): void
    {
        $this->effects(1);
        $action = $this->prepared('maria', 'inactive');
        $version = $this->page($action)['version'];

        $this->confirm($action, $version)->assertOk();
        $this->confirm($action, $version)->assertStatus(410)->assertJsonPath('status', 'done');

        $this->assertSame('inactive', $this->statusOf('maria'));
        $this->assertSame(1, $this->auditsOf('maria'));
    }

    public function test_deactivating_an_agent_who_has_been_away_works_and_leaves_the_same_audit_trail(): void
    {
        $this->effects(1);
        $action = $this->prepared('pedro', 'deactivated');

        $this->confirm($action, $this->page($action)['version'])->assertOk()->assertJsonPath('data.result.message', 'Pedro Reyes is now Deactivated.');

        $this->assertSame('deactivated', $this->statusOf('pedro'));
        $this->assertSame('ai_action', DB::table('audits')->where('auditable_id', $this->id['pedro'])->value('tags'));
    }

    public function test_a_removed_agent_is_still_changed_as_the_agents_page_allows_and_the_page_says_so(): void
    {
        $this->effects(1);
        $action = $this->prepared('maria', 'inactive');
        DB::table('agents')->where('id', $this->id['maria'])->update(['deleted_at' => now()]);

        $page = $this->page($action);

        $this->assertTrue($page['changed_since_prepared'], 'being removed is a move of the record');
        $this->assertNull($page['preview']['blocked']);
        $this->assertContains('Maria Santos is in the deleted view of the Agents page; the status is still saved.', $page['preview']['consequences']);

        $this->confirm($action, $page['version'])->assertOk();
        $this->assertSame('inactive', $this->statusOf('maria'));
    }

    // ── What moves between preparing and confirming ─────────────────────────

    public function test_a_status_someone_else_set_in_between_is_shown_again_and_nothing_is_done(): void
    {
        $this->effects(1);
        $action = $this->prepared('maria', 'inactive');
        $version = $this->page($action)['version'];
        DB::table('agents')->where('id', $this->id['maria'])->update(['status' => 'resigned']);

        $response = $this->confirm($action, $version)
            ->assertStatus(409)
            ->assertJsonPath('status', 'changed')
            ->assertJsonPath('data.preview.changes.0.before', 'Resigned')
            ->assertJsonPath('data.preview.changes.0.after', 'Inactive');

        $this->assertSame('resigned', $this->statusOf('maria'));
        $this->assertSame(0, $this->auditsOf('maria'));
        $this->assertSame('pending', $action->fresh()->status);

        // Read again, it can be confirmed.
        $this->confirm($action, $response->json('data.version'))->assertOk();
        $this->assertSame('inactive', $this->statusOf('maria'));
    }

    public function test_an_agent_who_comes_online_before_a_deactivation_is_confirmed_is_shown_again_with_the_rule_and_nothing_is_done(): void
    {
        $this->effects(0);
        $action = $this->prepared('pedro', 'deactivated');
        $version = $this->page($action)['version'];
        DB::table('users')->where('id', $this->id['pedro_user'])->update(['last_online_at' => now()->subHour()->format('Y-m-d H:i:s')]);

        $this->confirm($action, $version)
            ->assertStatus(409)
            ->assertJsonPath('status', 'changed')
            ->assertJsonPath('data.preview.blocked', 'This agent has been active within the last 45 days, so they can\'t be marked as deactivated. Use "Inactive" instead.')
            ->assertJsonPath('data.can_confirm', false);

        $this->assertSame('active', $this->statusOf('pedro'));
        $this->assertSame(0, $this->auditsOf('pedro'));
    }

    public function test_when_the_agent_already_has_the_status_the_page_says_so_and_a_press_is_refused_in_words(): void
    {
        $this->effects(0);
        $action = $this->prepared('maria', 'inactive');
        DB::table('agents')->where('id', $this->id['maria'])->update(['status' => 'inactive']);

        $page = $this->page($action);
        $this->assertSame('Maria Santos is already Inactive.', $page['preview']['blocked']);
        $this->assertFalse($page['can_confirm']);

        $this->confirm($action, $page['version'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'Maria Santos is already Inactive.');

        $this->assertSame('failed', $action->fresh()->status);
        $this->assertSame(0, $this->auditsOf('maria'));
    }

    public function test_a_deactivation_the_rule_refuses_is_refused_in_the_rules_words_even_when_the_page_was_read_after_it_moved(): void
    {
        $this->effects(0);
        $action = $this->prepared('pedro', 'deactivated');
        DB::table('users')->where('id', $this->id['pedro_user'])->update(['last_online_at' => now()->subHour()->format('Y-m-d H:i:s')]);

        $page = $this->page($action);
        $this->assertFalse($page['can_confirm']);

        $this->confirm($action, $page['version'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'This agent has been active within the last 45 days, so they can\'t be marked as deactivated. Use "Inactive" instead.');

        $this->assertSame('active', $this->statusOf('pedro'));
        $this->assertSame(0, $this->auditsOf('pedro'));
    }

    public function test_a_refusal_from_the_status_service_itself_is_told_to_the_person_and_changes_nothing(): void
    {
        // The reader saw nothing wrong, and the service refuses at the moment of the change (the agent was online in between).
        $this->mock(AgentStatusChanger::class, function (MockInterface $changer): void {
            $changer->shouldReceive('deactivationBlock')->andReturn(null);
            $changer->shouldReceive('change')->once()->andThrow(new AgentStatusRefused('Not now.'));
        });
        $action = $this->prepared('pedro', 'deactivated');

        $this->confirm($action, $this->page($action)['version'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'Not now.');

        $this->assertSame('failed', $action->fresh()->status);
        $this->assertSame('active', $this->statusOf('pedro'));
    }

    public function test_an_agent_who_is_gone_or_has_become_an_admin_cannot_be_confirmed(): void
    {
        $this->effects(0);
        $gone = $this->prepared('maria', 'inactive');
        $promoted = $this->prepared('pedro', 'resigned');

        DB::table('agents')->where('id', $this->id['maria'])->delete();
        DB::table('users')->where('id', $this->id['pedro_user'])->update(['role_id' => self::ADMIN]);

        $page = $this->page($gone);
        $this->assertSame('That agent could not be found.', $page['preview']['blocked']);
        $this->assertFalse($page['can_confirm']);
        $this->confirm($gone, $page['version'])->assertStatus(422)->assertJsonPath('message', 'That agent could not be found.');

        $page = $this->page($promoted);
        $this->assertStringContainsString('is an admin', $page['preview']['blocked']);
        $this->assertFalse($page['can_confirm']);
        $this->confirm($promoted, $page['version'])->assertForbidden()->assertJsonPath('status', 'not_allowed');

        $this->assertSame('active', $this->statusOf('pedro'));
    }

    public function test_a_person_who_is_no_longer_an_admin_or_a_switch_turned_off_stops_the_confirm(): void
    {
        $this->effects(0);
        $action = $this->prepared('maria', 'inactive');
        $version = $this->page($action)['version'];

        CapabilitySwitch::set(Capability::Actions, 'off');
        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');

        CapabilitySwitch::set(Capability::Actions, 'on');
        DB::table('users')->where('id', $this->id['boss'])->update(['role_id' => self::CLIENT]);
        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');

        $this->assertSame('active', $this->statusOf('maria'));
        $this->assertSame(0, $this->auditsOf('maria'));
        $this->assertSame('pending', $action->fresh()->status);
    }

    public function test_the_admins_own_agent_profile_is_not_confirmable_even_if_it_was_prepared_before_it_was_theirs(): void
    {
        $this->effects(0);
        // Pedro's account is the admin's own profile by the time the change is confirmed.
        $action = $this->prepared('pedro', 'resigned');
        DB::table('agents')->where('id', $this->id['pedro'])->update(['user_id' => $this->id['boss']]);

        $page = $this->page($action);

        $this->assertSame('This is your own agent profile, so its status is not changed here.', $page['preview']['blocked']);
        $this->assertFalse($page['can_confirm']);
        $this->confirm($action, $page['version'])->assertForbidden()->assertJsonPath('status', 'not_allowed');
        $this->assertSame('active', $this->statusOf('pedro'));
    }

    public function test_someone_elses_prepared_change_is_not_there_for_another_admin(): void
    {
        $this->effects(0);
        $action = $this->prepared('maria', 'inactive');

        Sanctum::actingAs(User::query()->findOrFail($this->id['admin2']));
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertNotFound();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertNotFound();

        $this->assertSame('active', $this->statusOf('maria'));
    }
}
