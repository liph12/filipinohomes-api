<?php

namespace Tests\Feature;

use App\Mcp\Support\McpKeys;
use App\Models\User;
use App\Services\Reports\Executive\MetricRegistry;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * `fh_metric`, `team_metric` and `my_metric` take up to twelve number ids in one call (`metrics`), answered through
 * MetricService::batch(). What stays true: the one-id call (`metric`) answers as before; each id is checked against
 * the person's policy (an agent cannot ask for the company's workings by putting them in a list); an id that is not
 * a number, or not theirs, or does not suit a filter is that id's own error and the rest are answered; the tools
 * stay read-only and shaped like no way to run or write anything.
 *
 * The shared Executive fixture; a1 leads team Alpha (a1, a2); a3 is an agent; there is an admin.
 */
class FhMcpMetricBatchTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $leaderKey;

    private string $agentKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila'));
        $this->createExecutiveReportTables();

        foreach (['2026_11_24_000001_create_mcp_keys_and_calls_tables.php', '2026_11_24_000002_add_who_to_mcp_keys_table.php', '2026_11_24_000003_let_mcp_keys_be_permanent.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->leaderKey = $this->keyFor($this->id['u1']);   // leads Alpha, so is also an agent
        $this->agentKey = $this->keyFor($this->id['u3']);    // a3, a plain agent
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function keyFor(int $userId): string
    {
        return McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
    }

    private function rpc(string $method, array $params = [], ?string $key = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'];

        if ($key !== null) {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $headers);
    }

    /** @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null} */
    private function tool(string $tool, array $arguments, string $key): array
    {
        $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $key);
        $text = (string) $response->json('result.content.0.text');

        return [
            'rpc_error' => $response->json('error.message'),
            'is_error' => (bool) $response->json('result.isError'),
            'text' => $text,
            'data' => json_decode($text, true),
        ];
    }

    /** @param  array<string, mixed>  $answer */
    private function byId(array $answer): array
    {
        return array_column($answer['metrics'], null, 'metric');
    }

    // ── The tool's shape ────────────────────────────────────────────────────

    public function test_the_tools_offer_one_number_or_a_list_and_stay_shaped_like_no_way_to_run_anything(): void
    {
        foreach ([[$this->adminKey, 'fh_metric'], [$this->leaderKey, 'team_metric'], [$this->leaderKey, 'my_metric'], [$this->agentKey, 'my_metric']] as [$key, $name]) {
            $tool = collect($this->rpc('tools/list', [], $key)->json('result.tools'))->firstWhere('name', $name);
            $schema = $tool['inputSchema'];

            $this->assertContains('metric', array_keys($schema['properties']), $name);
            $this->assertSame('array', $schema['properties']['metrics']['type'], $name);
            $this->assertSame(12, $schema['properties']['metrics']['maxItems'], $name);
            $this->assertSame(1, $schema['properties']['metrics']['minItems'], $name);
            $this->assertSame('string', $schema['properties']['metrics']['items']['type'], $name);
            $this->assertNotContains('metric', $schema['required'] ?? [], "{$name}: either one number or a list");
            $this->assertStringContainsString('up to 12', $tool['description'], $name);
            $this->assertStringContainsString('not_applicable', $tool['description'], "{$name}: says what compare does on a number measured now");
        }

        // FhMcpTest's fence, for every tool every role is shown, with the new argument in it.
        foreach ([$this->adminKey, $this->leaderKey, $this->agentKey] as $key) {
            foreach ($this->rpc('tools/list', [], $key)->json('result.tools') as $tool) {
                $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
                $this->assertDoesNotMatchRegularExpression('/(create|update|delete|drop|truncate|insert|exec|run|sql|shell|write|remove|send|query|command)/i', $tool['name']);

                foreach (array_keys($tool['inputSchema']['properties']) as $argument) {
                    $this->assertDoesNotMatchRegularExpression('/^(sql|query|statement|command|code|script|path|file|url)$/i', $argument, $tool['name']);
                }
            }
        }
    }

    // ── One number still answers as before ──────────────────────────────────

    public function test_one_number_is_answered_as_it_always_was(): void
    {
        $one = $this->tool('fh_metric', ['metric' => 'listings.total'], $this->adminKey);

        $this->assertFalse($one['is_error'], $one['text']);
        $this->assertSame('listings.total', $one['data']['metric']);
        $this->assertSame(10, $one['data']['value']);
        $this->assertArrayNotHasKey('metrics', $one['data'], 'The single answer is the number\'s own tile, not a list.');

        // A number that does not exist, or is not the person\'s, still fails the whole call, as it did.
        $this->assertTrue($this->tool('fh_metric', ['metric' => 'nope.nope'], $this->adminKey)['is_error']);
        $this->assertTrue($this->tool('my_metric', ['metric' => 'agents.active'], $this->agentKey)['is_error']);
    }

    // ── Several, through the batch path ─────────────────────────────────────

    public function test_several_numbers_are_a_list_with_each_ones_own_tile(): void
    {
        $ids = ['listings.total', 'deals.sold', 'inquiries.hanging.total', 'briefs.buyer', 'audit.queue'];
        $many = $this->tool('fh_metric', ['metrics' => $ids], $this->adminKey);

        $this->assertFalse($many['is_error'], $many['text']);
        $this->assertSame([5, 5], [$many['data']['asked'], $many['data']['answered']]);
        $this->assertSame($ids, array_column($many['data']['metrics'], 'metric'), 'In the order asked.');

        // Each is exactly the tile a one-number call gives.
        foreach ($many['data']['metrics'] as $tile) {
            $single = $this->tool('fh_metric', ['metric' => $tile['metric']], $this->adminKey)['data'];
            $this->assertSame($single['value'], $tile['value'], $tile['metric']);
            $this->assertSame($single['definition'], $tile['definition'], $tile['metric']);
            $this->assertSame($single['measured'], $tile['measured'], $tile['metric']);
        }

        $by = $this->byId($many['data']);
        $this->assertSame(10, $by['listings.total']['value']);
        $this->assertSame(1, $by['deals.sold']['value']);
        $this->assertSame(3, $by['inquiries.hanging.total']['value']);
        $this->assertSame(2, $by['briefs.buyer']['value'], 'a1\'s brief and the one on the admin\'s own link.');
        $this->assertSame(4, $by['audit.queue']['value']);
    }

    public function test_the_list_is_the_batch_path_and_keeps_each_number_where_a_single_ask_finds_it(): void
    {
        $range = ReportRange::resolve('2026-10-12', '2026-11-10'); // the last 30 days
        $this->tool('fh_metric', ['metrics' => ['listings.total', 'deals.sold']], $this->adminKey);

        foreach (['listings.total', 'deals.sold'] as $id) {
            $this->assertTrue(Cache::has('fhone:'.MetricRegistry::CACHE_VERSION.':value:'.sha1(json_encode([$id, $range->key(), [], false]))), $id);
        }
    }

    public function test_an_unknown_number_is_that_numbers_own_error_not_the_calls(): void
    {
        $many = $this->tool('fh_metric', ['metrics' => ['listings.total', 'no.such.number', 'deals.sold']], $this->adminKey);

        $this->assertFalse($many['is_error'], $many['text']);
        $this->assertSame([3, 2], [$many['data']['asked'], $many['data']['answered']]);
        $this->assertSame(['listings.total', 'no.such.number', 'deals.sold'], array_column($many['data']['metrics'], 'metric'));

        $bad = $this->byId($many['data'])['no.such.number'];
        $this->assertSame('unknown_metric', $bad['error']);
        $this->assertStringContainsString('catalog tool', $bad['message']);
        $this->assertArrayNotHasKey('value', $bad);
        $this->assertSame(10, $this->byId($many['data'])['listings.total']['value']);
    }

    public function test_an_agent_cannot_reach_the_companys_workings_by_putting_them_in_a_list(): void
    {
        $many = $this->tool('my_metric', ['metrics' => ['listings.total', 'agents.active', 'usage.total_users', 'leads.to_idle_agents', 'teams.total', 'deals.sold']], $this->agentKey);

        $this->assertFalse($many['is_error'], $many['text']);
        $by = $this->byId($many['data']);

        $this->assertSame(2, $many['data']['answered']);
        foreach (['agents.active', 'usage.total_users', 'leads.to_idle_agents', 'teams.total'] as $closed) {
            $this->assertSame('not_available', $by[$closed]['error'], $closed);
            $this->assertArrayNotHasKey('value', $by[$closed], $closed);
        }

        // What they may ask is theirs alone, as in a one-number call: a3's two listings.
        $this->assertSame(2, $by['listings.total']['value']);
        $this->assertSame(['agent_id' => $this->id['a3']], $by['listings.total']['filters']);
        $this->assertSame($this->tool('my_metric', ['metric' => 'deals.sold'], $this->agentKey)['data']['value'], $by['deals.sold']['value']);

        // Naming someone else changes nothing: that filter is not theirs to name.
        $named = $this->tool('my_metric', ['metrics' => ['listings.total'], 'agent_id' => $this->id['a1']], $this->agentKey);
        $this->assertSame(2, $named['data']['metrics'][0]['value']);
    }

    public function test_a_team_leader_gets_their_teams_numbers_and_not_the_companys(): void
    {
        $many = $this->tool('team_metric', ['metrics' => ['listings.total', 'teams.total', 'usage.total_users', 'deals.total']], $this->leaderKey);

        $this->assertFalse($many['is_error'], $many['text']);
        $by = $this->byId($many['data']);

        $this->assertSame(6, $by['listings.total']['value'], 'a1\'s three and a2\'s three.');
        $this->assertSame(['team_id' => $this->id['alpha']], $by['listings.total']['filters']);
        $this->assertSame('not_available', $by['teams.total']['error']);
        $this->assertSame('not_available', $by['usage.total_users']['error']);
        $this->assertSame($this->tool('team_metric', ['metric' => 'deals.total'], $this->leaderKey)['data']['value'], $by['deals.total']['value']);
    }

    public function test_a_filter_that_does_not_suit_one_number_is_its_own_error(): void
    {
        // An agent is a filter of the listing numbers, not of the team numbers.
        $many = $this->tool('fh_metric', ['metrics' => ['listings.total', 'teams.total'], 'agent_id' => $this->id['a2']], $this->adminKey);

        $this->assertFalse($many['is_error'], $many['text']);
        $by = $this->byId($many['data']);
        $this->assertSame(3, $by['listings.total']['value']);
        $this->assertSame('invalid_filter', $by['teams.total']['error']);
        $this->assertSame('filters', $by['teams.total']['field']);
    }

    public function test_compare_is_answered_for_each_number_and_says_where_it_does_not_apply(): void
    {
        $many = $this->tool('fh_metric', ['metrics' => ['deals.sold', 'listings.total', 'inquiries.hanging.total'], 'compare' => true], $this->adminKey);
        $by = $this->byId($many['data']);

        $this->assertSame('applied', $by['deals.sold']['compare_status']);
        $this->assertNotNull($by['deals.sold']['compare']);

        foreach (['listings.total', 'inquiries.hanging.total'] as $now) {
            $this->assertSame('not_applicable', $by[$now]['compare_status'], $now);
            $this->assertNull($by[$now]['compare'], $now);
            $this->assertStringContainsString('as of now', $by[$now]['compare_note'], $now);
        }

        // The same in a one-number call.
        $single = $this->tool('fh_metric', ['metric' => 'listings.total', 'compare' => true], $this->adminKey)['data'];
        $this->assertSame('not_applicable', $single['compare_status']);
        $this->assertNull($single['compare']);
        $this->assertSame('not_requested', $this->tool('fh_metric', ['metric' => 'listings.total'], $this->adminKey)['data']['compare_status']);
    }

    public function test_the_list_and_the_one_number_together_and_repeats_are_asked_once(): void
    {
        $many = $this->tool('fh_metric', ['metric' => 'listings.total', 'metrics' => ['deals.sold', 'listings.total', 'deals.sold']], $this->adminKey);

        $this->assertFalse($many['is_error'], $many['text']);
        $this->assertSame(['listings.total', 'deals.sold'], array_column($many['data']['metrics'], 'metric'));
        $this->assertSame(2, $many['data']['asked']);
    }

    public function test_a_list_longer_than_twelve_or_empty_or_missing_is_told_plainly(): void
    {
        $twelve = array_fill(0, 12, 'listings.total');
        $thirteen = [...array_map(fn (int $i): string => 'listings.total', range(1, 12)), 'deals.sold'];
        $this->assertFalse($this->tool('fh_metric', ['metrics' => $twelve], $this->adminKey)['is_error']);

        $over = $this->tool('fh_metric', ['metrics' => $thirteen], $this->adminKey);
        $this->assertTrue($over['is_error']);
        $this->assertStringContainsString('1 to 12', $over['text']);

        $empty = $this->tool('fh_metric', ['metrics' => []], $this->adminKey);
        $this->assertTrue($empty['is_error']);
        $this->assertStringContainsString('Name a number', $empty['text']);

        $none = $this->tool('fh_metric', ['compare' => true], $this->adminKey);
        $this->assertTrue($none['is_error']);
        $this->assertStringContainsString('Name a number with metric', $none['text']);

        $this->assertTrue($this->tool('fh_metric', ['metrics' => [['listings.total']]], $this->adminKey)['is_error']);
    }

    public function test_twelve_different_numbers_in_one_call(): void
    {
        $ids = ['listings.total', 'listings.live', 'listings.added', 'deals.total', 'deals.sold', 'inquiries.received', 'inquiries.hanging.total', 'inquiries.waiting.under_24h', 'leads.all', 'briefs.received', 'audit.queue', 'agents.active'];
        $many = $this->tool('fh_metric', ['metrics' => $ids], $this->adminKey);

        $this->assertFalse($many['is_error'], $many['text']);
        $this->assertSame([12, 12], [$many['data']['asked'], $many['data']['answered']]);
        $this->assertSame($ids, array_column($many['data']['metrics'], 'metric'));
    }

    public function test_a_call_with_several_numbers_changes_nothing_and_is_on_record_once(): void
    {
        $before = ['users' => DB::table('users')->count(), 'listings' => DB::table('listings')->count(), 'messages' => DB::table('messages')->count()];
        $calls = DB::table('mcp_calls')->count();

        $this->tool('fh_metric', ['metrics' => ['listings.total', 'deals.sold']], $this->adminKey);

        $this->assertSame($before, ['users' => DB::table('users')->count(), 'listings' => DB::table('listings')->count(), 'messages' => DB::table('messages')->count()]);
        $this->assertSame($calls + 1, DB::table('mcp_calls')->count());
        $this->assertSame('ok', DB::table('mcp_calls')->orderByDesc('id')->value('outcome'));
    }
}
