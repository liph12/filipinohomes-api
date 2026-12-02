<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpRole;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKinds;
use App\Services\AiActions\PendingActions;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Support\FakeActionKind;
use Tests\Support\FakeDraftKind;
use Tests\TestCase;

/**
 * fh_actions and my_actions (docs/mcp.md, "Changes"): what became of the changes prepared for a person, so that Claude can
 * say what happened after they have been to the website instead of taking their word for it. Over the real MCP endpoint.
 */
class ActionsToolTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    private User $admin;

    private User $agent;

    private string $adminKey;

    private string $agentKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();

        foreach (['2026_11_24_000001_create_mcp_keys_and_calls_tables.php', '2026_11_24_000002_add_who_to_mcp_keys_table.php', '2026_11_24_000003_let_mcp_keys_be_permanent.php', '2026_12_03_000001_create_mcp_pending_actions_table.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        Schema::create('fake_effects', function (Blueprint $table) {
            $table->id();
            $table->string('note');
            $table->unsignedBigInteger('by');
        });

        FakeActionKind::reset();
        ActionKinds::flush();
        ActionKinds::register(FakeActionKind::class);
        ActionKinds::register(FakeDraftKind::class);

        $this->admin = User::query()->findOrFail($this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']));
        [, $userId] = $this->makeAgent();
        $this->agent = User::query()->findOrFail($userId);
        $this->adminKey = McpKeys::issue($this->admin, 'test')['key'];
        $this->agentKey = McpKeys::issue($this->agent, 'test')['key'];

        CapabilitySwitch::set(Capability::Actions, CapabilitySwitch::ON);
    }

    protected function tearDown(): void
    {
        ActionKinds::flush();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rpc(string $method, array $params, string $key): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
            'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18', 'Authorization' => 'Bearer '.$key,
        ]);
    }

    /** @return array{is_error: bool, text: string, data: array<string, mixed>|null, rpc_error: string|null} */
    private function tool(string $tool, array $arguments, string $key): array
    {
        $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $key);
        $text = (string) $response->json('result.content.0.text');

        return ['rpc_error' => $response->json('error.message'), 'is_error' => (bool) $response->json('result.isError'), 'text' => $text, 'data' => json_decode($text, true)];
    }

    /** @return list<string> */
    private function toolsFor(string $key): array
    {
        return collect($this->rpc('tools/list', [], $key)->json('result.tools'))->pluck('name')->all();
    }

    private function prepare(User $person, int $record, string $kind = 'fake_note', string $note = 'hello'): McpPendingAction
    {
        return app(PendingActions::class)->propose($person, McpRole::of($person), $kind, ['note' => $note], 'note', $record);
    }

    public function test_each_role_is_offered_its_own_tool_only_while_the_changes_switch_lets_it_in(): void
    {
        $this->assertContains('fh_actions', $this->toolsFor($this->adminKey));
        $this->assertNotContains('my_actions', $this->toolsFor($this->adminKey));
        $this->assertContains('my_actions', $this->toolsFor($this->agentKey));
        $this->assertNotContains('fh_actions', $this->toolsFor($this->agentKey));

        CapabilitySwitch::set(Capability::Actions, CapabilitySwitch::ADMINS);
        $this->assertContains('fh_actions', $this->toolsFor($this->adminKey));
        $this->assertNotContains('my_actions', $this->toolsFor($this->agentKey));

        CapabilitySwitch::set(Capability::Actions, CapabilitySwitch::OFF);
        $this->assertNotContains('fh_actions', $this->toolsFor($this->adminKey));
        foreach ([[$this->adminKey, 'fh_actions'], [$this->agentKey, 'fh_actions'], [$this->agentKey, 'my_actions']] as [$key, $name]) {
            $refused = $this->tool($name, [], $key);
            $this->assertTrue($refused['is_error'] || $refused['rpc_error'] !== null, "{$name} was callable while it is off");
        }
    }

    public function test_it_is_read_only_and_never_writes_not_even_to_mark_what_ran_out(): void
    {
        $tools = collect($this->rpc('tools/list', [], $this->adminKey)->json('result.tools'))->keyBy('name');
        $this->assertTrue($tools['fh_actions']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['fh_actions']['annotations']['openWorldHint']);

        $late = $this->prepare($this->admin, 1);
        Carbon::setTestNow(now()->addHours(25));

        $before = McpPendingAction::query()->orderBy('id')->get()->toArray();
        $answer = $this->tool('fh_actions', [], $this->adminKey);
        $this->assertFalse($answer['is_error'], $answer['text']);

        $this->assertSame('expired', $answer['data']['changes'][0]['status'], 'a waiting one past its end reads as expired');
        $this->assertSame($before, McpPendingAction::query()->orderBy('id')->get()->toArray(), 'reading changed nothing');
        $this->assertSame('pending', $late->fresh()->status);
    }

    public function test_it_says_what_became_of_each_change_and_only_the_persons_own(): void
    {
        $waiting = $this->prepare($this->admin, 1);
        $done = $this->prepare($this->admin, 2, note: 'made');
        $declined = $this->prepare($this->admin, 3);
        $replaced = $this->prepare($this->admin, 4);
        $this->prepare($this->admin, 4, note: 'newer');
        $failed = $this->prepare($this->admin, 5);
        $this->prepare($this->agent, 6, note: 'not the admin\'s');

        $actions = app(PendingActions::class);
        $this->assertSame(PendingActions::DONE, $actions->confirm($this->admin, $done->public_id)['state']);
        $actions->decline($this->admin, $declined);
        FakeActionKind::$refuse = 'That could not be made.';
        $this->assertSame(PendingActions::FAILED, $actions->confirm($this->admin, $failed->public_id)['state']);

        $answer = $this->tool('fh_actions', [], $this->adminKey);
        $this->assertFalse($answer['is_error'], $answer['text']);
        $byId = collect($answer['data']['changes'])->keyBy('id');

        $this->assertSame(2, $answer['data']['waiting_for_the_person'], 'the first and the newer one for record 4');
        $this->assertSame('waiting', $byId[$waiting->public_id]['status']);
        $this->assertSame('https://filipinohomes.com/connect/action?id='.$waiting->public_id, $byId[$waiting->public_id]['open_this_link']);
        $this->assertSame('done', $byId[$done->public_id]['status']);
        $this->assertSame('The note was written.', $byId[$done->public_id]['what_was_made']);
        $this->assertArrayNotHasKey('open_this_link', $byId[$done->public_id]);
        $this->assertSame('cancelled', $byId[$declined->public_id]['status']);
        $this->assertSame('replaced', $byId[$replaced->public_id]['status']);
        $this->assertSame('failed', $byId[$failed->public_id]['status']);
        $this->assertSame('That could not be made.', $byId[$failed->public_id]['why_not']);
        $this->assertCount(6, $answer['data']['changes'], 'the agent\'s own is not in the admin\'s');
        $this->assertStringContainsString('only when its status is "done"', $answer['data']['note']);

        // What was asked for is never given back: only the title and what became of it.
        $this->assertStringNotContainsString('payload', $answer['text']);
        $this->assertSame(['id', 'what', 'status', 'prepared_at', 'decided_at', 'what_was_made'], array_keys($byId[$done->public_id]));
    }

    public function test_it_can_be_narrowed_by_status_and_by_days_and_a_waiting_one_is_always_listed(): void
    {
        $old = $this->prepare($this->admin, 1);
        app(PendingActions::class)->confirm($this->admin, $old->public_id);
        DB::table('mcp_pending_actions')->where('id', $old->id)->update(['created_at' => now()->subDays(10)]);
        $this->prepare($this->admin, 2);
        $stale = $this->prepare($this->admin, 3);
        DB::table('mcp_pending_actions')->where('id', $stale->id)->update(['created_at' => now()->subDays(10)]);

        $default = $this->tool('fh_actions', [], $this->adminKey);
        $this->assertSame(2, $default['data']['count'], 'the 10-day-old done one is outside the 7 days; both waiting ones are in');

        $wide = $this->tool('fh_actions', ['days' => 30], $this->adminKey);
        $this->assertSame(3, $wide['data']['count']);

        $onlyDone = $this->tool('fh_actions', ['status' => 'done', 'days' => 30], $this->adminKey);
        $this->assertSame(['done'], array_unique(array_column($onlyDone['data']['changes'], 'status')));

        $this->assertTrue($this->tool('fh_actions', ['status' => 'nonsense'], $this->adminKey)['is_error']);
        $this->assertTrue($this->tool('fh_actions', ['days' => 31], $this->adminKey)['is_error']);
    }

    public function test_one_change_by_id_and_someone_elses_looks_like_one_that_is_not_there(): void
    {
        $mine = $this->prepare($this->admin, 1);
        $theirs = $this->prepare($this->agent, 2);

        $one = $this->tool('fh_actions', ['action_id' => $mine->public_id], $this->adminKey);
        $this->assertFalse($one['is_error'], $one['text']);
        $this->assertSame($mine->public_id, $one['data']['change']['id']);

        $other = $this->tool('fh_actions', ['action_id' => $theirs->public_id], $this->adminKey);
        $unknown = $this->tool('fh_actions', ['action_id' => str_repeat('a', 32)], $this->adminKey);
        $this->assertTrue($other['is_error']);
        $this->assertSame($unknown['text'], $other['text'], 'the same answer whether it is theirs or not there');
        $this->assertTrue($this->tool('fh_actions', ['action_id' => 'short'], $this->adminKey)['is_error']);
    }

    public function test_a_reply_draft_points_to_its_page_and_never_gives_its_text(): void
    {
        $draft = $this->prepare($this->agent, 9, 'fake_draft', 'Thank you for asking: the unit is still available.');

        $answer = $this->tool('my_actions', [], $this->agentKey);
        $this->assertFalse($answer['is_error'], $answer['text']);
        $this->assertSame('waiting', $answer['data']['changes'][0]['status']);
        $this->assertSame('https://filipinohomes.com/connect/reply?draft='.$draft->public_id, $answer['data']['changes'][0]['open_this_link']);
        $this->assertStringNotContainsString('still available', $answer['text']);

        app(PendingActions::class)->used($this->agent, $draft);
        $after = $this->tool('my_actions', ['action_id' => $draft->public_id], $this->agentKey);
        $this->assertSame('done', $after['data']['change']['status']);
        $this->assertArrayNotHasKey('open_this_link', $after['data']['change']);
    }
}
