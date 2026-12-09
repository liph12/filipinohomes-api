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
use Tests\Concerns\AssertsRecordLinks;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * The rows behind a number say where to open them, and carry no picture addresses (McpRowLinks). The numbers
 * themselves are FhMcpTest's; this is what a row looks like to the AI.
 */
class McpRowLinksTest extends TestCase
{
    use AssertsRecordLinks;
    use CreatesExecutiveReportTables;
    use CreatesListingDraftTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    /** @var array<string, int> */
    private array $id = [];

    /** @var array<int, string> the key each person asks with, by user id */
    private array $keys = [];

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
        return json_decode($this->ask($userId, $tool, ['metric' => $metric, 'per_page' => 25]), true);
    }

    /** One tool call as this person, as the text Claude is given. */
    private function ask(int $userId, string $tool, array $arguments): string
    {
        // One key for each person, however many times they ask (a person may hold only a few).
        $key = $this->keys[$userId] ??= McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
        $this->app['auth']->forgetGuards();

        /** @var TestResponse $response */
        $response = $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]], [
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2025-06-18',
            'Authorization' => 'Bearer '.$key,
        ]);

        $this->assertFalse((bool) $response->json('result.isError'), (string) $response->json('result.content.0.text'));

        return (string) $response->json('result.content.0.text');
    }

    public function test_a_listing_row_says_where_to_open_it_for_an_admin_and_has_no_picture_address(): void
    {
        DB::table('listings')->where('code', '!=', '')->update(['featured_photo' => '["https://cdn.example.test/p.jpg"]']);

        $answer = $this->records($this->id['admin'], 'fh_metric_records', 'listings.total');

        $this->assertNotEmpty($answer['rows']);

        foreach ($answer['rows'] as $row) {
            // Its public page while the website lists it; the admin's read view of it, by its id, when it does not.
            $this->assertSame(
                $row['listing']['on_the_website']
                    ? 'https://example.test/'.$row['listing']['slug']
                    : 'https://example.test/admin/listing-audit-queue?listing='.$row['listing']['id'],
                $row['link'],
            );
            $this->assertSame('link', array_key_first($row), 'the link is the first thing on a row');
            $this->assertSame($row['link'], $row['listing']['link']);
            $this->assertSame('https://example.test/admin/agents/'.$row['agent']['id'], $row['agent']['link']);
            $this->assertArrayNotHasKey('photo', $row['listing']);
            $this->assertArrayNotHasKey('avatar', $row['agent']);
        }

        // The private listing is one of them, and so every row had a link.
        $private = collect($answer['rows'])->firstWhere('listing.id', $this->id['L10']);
        $this->assertFalse($private['listing']['on_the_website']);
        $this->assertSame('https://example.test/admin/listing-audit-queue?listing='.$this->id['L10'], $private['link']);
        $this->assertNotContains(null, array_column($answer['rows'], 'link'));

        $this->assertStringNotContainsString('cdn.example.test', json_encode($answer));
    }

    public function test_a_public_listing_of_an_agent_who_is_not_active_or_was_deleted_is_not_on_the_website(): void
    {
        // The one rule (RecordLinks::onWebsite): public, and its agent active and not deleted.
        DB::table('agents')->where('id', $this->id['a3'])->update(['status' => 'inactive']);
        DB::table('agents')->where('id', $this->id['a4'])->update(['deleted_at' => now()]);

        $rows = collect($this->records($this->id['admin'], 'fh_metric_records', 'listings.total')['rows'])->keyBy('listing.id');

        foreach (['L4'] as $listing) {
            $this->assertFalse($rows[$this->id[$listing]]['listing']['on_the_website'], $listing);
            $this->assertSame('https://example.test/admin/listing-audit-queue?listing='.$this->id[$listing], $rows[$this->id[$listing]]['link'], $listing);
        }
        // a4's profile was removed: someone who has left FH, whose listings are in no number or list at all (LeftCompany).
        $this->assertFalse($rows->has($this->id['L6']), 'a removed agent\'s listing is not listed');

        $this->assertTrue($rows[$this->id['L1']]['listing']['on_the_website']);
    }

    public function test_the_listings_of_an_agent_in_a_town_come_with_a_link_on_every_row(): void
    {
        // "What are the listings of this agent in this town": the whole list, narrowed by agent_id and city_id.
        $rows = json_decode($this->ask($this->id['admin'], 'fh_metric_records', ['metric' => 'listings.total', 'agent_id' => $this->id['a2'], 'city_id' => 10, 'per_page' => 25]), true)['rows'];

        // a2's two listings in city 10: one flagged and public, one private.
        $this->assertEqualsCanonicalizing([$this->id['L8'], $this->id['L10']], array_column(array_column($rows, 'listing'), 'id'));

        foreach ($rows as $row) {
            $this->assertSame($this->id['a2'], $row['agent']['id']);
            $this->assertNotNull($row['link']);
            $this->assertStringStartsWith('https://example.test/', $row['link']);
        }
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

        // Asked for as their own work, the same person is answered as an agent: their own public profile.
        $own = $this->records($this->id['u1'], 'my_metric_records', 'listings.total');

        $this->assertNotEmpty($own['rows']);

        foreach ($own['rows'] as $row) {
            $this->assertSame($this->id['a1'], $row['agent']['id']);
            $this->assertStringStartsWith('https://example.test/agents/', $row['agent']['link']);
        }
    }

    public function test_a_listing_that_is_not_on_the_website_opens_the_owners_edit_form_and_a_leaders_audit_view_for_a_members(): void
    {
        // An agent's own private listing: no public page, so the form that is theirs.
        DB::table('listings')->where('id', $this->id['L4'])->update(['visibility' => 'private']);

        $agent = collect($this->records($this->id['u3'], 'my_metric_records', 'listings.total')['rows'])->keyBy('listing.id');

        $this->assertSame('https://example.test/agent/create-listing?edit='.$this->id['L4'], $agent[$this->id['L4']]['link']);
        $this->assertSame('https://example.test/'.$agent[$this->id['L5']]['listing']['slug'], $agent[$this->id['L5']]['link'], 'their public one keeps its public page');

        // A team leader: a member's private listing in the team's audit view, their own in their edit form.
        DB::table('listings')->where('id', $this->id['L9'])->update(['visibility' => 'private']);

        $team = collect($this->records($this->id['u1'], 'team_metric_records', 'listings.total')['rows'])->keyBy('listing.id');

        $this->assertSame($this->id['a2'], $team[$this->id['L10']]['agent']['id']);
        $this->assertSame('https://example.test/agent/listing-audit-queue?listing='.$this->id['L10'], $team[$this->id['L10']]['link']);
        $this->assertSame('https://example.test/agent/create-listing?edit='.$this->id['L9'], $team[$this->id['L9']]['link']);
        $this->assertSame('https://example.test/'.$team[$this->id['L1']]['listing']['slug'], $team[$this->id['L1']]['link']);

        foreach ($team as $row) {
            $this->assertNotNull($row['link'], 'every listing of the team has a page for its leader');
        }
    }

    public function test_an_inquiry_row_opens_its_thread_and_a_client_has_no_link_and_no_picture(): void
    {
        $answer = $this->records($this->id['admin'], 'fh_metric_records', 'inquiries.received');

        $this->assertNotEmpty($answer['rows']);

        foreach ($answer['rows'] as $row) {
            $this->assertSame('https://example.test/inbox/'.$row['listing']['slug'].'-'.$row['chat']['chat_id'], $row['link']);
            $this->assertSame('https://example.test/'.$row['listing']['slug'], $row['listing']['link'], 'the listing it is about keeps its own link');
            $this->assertArrayNotHasKey('link', $row['client']);
            $this->assertArrayNotHasKey('avatar', $row['client']);
        }
    }

    public function test_a_lead_row_opens_its_thread_or_its_brief_and_a_form_registration_has_no_page(): void
    {
        $rows = collect($this->records($this->id['admin'], 'fh_metric_records', 'leads.all')['rows']);

        $this->assertGreaterThanOrEqual(4, $rows->pluck('source')->unique()->count(), 'every kind of lead is there');

        foreach ($rows as $row) {
            $this->assertArrayHasKey('link', $row);

            if ($row['chat'] !== null) {
                // A listing inquiry or a message to the agent: the thread, by the chat's id.
                $this->assertSame('https://example.test/inbox/chat-'.$row['chat']['chat_id'], $row['link']);
            } elseif (isset($row['brief'])) {
                $this->assertSame('https://example.test/admin/buyers-link?view='.$row['brief']['kind'].'s&brief='.$row['brief']['id'], $row['link']);
            } else {
                $this->assertNull($row['link'], 'a registration on a Buyer Form has no page of its own');
            }
        }

        $this->assertNotEmpty($rows->filter(fn (array $row): bool => isset($row['brief'])));
        $this->assertNotEmpty($rows->filter(fn (array $row): bool => $row['link'] === null));

        // An agent's own brief opens on their own Buyers & Sellers page.
        $own = collect($this->records($this->id['u1'], 'my_metric_records', 'briefs.received')['rows']);

        $this->assertCount(1, $own);
        $this->assertSame('https://example.test/agent/buyers-link?view=buyers&brief='.$own[0]['brief']['id'], $own[0]['link']);

        // A team leader has no page for a member's brief (the page opens nothing for a lead that is not their own).
        DB::table('client_briefs')->where('id', $own[0]['brief']['id'])->update(['agent_id' => $this->id['a2']]);
        $member = collect($this->records($this->id['u1'], 'team_metric_records', 'briefs.received')['rows']);

        $this->assertCount(1, $member);
        $this->assertNull($member[0]['link']);
    }

    public function test_an_agent_row_and_a_team_row_open_where_the_admin_sees_them(): void
    {
        $agents = $this->records($this->id['admin'], 'fh_metric_records', 'agents.headcount');

        $this->assertNotEmpty($agents['rows']);

        foreach ($agents['rows'] as $row) {
            $this->assertSame('https://example.test/admin/agents/'.$row['agent']['id'], $row['link']);
        }

        $teams = $this->records($this->id['admin'], 'fh_metric_records', 'teams.total');

        $this->assertNotEmpty($teams['rows']);

        foreach ($teams['rows'] as $row) {
            // A team has no page of its own: the Agents page, narrowed to it.
            $this->assertSame('https://example.test/admin/agents-teams/agents?team_id='.$row['team']['id'].'&team_name='.rawurlencode($row['team']['name']), $row['link']);
        }
    }

    public function test_a_row_with_no_page_says_so_with_a_null_link_and_what_is_not_a_row_is_left_alone(): void
    {
        // A person (a client) has no page: the row says so, and loses only its picture.
        $result = ['entity' => 'user', 'rows' => [['person' => ['id' => 5, 'name' => 'A Client', 'avatar' => 'https://cdn.example.test/a.png']]], 'meta' => ['total' => 1]];

        $this->assertSame(
            ['entity' => 'user', 'rows' => [['link' => null, 'person' => ['id' => 5, 'name' => 'A Client']]], 'meta' => ['total' => 1]],
            McpRowLinks::decorate($result, McpRole::Admin),
        );

        // A listing with no page address on record: an admin still has the read view of it, by its id; an agent who does not own it has nothing.
        $listing = ['entity' => 'listing', 'rows' => [['listing' => ['id' => 1, 'slug' => '']]]];

        $this->assertSame(
            ['entity' => 'listing', 'rows' => [['link' => 'https://example.test/admin/listing-audit-queue?listing=1', 'listing' => ['id' => 1, 'slug' => '', 'link' => 'https://example.test/admin/listing-audit-queue?listing=1']]]],
            McpRowLinks::decorate($listing, McpRole::Admin),
        );
        $this->assertSame(
            ['entity' => 'listing', 'rows' => [['link' => null, 'listing' => ['id' => 1, 'slug' => '', 'link' => null]]]],
            McpRowLinks::decorate($listing, McpRole::Agent, 9),
        );

        // No rows: nothing to link, nothing breaks.
        $this->assertSame(['entity' => 'listing'], McpRowLinks::decorate(['entity' => 'listing'], McpRole::Admin));
    }

    // ── Every list, every role ──────────────────────────────────────────────

    public function test_every_row_behind_a_number_says_where_it_opens_for_each_role_however_the_page_address_reads(): void
    {
        // [who asks, the tool, the numbers whose records are listed]. A person (a client) has no page, so a list of them may link nothing.
        $asks = [
            'an admin' => [$this->id['admin'], 'fh_metric_records', ['listings.total', 'listings.live', 'deals.total', 'inquiries.received', 'leads.all', 'agents.headcount', 'teams.total', 'usage.new_clients']],
            'a team leader, of the team' => [$this->id['u1'], 'team_metric_records', ['listings.total', 'deals.total', 'inquiries.received', 'leads.all', 'agents.headcount']],
            'a team leader, of their own work' => [$this->id['u1'], 'my_metric_records', ['listings.total', 'inquiries.received', 'leads.all']],
            'an agent' => [$this->id['u3'], 'my_metric_records', ['listings.total', 'deals.total', 'inquiries.received', 'leads.all']],
        ];

        foreach (['as it stands', 'with page addresses the lock would break'] as $pass => $state) {
            if ($pass === 1) {
                $this->breakEveryListingAddress();
                Cache::flush();
            }

            foreach ($asks as $who => [$userId, $tool, $metrics]) {
                foreach ($metrics as $metric) {
                    $answer = $this->records($userId, $tool, $metric);

                    $this->assertEveryRowIsLinked($answer['rows'], "{$who}: {$tool} {$metric}, {$state}", $answer['entity'] !== 'user');
                }
            }
        }

        // With every page address broken, a listing still opens for the admin, by its id.
        foreach ($this->records($this->id['admin'], 'fh_metric_records', 'listings.total')['rows'] as $row) {
            $this->assertSame('https://example.test/admin/listing-audit-queue?listing='.$row['listing']['id'], $row['link']);
        }

        // And an inquiry on its thread, by the chat's number alone.
        foreach ($this->records($this->id['admin'], 'fh_metric_records', 'inquiries.received')['rows'] as $row) {
            $this->assertSame('https://example.test/inbox/chat-'.$row['chat']['chat_id'], $row['link']);
        }
    }

    public function test_a_split_by_agent_or_by_team_links_each_row_and_a_split_by_place_is_left_as_it_was(): void
    {
        $by = fn (int $userId, string $tool, string $metric, string $split): array => json_decode($this->ask($userId, $tool, ['metric' => $metric, 'by' => $split]), true);

        // An admin: each agent on their page in the admin, each team on the Agents page narrowed to it.
        $agents = $by($this->id['admin'], 'fh_metric_breakdown', 'listings.total', 'agent');
        $this->assertEveryRowIsLinked($agents['rows'], 'fh_metric_breakdown by agent');

        foreach ($agents['rows'] as $row) {
            $this->assertSame('https://example.test/admin/agents/'.$row['key'], $row['link']);
            $this->assertSame(['agent_id' => $row['key']], $row['filters'], 'the row is otherwise as the report gives it');
        }

        $teams = $by($this->id['admin'], 'fh_metric_breakdown', 'listings.total', 'team');
        $this->assertEveryRowIsLinked($teams['rows'], 'fh_metric_breakdown by team');

        foreach ($teams['rows'] as $row) {
            $this->assertSame('https://example.test/admin/agents-teams/agents?team_id='.$row['key'].'&team_name='.rawurlencode($row['label']), $row['link']);
        }

        // What has no team is gathered in a row of its own, which opens nothing.
        $this->assertNotNull($teams['none']);
        $this->assertArrayNotHasKey('link', $teams['none']);

        // A team leader: each member on the leader's page for them.
        $members = $by($this->id['u1'], 'team_metric_breakdown', 'listings.total', 'agent');
        $this->assertEveryRowIsLinked($members['rows'], 'team_metric_breakdown by agent');

        foreach ($members['rows'] as $row) {
            $this->assertSame('https://example.test/agent/agents/'.$row['key'], $row['link']);
        }

        // A place is a group, not a record: no link is made up for it.
        foreach ($by($this->id['admin'], 'fh_metric_breakdown', 'listings.total', 'city')['rows'] as $row) {
            $this->assertArrayNotHasKey('link', $row);
        }
    }

    public function test_a_full_page_of_long_titled_rows_with_their_links_stays_under_the_size_an_answer_may_be(): void
    {
        // The longest a title and a page address can be (255 characters each), on a full page of 25 rows: the links must not
        // push an answer that fitted before over the size the server refuses to send.
        $ids = [];

        for ($n = 1; $n <= 25; $n++) {
            $ids[] = $id = $this->makeListing($this->id['a6'], ['name' => mb_substr(str_repeat("Spacious Corner Lot With Sea View Number {$n} ", 7), 0, 255), 'city' => 10]);
            DB::table('listings')->where('id', $id)->update(['slug' => substr(str_repeat("spacious-corner-lot-with-sea-view-number-{$n}-", 7), 0, 250).'-'.$id]);
        }

        $max = (int) config('fhmcp.max_result_bytes');
        $this->assertSame(60000, $max);
        $this->assertSame(25, (int) config('fhmcp.max_per_page'));

        foreach (['listings.total' => ['agent_id' => $this->id['a6']], 'listings.live' => ['agent_id' => $this->id['a6']]] as $metric => $filter) {
            $text = $this->ask($this->id['admin'], 'fh_metric_records', ['metric' => $metric, 'per_page' => 25] + $filter);
            $answer = json_decode($text, true);

            $this->assertCount(25, $answer['rows'], $metric);
            $this->assertEqualsCanonicalizing($ids, array_column(array_column($answer['rows'], 'listing'), 'id'));
            $this->assertLessThan($max, strlen($text), "{$metric}: 25 long rows with links are ".strlen($text).' bytes');

            foreach ($answer['rows'] as $row) {
                $this->assertSame(255, mb_strlen($row['listing']['name']));
                $this->assertSame('https://example.test/'.$row['listing']['slug'], $row['link']);
            }
        }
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
