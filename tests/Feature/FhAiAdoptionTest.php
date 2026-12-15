<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * fh_ai_adoption: who has connected Claude, by team (the default), office or role, or one team's members. Claude only:
 * Claude Code and ChatGPT connections and their calls are not counted. Admins only, behind the "Leads and inquiries"
 * switch. A person counts once however many connections they made; people who left are not counted; a team's list
 * includes the members who never connected.
 *
 * The scenario's teams: Alpha (a1 leader, a2), Bravo (a3), Charlie (a2 again, credited to Alpha, the lower id).
 */
class FhAiAdoptionTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');
        Carbon::setTestNow(Carbon::parse('2026-12-15 14:00', 'Asia/Manila')->utc());
        config(['fhmcp.rate_limit' => 100000]);
        $this->createExecutiveReportTables();

        foreach (['2026_11_24_000001_create_mcp_keys_and_calls_tables.php', '2026_11_24_000002_add_who_to_mcp_keys_table.php', '2026_11_24_000003_let_mcp_keys_be_permanent.php', '2026_11_24_000004_create_mcp_oauth_tables.php'] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        $this->id = $this->seedExecutiveScenario();
        $this->id['u2'] = (int) DB::table('agents')->where('id', $this->id['a2'])->value('user_id');
        $this->id['u4'] = (int) DB::table('agents')->where('id', $this->id['a4'])->value('user_id');
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->adminKey = McpKeys::issue(User::query()->findOrFail($this->id['admin']), 'test')['key'];
        Setting::set(Capability::Records->key(), 'admins');

        DB::table('users')->where('id', $this->id['u1'])->update(['name' => 'Maria Santos']);
        DB::table('users')->where('id', $this->id['u2'])->update(['name' => 'Jose Cruz']);
        DB::table('users')->where('id', $this->id['u3'])->update(['name' => 'Ana Reyes']);

        // Maria (Alpha, leader): two Claude connections, one ended by a newer one; asked twice this month.
        $maria = $this->connection($this->id['u1'], 'claude', 'team_leader');
        $this->connection($this->id['u1'], 'claude', 'team_leader', revoked: true);
        $this->asked($maria, $this->id['u1'], '2026-12-14 10:00');
        $this->asked($maria, $this->id['u1'], '2026-12-10 10:00');
        // Jose (Alpha): connected once, ended it, never asked.
        $this->connection($this->id['u2'], 'claude', 'agent', revoked: true);
        // Ana (Bravo): Claude, still connected, asked 40 days ago (outside the default 30, inside 90). Her ChatGPT asked
        // yesterday, which is not Claude and does not count.
        $ana = $this->connection($this->id['u3'], 'claude', 'agent');
        $this->asked($ana, $this->id['u3'], '2026-11-05 10:00');
        $anaGpt = $this->connection($this->id['u3'], 'chatgpt', 'agent');
        $this->asked($anaGpt, $this->id['u3'], '2026-12-14 10:00');
        // The Boss: no agent row, so no team; Claude; asked once.
        $boss = $this->connection($this->id['admin'], 'claude', 'admin');
        $this->asked($boss, $this->id['admin'], '2026-12-15 09:00');
        // u4 (no team) has only Claude Code: not counted anywhere.
        $code = $this->connection($this->id['u4'], 'claude-code', 'admin');
        $this->asked($code, $this->id['u4'], '2026-12-14 10:00');
        // u6 has left Filipino Homes: connected and asked, never counted.
        DB::table('agents')->where('id', $this->id['a6'])->update(['status' => 'resigned']);
        $gone = $this->connection($this->id['u6'], 'claude', 'agent');
        $this->asked($gone, $this->id['u6'], '2026-12-14 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function connection(int $userId, string $client, string $role, bool $revoked = false): int
    {
        return DB::table('mcp_connections')->insertGetId([
            'user_id' => $userId, 'client_id' => $client, 'client_kind' => $client === 'claude-code' ? 'loopback' : 'hosted', 'role' => $role,
            'resource' => 'https://api.example.test/mcp/filipinohomes', 'scope' => 'fh:read',
            'expires_at' => Carbon::now()->addDays(50), 'revoked_at' => $revoked ? Carbon::now()->subDay() : null, 'revoked_reason' => $revoked ? 'replaced' : null,
            'created_at' => Carbon::now()->subDays(20), 'updated_at' => Carbon::now(),
        ]);
    }

    private function asked(int $connectionId, int $userId, string $manila): void
    {
        DB::table('mcp_calls')->insert([
            'mcp_connection_id' => $connectionId, 'user_id' => $userId, 'role' => 'agent', 'tool' => 'my_metric', 'outcome' => 'ok',
            'duration_ms' => 10, 'bytes' => 10, 'created_at' => Carbon::parse($manila, 'Asia/Manila')->utc(),
        ]);
    }

    private function rpc(string $method, array $params, string $key): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp/filipinohomes', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
            'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18', 'Authorization' => 'Bearer '.$key,
        ]);
    }

    /** @return array<string, mixed> */
    private function ask(array $arguments = [], ?string $key = null): array
    {
        $response = $this->rpc('tools/call', ['name' => 'fh_ai_adoption', 'arguments' => (object) $arguments], $key ?? $this->adminKey)->assertOk();
        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return json_decode((string) $response->json('result.content.0.text'), true);
    }

    public function test_by_team_each_person_counts_once_and_people_who_left_are_not_counted(): void
    {
        $answer = $this->ask();

        $this->assertSame('team', $answer['grouped_by']);
        $rows = collect($answer['rows'])->keyBy('name');
        $this->assertSame(['Alpha', 'Bravo', 'No team'], $rows->keys()->sort()->values()->all());
        $this->assertSame(
            ['team_id' => $this->id['alpha'], 'name' => 'Alpha', 'signed_in' => 2, 'still_connected' => 1, 'used_it' => 1, 'questions' => 2],
            $rows['Alpha'],
            'Maria counts once for her two connections; Jose signed in but is no longer connected',
        );
        $this->assertSame(['signed_in' => 1, 'still_connected' => 1, 'used_it' => 0, 'questions' => 0], array_slice($rows['Bravo'], 2), 'Claude asked 40 days ago (outside 30 days); her ChatGPT is not counted');
        $this->assertSame(0, $rows['No team']['team_id']);
        $this->assertSame(['signed_in' => 1, 'still_connected' => 1, 'used_it' => 1, 'questions' => 1], array_slice($rows['No team'], 2), 'the admin, with no agent row; u4\'s Claude Code is not counted');
        $this->assertSame(['signed_in' => 4, 'still_connected' => 3, 'used_it' => 2, 'questions' => 3], $answer['total']);
        $this->assertSame('Alpha', $answer['rows'][0]['name'], 'most signed in first');
        $this->assertStringNotContainsString('@', json_encode($answer), 'no contact details');
    }

    public function test_the_window_and_the_other_groupings(): void
    {
        $this->assertSame(['signed_in' => 4, 'still_connected' => 3, 'used_it' => 3, 'questions' => 4], $this->ask(['days' => 90])['total'], 'Ana\'s Claude asked within 90 days');

        $byApp = $this->rpc('tools/call', ['name' => 'fh_ai_adoption', 'arguments' => ['group_by' => 'app']], $this->adminKey);
        $this->assertTrue((bool) $byApp->json('result.isError'), 'Claude only: there is no grouping by app');

        $roles = collect($this->ask(['group_by' => 'role'])['rows'])->keyBy('name');
        $this->assertArrayNotHasKey('team_id', $roles['Admin']);
        $this->assertSame(['Admin' => 1, 'Agent' => 2, 'Team leader' => 1], $roles->map(fn ($r) => $r['signed_in'])->sortKeys()->all());

        $offices = collect($this->ask(['group_by' => 'office'])['rows'])->pluck('signed_in')->sum();
        $this->assertSame(4, $offices);
    }

    public function test_one_team_lists_every_member_those_who_never_connected_included(): void
    {
        [$a7] = $this->makeAgent(['region' => 'cebu'], ['name' => 'Never Connected']);
        DB::table('team_agents')->insert(['team_id' => $this->id['alpha'], 'agent_id' => $a7, 'is_leader' => false, 'status' => 'active']);

        $answer = $this->ask(['team_id' => $this->id['alpha']]);

        $this->assertSame(['team_id' => $this->id['alpha'], 'name' => 'Alpha'], $answer['team']);
        $this->assertSame(['members' => 3, 'signed_in' => 2, 'still_connected' => 1, 'used_it' => 1, 'never_connected' => 1], $answer['summary']);
        $this->assertSame(['Maria Santos', 'Jose Cruz', 'Never Connected'], array_column($answer['members'], 'name'), 'most active first');
        $this->assertTrue($answer['members'][0]['is_leader']);
        $this->assertSame('2026-12-14 10:00', $answer['members'][0]['last_asked']);
        $this->assertArrayNotHasKey('apps', $answer['members'][0]);
        $this->assertFalse($answer['members'][2]['signed_in']);

        $noTeam = $this->ask(['team_id' => 0]);
        $this->assertSame(['The Boss'], array_column($noTeam['members'], 'name'), 'u4 connected only Claude Code');
        $this->assertNull($noTeam['summary']['members']);

        $missing = $this->rpc('tools/call', ['name' => 'fh_ai_adoption', 'arguments' => ['team_id' => 999999]], $this->adminKey);
        $this->assertTrue((bool) $missing->json('result.isError'));
        $this->assertStringContainsString('no team with that id', (string) $missing->json('result.content.0.text'));
    }

    public function test_it_is_for_admins_and_only_while_the_switch_is_on(): void
    {
        $leaderKey = McpKeys::issue(User::query()->findOrFail($this->id['u1']), 'test')['key'];
        $names = fn (string $key): array => collect($this->rpc('tools/list', [], $key)->json('result.tools'))->pluck('name')->all();

        $this->assertContains('fh_ai_adoption', $names($this->adminKey));
        $this->assertNotContains('fh_ai_adoption', $names($leaderKey));
        $refused = $this->rpc('tools/call', ['name' => 'fh_ai_adoption', 'arguments' => (object) []], $leaderKey);
        $this->assertTrue((bool) $refused->json('result.isError') || $refused->json('error') !== null, 'a team leader cannot call it by name');

        Setting::set(Capability::Records->key(), 'off');
        Cache::flush();
        $this->assertNotContains('fh_ai_adoption', $names($this->adminKey));
    }
}
