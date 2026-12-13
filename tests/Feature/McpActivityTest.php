<?php

namespace Tests\Feature;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpAnswerSummary;
use App\Mcp\Support\McpAudit;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordedCallTool;
use App\Mcp\Support\Refusal;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * The activity list (System Settings > AI access): what the AI was asked is on record with how it went (ok, refused,
 * error, denied) and which AI asked; an admin can narrow and page it; and it is kept for 90 days.
 */
class McpActivityTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesListingDraftTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila'));
        $this->createExecutiveReportTables();
        $this->createListingDraftTables();
        (require database_path('migrations/2026_11_24_000004_create_mcp_oauth_tables.php'))->up();

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    /** @return list<object> */
    private function calls(): array
    {
        return DB::table('mcp_calls')->orderBy('id')->get()->all();
    }

    private function addCall(array $row): void
    {
        DB::table('mcp_calls')->insert($row + ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_metric', 'outcome' => 'ok', 'created_at' => now()]);
    }

    // ── What is put on record ───────────────────────────────────────────────

    public function test_a_call_to_a_tool_the_person_is_not_shown_is_on_record_as_denied(): void
    {
        // a3 is a plain agent (a1 leads a team in the shared fixture).
        $agentKey = McpKeys::issue(User::query()->findOrFail($this->id['u3']), 'test')['key'];

        // An admin's tool, and one that does not exist at all: neither is there to be called, and both are on record.
        $first = $this->rpc('tools/call', ['name' => 'fh_metrics_catalog', 'arguments' => (object) ['search' => 'sold']], $agentKey);
        $second = $this->rpc('tools/call', ['name' => 'fh_nonsense', 'arguments' => (object) []], $agentKey);

        $this->assertNotNull($first->json('error.message'));
        $this->assertNotNull($second->json('error.message'));

        $rows = $this->calls();
        $this->assertCount(2, $rows);
        // A tool of this server keeps its name; a name that is not one of its tools is one label (what was typed is not kept).
        $this->assertSame(['fh_metrics_catalog', RecordedCallTool::UNKNOWN], array_map(fn (object $row): string => $row->tool, $rows));

        foreach ($rows as $row) {
            $this->assertSame('denied', $row->outcome);
            $this->assertSame('agent', $row->role);
            $this->assertSame($this->id['u3'], (int) $row->user_id);
            $this->assertSame('not available to this account', $row->error);
        }

        // What was asked is kept by name only: the tool was never offered, so nothing checked what was in it.
        $this->assertSame(['fields' => 'search'], json_decode((string) $rows[0]->arguments, true));
        $this->assertSame([], json_decode((string) $rows[1]->arguments, true));
    }

    public function test_a_call_nobody_checked_keeps_neither_what_it_said_nor_the_name_it_made_up(): void
    {
        // a3 is a plain agent, and the prepared-listing tools are off (their switch is), so they are not offered.
        $agentKey = McpKeys::issue(User::query()->findOrFail($this->id['u3']), 'test')['key'];
        $flyer = ['title' => 'Owner Juan dela Cruz selling 2BR, unit 5B', 'description' => 'Contact owner Maria Santos on 0917 123 4567, 12 Orchid Street'];

        $this->rpc('tools/call', ['name' => 'save_listing_draft', 'arguments' => (object) $flyer], $agentKey);
        $this->rpc('tools/call', ['name' => 'juan@example.com 0917 123 4567 Bearer fhk_abcdef', 'arguments' => (object) ['owner' => 'Juan dela Cruz', 'note' => 'Maria Santos, 12 Orchid Street']], $agentKey);

        $rows = $this->calls();
        $this->assertCount(2, $rows);
        $this->assertSame(['save_listing_draft', RecordedCallTool::UNKNOWN], array_map(fn (object $row): string => $row->tool, $rows));
        $this->assertSame(['fields' => 'title,description'], json_decode((string) $rows[0]->arguments, true));
        $this->assertSame(['fields' => 'owner,note'], json_decode((string) $rows[1]->arguments, true));

        foreach ($rows as $row) {
            foreach (['Juan', 'Maria', 'Orchid', 'example.com', '0917', 'Bearer', 'fhk_', '5B'] as $said) {
                $this->assertStringNotContainsString($said, $row->tool.(string) $row->arguments.(string) $row->error, 'what was said stays out of the record');
            }
        }
    }

    public function test_the_tool_picker_offers_a_bounded_number_of_names(): void
    {
        DB::table('mcp_calls')->insert(array_map(fn (int $i): array => [
            'user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'tool_'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'outcome' => 'ok', 'created_at' => now(),
        ], range(0, 129)));

        $this->as($this->id['admin']);

        $tools = $this->getJson('/api/admin/mcp-calls')->assertOk()->json('tools');

        $this->assertCount(100, $tools);
        $this->assertSame('tool_000', $tools[0]);
    }

    public function test_a_tool_that_is_shown_and_works_is_still_recorded_as_ok_and_a_request_with_no_key_is_not_recorded(): void
    {
        $adminKey = McpKeys::issue(User::query()->findOrFail($this->id['admin']), 'test')['key'];

        $this->rpc('tools/call', ['name' => 'fh_guide', 'arguments' => (object) []], $adminKey)->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'fh_guide']], ['Accept' => 'application/json, text/event-stream'])->assertUnauthorized();

        $this->assertSame(['ok'], array_map(fn (object $row): string => $row->outcome, $this->calls()));
    }

    public function test_a_rule_that_says_no_is_on_record_as_refused_and_is_not_an_error(): void
    {
        Auth::setUser(User::query()->findOrFail($this->id['admin']));

        $tool = new #[Name('refusing_tool')] #[Description('Says no.')] class extends FhTool
        {
            public function schema(JsonSchema $schema): array
            {
                return [];
            }

            protected function open(User $user, McpRole $role): bool
            {
                return true;
            }

            protected function rules(): array
            {
                return [];
            }

            protected function answer(array $input, McpActor $actor): array
            {
                throw new Refusal('That is more than three a day.');
            }
        };

        $response = $tool->handle(new McpRequest(['x' => 1]));

        $this->assertTrue($response->isError());

        $rows = $this->calls();
        $this->assertCount(1, $rows);
        $this->assertSame('refused', $rows[0]->outcome);
        $this->assertSame('That is more than three a day.', $rows[0]->error);
        $this->assertSame('refusing_tool', $rows[0]->tool);
    }

    // ── The list ────────────────────────────────────────────────────────────

    private function seedList(): void
    {
        $connection = fn (string $client, int $user): int => DB::table('mcp_connections')->insertGetId([
            'user_id' => $user, 'client_id' => $client, 'client_kind' => $client === 'claude-code' ? 'loopback' : 'hosted', 'role' => 'admin',
            'resource' => 'x', 'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $claude = $connection('claude', $this->id['admin']);
        $code = $connection('claude-code', $this->id['admin']);
        $chatgpt = $connection('chatgpt', $this->id['u1']);
        $key = DB::table('mcp_keys')->insertGetId(['user_id' => $this->id['admin'], 'name' => 'Boss key', 'prefix' => 'fhk_abc', 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->addDays(10), 'created_at' => now(), 'updated_at' => now()]);

        // In the order they happened, oldest first, so the newest has the highest id.
        $this->addCall(['mcp_key_id' => $key, 'tool' => 'fh_guide', 'created_at' => now()->subDays(20)]);
        $this->addCall(['mcp_connection_id' => $claude, 'created_at' => now()->subMinutes(5)]);
        $this->addCall(['mcp_connection_id' => $claude, 'outcome' => 'refused', 'error' => 'limit', 'tool' => 'fh_find', 'created_at' => now()->subMinutes(4)]);
        $this->addCall(['mcp_connection_id' => $code, 'outcome' => 'error', 'tool' => 'fh_find', 'created_at' => now()->subMinutes(3)]);
        $this->addCall(['mcp_connection_id' => $chatgpt, 'user_id' => $this->id['u1'], 'role' => 'agent', 'tool' => 'my_metric', 'outcome' => 'denied', 'created_at' => now()->subMinutes(2)]);
        $this->addCall(['mcp_key_id' => $key, 'created_at' => now()->subMinute()]);
    }

    public function test_the_list_is_for_admins_and_says_which_ai_asked_and_how_it_went(): void
    {
        $this->seedList();

        foreach (['u1'] as $who) {
            $this->as($this->id[$who]);
            $this->getJson('/api/admin/mcp-calls')->assertForbidden();
        }

        $this->as($this->id['admin']);
        $answer = $this->getJson('/api/admin/mcp-calls')->assertOk()->json();

        $this->assertSame(6, $answer['meta']['total']);
        $this->assertSame(['ok' => 3, 'refused' => 1, 'error' => 1, 'denied' => 1], $answer['counts']);
        $this->assertSame(['fh_find', 'fh_guide', 'fh_metric', 'my_metric'], $answer['tools']);

        // Newest first.
        $this->assertSame(['fh_metric', 'my_metric', 'fh_find', 'fh_find', 'fh_metric', 'fh_guide'], array_column($answer['data'], 'tool'));

        $ai = array_column($answer['data'], 'ai');
        $this->assertSame(['id' => 'key', 'name' => 'Key', 'app' => 'Boss key'], $ai[0]);
        $this->assertSame(['id' => 'chatgpt', 'name' => 'ChatGPT', 'app' => 'ChatGPT'], $ai[1]);
        $this->assertSame(['id' => 'claude', 'name' => 'Claude', 'app' => 'Claude Code'], $ai[2]);
        $this->assertSame(['id' => 'claude', 'name' => 'Claude', 'app' => 'Claude'], $ai[3]);
    }

    public function test_the_list_can_be_narrowed_and_the_counts_ignore_only_the_outcome(): void
    {
        $this->seedList();
        $this->as($this->id['admin']);

        $refused = $this->getJson('/api/admin/mcp-calls?outcome=refused')->assertOk()->json();
        $this->assertSame(1, $refused['meta']['total']);
        $this->assertSame('refused', $refused['data'][0]['outcome']);
        $this->assertSame(['ok' => 3, 'refused' => 1, 'error' => 1, 'denied' => 1], $refused['counts'], 'the chips still say how many of each there are');

        $this->assertSame(2, $this->getJson('/api/admin/mcp-calls?tool=fh_find')->json('meta.total'));
        $this->assertSame(['fh_find', 'fh_guide', 'fh_metric', 'my_metric'], $this->getJson('/api/admin/mcp-calls?tool=fh_find')->json('tools'), 'the picker still offers the others');
        $this->assertSame(['fh_find', 'fh_metric'], $this->getJson('/api/admin/mcp-calls?ai=claude&outcome=refused')->json('tools'), 'but only those asked for within the rest, the outcome aside (as the counts are)');
        $this->assertSame(1, $this->getJson('/api/admin/mcp-calls?person='.$this->id['u1'])->json('meta.total'));
        $this->assertSame(3, $this->getJson('/api/admin/mcp-calls?ai=claude')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/admin/mcp-calls?ai=chatgpt')->json('meta.total'));
        $this->assertSame(2, $this->getJson('/api/admin/mcp-calls?ai=key')->json('meta.total'));
        $this->assertSame(5, $this->getJson('/api/admin/mcp-calls?days=7')->json('meta.total'), 'the one 20 days ago is out');

        $both = $this->getJson('/api/admin/mcp-calls?ai=claude&outcome=ok')->json();
        $this->assertSame(1, $both['meta']['total']);
        $this->assertSame(['ok' => 1, 'refused' => 1, 'error' => 1, 'denied' => 0], $both['counts']);
    }

    public function test_the_list_is_paged_and_the_first_versions_limit_still_works(): void
    {
        $this->seedList();
        $this->as($this->id['admin']);

        $first = $this->getJson('/api/admin/mcp-calls?per_page=4')->assertOk()->json();
        $second = $this->getJson('/api/admin/mcp-calls?per_page=4&page=2')->assertOk()->json();

        $this->assertCount(4, $first['data']);
        $this->assertCount(2, $second['data']);
        $this->assertSame(['total' => 6, 'page' => 1, 'per_page' => 4, 'last_page' => 2], $first['meta']);
        $this->assertSame([], array_intersect(array_column($first['data'], 'id'), array_column($second['data'], 'id')));

        $this->assertCount(3, $this->getJson('/api/admin/mcp-calls?limit=3')->json('data'));
    }

    public function test_the_list_still_answers_where_the_sign_in_tables_are_not_there_yet(): void
    {
        $this->addCall(['tool' => 'fh_metric']);
        $this->addCall(['tool' => 'fh_guide', 'outcome' => 'refused']);

        Schema::drop('mcp_connections');
        Schema::table('mcp_calls', function ($table): void {
            $table->dropIndex(['mcp_connection_id']);
            $table->dropColumn('mcp_connection_id');
        });

        $this->as($this->id['admin']);

        $answer = $this->getJson('/api/admin/mcp-calls')->assertOk()->json();
        $this->assertSame(2, $answer['meta']['total']);
        $this->assertSame(['key', 'key'], array_column(array_column($answer['data'], 'ai'), 'id'));

        $this->assertSame(2, $this->getJson('/api/admin/mcp-calls?ai=key')->assertOk()->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/admin/mcp-calls?ai=claude')->assertOk()->json('meta.total'));
    }

    public function test_a_filter_nobody_knows_is_refused(): void
    {
        $this->as($this->id['admin']);

        foreach (['outcome=maybe', 'ai=bard', 'days=0', 'per_page=500', 'person=abc'] as $query) {
            $this->getJson('/api/admin/mcp-calls?'.$query)->assertUnprocessable();
        }
    }

    // ── What was told back ──────────────────────────────────────────────────

    /** The summary column and the answers table (the migration a host runs by hand). */
    private function withAnswers(): void
    {
        (require database_path('migrations/2026_12_13_000007_add_answers_to_mcp_calls.php'))->up();
        McpAudit::forgetAnswersReady();
    }

    /** A tool that answers with two rows of ten, and keeps its answer or not. */
    private function answeringTool(bool $keeps): FhTool
    {
        $tool = $keeps
            ? new #[Name('answering_tool')] #[Description('Answers.')] class extends FhTool
            {
                public function schema(JsonSchema $schema): array
                {
                    return [];
                }

                protected function open(User $user, McpRole $role): bool
                {
                    return true;
                }

                protected function rules(): array
                {
                    return ['city' => ['nullable', 'string']];
                }

                protected function answer(array $input, McpActor $actor): array
                {
                    return ['rows' => [['name' => 'Ana'], ['name' => 'Ben']], 'page' => ['total' => 10, 'page' => 1]];
                }
            }
        : new #[Name('private_tool')] #[Description('Answers privately.')] class extends FhTool
        {
            public function schema(JsonSchema $schema): array
            {
                return [];
            }

            protected function open(User $user, McpRole $role): bool
            {
                return true;
            }

            protected function rules(): array
            {
                return [];
            }

            protected function answer(array $input, McpActor $actor): array
            {
                return ['messages' => [['text' => 'call me']]];
            }

            protected function keepsAnswer(): bool
            {
                return false;
            }
        };

        return $tool;
    }

    public function test_what_the_ai_was_told_back_is_kept_and_opened_from_its_details(): void
    {
        $this->withAnswers();
        Auth::setUser(User::query()->findOrFail($this->id['admin']));

        $this->assertFalse($this->answeringTool(true)->handle(new McpRequest(['city' => 'Cebu']))->isError());

        $rows = $this->calls();
        $this->assertCount(1, $rows);
        $this->assertSame('2 rows, 10 in all', $rows[0]->summary);

        $this->as($this->id['admin']);
        $listed = $this->getJson('/api/admin/mcp-calls')->assertOk()->json('data.0');
        $this->assertSame('2 rows, 10 in all', $listed['summary']);
        $this->assertTrue($listed['has_answer']);
        $this->assertArrayNotHasKey('answer', $listed, 'the list never carries the text');

        $told = $this->getJson('/api/admin/mcp-calls/'.$rows[0]->id)->assertOk()->json();
        $this->assertSame($listed, $told['call'], 'the details carry the call as the list shows it, for a link to them');
        $this->assertSame(['rows' => [['name' => 'Ana'], ['name' => 'Ben']], 'page' => ['total' => 10, 'page' => 1]], json_decode($told['answer'], true));

        $this->getJson('/api/admin/mcp-calls/999999')->assertNotFound();

        $this->as($this->id['u1']);
        $this->getJson('/api/admin/mcp-calls/'.$rows[0]->id)->assertForbidden();
    }

    public function test_a_tool_that_holds_clients_words_keeps_only_the_size_of_its_answer(): void
    {
        $this->withAnswers();
        Auth::setUser(User::query()->findOrFail($this->id['admin']));

        $this->assertFalse($this->answeringTool(false)->handle(new McpRequest([]))->isError());

        $row = $this->calls()[0];
        $this->assertSame('1 message', $row->summary);
        $this->assertSame(0, DB::table('mcp_call_answers')->count());

        $this->as($this->id['admin']);
        $this->assertFalse($this->getJson('/api/admin/mcp-calls')->json('data.0.has_answer'));
        $this->assertNull($this->getJson('/api/admin/mcp-calls/'.$row->id)->assertOk()->json('answer'));
    }

    public function test_a_host_that_has_not_run_the_migration_still_records_and_lists(): void
    {
        Auth::setUser(User::query()->findOrFail($this->id['admin']));

        $this->assertFalse($this->answeringTool(true)->handle(new McpRequest([]))->isError());
        $this->assertCount(1, $this->calls());

        $this->as($this->id['admin']);
        $row = $this->getJson('/api/admin/mcp-calls')->assertOk()->json('data.0');
        $this->assertNull($row['summary']);
        $this->assertFalse($row['has_answer']);
        $this->assertNull($this->getJson('/api/admin/mcp-calls/'.$row['id'])->assertOk()->json('answer'));
        $this->assertSame($row, $this->getJson('/api/admin/mcp-calls/'.$row['id'])->json('call'));
    }

    public function test_the_summary_says_only_sizes_and_numbers(): void
    {
        $this->assertSame('no rows', McpAnswerSummary::of(['rows' => []]));
        $this->assertSame('1 listing, 3 agents, 40 in all', McpAnswerSummary::of(['listings' => [1], 'agents' => [1, 2, 3], 'total' => 40]));
        $this->assertSame('value 1,204', McpAnswerSummary::of(['metric' => 'listings.live', 'value' => 1204]));
        $this->assertSame('value 3.25', McpAnswerSummary::of(['value' => 3.25]));
        $this->assertNull(McpAnswerSummary::of(['name' => 'Ana', 'count' => 'x']));
    }

    public function test_the_list_can_be_searched_sorted_and_narrowed_to_a_role(): void
    {
        $this->withAnswers();
        $this->seedList();
        $this->as($this->id['admin']);

        $this->assertSame(1, $this->getJson('/api/admin/mcp-calls?role=agent')->json('meta.total'));
        $this->assertSame(5, $this->getJson('/api/admin/mcp-calls?role=admin')->json('meta.total'));

        $this->assertSame(2, $this->getJson('/api/admin/mcp-calls?q=fh_find')->json('meta.total'));
        $this->assertSame(5, $this->getJson('/api/admin/mcp-calls?q=boss')->json('meta.total'), 'by who asked');
        $this->assertSame(1, $this->getJson('/api/admin/mcp-calls?q=limit')->json('meta.total'), 'by the error');
        $this->assertSame(0, $this->getJson('/api/admin/mcp-calls?q=boss%20my_metric')->json('meta.total'), 'every word must match');

        $first = DB::table('mcp_calls')->min('id');
        $this->assertSame([$first], array_column($this->getJson('/api/admin/mcp-calls?q=%23'.$first)->json('data'), 'id'), '#id finds that call');

        $oldest = $this->getJson('/api/admin/mcp-calls?sort=when&dir=asc')->json('data');
        $this->assertSame('fh_guide', $oldest[0]['tool']);

        $byTool = array_column($this->getJson('/api/admin/mcp-calls?sort=tool&dir=asc')->json('data'), 'tool');
        $this->assertSame(['fh_find', 'fh_find', 'fh_guide', 'fh_metric', 'fh_metric', 'my_metric'], $byTool);

        foreach (['sort=ip', 'dir=up', 'role=boss'] as $query) {
            $this->getJson('/api/admin/mcp-calls?'.$query)->assertUnprocessable();
        }
    }

    public function test_an_answer_goes_with_its_call_after_ninety_days(): void
    {
        $this->withAnswers();
        $this->addCall(['created_at' => now()->subDays(91)]);
        $this->addCall(['created_at' => now()]);

        foreach (DB::table('mcp_calls')->pluck('id') as $id) {
            DB::table('mcp_call_answers')->insert(['mcp_call_id' => $id, 'text' => '{}']);
        }

        $this->assertSame(0, Artisan::call('fhmcp:prune'));
        $this->assertSame(1, DB::table('mcp_call_answers')->count());
    }

    // ── How long it is kept ─────────────────────────────────────────────────

    public function test_what_was_asked_is_kept_for_ninety_days_and_then_goes_however_much_there_is(): void
    {
        foreach (range(1, 1100) as $n) {
            $this->addCall(['created_at' => now()->subDays(91)]);
        }

        $this->addCall(['created_at' => now()->subDays(89)]);
        $this->addCall(['created_at' => now()]);

        $this->assertSame(0, Artisan::call('fhmcp:prune'));
        $this->assertSame(2, DB::table('mcp_calls')->count());
        $this->assertSame(0, Artisan::call('fhmcp:prune'), 'twice is fine');
        $this->assertSame(2, DB::table('mcp_calls')->count());

        // The retention is a setting.
        config(['fhmcp.calls_keep_days' => 30]);
        $this->addCall(['created_at' => now()->subDays(40)]);
        $this->assertSame(0, Artisan::call('fhmcp:prune'));
        $this->assertSame(1, DB::table('mcp_calls')->count(), 'only today is within thirty days');
    }
}
