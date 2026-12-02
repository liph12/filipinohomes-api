<?php

namespace Tests\Feature;

use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpRowLinks;
use App\Mcp\Support\McpUrl;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * The rows behind a number say where to open them, and carry no picture addresses (McpRowLinks). The numbers
 * themselves are FhMcpTest's; this is what a row looks like to the AI.
 */
class McpRowLinksTest extends TestCase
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

        $this->id = $this->seedExecutiveScenario();
        // a1 leads a team in the shared fixture; these tests want a plain agent, a3.
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        config(['fhmcp.consent_url' => 'https://example.test/connect/claude']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function records(int $userId, string $tool, string $metric): array
    {
        $key = McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
        $this->app['auth']->forgetGuards();

        /** @var TestResponse $response */
        $response = $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) ['metric' => $metric, 'per_page' => 25]]], [
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-06-18',
            'Authorization' => 'Bearer '.$key,
        ]);

        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return json_decode((string) $response->json('result.content.0.text'), true);
    }

    public function test_a_listing_row_says_where_to_open_it_for_an_admin_and_has_no_picture_address(): void
    {
        DB::table('listings')->where('code', '!=', '')->update(['featured_photo' => '["https://cdn.example.test/p.jpg"]']);

        $answer = $this->records($this->id['admin'], 'fh_metric_records', 'listings.total');

        $this->assertNotEmpty($answer['rows']);

        foreach ($answer['rows'] as $row) {
            $this->assertSame('https://example.test/'.$row['listing']['slug'], $row['link']);
            $this->assertSame($row['link'], $row['listing']['link']);
            $this->assertSame('https://example.test/admin/agents/'.$row['agent']['id'], $row['agent']['link']);
            $this->assertArrayNotHasKey('photo', $row['listing']);
            $this->assertArrayNotHasKey('avatar', $row['agent']);
        }

        $this->assertStringNotContainsString('cdn.example.test', json_encode($answer));
    }

    public function test_an_agent_is_given_the_public_profile_and_a_team_leader_the_page_for_their_members(): void
    {
        $agent = $this->records($this->id['u3'], 'my_metric_records', 'listings.total');

        $this->assertNotEmpty($agent['rows']);
        $this->assertStringStartsWith('https://example.test/agents/', $agent['rows'][0]['agent']['link']);

        // u1 leads Alpha: asked for as a team leader, a member's row opens the leader's page for that member.
        $leader = $this->records($this->id['u1'], 'team_metric_records', 'listings.total');

        $this->assertNotEmpty($leader['rows']);

        foreach ($leader['rows'] as $row) {
            $this->assertSame('https://example.test/agent/agents/'.$row['agent']['id'], $row['agent']['link']);
        }
    }

    public function test_an_inquiry_row_opens_its_thread_and_a_client_has_no_link_and_no_picture(): void
    {
        $answer = $this->records($this->id['admin'], 'fh_metric_records', 'inquiries.received');

        $this->assertNotEmpty($answer['rows']);

        foreach ($answer['rows'] as $row) {
            $this->assertSame('https://example.test/inbox/'.$row['listing']['slug'].'-'.$row['chat']['chat_id'], $row['link']);
            $this->assertArrayNotHasKey('link', $row['client']);
            $this->assertArrayNotHasKey('avatar', $row['client']);
        }
    }

    public function test_the_decorator_leaves_what_it_does_not_know_alone(): void
    {
        $result = ['entity' => 'user', 'rows' => [['person' => ['id' => 5, 'name' => 'A Client', 'avatar' => 'https://cdn.example.test/a.png']]], 'meta' => ['total' => 1]];

        $this->assertSame(
            ['entity' => 'user', 'rows' => [['person' => ['id' => 5, 'name' => 'A Client']]], 'meta' => ['total' => 1]],
            McpRowLinks::decorate($result, McpRole::Admin),
        );

        // No rows, no slug, no id: nothing to link, nothing breaks.
        $this->assertSame(['entity' => 'listing', 'rows' => [['listing' => ['id' => 1, 'slug' => '']]]], McpRowLinks::decorate(['entity' => 'listing', 'rows' => [['listing' => ['id' => 1, 'slug' => '']]]], McpRole::Admin));
        $this->assertSame(['entity' => 'listing'], McpRowLinks::decorate(['entity' => 'listing'], McpRole::Admin));
    }

    public function test_the_owner_link_opens_claudes_workspace_page_with_the_server_filled_in(): void
    {
        config(['fhmcp.public_url' => 'https://api.example.test']);

        $link = McpUrl::ownerLink();

        $this->assertStringStartsWith('https://claude.ai/admin-settings/connectors?modal=add-custom-connector&', $link);
        $this->assertStringContainsString('connectorName=Filipino%20Homes', $link);
        $this->assertStringContainsString('connectorUrl='.rawurlencode('https://api.example.test/mcp/filipinohomes'), $link);
        $this->assertSame('https://example.test/admin/agents/9', McpLinks::agentPage(McpRole::Admin, 9));
    }
}
