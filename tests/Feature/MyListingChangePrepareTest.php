<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Listing;
use App\Models\McpPendingAction;
use App\Models\Property;
use App\Models\User;
use App\Services\ExpoPushService;
use App\Services\Listing\ListingFeedSwitch;
use App\Services\Listing\ListingPriceRules;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesListingChangeFixtures;
use Tests\TestCase;

/**
 * my_listing_change_prepare and the listing_change kind behind it: Claude prepares one change to one of an agent's own
 * listings (its status, its visibility or its price) and the agent confirms it on the website, where the website's own
 * service makes it. Through the real MCP endpoint for the tool and the website's own endpoints for the person.
 *
 * Maria Santos is an agent with a public sale listing (Verified), a public rental, a private lot and a sold townhouse;
 * Lito Cruz leads a team and has a listing of his own; Pedro Reyes is another agent; the boss is an admin.
 */
class MyListingChangePrepareTest extends TestCase
{
    use CreatesListingChangeFixtures;

    private const ENDPOINT = '/mcp/filipinohomes';

    private const SITE = 'https://example.test';

    private const TOOL = 'my_listing_change_prepare';

    /** @var array<string, int> */
    private array $id = [];

    /** @var array<string, string> */
    private array $key = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        config(['fhmcp.consent_url' => self::SITE.'/connect/claude']);
        $this->createListingChangeFixtures();
        ListingFeedSwitch::flush();
        ListingPriceRules::flush();

        foreach ([
            '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
            '2026_11_24_000002_add_who_to_mcp_keys_table.php',
            '2026_11_24_000003_let_mcp_keys_be_permanent.php',
            '2026_12_03_000001_create_mcp_pending_actions_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        [$this->id['maria'], $this->id['maria_user']] = $this->makeAgent(['first_name' => 'Maria', 'last_name' => 'Santos'], ['name' => 'Maria Santos']);
        [$this->id['lito'], $this->id['lito_user']] = $this->makeAgent(['first_name' => 'Lito', 'last_name' => 'Cruz'], ['name' => 'Lito Cruz']);
        [$this->id['pedro'], $this->id['pedro_user']] = $this->makeAgent(['first_name' => 'Pedro', 'last_name' => 'Reyes'], ['name' => 'Pedro Reyes']);
        $this->id['boss'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
        $this->makeTeam('Alpha', [$this->id['lito'], $this->id['maria']], $this->id['lito']);

        $this->id['house'] = $this->makeListing($this->id['maria'], ['name' => 'Lahug Townhouse', 'price' => 5_000_000]);
        $this->id['rental'] = $this->makeListing($this->id['maria'], ['name' => 'Mabolo Studio', 'category' => 2, 'price' => 25_000]);
        $this->id['lot'] = $this->makeListing($this->id['maria'], ['name' => 'Banilad Lot', 'visibility' => 'private', 'subtype' => 31, 'lot' => 500, 'price' => 3_000_000]);
        $this->id['sold'] = $this->makeListing($this->id['maria'], ['name' => 'Talamban Condo', 'status' => 'sold', 'deal' => '2026-11-01', 'price' => 2_000_000]);
        $this->id['leader'] = $this->makeListing($this->id['lito'], ['name' => 'Leader Condo', 'price' => 4_000_000]);
        $this->id['pedros'] = $this->makeListing($this->id['pedro'], ['name' => 'Pedro Bungalow', 'price' => 6_000_000]);
        DB::table('listings')->where('id', $this->id['house'])->update(['verification_status' => 'verified']);

        foreach (['boss' => 'boss', 'maria' => 'maria_user', 'lito' => 'lito_user', 'pedro' => 'pedro_user'] as $who => $user) {
            $this->key[$who] = McpKeys::issue(User::query()->findOrFail($this->id[$user]), 'test')['key'];
        }

        CapabilitySwitch::set(Capability::Actions, 'on');
        CapabilitySwitch::set(Capability::Records, 'on');
        // An agent who confirms their own listing is never pushed: they know.
        $this->mock(ExpoPushService::class)->shouldNotReceive('notify');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ListingFeedSwitch::flush();
        ListingPriceRules::flush();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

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
    private function tool(array $arguments, string $who = 'maria'): array
    {
        $response = $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) $arguments], $this->key[$who]);
        $text = (string) $response->json('result.content.0.text');

        return ['rpc_error' => $response->json('error.message'), 'is_error' => (bool) $response->json('result.isError'), 'text' => $text, 'data' => json_decode($text, true)];
    }

    /** @return list<array<string, mixed>> */
    private function toolsListedFor(string $who): array
    {
        return $this->rpc('tools/list', [], $this->key[$who])->json('result.tools');
    }

    private function listed(string $who): bool
    {
        return in_array(self::TOOL, array_column($this->toolsListedFor($who), 'name'), true);
    }

    /** Claude prepares the change (as Maria unless said) and the row it saved comes back. */
    private function prepared(array $arguments, string $who = 'maria'): McpPendingAction
    {
        $answer = $this->tool($arguments, $who);
        $this->assertFalse($answer['is_error'], $answer['text']);

        preg_match('/id=([A-Za-z0-9]{32})/', $answer['data']['open_this_link_to_confirm'], $m);

        return McpPendingAction::query()->where('public_id', $m[1])->firstOrFail();
    }

    /** @return array<string, mixed> what the confirm page is given for the person */
    private function page(McpPendingAction $action, string $as = 'maria_user'): array
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$as]));

        return $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk()->json('data');
    }

    private function confirm(McpPendingAction $action, ?string $version, string $as = 'maria_user'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$as]));

        return $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm', $version === null ? [] : ['version' => $version]);
    }

    private function listing(string $which): object
    {
        return DB::table('listings')->where('id', $this->id[$which])->first();
    }

    private function property(string $which): object
    {
        return $this->propertyOf($this->id[$which]);
    }

    /** What nothing may have changed: every listing and property row, and the activity log. */
    private function snapshot(): array
    {
        $rows = fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        return [$rows('listings'), $rows('properties'), DB::table('audits')->count()];
    }

    private function enforce(): void
    {
        ListingFeedSwitch::set(ListingFeedSwitch::VALIDATION, 'enforce');
        ListingFeedSwitch::flush();
    }

    // ── Who is offered it ───────────────────────────────────────────────────

    public function test_agents_and_team_leaders_are_offered_it_and_an_admin_is_not(): void
    {
        $this->assertTrue($this->listed('maria'));
        $this->assertTrue($this->listed('lito'));
        $this->assertFalse($this->listed('boss'));

        $call = $this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['listing_id' => $this->id['house'], 'visibility' => 'private']], $this->key['boss']);

        $this->assertNotNull($call->json('error'));
        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('denied', DB::table('mcp_calls')->where('tool', self::TOOL)->value('outcome'));
    }

    public function test_it_is_neither_listed_nor_callable_while_the_changes_switch_is_off_or_for_admins_only(): void
    {
        foreach (['off', 'admins'] as $mode) {
            CapabilitySwitch::set(Capability::Actions, $mode);

            $this->assertFalse($this->listed('maria'), $mode);
            $this->assertFalse($this->listed('lito'), $mode);
            $this->assertNotNull($this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['listing_id' => $this->id['house'], 'visibility' => 'private']], $this->key['maria'])->json('error'), $mode);
        }

        $this->assertSame(0, McpPendingAction::query()->count());
        $this->assertSame('public', $this->listing('house')->visibility);
    }

    public function test_it_is_neither_listed_nor_callable_while_the_records_switch_is_off(): void
    {
        // The listing_id comes from my_listings, which the Records switch opens: without it there is nothing to give.
        CapabilitySwitch::set(Capability::Records, 'off');

        $this->assertFalse($this->listed('maria'));
        $this->assertFalse($this->listed('lito'));
        $this->assertNotNull($this->rpc('tools/call', ['name' => self::TOOL, 'arguments' => (object) ['listing_id' => $this->id['house'], 'visibility' => 'private']], $this->key['maria'])->json('error'));
        $this->assertSame(0, McpPendingAction::query()->count());
    }

    public function test_a_field_sent_empty_is_a_field_not_sent(): void
    {
        $house = $this->id['house'];

        // A model that has nothing for a field often sends "" for it.
        $padded = $this->tool(['listing_id' => $house, 'visibility' => 'private', 'status' => '', 'status_change_date' => '', 'status_remark' => '', 'price' => '']);
        $this->assertFalse($padded['is_error'], $padded['text']);

        $price = $this->tool(['listing_id' => $house, 'price' => 4_100_000, 'status' => null, 'visibility' => '']);
        $this->assertFalse($price['is_error'], $price['text']);

        // Only empty ones: there is nothing to change, said in words (not a failure of ours).
        $none = $this->tool(['listing_id' => $house, 'price' => '', 'status' => '']);
        $this->assertTrue($none['is_error']);
        $this->assertStringContainsString('Say what to change', $none['text']);
    }

    public function test_the_remark_is_plain_text_like_the_websites_own_endpoint_makes_it(): void
    {
        $remark = "Sold <img src=x onerror=alert(1)> \u{202E}gnirts\u{200B}";
        $action = $this->prepared(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => $remark]);

        $stored = (string) $action->payload['status_remark'];
        $this->assertStringNotContainsString('<img', $stored);
        $this->assertStringNotContainsString("\u{202E}", $stored);
        $this->assertStringNotContainsString("\u{200B}", $stored);
        $this->assertStringContainsString('Sold', $stored);
    }

    public function test_the_tool_says_what_it_is_and_takes_one_listing_and_one_change(): void
    {
        $tool = collect($this->toolsListedFor('maria'))->firstWhere('name', self::TOOL);

        $this->assertSame(['listing_id', 'status', 'status_change_date', 'status_remark', 'visibility', 'price'], array_keys($tool['inputSchema']['properties']));
        $this->assertSame(['listing_id'], $tool['inputSchema']['required']);
        $this->assertSame(['active', 'rented', 'sold', 'leased'], $tool['inputSchema']['properties']['status']['enum']);
        $this->assertSame(['public', 'private'], $tool['inputSchema']['properties']['visibility']['enum']);
        $this->assertFalse($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertFalse($tool['annotations']['openWorldHint']);
        $this->assertStringContainsString('only prepares', $tool['description']);
        $this->assertStringContainsString('nothing changes until the agent', $tool['description']);
        $this->assertStringNotContainsString('I will', $tool['description']);
        $this->assertDoesNotMatchRegularExpression('/(create|update|delete|drop|truncate|insert|exec|run|sql|shell|write|remove|send|query|command)/i', $tool['name']);
    }

    // ── What it refuses, before anything is saved ───────────────────────────

    public function test_a_listing_that_is_not_theirs_and_one_that_does_not_exist_are_answered_alike_and_nothing_is_saved(): void
    {
        DB::table('listings')->where('id', $this->id['sold'])->update(['deleted_at' => now()]);

        $answers = [];

        foreach ([['someone else\'s', $this->id['pedros']], ['one that is not there', 999999], ['one that was deleted', $this->id['sold']], ['a team mate\'s, led by them', $this->id['house']]] as [$case, $listingId]) {
            $who = $case === 'a team mate\'s, led by them' ? 'pedro' : 'maria';
            $answer = $this->tool(['listing_id' => $listingId, 'visibility' => 'private'], $who);
            $this->assertTrue($answer['is_error'], $case);
            $answers[$case] = str_replace((string) $listingId, 'X', $answer['text']);
            $this->assertSame('refused', DB::table('mcp_calls')->where('tool', self::TOOL)->orderByDesc('id')->value('outcome'), $case);
        }

        $this->assertCount(1, array_unique($answers), 'the same words, so nobody learns which listings exist');
        $this->assertStringContainsString('among yours', reset($answers));
        $this->assertSame(0, McpPendingAction::query()->count());
    }

    public function test_a_team_leader_prepares_for_their_own_listings_but_not_for_a_team_mates(): void
    {
        $own = $this->tool(['listing_id' => $this->id['leader'], 'visibility' => 'private'], 'lito');
        $mates = $this->tool(['listing_id' => $this->id['house'], 'visibility' => 'private'], 'lito');

        $this->assertFalse($own['is_error'], $own['text']);
        $this->assertTrue($mates['is_error']);
        $this->assertStringContainsString('among yours', $mates['text']);
        $this->assertSame(1, McpPendingAction::query()->count());
        $this->assertSame('team_leader', McpPendingAction::query()->value('role'));
    }

    public function test_it_refuses_two_kinds_of_change_at_once_and_none_and_a_status_without_its_day_and_saves_nothing(): void
    {
        $house = $this->id['house'];

        foreach ([
            'two at once' => [['listing_id' => $house, 'visibility' => 'private', 'price' => 4_000_000], 'One change at a time'],
            'status and price' => [['listing_id' => $house, 'status' => 'sold', 'status_change_date' => '2026-12-01', 'price' => 4_000_000], 'One change at a time'],
            'nothing asked' => [['listing_id' => $house], 'Say what to change'],
            'a day without a status' => [['listing_id' => $house, 'status_change_date' => '2026-12-01', 'visibility' => 'private'], 'go with a status change only'],
            'a remark without a status' => [['listing_id' => $house, 'status_remark' => 'Closed', 'price' => 4_000_000], 'go with a status change only'],
        ] as $case => [$arguments, $message]) {
            $answer = $this->tool($arguments);

            $this->assertTrue($answer['is_error'], $case);
            $this->assertStringContainsString($message, $answer['text'], $case);
            $this->assertStringContainsString('Nothing was prepared.', $answer['text'], $case);
            $this->assertSame('refused', DB::table('mcp_calls')->where('tool', self::TOOL)->orderByDesc('id')->value('outcome'), $case);
        }

        $this->assertSame(0, McpPendingAction::query()->count());
    }

    public function test_it_refuses_what_the_website_would_not_take(): void
    {
        $house = $this->id['house'];

        foreach ([
            'a status that is not one' => ['listing_id' => $house, 'status' => 'deleted', 'status_change_date' => '2026-12-01'],
            'a status without its day' => ['listing_id' => $house, 'status' => 'sold'],
            'a day that is not a day' => ['listing_id' => $house, 'status' => 'sold', 'status_change_date' => '2026-02-30'],
            'a day written another way' => ['listing_id' => $house, 'status' => 'sold', 'status_change_date' => '12/01/2026'],
            'a visibility that is not one' => ['listing_id' => $house, 'visibility' => 'hidden'],
            'a price that is words' => ['listing_id' => $house, 'price' => 'cheap'],
            'a price of nothing' => ['listing_id' => $house, 'price' => 0],
            'a price below zero' => ['listing_id' => $house, 'price' => -5],
            'no listing' => ['visibility' => 'private'],
            'a listing id of zero' => ['listing_id' => 0, 'visibility' => 'private'],
        ] as $case => $arguments) {
            $this->assertTrue($this->tool($arguments)['is_error'], $case);
        }

        $this->assertSame(0, McpPendingAction::query()->count());
    }

    public function test_it_refuses_a_change_that_would_change_nothing(): void
    {
        foreach ([
            'already public' => [['listing_id' => $this->id['house'], 'visibility' => 'public'], 'already public'],
            'already private' => [['listing_id' => $this->id['lot'], 'visibility' => 'private'], 'already private'],
            'the price it has' => [['listing_id' => $this->id['house'], 'price' => 5_000_000], 'already has this price'],
            'the same price written with centavos' => [['listing_id' => $this->id['house'], 'price' => 5000000.00], 'already has this price'],
            'sold again on the same day' => [['listing_id' => $this->id['sold'], 'status' => 'sold', 'status_change_date' => '2026-11-01'], 'already marked sold on that day'],
        ] as $case => [$arguments, $message]) {
            $answer = $this->tool($arguments);

            $this->assertTrue($answer['is_error'], $case);
            $this->assertStringContainsString($message, $answer['text'], $case);
            $this->assertSame('refused', DB::table('mcp_calls')->where('tool', self::TOOL)->orderByDesc('id')->value('outcome'), $case);
        }

        // The website lets a deal that is already marked be given another day: that is a change.
        $this->assertFalse($this->tool(['listing_id' => $this->id['sold'], 'status' => 'sold', 'status_change_date' => '2026-11-15'])['is_error']);
        $this->assertSame(1, McpPendingAction::query()->count());
    }

    public function test_it_refuses_a_price_the_websites_rule_refuses_and_takes_one_it_only_logs(): void
    {
        // While the rule only logs (its default), an implausible price is taken, as the website's quick edit takes it.
        $this->assertFalse($this->tool(['listing_id' => $this->id['rental'], 'price' => 25])['is_error']);
        $this->assertSame(1, McpPendingAction::query()->count());

        $this->enforce();
        McpPendingAction::query()->delete();

        $answer = $this->tool(['listing_id' => $this->id['rental'], 'price' => 25]);

        $this->assertTrue($answer['is_error']);
        $this->assertStringContainsString('₱25 a month looks like ₱25,000. Enter the full monthly rent (for example 25000).', $answer['text']);
        $this->assertStringContainsString('Nothing was prepared.', $answer['text']);
        $this->assertSame(0, McpPendingAction::query()->count());

        // A price that is unusual but possible is the website's to confirm on its own form, not here.
        $this->assertTrue($this->tool(['listing_id' => $this->id['lot'], 'price' => 85_000])['is_error']);
        $this->assertSame(0, McpPendingAction::query()->count());

        $this->assertFalse($this->tool(['listing_id' => $this->id['rental'], 'price' => 30_000])['is_error']);
    }

    // ── What it saves ───────────────────────────────────────────────────────

    public function test_it_saves_one_waiting_change_and_changes_nothing_on_the_listing(): void
    {
        $before = $this->snapshot();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update(?:\s+or\s+\w+)?|delete\s+from|replace\s+into)\s+[`"\[]?(\w+)/i', $query->sql, $target) === 1) {
                $writes[] = $target[1];
            }
        });

        foreach ([
            ['status', ['status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => 'Sold to a family'], 'listing_status', ['change' => 'status', 'status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => 'Sold to a family']],
            ['visibility', ['visibility' => 'private'], 'listing_visibility', ['change' => 'visibility', 'visibility' => 'private']],
            ['price', ['price' => 4_800_000], 'listing_price', ['change' => 'price', 'price' => 4_800_000]],
        ] as [$case, $arguments, $recordType, $payload]) {
            $answer = $this->tool(['listing_id' => $this->id['house']] + $arguments);

            $this->assertFalse($answer['is_error'], $answer['text']);
            $row = McpPendingAction::query()->where('record_type', $recordType)->sole();

            $this->assertSame('pending', $row->status, $case);
            $this->assertSame('listing_change', $row->kind, $case);
            $this->assertSame($this->id['house'], $row->record_id, $case);
            $this->assertEquals($payload, $row->payload, $case);
            $this->assertSame($this->id['maria_user'], $row->user_id, $case);
            $this->assertSame('agent', $row->role, $case);
            $this->assertSame(64, strlen((string) $row->fingerprint), $case);
            $this->assertSame('waiting_for_the_person_to_confirm', $answer['data']['status'], $case);
            $this->assertSame(self::SITE.'/connect/action?id='.$row->public_id, $answer['data']['open_this_link_to_confirm'], $case);
            $this->assertStringContainsString('Nothing has changed yet', $answer['data']['note'], $case);
        }

        $this->assertSame($before, $this->snapshot(), 'the listing, its property and the activity log are untouched');
        $this->assertSame(3, McpPendingAction::query()->count());

        foreach ($writes as $table) {
            $this->assertContains($table, ['mcp_pending_actions', 'mcp_calls', 'mcp_keys'], 'a call wrote somewhere it should not');
        }
    }

    public function test_the_answer_says_the_listing_the_change_what_follows_and_the_button_without_repeating_a_remark(): void
    {
        $data = $this->tool(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => 'Buyer is the Reyes family'])['data'];

        $this->assertSame('Mark "Lahug Townhouse" as sold', $data['title']);
        $this->assertSame(['id' => $this->id['house'], 'name' => 'Lahug Townhouse', 'code' => $this->listing('house')->code, 'status' => 'active', 'visibility' => 'public', 'page' => self::SITE.'/'.$this->listing('house')->slug], $data['listing']);
        $this->assertSame(['Status: Active → Sold', 'Date: Not set → Dec 1, 2026', 'Remark: changed (the agent reads it in full on the website)'], $data['changes']);
        $this->assertContains('The listing stays on the public site, shown as sold, after the available listings in the search results.', $data['what_follows']);
        $this->assertSame('Mark as sold', $data['the_button_says']);
        $this->assertStringNotContainsString('Reyes family', json_encode($data));

        $data = $this->tool(['listing_id' => $this->id['house'], 'price' => 4_800_000])['data'];

        $this->assertSame('Change the price of "Lahug Townhouse" to ₱4,800,000', $data['title']);
        $this->assertSame(['Price: ₱5,000,000 → ₱4,800,000'], $data['changes']);
        $this->assertSame('Change price', $data['the_button_says']);
    }

    // ── What the person is shown, from live data ────────────────────────────

    public function test_the_confirm_page_shows_a_status_change_with_its_day_and_what_follows(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => 'Sold to a family']);
        $page = $this->page($action);
        $preview = $page['preview'];

        $this->assertSame('Mark "Lahug Townhouse" as sold', $page['title']);
        $this->assertSame('/connect/action?id='.$action->public_id, $page['open_path']);
        $this->assertSame('Mark "Lahug Townhouse" as sold', $preview['summary']);
        $this->assertSame(['type' => 'listing', 'label' => 'Lahug Townhouse', 'link' => self::SITE.'/'.$this->listing('house')->slug], $preview['record']);
        $this->assertSame([
            ['label' => 'Status', 'before' => 'Active', 'after' => 'Sold'],
            ['label' => 'Date', 'before' => 'Not set', 'after' => 'Dec 1, 2026'],
            ['label' => 'Remark', 'before' => 'No remark', 'after' => 'Sold to a family'],
        ], $preview['changes']);
        $this->assertSame('Mark as sold', $preview['confirm_label']);
        $this->assertNull($preview['blocked']);
        $this->assertTrue($page['can_confirm']);
        $this->assertFalse($page['changed_since_prepared']);
        $this->assertSame([
            'The listing stays on the public site, shown as sold, after the available listings in the search results.',
            'It counts as a closed deal on Dec 1, 2026 in the dashboards and reports.',
        ], $preview['consequences']);
    }

    public function test_the_status_consequences_follow_the_direction_and_the_listings_state(): void
    {
        // A private listing is not on the public site either way.
        $lines = $this->page($this->prepared(['listing_id' => $this->id['lot'], 'status' => 'rented', 'status_change_date' => '2026-12-03']))['preview']['consequences'];
        $this->assertSame(['The listing is not on the public site now (it is private), so visitors do not see the change.', 'It counts as a closed deal on Dec 3, 2026 in the dashboards and reports.'], $lines);

        // A day that is still ahead is said.
        $lines = $this->page($this->prepared(['listing_id' => $this->id['house'], 'status' => 'leased', 'status_change_date' => '2026-12-20']))['preview']['consequences'];
        $this->assertContains('That day has not come yet.', $lines);

        // Back to active: it is available again, and stops counting as a closed deal.
        $lines = $this->page($this->prepared(['listing_id' => $this->id['sold'], 'status' => 'active', 'status_change_date' => '2026-12-03']))['preview']['consequences'];
        $this->assertSame(['The listing shows as available again on the public site, among the available listings.', 'It stops counting as a closed deal in the dashboards and reports.'], $lines);
    }

    public function test_the_confirm_page_shows_visibility_before_and_after_and_what_it_does_to_the_public_site(): void
    {
        $private = $this->page($this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']))['preview'];

        $this->assertSame([['label' => 'Visibility', 'before' => 'Public', 'after' => 'Private']], $private['changes']);
        $this->assertSame('Make private', $private['confirm_label']);
        $this->assertSame('Make "Lahug Townhouse" private', $private['summary']);
        $this->assertSame([
            'The listing leaves the website\'s searches, lists and sitemap, and visitors can no longer open its page: only you and the company\'s staff can.',
            'You still see it in My Listings, and can make it public again.',
        ], $private['consequences']);

        $public = $this->page($this->prepared(['listing_id' => $this->id['lot'], 'visibility' => 'public']))['preview'];

        $this->assertSame([['label' => 'Visibility', 'before' => 'Private', 'after' => 'Public']], $public['changes']);
        $this->assertSame('Make public', $public['confirm_label']);
        $this->assertSame(['The listing is on the website\'s searches, lists and sitemap again.'], $public['consequences']);
        $this->assertSame(self::SITE.'/agent/create-listing?edit='.$this->id['lot'], $public['record']['link'], 'a private listing is opened in its edit form');

        // A sold listing made public again shows as sold.
        DB::table('listings')->where('id', $this->id['sold'])->update(['visibility' => 'private']);
        $lines = $this->page($this->prepared(['listing_id' => $this->id['sold'], 'visibility' => 'public']))['preview']['consequences'];
        $this->assertContains('It is marked sold, so it shows as sold, after the available listings.', $lines);
    }

    public function test_the_confirm_page_says_when_a_price_change_sends_a_verified_listing_back_to_review(): void
    {
        $preview = $this->page($this->prepared(['listing_id' => $this->id['house'], 'price' => 4_800_000]))['preview'];

        $this->assertSame([['label' => 'Price', 'before' => '₱5,000,000', 'after' => '₱4,800,000']], $preview['changes']);
        $this->assertSame('Change price', $preview['confirm_label']);
        $this->assertSame('Change the price of "Lahug Townhouse" to ₱4,800,000', $preview['summary']);
        $this->assertSame([
            'This listing is Verified. Changing its price sends it back for review: it will show as Pending review and lose its Verified status until an auditor checks it again.',
            'The new price shows on the listing\'s page and in the website\'s searches.',
        ], $preview['consequences']);

        DB::table('listings')->where('id', $this->id['house'])->update(['verification_status' => 'fully_verified']);
        $lines = $this->page($this->prepared(['listing_id' => $this->id['house'], 'price' => 4_700_000]))['preview']['consequences'];
        $this->assertStringContainsString('This listing is Fully Verified.', $lines[0]);

        // A listing that is not Verified is not put back in review, and a private one has no public price to show.
        foreach ([null, 'flagged', 'pending_review'] as $audit) {
            DB::table('listings')->where('id', $this->id['house'])->update(['verification_status' => $audit]);
            $lines = $this->page($this->prepared(['listing_id' => $this->id['house'], 'price' => 4_600_000]))['preview']['consequences'];
            $this->assertSame(['The new price shows on the listing\'s page and in the website\'s searches.'], $lines, (string) $audit);
        }

        $this->assertSame(['The listing is not on the public site now (it is private), so the new price is not shown there yet.'], $this->page($this->prepared(['listing_id' => $this->id['lot'], 'price' => 2_900_000]))['preview']['consequences']);

        // An assume listing's price is only the cash-out.
        DB::table('listings')->where('id', $this->id['rental'])->update(['category_id' => 4]);
        $lines = $this->page($this->prepared(['listing_id' => $this->id['rental'], 'price' => 30_000]))['preview']['consequences'];
        $this->assertContains('For an assume listing the price is only the cash-out the buyer pays up front.', $lines);
    }

    public function test_the_list_names_the_change_in_words(): void
    {
        $this->prepared(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01']);
        $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $this->prepared(['listing_id' => $this->id['rental'], 'price' => 28_000]);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['maria_user']));
        $titles = collect($this->getJson('/api/mcp/actions')->assertOk()->json('data'))->pluck('title')->all();

        $this->assertEqualsCanonicalizing(['Mark "Lahug Townhouse" as sold', 'Make "Lahug Townhouse" private', 'Change the price of "Mabolo Studio" to ₱28,000'], $titles);
    }

    public function test_a_newer_change_of_the_same_kind_for_the_same_listing_replaces_the_one_before_and_nothing_else_is_touched(): void
    {
        $sold = $this->prepared(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01']);
        $private = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $price = $this->prepared(['listing_id' => $this->id['house'], 'price' => 4_800_000]);
        $otherListing = $this->prepared(['listing_id' => $this->id['rental'], 'status' => 'rented', 'status_change_date' => '2026-12-02']);

        $rented = $this->prepared(['listing_id' => $this->id['house'], 'status' => 'rented', 'status_change_date' => '2026-12-02']);
        $cheaper = $this->prepared(['listing_id' => $this->id['house'], 'price' => 4_700_000]);

        $this->assertSame('superseded', $sold->fresh()->status);
        $this->assertSame('superseded', $price->fresh()->status);
        $this->assertSame('pending', $private->fresh()->status, 'a different kind of change does not clash');
        $this->assertSame('pending', $otherListing->fresh()->status, 'another listing does not clash');
        $this->assertSame('pending', $rented->fresh()->status);
        $this->assertSame('pending', $cheaper->fresh()->status);
        $this->assertSame(['change' => 'price', 'price' => 4_700_000], $cheaper->payload);
    }

    // ── Confirming it, end to end ───────────────────────────────────────────

    public function test_confirming_a_status_marks_the_property_like_the_website_and_the_audit_says_who_and_how(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01', 'status_remark' => 'Sold to a family']);
        $version = $this->page($action)['version'];

        $this->confirm($action, $version)
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.result.message', '"Lahug Townhouse" is now marked sold.')
            ->assertJsonPath('data.result.link', self::SITE.'/'.$this->listing('house')->slug);

        $property = $this->property('house');
        $this->assertSame('sold', $property->status);
        $this->assertStringStartsWith('2026-12-01', (string) $property->status_change_date);
        $this->assertSame('Sold to a family', $property->status_remark);
        $this->assertSame('done', $action->fresh()->status);
        $this->assertSame('Open the listing', $action->fresh()->result['link_label']);

        $rows = $this->auditRows(Property::class, (int) $property->id);
        $this->assertCount(1, $rows);
        $this->assertSame('ai_action', $rows[0]->tags);
        $this->assertSame('status_change', $rows[0]->source, 'the website\'s own source');
        $this->assertSame('listings', $rows[0]->category);
        $this->assertSame('Maria Santos', $rows[0]->user_name);
        $this->assertSame('active', json_decode($rows[0]->old_values, true)['status']);
        $this->assertSame('sold', json_decode($rows[0]->new_values, true)['status']);
        $this->assertStringContainsString('Maria Santos changed Lahug Townhouse status to sold', $rows[0]->description);
        $this->assertStringContainsString('Done through Claude and confirmed by the person on the website (action '.$action->public_id.')', $rows[0]->description);
        $this->assertSame([], $this->auditRows(Listing::class), 'the listing itself was not touched');
    }

    public function test_confirming_a_status_keeps_the_remark_when_none_was_given(): void
    {
        DB::table('properties')->where('id', $this->property('sold')->id)->update(['status_remark' => 'Closed in November']);
        $action = $this->prepared(['listing_id' => $this->id['sold'], 'status' => 'active', 'status_change_date' => '2026-12-03']);

        $this->confirm($action, $this->page($action)['version'])->assertOk()->assertJsonPath('data.result.message', '"Talamban Condo" is marked active again.');

        $this->assertSame('active', $this->property('sold')->status);
        $this->assertSame('Closed in November', $this->property('sold')->status_remark);
    }

    public function test_confirming_a_visibility_makes_it_like_the_website_and_ends_on_the_agents_own_list_when_it_is_private(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);

        $this->confirm($action, $this->page($action)['version'])
            ->assertOk()
            ->assertJsonPath('data.result.message', '"Lahug Townhouse" is now private.')
            ->assertJsonPath('data.result.link', self::SITE.'/agent/my-listings?search='.rawurlencode((string) $this->listing('house')->code));

        $this->assertSame('private', $this->listing('house')->visibility);
        $this->assertSame('Open my listings', $action->fresh()->result['link_label']);

        $rows = $this->auditRows(Listing::class, $this->id['house']);
        $this->assertCount(1, $rows);
        $this->assertSame('ai_action', $rows[0]->tags);
        $this->assertSame('visibility_toggle', $rows[0]->source);
        $this->assertSame('public', json_decode($rows[0]->old_values, true)['visibility']);
        $this->assertSame('private', json_decode($rows[0]->new_values, true)['visibility']);
        $this->assertStringContainsString('Maria Santos changed Lahug Townhouse visibility to private', $rows[0]->description);
        $this->assertStringContainsString('Done through Claude and confirmed by the person on the website (action '.$action->public_id.')', $rows[0]->description);
        $this->assertSame([], $this->auditRows(Property::class), 'the property was not touched');
    }

    public function test_confirming_a_price_changes_it_like_the_quick_edit_and_a_verified_listing_goes_back_to_review(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'price' => 4_800_000]);

        $this->confirm($action, $this->page($action)['version'])
            ->assertOk()
            ->assertJsonPath('data.result.message', 'The price of "Lahug Townhouse" is now ₱4,800,000. It is back in review.')
            ->assertJsonPath('data.result.link', self::SITE.'/'.$this->listing('house')->slug);

        $row = $this->listing('house');
        $this->assertEquals(4_800_000, $row->price);
        $this->assertSame('pending_review', $row->verification_status);
        $this->assertNotNull($row->re_submitted_at);
        $this->assertSame([['label' => 'Price', 'original' => '5000000.00', 'current' => '4800000.00']], json_decode($row->agent_edited_fields, true));

        $rows = $this->auditRows(Listing::class, $this->id['house']);
        $this->assertCount(1, $rows);
        $this->assertSame('ai_action', $rows[0]->tags);
        $this->assertSame('quick_edit', $rows[0]->source);
        $this->assertSame('pending_review', json_decode($rows[0]->new_values, true)['verification_status']);
        $this->assertStringContainsString('Maria Santos edited Lahug Townhouse', $rows[0]->description);
        $this->assertStringContainsString('Done through Claude and confirmed by the person on the website (action '.$action->public_id.')', $rows[0]->description);
    }

    public function test_confirming_a_price_on_a_listing_that_is_not_verified_leaves_its_review_alone(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['rental'], 'price' => 28_000]);

        $this->confirm($action, $this->page($action)['version'])->assertOk()->assertJsonPath('data.result.message', 'The price of "Mabolo Studio" is now ₱28,000.');

        $this->assertEquals(28_000, DB::table('listings')->where('id', $this->id['rental'])->value('price'));
        $this->assertNull(DB::table('listings')->where('id', $this->id['rental'])->value('verification_status'));
    }

    public function test_a_team_leader_confirms_a_change_to_their_own_listing(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['leader'], 'visibility' => 'private'], 'lito');

        $this->confirm($action, $this->page($action, 'lito_user')['version'], 'lito_user')->assertOk();

        $this->assertSame('private', $this->listing('leader')->visibility);
    }

    public function test_a_second_press_does_nothing_more(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $version = $this->page($action)['version'];

        $this->confirm($action, $version)->assertOk();
        $this->confirm($action, $version)->assertStatus(410)->assertJsonPath('status', 'done');

        $this->assertSame('private', $this->listing('house')->visibility);
        $this->assertCount(1, $this->auditRows(Listing::class, $this->id['house']));
    }

    public function test_a_change_that_fails_after_the_listing_was_saved_is_undone_pushes_nobody_and_can_be_pressed_again(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01']);
        $version = $this->page($action)['version'];
        $listings = DB::table('listings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $properties = DB::table('properties')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        // The property is saved first and its audit row is written after it, in the same transaction: with nowhere to write it, the
        // whole change fails, and the property goes back as it was.
        Schema::drop('audits');
        $saved = [];
        DB::listen(function ($query) use (&$saved): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update "properties"')) {
                $saved[] = $query->sql;
            }
        });

        $this->confirm($action, $version)->assertStatus(500)->assertJsonPath('status', 'error');

        $this->assertNotSame([], $saved, 'the property was saved before the change failed');

        $this->assertSame($listings, DB::table('listings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
        $this->assertSame($properties, DB::table('properties')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(), 'nothing was kept');
        $this->assertSame('pending', $action->fresh()->status);
    }

    // ── A listing that moved after the person looked ────────────────────────

    public function test_a_status_changed_in_between_is_shown_again_and_nothing_is_done(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'status' => 'sold', 'status_change_date' => '2026-12-01']);
        $version = $this->page($action)['version'];
        DB::table('properties')->where('id', $this->property('house')->id)->update(['status' => 'rented']);

        $response = $this->confirm($action, $version)
            ->assertStatus(409)
            ->assertJsonPath('status', 'changed')
            ->assertJsonPath('data.preview.changes.0.before', 'Rented')
            ->assertJsonPath('data.preview.changes.0.after', 'Sold');

        $this->assertSame('rented', $this->property('house')->status);
        $this->assertSame([], $this->auditRows(Property::class));
        $this->assertSame('pending', $action->fresh()->status);

        // Read again, it can be confirmed.
        $this->confirm($action, $response->json('data.version'))->assertOk();
        $this->assertSame('sold', $this->property('house')->status);
    }

    public function test_a_visibility_or_a_price_changed_in_between_is_shown_again_and_nothing_is_done(): void
    {
        $visibility = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $price = $this->prepared(['listing_id' => $this->id['rental'], 'price' => 28_000]);
        $seenVisibility = $this->page($visibility)['version'];
        $seenPrice = $this->page($price)['version'];

        DB::table('listings')->where('id', $this->id['house'])->update(['visibility' => 'private']);
        DB::table('listings')->where('id', $this->id['rental'])->update(['price' => 26_000]);

        $this->confirm($visibility, $seenVisibility)->assertStatus(409)->assertJsonPath('status', 'changed')->assertJsonPath('data.can_confirm', false);
        $this->confirm($price, $seenPrice)->assertStatus(409)->assertJsonPath('data.preview.changes.0.before', '₱26,000');

        $this->assertSame([], $this->auditRows(Listing::class));
        $this->assertEquals(26_000, DB::table('listings')->where('id', $this->id['rental'])->value('price'));
    }

    public function test_the_hourly_rotation_stamping_the_listing_does_not_show_the_page_as_changed(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $version = $this->page($action)['version'];

        DB::table('listings')->where('id', $this->id['house'])->update(['updated_at' => now()->addHour()]);

        $this->assertSame($version, $this->page($action)['version']);
        $this->confirm($action, $version)->assertOk();
    }

    public function test_a_listing_that_is_gone_is_said_so_and_cannot_be_changed(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $seen = $this->page($action)['version'];
        DB::table('listings')->where('id', $this->id['house'])->update(['deleted_at' => now()]);

        // What they looked at is no longer true: it is shown again, as it is.
        $this->confirm($action, $seen)->assertStatus(409)->assertJsonPath('data.preview.blocked', 'This listing no longer exists, so it cannot be changed.');

        // Read again and pressed anyway: refused in words, and nothing is done.
        $page = $this->page($action);
        $this->assertFalse($page['can_confirm']);
        $this->confirm($action, $page['version'])->assertStatus(422)->assertJsonPath('message', 'This listing no longer exists, so it cannot be changed.');

        $this->assertSame('public', $this->listing('house')->visibility);
        $this->assertSame('failed', $action->fresh()->status);
    }

    public function test_when_the_listing_already_has_the_change_the_page_says_so_and_a_press_is_refused_in_words(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        DB::table('listings')->where('id', $this->id['house'])->update(['visibility' => 'private']);

        $page = $this->page($action);

        $this->assertSame('Nothing would change: the listing is already private.', $page['preview']['blocked']);
        $this->assertFalse($page['can_confirm']);
        $this->confirm($action, $page['version'])->assertStatus(422)->assertJsonPath('message', 'Nothing would change: the listing is already private.');
        $this->assertSame([], $this->auditRows(Listing::class));
    }

    public function test_a_price_the_rule_refuses_by_the_time_it_is_confirmed_is_refused_in_its_words_and_nothing_is_changed(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['rental'], 'price' => 25]);
        $this->enforce();

        $page = $this->page($action);

        $this->assertSame('₱25 a month looks like ₱25,000. Enter the full monthly rent (for example 25000).', $page['preview']['blocked']);
        $this->assertFalse($page['can_confirm']);
        $this->assertSame([], $page['preview']['consequences']);

        $this->confirm($action, $page['version'])->assertStatus(422)->assertJsonPath('message', '₱25 a month looks like ₱25,000. Enter the full monthly rent (for example 25000).');
        $this->assertEquals(25_000, DB::table('listings')->where('id', $this->id['rental'])->value('price'));
        $this->assertSame([], $this->auditRows(Listing::class));
    }

    // ── Who may confirm ─────────────────────────────────────────────────────

    public function test_an_agent_who_is_demoted_or_a_switch_turned_off_stops_the_confirm(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $version = $this->page($action)['version'];

        CapabilitySwitch::set(Capability::Actions, 'off');
        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');
        CapabilitySwitch::set(Capability::Actions, 'on');

        // An agent who is not active is turned away at the door, before the change is asked.
        DB::table('agents')->where('id', $this->id['maria'])->update(['status' => 'inactive']);
        $this->confirm($action, $version)->assertForbidden();
        DB::table('agents')->where('id', $this->id['maria'])->update(['status' => 'active']);

        DB::table('users')->where('id', $this->id['maria_user'])->update(['role_id' => self::CLIENT]);
        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');

        $this->assertSame('public', $this->listing('house')->visibility);
        $this->assertSame([], $this->auditRows(Listing::class));
        $this->assertSame('pending', $action->fresh()->status);
    }

    public function test_a_listing_handed_to_another_agent_cannot_be_confirmed_by_the_one_who_prepared_it(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'price' => 4_800_000]);
        $version = $this->page($action)['version'];
        DB::table('listings')->where('id', $this->id['house'])->update(['agent_id' => $this->id['pedro']]);

        $this->confirm($action, $version)->assertForbidden()->assertJsonPath('status', 'not_allowed');

        $this->assertEquals(5_000_000, $this->listing('house')->price);
        $this->assertSame([], $this->auditRows(Listing::class));
        $this->assertSame('pending', $action->fresh()->status);
    }

    public function test_someone_elses_prepared_change_is_not_there_for_another_agent_and_an_admin_cannot_confirm_it(): void
    {
        $action = $this->prepared(['listing_id' => $this->id['house'], 'visibility' => 'private']);
        $this->app['auth']->forgetGuards();

        foreach (['pedro_user', 'boss'] as $who) {
            Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
            $this->getJson('/api/mcp/actions/'.$action->public_id)->assertNotFound();
            $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertNotFound();
        }

        $this->assertSame('public', $this->listing('house')->visibility);
    }
}
