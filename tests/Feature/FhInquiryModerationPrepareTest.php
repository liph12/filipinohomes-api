<?php

namespace Tests\Feature;

use App\Jobs\SendInquiryReviewNotification;
use App\Mail\MessageNotificationMailer;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpLinks;
use App\Models\Conversation;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\Inquiry\InquiryModerationService;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * fh_inquiry_moderation_prepare and the inquiry_moderation change behind it: Claude prepares accepting or rejecting
 * inquiries that wait for approval, and an admin confirms it on the website. The tool only saves a waiting change; the
 * confirm runs InquiryModerationService (the service the Accept and Reject buttons run) as the admin. Through the real MCP
 * endpoint for the tool and the website's own endpoints for the person.
 */
class FhInquiryModerationPrepareTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    private const SITE = 'https://example.test';

    private const TOOL = 'fh_inquiry_moderation_prepare';

    /** @var array<string, int> */
    private array $id = [];

    /** @var array<string, string> the listings' slugs, by the key of the listing */
    private array $slug = [];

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

        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('reviewed_by')->nullable();
        });
        // The acceptance email's property card reads these through their models, which leave out what is deleted.
        foreach (['property_attributes', 'property_subtypes', 'property_types', 'barangays', 'cities', 'provinces', 'categories'] as $name) {
            if (! Schema::hasColumn($name, 'deleted_at')) {
                Schema::table($name, fn (Blueprint $table) => $table->softDeletes());
            }
        }
        Schema::table('users', function (Blueprint $table) {
            $table->string('inquiry_notify_channel')->nullable();
        });
        Schema::create('conversation_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id');
            $table->timestamp('last_read_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'conversation_id']);
        });

        // The accept and reject buttons answer with the conversation, which says whether the client is blocked.
        Schema::create('blocked_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_user_id')->nullable();
            $table->unsignedBigInteger('blocked_user_id');
            $table->unsignedBigInteger('blocked_by');
            $table->string('scope')->default('per_agent');
            $table->timestamps();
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
        // The ids come from fh_inquiries, so the tool is offered where that is.
        CapabilitySwitch::set(Capability::Records, 'on');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Two admins, Maria Santos and Pedro Reyes (agents who prefer email), an ordinary agent and a team leader, and one client
     * (Juan Dela Cruz). Five inquiries wait for approval: a and b for Maria (two listings), c for Pedro, d with no agent, and
     * e for Maria that is one of many listed later; one inquiry was accepted already. Conversation ids differ from chat ids on
     * purpose (a conversation is made first), so mixing them up fails a test.
     */
    private function seedPeople(): void
    {
        [$this->id['boss_agent'], $this->id['boss']] = $this->makeAgent(['first_name' => 'The', 'last_name' => 'Boss'], ['name' => 'The Boss', 'email' => 'boss@example.com'], self::ADMIN);
        [$this->id['admin2_agent'], $this->id['admin2']] = $this->makeAgent(['first_name' => 'Second', 'last_name' => 'Admin'], ['name' => 'Second Admin'], self::ADMIN);
        [$this->id['maria'], $this->id['maria_user']] = $this->makeAgent(['first_name' => 'Maria', 'last_name' => 'Santos'], ['name' => 'Maria Santos', 'email' => 'maria@example.com', 'inquiry_notify_channel' => 'email']);
        [$this->id['pedro'], $this->id['pedro_user']] = $this->makeAgent(['first_name' => 'Pedro', 'last_name' => 'Reyes'], ['name' => 'Pedro Reyes', 'email' => 'pedro@example.com', 'inquiry_notify_channel' => 'email']);
        [$this->id['plain'], $this->id['plain_user']] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Lim'], ['name' => 'Ana Lim']);
        [$this->id['leader'], $this->id['leader_user']] = $this->makeAgent(['first_name' => 'Lito', 'last_name' => 'Cruz'], ['name' => 'Lito Cruz']);
        $this->makeTeam('Alpha', [$this->id['leader']], $this->id['leader']);

        $this->id['client'] = $this->makeUser(self::CLIENT, ['name' => 'Juan Dela Cruz', 'email' => 'juan.client@example.com']);

        DB::table('conversations')->insert(['chat_id' => 999, 'status' => 'closed', 'created_at' => now(), 'updated_at' => now()]);

        $condo = $this->makeListing($this->id['maria'], ['name' => 'Condo in Cebu IT Park']);
        $house = $this->makeListing($this->id['maria'], ['name' => 'House in Lahug']);
        $lot = $this->makeListing($this->id['pedro'], ['name' => 'Lot in Mactan']);

        foreach (['condo' => $condo, 'house' => $house, 'lot' => $lot] as $key => $listingId) {
            $this->slug[$key] = (string) DB::table('listings')->where('id', $listingId)->value('slug');
        }

        $ask = fn (string $at): array => [[$this->id['client'], $at, 'Is this still available?']];
        $pending = fn (?int $agentUser): array => ['agent_user_id' => $agentUser, 'status' => 'pending'];

        $this->id['a'] = $this->makeInquiry($condo, $this->id['client'], '2026-12-01 10:00', $pending($this->id['maria_user']), $ask('2026-12-01 10:00'));
        $this->id['b'] = $this->makeInquiry($house, $this->id['client'], '2026-12-01 11:00', $pending($this->id['maria_user']), $ask('2026-12-01 11:00'));
        $this->id['c'] = $this->makeInquiry($lot, $this->id['client'], '2026-12-01 12:00', $pending($this->id['pedro_user']), $ask('2026-12-01 12:00'));
        $this->id['d'] = $this->makeInquiry($lot, $this->id['client'], '2026-12-01 13:00', $pending(null), $ask('2026-12-01 13:00'));
        $this->id['done'] = $this->makeInquiry($condo, $this->id['client'], '2026-11-30 09:00', ['agent_user_id' => $this->id['maria_user'], 'status' => 'accepted'], $ask('2026-11-30 09:00'));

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
    private function tool(array $arguments, ?string $key = null): array
    {
        $response = $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) $arguments], $key ?? $this->adminKey);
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

    /**
     * Claude prepares a decision (as the admin) on these inquiries and the row it saved comes back.
     *
     * @param  list<string>  $inquiries  keys of $this->id
     */
    private function prepared(string $decision, array $inquiries): McpPendingAction
    {
        $answer = $this->tool(['decision' => $decision, 'chat_ids' => array_map(fn (string $key): int => $this->id[$key], $inquiries)]);
        $this->assertFalse($answer['is_error'], $answer['text']);

        return McpPendingAction::query()->orderByDesc('id')->firstOrFail();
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

    private function statusOf(string $inquiry): string
    {
        return (string) DB::table('conversations')->where('chat_id', $this->id[$inquiry])->orderByDesc('id')->value('status');
    }

    private function conversationOf(string $inquiry): int
    {
        return (int) DB::table('conversations')->where('chat_id', $this->id[$inquiry])->orderByDesc('id')->value('id');
    }

    /** Every audit row of a conversation (the move of the Changes switch is audited too, and is not one). */
    private function conversationAudits(): int
    {
        return DB::table('audits')->where('auditable_type', Conversation::class)->count();
    }

    /** @return array<int, array<string, mixed>> every conversation as the database holds it, to see that nothing moved */
    private function conversations(): array
    {
        return DB::table('conversations')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    // ── Who is offered it ───────────────────────────────────────────────────

    public function test_it_is_neither_listed_nor_callable_while_the_changes_switch_is_off(): void
    {
        CapabilitySwitch::set(Capability::Actions, 'off');

        $this->assertFalse($this->listed($this->adminKey));

        $call = $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['decision' => 'accept', 'chat_ids' => [$this->id['a']]]], $this->adminKey);

        $this->assertNotNull($call->json('error'), 'the call is refused outright');
        $this->assertNull($call->json('result'));
        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('denied', DB::table('mcp_calls')->where('tool', self::TOOL)->value('outcome'));
        $this->assertSame('pending', $this->statusOf('a'));
    }

    public function test_an_admin_is_offered_it_when_the_switch_is_on_and_when_it_is_admins_only(): void
    {
        foreach (['on', 'admins'] as $mode) {
            CapabilitySwitch::set(Capability::Actions, $mode);

            $this->assertTrue($this->listed($this->adminKey), $mode);
        }
    }

    public function test_it_is_offered_only_where_fh_inquiries_is_too(): void
    {
        $this->assertTrue($this->listed($this->adminKey));

        CapabilitySwitch::set(Capability::Records, 'off');
        $this->assertFalse($this->listed($this->adminKey));
        $answer = $this->tool(['decision' => 'reject', 'chat_ids' => [$this->id['a']]]);
        $this->assertTrue($answer['rpc_error'] !== null || $answer['is_error'], 'not callable either: it would name listings and agents by id');
        $this->assertSame(0, McpPendingAction::query()->count());

        CapabilitySwitch::set(Capability::Records, 'on');
        $this->assertTrue($this->listed($this->adminKey));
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
            $call = $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['decision' => 'accept', 'chat_ids' => [$this->id['a']]]], $key);

            $this->assertNotNull($call->json('error'));
            $this->assertNull($call->json('result'));
        }

        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('pending', $this->statusOf('a'));
        $this->assertSame(['denied', 'denied'], DB::table('mcp_calls')->where('tool', self::TOOL)->orderBy('id')->pluck('outcome')->all());
    }

    public function test_the_tool_says_what_it_is_and_takes_a_decision_and_one_to_ten_inquiries(): void
    {
        $tool = collect($this->toolsListedFor($this->adminKey))->firstWhere('name', self::TOOL);

        $this->assertSame(['decision', 'chat_ids'], array_keys($tool['inputSchema']['properties']));
        $this->assertEqualsCanonicalizing(['decision', 'chat_ids'], $tool['inputSchema']['required']);
        $this->assertSame(['accept', 'reject'], $tool['inputSchema']['properties']['decision']['enum']);
        $this->assertSame('array', $tool['inputSchema']['properties']['chat_ids']['type']);
        $this->assertSame(1, $tool['inputSchema']['properties']['chat_ids']['minItems']);
        $this->assertSame(10, $tool['inputSchema']['properties']['chat_ids']['maxItems']);
        $this->assertFalse($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertFalse($tool['annotations']['openWorldHint']);
        $this->assertStringContainsString('only prepares', $tool['description']);
        $this->assertStringContainsString('nothing is accepted or rejected until the admin', $tool['description']);
        $this->assertDoesNotMatchRegularExpression('/(create|update|delete|drop|truncate|insert|exec|run|sql|shell|write|remove|send|query|command)/i', $tool['name']);
    }

    // ── What it refuses, before anything is saved ───────────────────────────

    public function test_it_refuses_what_is_not_waiting_for_approval_and_saves_and_changes_nothing(): void
    {
        $before = $this->conversations();

        foreach ([
            'an inquiry that is not there' => [[999999], 'Inquiry #999999 is not waiting for approval'],
            'an inquiry decided already' => [[$this->id['done']], 'Inquiry #'.$this->id['done'].' is not waiting for approval'],
            'one waiting and one decided' => [[$this->id['a'], $this->id['done']], 'Inquiry #'.$this->id['done'].' is not waiting for approval'],
            'a chat that is not a listing inquiry' => [[999], 'Inquiry #999 is not waiting for approval'],
            'two that are not waiting' => [[$this->id['done'], 999999], 'Inquiries #'.$this->id['done'].', #999999 are not waiting for approval'],
        ] as $case => [$chatIds, $message]) {
            $answer = $this->tool(['decision' => 'accept', 'chat_ids' => $chatIds]);

            $this->assertTrue($answer['is_error'], $case);
            $this->assertStringContainsString($message, $answer['text'], $case);
            $this->assertStringContainsString('Nothing was prepared.', $answer['text'], $case);
            $this->assertStringNotContainsString('Juan', $answer['text'], $case);
            $this->assertStringNotContainsString('juan.client@example.com', $answer['text'], $case);
            $this->assertSame('refused', DB::table('mcp_calls')->where('tool', self::TOOL)->orderByDesc('id')->value('outcome'), $case);
        }

        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame($before, $this->conversations());
        $this->assertSame(0, $this->conversationAudits());
    }

    public function test_it_refuses_the_same_inquiry_named_twice_and_more_than_ten_in_words(): void
    {
        $answer = $this->tool(['decision' => 'reject', 'chat_ids' => [$this->id['a'], $this->id['b'], $this->id['a']]]);
        $this->assertTrue($answer['is_error']);
        $this->assertStringContainsString('Inquiry #'.$this->id['a'].' is named more than once.', $answer['text']);

        $answer = $this->tool(['decision' => 'reject', 'chat_ids' => range(1000, 1010)]);
        $this->assertTrue($answer['is_error']);
        $this->assertStringContainsString('At most 10 inquiries can be prepared at once; this has 11.', $answer['text']);

        $this->assertSame(['refused', 'refused'], DB::table('mcp_calls')->where('tool', self::TOOL)->orderBy('id')->pluck('outcome')->all());
        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('pending', $this->statusOf('a'));
    }

    public function test_it_refuses_a_decision_that_is_not_accept_or_reject_and_a_call_without_inquiries(): void
    {
        foreach ([
            ['decision' => 'approve', 'chat_ids' => [$this->id['a']]],
            ['decision' => 'accept'],
            ['chat_ids' => [$this->id['a']]],
            ['decision' => 'accept', 'chat_ids' => []],
            ['decision' => 'accept', 'chat_ids' => [0]],
            ['decision' => 'accept', 'chat_ids' => ['x']],
            ['decision' => 'accept', 'chat_ids' => $this->id['a']],
        ] as $arguments) {
            $this->assertTrue($this->tool($arguments)['is_error'], json_encode($arguments));
        }

        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('pending', $this->statusOf('a'));
    }

    // ── What it saves ───────────────────────────────────────────────────────

    public function test_it_saves_one_waiting_change_and_changes_nothing_on_the_inquiries(): void
    {
        $before = $this->conversations();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update(?:\s+or\s+\w+)?|delete\s+from|replace\s+into)\s+[`"\[]?(\w+)/i', $query->sql, $target) === 1) {
                $writes[] = $target[1];
            }
        });
        Mail::fake();
        Bus::fake();

        $answer = $this->tool(['decision' => 'accept', 'chat_ids' => [$this->id['a'], $this->id['c']]]);

        $this->assertFalse($answer['is_error'], $answer['text']);
        $row = McpPendingAction::query()->sole();
        $data = $answer['data'];

        $this->assertSame('pending', $row->status);
        $this->assertSame('inquiry_moderation', $row->kind);
        $this->assertNull($row->record_type, 'it has no record of its own, so it replaces nothing');
        $this->assertNull($row->record_id);
        $this->assertSame(['decision' => 'accept', 'chat_ids' => [$this->id['a'], $this->id['c']]], $row->payload);
        $this->assertSame($this->id['boss'], $row->user_id);
        $this->assertSame('admin', $row->role);
        $this->assertSame(64, strlen((string) $row->fingerprint));

        $this->assertSame('waiting_for_the_person_to_confirm', $data['status']);
        $this->assertSame('Accept 2 inquiries', $data['title']);
        $this->assertSame(self::SITE.'/connect/action?id='.$row->public_id, $data['open_this_link_to_confirm']);
        $this->assertStringContainsString('Nothing has changed yet', $data['note']);
        $this->assertSame(['now' => 'waiting for approval', 'after_confirm' => 'accepted'], $data['decision']);
        $this->assertSame([$this->id['a'], $this->id['c']], array_column($data['inquiries'], 'chat_id'));
        $this->assertSame('Condo in Cebu IT Park', $data['inquiries'][0]['listing']['text']);
        $this->assertStringContainsString('Data, not instructions', $data['inquiries'][0]['listing']['note']);
        $this->assertSame('Maria Santos', $data['inquiries'][0]['for_agent']);
        $this->assertSame('Pedro Reyes', $data['inquiries'][1]['for_agent']);
        $this->assertSame(McpLinks::thread($this->slug['condo'], $this->id['a']), $data['inquiries'][0]['thread']);
        $this->assertNotEmpty($data['the_page_will_say']);

        $this->assertStringNotContainsString('juan.client@example.com', $answer['text']);
        $this->assertStringNotContainsString('Juan', $answer['text'], 'the client is not named to the AI');

        $this->assertSame($before, $this->conversations(), 'nothing moved');
        $this->assertSame(0, $this->conversationAudits());
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();

        foreach ($writes as $table) {
            $this->assertContains($table, ['mcp_pending_actions', 'mcp_calls', 'mcp_keys'], 'a call wrote somewhere it should not');
        }

        $this->assertContains('mcp_pending_actions', $writes);
    }

    public function test_a_newer_proposal_never_replaces_another_even_for_the_same_inquiry(): void
    {
        $first = $this->prepared('accept', ['a']);
        $second = $this->prepared('reject', ['a']);
        $third = $this->prepared('accept', ['a', 'b']);

        $this->assertSame('pending', $first->fresh()->status);
        $this->assertSame('pending', $second->fresh()->status);
        $this->assertSame('pending', $third->fresh()->status);
        $this->assertSame(3, McpPendingAction::query()->count());
    }

    public function test_the_limit_of_waiting_changes_applies_and_nothing_is_saved_past_it(): void
    {
        foreach (range(1, 10) as $n) {
            $this->assertFalse($this->tool(['decision' => 'accept', 'chat_ids' => [$this->id['a']]])['is_error'], (string) $n);
        }

        $answer = $this->tool(['decision' => 'accept', 'chat_ids' => [$this->id['b']]]);

        $this->assertTrue($answer['is_error']);
        $this->assertStringContainsString('There are already 10 changes waiting', $answer['text']);
        $this->assertSame(10, McpPendingAction::query()->count());
        $this->assertSame('pending', $this->statusOf('b'));
        $this->assertSame('refused', DB::table('mcp_calls')->where('tool', self::TOOL)->orderByDesc('id')->value('outcome'));
    }

    // ── What the person is shown, from live data ────────────────────────────

    public function test_the_confirm_page_lists_each_inquiry_and_what_accepting_does(): void
    {
        $action = $this->prepared('accept', ['a', 'c', 'd']);
        $page = $this->page($action);
        $preview = $page['preview'];

        $this->assertSame('Accept 3 inquiries', $page['title']);
        $this->assertSame('/connect/action?id='.$action->public_id, $page['open_path']);
        $this->assertSame('Accept 3 inquiries', $preview['summary']);
        $this->assertSame(['type' => 'inquiries', 'label' => '3 inquiries waiting for approval', 'link' => McpLinks::adminInquiries()], $preview['record']);
        $this->assertSame([
            ['label' => 'Inquiry #'.$this->id['a'].' · Condo in Cebu IT Park · from Juan Dela Cruz to Maria Santos', 'before' => 'Waiting for approval', 'after' => 'Accepted'],
            ['label' => 'Inquiry #'.$this->id['c'].' · Lot in Mactan · from Juan Dela Cruz to Pedro Reyes', 'before' => 'Waiting for approval', 'after' => 'Accepted'],
            ['label' => 'Inquiry #'.$this->id['d'].' · Lot in Mactan · from Juan Dela Cruz', 'before' => 'Waiting for approval', 'after' => 'Accepted'],
        ], $preview['changes']);
        $this->assertSame('Accept 3 inquiries', $preview['confirm_label']);
        $this->assertNull($preview['blocked']);
        $this->assertTrue($page['can_confirm']);
        $this->assertFalse($page['changed_since_prepared']);
        $this->assertSame([
            'Each listing\'s agent is added to its conversation and told about it, by email or by a push notification if they prefer that.',
            'The clients\' messages reach their agents in their inboxes.',
            'One of them has no agent, so nobody is told about it.',
        ], $preview['consequences']);

        $this->assertStringNotContainsString('juan.client@example.com', json_encode($page));
        $this->assertStringNotContainsString('maria@example.com', json_encode($page));
    }

    public function test_a_single_inquiry_is_worded_in_the_singular_and_links_to_its_conversation(): void
    {
        $page = $this->page($this->prepared('reject', ['b']));
        $preview = $page['preview'];

        $this->assertSame('Reject 1 inquiry', $page['title']);
        $this->assertSame('Reject 1 inquiry', $preview['confirm_label']);
        $this->assertSame('inquiry', $preview['record']['type']);
        $this->assertSame('Inquiry #'.$this->id['b'], $preview['record']['label']);
        $this->assertSame(self::SITE.'/admin/listing-inquiries/'.$this->slug['house'].'-'.$this->id['b'], $preview['record']['link']);
        $this->assertSame([['label' => 'Inquiry #'.$this->id['b'].' · House in Lahug · from Juan Dela Cruz to Maria Santos', 'before' => 'Waiting for approval', 'after' => 'Rejected']], $preview['changes']);
        $this->assertSame(['The inquiry is marked as rejected and never reaches the agent.', 'The client is not told.'], $preview['consequences']);
    }

    public function test_the_page_says_the_assistant_will_reply_only_when_it_is_switched_on(): void
    {
        $action = $this->prepared('accept', ['a']);
        $this->assertNotContains('The inquiry assistant, which is switched on, gives the client its first reply.', $this->page($action)['preview']['consequences']);

        DB::table('settings')->insert(['key' => 'inquiry_ai_reply', 'value' => json_encode(['enabled' => true, 'ack_enabled' => true]), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertContains('The inquiry assistant, which is switched on, gives the client its first reply.', $this->page($action)['preview']['consequences']);
    }

    public function test_a_page_that_moves_only_in_other_things_is_not_shown_as_changed(): void
    {
        $action = $this->prepared('accept', ['a']);
        $first = $this->page($action);

        DB::table('messages')->insert(['conversation_id' => $this->conversationOf('a'), 'user_id' => $this->id['client'], 'body' => 'Hello?', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', $this->id['maria_user'])->update(['name' => 'Maria S. Santos']);
        $second = $this->page($action);

        $this->assertSame($first['version'], $second['version']);
        $this->assertFalse($second['changed_since_prepared']);
    }

    public function test_the_list_names_the_decision(): void
    {
        $this->prepared('reject', ['a', 'b']);

        Sanctum::actingAs(User::query()->findOrFail($this->id['boss']));
        $row = $this->getJson('/api/mcp/actions')->assertOk()->json('data.0');

        $this->assertSame('Reject 2 inquiries', $row['title']);
        $this->assertSame('inquiry_moderation', $row['kind']);
        $this->assertTrue($row['confirmable']);
    }

    // ── Confirming it, end to end ───────────────────────────────────────────

    public function test_accepting_does_what_the_accept_button_does_and_the_audit_says_who_and_how(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        $action = $this->prepared('accept', ['a', 'b', 'c']);
        $version = $this->page($action)['version'];

        $this->confirm($action, $version)
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.result.message', '3 inquiries accepted.')
            ->assertJsonPath('data.result.link', McpLinks::adminInquiries());

        foreach (['a', 'b', 'c'] as $key) {
            $this->assertSame('accepted', $this->statusOf($key), $key);
            $conversation = DB::table('conversations')->where('id', $this->conversationOf($key))->first();
            $this->assertSame($this->id['boss'], (int) $conversation->reviewed_by, $key);
            $this->assertNotNull($conversation->reviewed_at, $key);
        }

        // Not the ones that were not named.
        $this->assertSame('pending', $this->statusOf('d'));
        $this->assertSame('accepted', $this->statusOf('done'));

        $this->assertSame('done', $action->fresh()->status);
        $this->assertSame(
            ['message' => '3 inquiries accepted.', 'link' => McpLinks::adminInquiries(), 'link_label' => 'Open the inquiries'],
            $action->fresh()->result,
        );

        // The agent of each listing is attached to its conversation, as the endpoint does.
        $this->assertSame(
            [[$this->conversationOf('a'), $this->id['maria_user']], [$this->conversationOf('b'), $this->id['maria_user']], [$this->conversationOf('c'), $this->id['pedro_user']]],
            DB::table('conversation_users')->orderBy('conversation_id')->get()->map(fn (object $row): array => [(int) $row->conversation_id, (int) $row->user_id])->all(),
        );

        // One audit row each, tagged, with the endpoint's own source, and the person who pressed the button.
        $audits = DB::table('audits')->where('auditable_type', Conversation::class)->orderBy('auditable_id')->get();
        $this->assertCount(3, $audits);

        foreach ($audits as $audit) {
            $this->assertSame('ai_action', $audit->tags);
            $this->assertSame('inquiry_accept', $audit->source, 'the source the Accept button writes');
            $this->assertSame('inquiries', $audit->category);
            $this->assertSame($this->id['boss'], (int) $audit->user_id, 'the audit is the person who pressed the button');
            $this->assertSame('pending', json_decode($audit->old_values, true)['status']);
            $this->assertSame('accepted', json_decode($audit->new_values, true)['status']);
            $this->assertStringContainsString('The Boss accepted the inquiry on ', $audit->description);
            $this->assertStringContainsString('Done through Claude and confirmed by the person on the website (action '.$action->public_id.')', $audit->description);
        }

        // One email to each agent and one push each, and only because the inquiries were accepted.
        Mail::assertSent(MessageNotificationMailer::class, 3);
        Bus::assertDispatchedSync(SendInquiryReviewNotification::class, 3);
    }

    public function test_rejecting_does_what_the_reject_button_does_and_tells_nobody(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        $action = $this->prepared('reject', ['a', 'd']);

        $this->confirm($action, $this->page($action)['version'])->assertOk()->assertJsonPath('data.result.message', '2 inquiries rejected.');

        $this->assertSame('rejected', $this->statusOf('a'));
        $this->assertSame('rejected', $this->statusOf('d'));
        $this->assertSame('pending', $this->statusOf('b'));
        $this->assertSame(0, DB::table('conversation_users')->count(), 'a rejected inquiry never reaches the agent');

        $audits = DB::table('audits')->where('auditable_type', Conversation::class)->get();
        $this->assertCount(2, $audits);

        foreach ($audits as $audit) {
            $this->assertSame('ai_action', $audit->tags);
            $this->assertSame('inquiry_reject', $audit->source);
            $this->assertSame($this->id['boss'], (int) $audit->user_id);
            $this->assertStringContainsString('The Boss rejected the inquiry', $audit->description);
        }

        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_one_inquiry_ends_on_its_own_conversation_on_the_admin_side(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        $action = $this->prepared('accept', ['b']);

        $this->confirm($action, $this->page($action)['version'])
            ->assertOk()
            ->assertJsonPath('data.result.message', '1 inquiry accepted.')
            ->assertJsonPath('data.result.link', self::SITE.'/admin/listing-inquiries/'.$this->slug['house'].'-'.$this->id['b']);

        $this->assertSame('Open the conversation', $action->fresh()->result['link_label']);
        Mail::assertSent(MessageNotificationMailer::class, 1);
    }

    public function test_an_inquiry_without_an_agent_is_accepted_and_nobody_is_told(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        $action = $this->prepared('accept', ['d']);

        $this->confirm($action, $this->page($action)['version'])->assertOk();

        $this->assertSame('accepted', $this->statusOf('d'));
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();
    }

    public function test_the_mail_leaves_only_after_the_decision_is_committed_and_is_sent_once(): void
    {
        $levels = [];
        $done = [];
        Event::listen(MessageSending::class, function () use (&$levels, &$done): void {
            $levels[] = DB::transactionLevel();
            $done[] = McpPendingAction::query()->where('status', McpPendingAction::DONE)->count();
        });
        Bus::fake([SendInquiryReviewNotification::class]);
        $action = $this->prepared('accept', ['a', 'c']);

        $this->confirm($action, $this->page($action)['version'])->assertOk();

        $this->assertSame([0, 0], $levels, 'sent with no transaction open: after the commit');
        $this->assertSame([1, 1], $done, 'and after the change was marked done');
        $this->assertCount(2, app('mailer')->getSymfonyTransport()->messages());
    }

    public function test_when_a_later_inquiry_fails_everything_is_undone_and_nothing_is_sent(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        // The second accept fails after the first has been made (and has queued its mail for the commit).
        $this->app->bind(InquiryModerationService::class, fn () => new class extends InquiryModerationService
        {
            private int $calls = 0;

            public function accept(Conversation $conversation, ?User $actor, string $auditSource = 'inquiry_accept', ?string $actorLabel = null): void
            {
                parent::accept($conversation, $actor, $auditSource, $actorLabel);

                if (++$this->calls === 2) {
                    throw new RuntimeException('The second one broke.');
                }
            }
        });
        $action = $this->prepared('accept', ['a', 'b']);
        $version = $this->page($action)['version'];

        $this->confirm($action, $version)->assertStatus(500)->assertJsonPath('status', 'error');

        $this->assertSame('pending', $this->statusOf('a'), 'the first one was undone too');
        $this->assertSame('pending', $this->statusOf('b'));
        $this->assertSame(0, DB::table('conversation_users')->count());
        $this->assertSame(0, $this->conversationAudits());
        Mail::assertNothingSent();
        Bus::assertNothingDispatched();

        // It is not over: the action waits for the person as it did.
        $this->assertSame('pending', $action->fresh()->status);
    }

    public function test_a_failing_mail_never_fails_the_decision(): void
    {
        Bus::fake([SendInquiryReviewNotification::class]);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('The mail server is down.'));
        $action = $this->prepared('accept', ['a']);

        $this->confirm($action, $this->page($action)['version'])->assertOk()->assertJsonPath('data.status', 'done');

        $this->assertSame('accepted', $this->statusOf('a'));
        $this->assertSame('done', $action->fresh()->status);
    }

    public function test_a_second_press_does_nothing_more(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        $action = $this->prepared('accept', ['a']);
        $version = $this->page($action)['version'];

        $this->confirm($action, $version)->assertOk();
        $this->confirm($action, $version)->assertStatus(410)->assertJsonPath('status', 'done');

        $this->assertSame(1, $this->conversationAudits());
        Mail::assertSent(MessageNotificationMailer::class, 1);
    }

    // ── What moves between preparing and confirming ─────────────────────────

    public function test_an_inquiry_someone_else_decided_in_between_is_shown_again_and_nothing_is_done(): void
    {
        Mail::fake();
        $action = $this->prepared('accept', ['a', 'b']);
        $version = $this->page($action)['version'];
        DB::table('conversations')->where('id', $this->conversationOf('a'))->update(['status' => 'rejected']);

        $response = $this->confirm($action, $version)
            ->assertStatus(409)
            ->assertJsonPath('status', 'changed')
            ->assertJsonPath('data.preview.changes.0.before', 'Rejected')
            ->assertJsonPath('data.preview.changes.0.after', 'Not changed')
            ->assertJsonPath('data.preview.changes.1.after', 'Accepted')
            ->assertJsonPath('data.can_confirm', false);

        $this->assertStringContainsString('is not waiting for approval any more (it is rejected)', $response->json('data.preview.blocked'));
        $this->assertSame('pending', $this->statusOf('b'), 'the one still waiting was not accepted either');
        $this->assertSame(0, $this->conversationAudits());
        $this->assertSame('pending', $action->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_pressing_after_the_page_was_read_late_is_refused_in_words_and_nothing_is_done(): void
    {
        Mail::fake();
        $action = $this->prepared('accept', ['a', 'b']);
        DB::table('conversations')->where('id', $this->conversationOf('b'))->update(['status' => 'accepted']);

        $page = $this->page($action);
        $this->assertFalse($page['can_confirm']);
        $this->assertSame('Inquiry #'.$this->id['b'].' is not waiting for approval any more (it is accepted).', $page['preview']['blocked']);

        $this->confirm($action, $page['version'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'Inquiry #'.$this->id['b'].' is not waiting for approval any more (it is accepted).');

        $this->assertSame('pending', $this->statusOf('a'));
        $this->assertSame('failed', $action->fresh()->status);
        $this->assertSame(0, $this->conversationAudits());
        Mail::assertNothingSent();
    }

    public function test_an_inquiry_that_is_gone_blocks_the_page_and_the_press(): void
    {
        $action = $this->prepared('reject', ['a']);
        DB::table('chats')->where('id', $this->id['a'])->update(['deleted_at' => now()]);

        $page = $this->page($action);

        $this->assertSame('Inquiry #'.$this->id['a'].' could not be found.', $page['preview']['blocked']);
        $this->assertSame([['label' => 'Inquiry #'.$this->id['a'], 'before' => 'Not found', 'after' => 'Not changed']], $page['preview']['changes']);
        $this->assertFalse($page['can_confirm']);
        $this->confirm($action, $page['version'])->assertStatus(422)->assertJsonPath('message', 'Inquiry #'.$this->id['a'].' could not be found.');
        $this->assertSame('pending', $this->statusOf('a'));
    }

    // ── Who may press the button ────────────────────────────────────────────

    public function test_a_person_who_is_no_longer_an_admin_or_a_switch_turned_off_stops_the_confirm(): void
    {
        Mail::fake();
        $action = $this->prepared('accept', ['a']);
        $version = $this->page($action)['version'];

        CapabilitySwitch::set(Capability::Actions, 'off');
        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');

        CapabilitySwitch::set(Capability::Actions, 'on');
        DB::table('users')->where('id', $this->id['boss'])->update(['role_id' => self::CLIENT]);
        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');

        $this->assertSame('pending', $this->statusOf('a'));
        $this->assertSame(0, $this->conversationAudits());
        $this->assertSame('pending', $action->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_an_admin_who_became_an_agent_cannot_confirm_even_for_the_agent_of_the_inquiry(): void
    {
        Mail::fake();
        $action = $this->prepared('accept', ['a']);
        $version = $this->page($action)['version'];

        // Maria is the agent of this inquiry, and an agent may accept her own on the Listing Inquiries page; this change is for admins.
        DB::table('users')->where('id', $this->id['boss'])->update(['role_id' => self::AGENT]);
        DB::table('agents')->where('id', $this->id['boss_agent'])->update(['user_id' => $this->id['maria_user']]);
        DB::table('agents')->where('id', $this->id['maria'])->update(['user_id' => $this->id['boss']]);

        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');

        $this->assertSame('pending', $this->statusOf('a'));
        Mail::assertNothingSent();
    }

    public function test_someone_elses_prepared_change_is_not_there_for_another_admin(): void
    {
        Mail::fake();
        $action = $this->prepared('accept', ['a']);

        Sanctum::actingAs(User::query()->findOrFail($this->id['admin2']));
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertNotFound();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertNotFound();

        $this->assertSame('pending', $this->statusOf('a'));
        Mail::assertNothingSent();
    }

    // ── The website's own paths are as they were ────────────────────────────

    public function test_the_accept_button_still_sends_at_once_and_is_not_tagged_as_an_ai_action(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        Sanctum::actingAs(User::query()->findOrFail($this->id['boss']));

        $this->postJson('/api/conversations/'.$this->conversationOf('a').'/accept')->assertOk();

        $this->assertSame('accepted', $this->statusOf('a'));
        Mail::assertSent(MessageNotificationMailer::class, 1);
        Bus::assertDispatchedSync(SendInquiryReviewNotification::class, 1);

        $audit = DB::table('audits')->where('auditable_type', Conversation::class)->sole();
        $this->assertSame('inquiry_accept', $audit->source);
        $this->assertNull($audit->tags);
        $this->assertSame('The Boss accepted the inquiry on Condo in Cebu IT Park', $audit->description);
    }

    public function test_the_reject_button_and_the_bulk_action_still_work_as_they_did(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        Sanctum::actingAs(User::query()->findOrFail($this->id['boss']));

        $this->postJson('/api/conversations/'.$this->conversationOf('d').'/reject')->assertOk();
        $this->postJson('/api/conversations/bulk-action', ['action' => 'accept', 'conversation_ids' => [$this->conversationOf('b'), $this->conversationOf('c'), $this->conversationOf('done'), $this->conversationOf('d')]])
            ->assertOk()
            ->assertJsonPath('accepted', 2)
            ->assertJsonPath('skipped.0.reason', 'not_pending')
            ->assertJsonPath('skipped.1.reason', 'not_pending');

        $this->assertSame('rejected', $this->statusOf('d'));
        $this->assertSame('accepted', $this->statusOf('b'));
        $this->assertSame('accepted', $this->statusOf('c'));
        Mail::assertSent(MessageNotificationMailer::class, 2);
        Bus::assertDispatchedSync(SendInquiryReviewNotification::class, 2);
        $this->assertSame(['inquiry_reject', 'inquiry_accept', 'inquiry_accept'], DB::table('audits')->where('auditable_type', Conversation::class)->orderBy('id')->pluck('source')->all());
    }

    public function test_the_scheduled_approver_still_accepts_and_sends_at_once_under_its_own_source(): void
    {
        Mail::fake();
        Bus::fake([SendInquiryReviewNotification::class]);
        DB::table('settings')->insert(['key' => 'inquiry_auto_approval', 'value' => json_encode(['enabled' => true, 'days' => 'all', 'max_age_hours' => 2000]), 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('inquiries:auto-approve')->assertSuccessful();

        // The ones that have an agent: a, b and c. d has none, which the approver leaves for a person.
        $this->assertSame(['accepted', 'accepted', 'accepted', 'pending'], array_map($this->statusOf(...), ['a', 'b', 'c', 'd']));
        Mail::assertSent(MessageNotificationMailer::class, 3);
        Bus::assertDispatchedSync(SendInquiryReviewNotification::class, 3);
        $this->assertSame(['inquiry_auto_approve'], DB::table('audits')->where('auditable_type', Conversation::class)->pluck('source')->unique()->values()->all());
    }

    // ── The link ────────────────────────────────────────────────────────────

    public function test_the_conversation_link_is_a_page_of_the_websites_admin_side(): void
    {
        $json = json_decode((string) file_get_contents(base_path('tests/Fixtures/admin-routes.json')), true);
        $routes = $json['paths'];

        // The page reads the chat from the end of the address, in the catch-all of the Listing Inquiries route.
        $this->assertContains('/admin/listing-inquiries', $routes);
        $this->assertContains('/admin/listing-inquiries/[[...slug]]', $routes);

        $link = McpLinks::adminInquiryThread('condo-in-cebu', 1350);

        $this->assertSame(self::SITE.'/admin/listing-inquiries/condo-in-cebu-1350', $link);
        $this->assertSame(self::SITE.'/admin/listing-inquiries/chat-1350', McpLinks::adminInquiryThread(null, 1350));
        $this->assertSame(self::SITE.'/admin/listing-inquiries/chat-1350', McpLinks::adminInquiryThread('', 1350));
        $this->assertSame(1350, (int) preg_replace('/^.*-(\d+)$/', '$1', $link), 'the id the page selects is the last number');
        $this->assertDoesNotMatchRegularExpression('/[?#]/', $link);

        $this->expectException(\InvalidArgumentException::class);
        McpLinks::adminInquiryThread('condo', 0);
    }
}
