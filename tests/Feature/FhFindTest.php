<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpLinks;
use App\Models\Setting;
use App\Models\User;
use App\Services\McpFind\FindService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsRecordLinks;
use Tests\Concerns\CreatesCompanyEventTables;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * fh_find, the admin's way to a record by name or code: an agent, a listing, a team or a company event, with what
 * identifies it and a link to where it is on the website. Behind the "More answers" switch, for admins only.
 *
 * Runs on the Executive Report's fixture (seedExecutiveScenario(): a1 leads team Alpha, a3 is a plain agent)
 * with a few named people, listings, teams and events on top. The website is https://example.test here.
 */
class FhFindTest extends TestCase
{
    use AssertsRecordLinks;
    use CreatesCompanyEventTables;
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    private const SITE = 'https://example.test';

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

        // Held in UTC like the app's own clock (a model reads its dates back in the clock's zone).
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        config(['fhmcp.consent_url' => self::SITE.'/connect/claude']);
        $this->createExecutiveReportTables();

        foreach ([
            '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
            '2026_11_24_000002_add_who_to_mcp_keys_table.php',
            '2026_11_24_000003_let_mcp_keys_be_permanent.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $this->createCompanyEventTables();

        // What an agent and a user hold that no answer may carry.
        Schema::table('agents', function (Blueprint $table) {
            $table->string('mobile_no')->nullable();
            $table->string('whats_app_no')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('mobile_no')->nullable();
        });

        $this->id = $this->seedExecutiveScenario();
        $this->seedPeopleAndRecords();

        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->leaderKey = $this->keyFor($this->id['u1']);
        $this->agentKey = $this->keyFor($this->id['u3']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * A named agent with everything an answer must keep out: a mobile number, WhatsApp, an email address and a
     * photo, on the agent and on their account.
     */
    private function person(string $first, string $last, array $agent = [], array $user = []): array
    {
        $slug = strtolower($first.'.'.$last);

        return $this->makeAgent($agent + [
            'first_name' => $first,
            'last_name' => $last,
            'avatar' => "https://cdn.example.test/agent-{$slug}.png",
            'mobile_no' => '09171234567',
            'whats_app_no' => '+639171234567',
        ], $user + [
            'name' => trim($first.' '.$last),
            'email' => "{$slug}@example.com",
            'mobile_no' => '09181234567',
            'avatar' => "https://cdn.example.test/user-{$slug}.png",
        ]);
    }

    private function seedPeopleAndRecords(): void
    {
        [$maria, $mariaUser] = $this->person('Maria', 'Santos', ['region' => 'cebu'], ['last_online_at' => $this->utc('2026-11-10 01:30')]);
        [$cruz] = $this->person('Maria', 'Cruz', ['status' => 'inactive']);
        [$mariano] = $this->person('Mariano', 'Santos', ['status' => 'terminated', 'region' => null]);
        [$gone] = $this->person('Maria', 'Deleted', ['deleted_at' => $this->utc('2026-10-01 09:00')]);
        [$staff] = $this->makeAgent(['first_name' => '', 'last_name' => ''], ['name' => 'Front Desk']);
        $this->id += compact('maria', 'mariaUser', 'cruz', 'mariano', 'gone', 'staff');

        $this->id['zulu'] = $this->makeTeam('Zulu Squad', [$maria, $cruz], leader: $maria);
        $this->id['zulu_reserve'] = $this->makeTeam('Zulu Reserve', [], status: 'inactive');
        $this->id['zulu_solo'] = $this->makeTeam('Zulu', []);

        // The condo an admin asks about by code.
        $this->id['condo'] = $this->makeListing($maria, ['name' => 'For Sale: 2BR Condo in Lahug, Cebu City', 'price' => 6_500_000, 'city' => 10]);
        DB::table('listings')->where('id', $this->id['condo'])->update([
            'code' => 'CEB-12345',
            'slug' => 'for-sale-2br-condo-in-lahug-cebu-city',
            'featured_photo' => '["https://cdn.example.test/photo-lahug.jpg"]',
        ]);

        // One that has been audited and has an Authority to Sell, one that is private, one that is another category.
        $this->id['audited'] = $this->makeListing($cruz, ['name' => 'Corner House in Banilad', 'price' => 12_345.5, 'subtype' => 21]);
        DB::table('listings')->where('id', $this->id['audited'])->update([
            'code' => 'CEB-20001', 'slug' => 'corner-house-in-banilad',
            'verification_status' => 'fully_verified', 'audited_at' => $this->utc('2026-11-07 00:30'),
        ]);
        DB::table('properties')->where('id', DB::table('listings')->where('id', $this->id['audited'])->value('property_id'))
            ->update(['has_ats_files' => true, 'ats_status' => 'approve', 'ats_expiration_date' => '2027-01-31']);

        $this->id['private'] = $this->makeListing($maria, ['name' => 'Quiet Lot in Talisay', 'visibility' => 'private', 'subtype' => 31, 'status' => 'sold']);
        DB::table('listings')->where('id', $this->id['private'])->update(['code' => 'CEB-30003', 'slug' => 'quiet-lot-in-talisay']);

        DB::table('categories')->insert(['id' => 4, 'name' => 'Assume Balance']);
        $this->id['assume'] = $this->makeListing($maria, ['name' => 'Assume Balance: Condo in Mandaue City', 'category' => 4, 'price' => 250_000]);
        DB::table('listings')->where('id', $this->id['assume'])->update(['code' => 'CEB-40004', 'slug' => 'assume-balance-condo-in-mandaue-city']);

        // Gone: a deleted listing, and one whose property was marked deleted.
        $deleted = $this->makeListing($maria, ['name' => 'Sunny Villa One']);
        DB::table('listings')->where('id', $deleted)->update(['deleted_at' => $this->utc('2026-11-01 09:00')]);
        $marked = $this->makeListing($maria, ['name' => 'Sunny Villa Two', 'status' => 'deleted']);
        $this->makeListing($maria, ['name' => 'Sunny Villa Three']);
        $this->id += compact('deleted', 'marked');

        // A listing that is only found by what its title has in it, and one whose code is the text.
        $this->id['near'] = $this->makeListing($maria, ['name' => 'Near LAH-77 gate']);
        $this->id['lah'] = $this->makeListing($maria, ['name' => 'Penthouse with a view']);
        DB::table('listings')->where('id', $this->id['lah'])->update(['code' => 'LAH-77']);

        // Events: one coming up and open, one hidden and closed, one that is over, one deleted.
        $this->id['open_house'] = $this->makeEvent('Mantra Open House', '2026-11-20 09:00', ['capacity' => 100, 'place' => 'Mantra Tower, Cebu City']);
        $this->id['caravan'] = $this->makeEvent('Mantra Caravan', '2026-11-15 08:00', ['is_public' => false, 'registration_open' => false]);
        $this->id['old_house'] = $this->makeEvent('Mantra Open House 2025', '2025-11-20 09:00', ['ends_at' => $this->utc('2025-11-20 12:00')]);
        $this->makeEvent('Mantra Cancelled Fair', '2026-11-25 09:00', ['status' => 'deleted']);
    }

    private function makeEvent(string $title, string $starts, array $over = []): int
    {
        return DB::table('company_events')->insertGetId($over + [
            'title' => $title,
            'slug' => Str::slug($title),
            'starts_at' => $this->utc($starts),
            'timezone' => 'Asia/Manila',
            'place' => 'Cebu City',
            'status' => 'active',
            'is_public' => true,
            'registration_open' => true,
        ]);
    }

    private function switchTo(string $mode): void
    {
        Setting::set(Capability::More->key(), $mode);
    }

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

    /** @param  array{rpc_error: string|null, is_error: bool}  $answer */
    private function refused(array $answer): bool
    {
        return $answer['is_error'] || $answer['rpc_error'] !== null;
    }

    /** @return list<string> */
    private function toolsFor(string $key): array
    {
        $names = collect($this->rpc('tools/list', [], $key)->json('result.tools'))->pluck('name')->all();
        sort($names);

        return $names;
    }

    /**
     * What an admin gets back, with the switch on.
     *
     * @return array<string, mixed>
     */
    private function find(string $kind, string $text): array
    {
        $this->switchTo('admins');

        $answer = $this->tool('fh_find', ['kind' => $kind, 'text' => $text], $this->adminKey);

        $this->assertNull($answer['rpc_error'], (string) $answer['rpc_error']);
        $this->assertFalse($answer['is_error'], $answer['text']);

        return $answer['data'];
    }

    /** @return list<mixed> the ids of the results, in order */
    private function ids(array $answer): array
    {
        return array_column($answer['results'], 'id');
    }

    // ── Who is offered it ───────────────────────────────────────────────────

    public function test_with_the_switch_off_the_tool_is_not_listed_and_cannot_be_called_by_anyone(): void
    {
        $this->assertSame('off', Setting::get(Capability::More->key(), 'off'));

        $before = DB::table('mcp_calls')->count();

        foreach ([$this->adminKey, $this->leaderKey, $this->agentKey] as $key) {
            $this->assertNotContains('fh_find', $this->toolsFor($key));
            $this->assertTrue($this->refused($this->tool('fh_find', ['kind' => 'agent', 'text' => 'maria'], $key)));
        }

        // Nothing ran, so nothing is on record as run: the three attempts are on record as denied (RecordedCallTool).
        $this->assertSame($before + 3, DB::table('mcp_calls')->count());
        $this->assertSame(['denied', 'denied', 'denied'], DB::table('mcp_calls')->orderByDesc('id')->limit(3)->pluck('outcome')->all());
    }

    public function test_admins_only_shows_it_to_admins_and_everyone_does_not_widen_an_admin_tool(): void
    {
        foreach (['admins', 'on'] as $mode) {
            $this->switchTo($mode);

            $this->assertContains('fh_find', $this->toolsFor($this->adminKey), $mode);
            $this->assertFalse($this->refused($this->tool('fh_find', ['kind' => 'team', 'text' => 'alpha'], $this->adminKey)), $mode);

            // It is the company's records: a team leader and an agent are not shown it, and cannot call it by name.
            foreach ([$this->leaderKey, $this->agentKey] as $key) {
                $this->assertNotContains('fh_find', $this->toolsFor($key), $mode);
                $this->assertTrue($this->refused($this->tool('fh_find', ['kind' => 'team', 'text' => 'alpha'], $key)), $mode);
            }
        }

        // Back off: gone again, at once.
        $this->switchTo('off');
        $this->assertNotContains('fh_find', $this->toolsFor($this->adminKey));
    }

    public function test_a_client_that_has_not_signed_in_is_not_shown_it_even_with_the_open_handshake(): void
    {
        $this->switchTo('on');
        config(['fhmcp.open_handshake' => true]);

        $names = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();

        $this->assertNotContains('fh_find', $names);
        $this->assertNotContains('fh_today', $names);
    }

    public function test_the_tool_is_read_only_and_none_of_its_arguments_is_shaped_like_a_way_to_run_something(): void
    {
        $this->switchTo('admins');

        $tool = collect($this->rpc('tools/list', [], $this->adminKey)->json('result.tools'))->firstWhere('name', 'fh_find');

        $this->assertNotNull($tool);
        $this->assertSame('Filipino Homes: find a record', $tool['title']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertFalse($tool['annotations']['openWorldHint']);
        $this->assertDoesNotMatchRegularExpression('/(create|update|delete|drop|truncate|insert|exec|run|sql|shell|write|remove|send|query|command)/i', $tool['name']);

        $arguments = array_keys($tool['inputSchema']['properties']);
        $this->assertSame(['kind', 'text'], $arguments);

        foreach ($arguments as $argument) {
            $this->assertDoesNotMatchRegularExpression('/^(sql|query|statement|command|code|script|path|file|url)$/i', $argument);
        }

        $this->assertSame(FindService::KINDS, $tool['inputSchema']['properties']['kind']['enum']);
        $this->assertSame(['kind', 'text'], $tool['inputSchema']['required']);
        $this->assertSame(2, $tool['inputSchema']['properties']['text']['minLength']);
        $this->assertSame(80, $tool['inputSchema']['properties']['text']['maxLength']);

        // What it says about itself describes what it returns and gives no instruction.
        $this->assertStringContainsString('Read-only', $tool['description']);
        $this->assertStringNotContainsString('You must', $tool['description']);
    }

    // ── Listings ────────────────────────────────────────────────────────────

    public function test_a_listing_is_found_by_its_code_with_what_identifies_it_and_where_to_open_it(): void
    {
        // Typed in lower case, as a person would.
        $answer = $this->find('listing', 'ceb-12345');

        $this->assertSame(['kind' => 'listing', 'count' => 1, 'more' => false], array_intersect_key($answer, array_flip(['kind', 'count', 'more'])));
        $this->assertArrayNotHasKey('note', $answer);

        $this->assertSame([
            'id' => $this->id['condo'],
            'name' => 'For Sale: 2BR Condo in Lahug, Cebu City',
            'code' => 'CEB-12345',
            'price' => 6500000,
            'category' => 'For Sale',
            'type' => 'Condominium',
            'status' => 'active',
            'visibility' => 'public',
            'agent' => ['id' => $this->id['maria'], 'name' => 'Maria Santos', 'team' => ['id' => $this->id['zulu'], 'name' => 'Zulu Squad'], 'link' => self::SITE.'/admin/agents/'.$this->id['maria']],
            'audit' => ['status' => 'not audited', 'audited_on' => null],
            'ats' => ['status' => 'none', 'expires_on' => null],
            // The one link to show: its public page, because it is on the website.
            'link' => self::SITE.'/for-sale-2br-condo-in-lahug-cebu-city',
            'links' => [
                'public' => self::SITE.'/for-sale-2br-condo-in-lahug-cebu-city',
                'admin' => self::SITE.'/admin/create-listing?edit='.$this->id['condo'],
            ],
        ], $answer['results'][0]);
    }

    public function test_a_listing_says_its_audit_state_and_its_authority_to_sell_as_the_ai_report_counts_them(): void
    {
        $result = $this->find('listing', 'CEB-20001')['results'][0];

        $this->assertSame(12345.5, $result['price']);
        $this->assertSame('House', $result['type']);
        // 00:30 on Nov 7 in Manila is Nov 6 in UTC, where it is stored: the day an admin means is Manila's.
        $this->assertSame(['status' => 'fully_verified', 'audited_on' => '2026-11-07'], $result['audit']);
        $this->assertSame(['status' => 'approved', 'expires_on' => '2027-01-31'], $result['ats']);
        $this->assertSame($this->id['cruz'], $result['agent']['id']);

        // A property starts out "approved"; with no file uploaded there is no Authority to Sell at all.
        $this->assertSame(['status' => 'none', 'expires_on' => null], $this->find('listing', 'CEB-12345')['results'][0]['ats']);
    }

    public function test_a_private_listing_has_no_public_page_to_link_and_a_sold_one_says_so(): void
    {
        $result = $this->find('listing', 'CEB-30003')['results'][0];

        $this->assertSame('private', $result['visibility']);
        $this->assertSame('sold', $result['status']);
        $this->assertNull($result['links']['public']);
        $this->assertSame(self::SITE.'/admin/create-listing?edit='.$this->id['private'], $result['links']['admin']);
        // Its one link is the admin's read view of it, which opens whatever the listing's visibility.
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing='.$this->id['private'], $result['link']);
    }

    public function test_a_public_listing_whose_agent_is_not_active_or_was_deleted_has_no_public_page_either(): void
    {
        // CEB-20001 is public, and its agent (Maria Cruz) is inactive: the website shows "no longer available" on its page.
        $result = $this->find('listing', 'CEB-20001')['results'][0];

        $this->assertSame('public', $result['visibility']);
        $this->assertSame($this->id['cruz'], $result['agent']['id']);
        $this->assertNull($result['links']['public']);
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing='.$result['id'], $result['link']);
        $this->assertSame(self::SITE.'/admin/agents/'.$this->id['cruz'], $result['agent']['link']);

        // An active agent who was deleted takes their listings off the website the same way.
        $condo = $this->find('listing', 'CEB-12345')['results'][0];
        $this->assertSame(self::SITE.'/for-sale-2br-condo-in-lahug-cebu-city', $condo['link']);

        DB::table('agents')->where('id', $this->id['maria'])->update(['deleted_at' => now()]);

        $condo = $this->find('listing', 'CEB-12345')['results'][0];
        $this->assertNull($condo['links']['public']);
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing='.$this->id['condo'], $condo['link']);
    }

    public function test_a_listing_whose_page_address_holds_a_number_is_linked_by_its_id_so_the_link_arrives_whole(): void
    {
        // A title with a mobile number in it made this page address; the output lock would blank the number inside the link.
        DB::table('listings')->where('id', $this->id['condo'])->update(['slug' => 'condo-in-lahug-call-0917-123-4567']);

        $this->switchTo('admins');
        $answer = $this->tool('fh_find', ['kind' => 'listing', 'text' => 'CEB-12345'], $this->adminKey);
        $result = $answer['data']['results'][0];

        $this->assertStringNotContainsString('[number removed]', $answer['text']);
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing='.$this->id['condo'], $result['link']);
        $this->assertNull($result['links']['public']);
    }

    public function test_an_assume_balance_listing_is_found_too_and_its_price_is_said_to_be_only_the_cash_out(): void
    {
        // The AI Report leaves this category out of its listings; a person asking about one means a real listing.
        $result = $this->find('listing', 'CEB-40004')['results'][0];

        $this->assertSame($this->id['assume'], $result['id']);
        $this->assertSame('Assume Balance', $result['category']);
        $this->assertSame(250000, $result['price']);
        $this->assertSame('Only the cash-out the buyer pays up front.', $result['price_note']);

        $this->assertSame([$this->id['assume']], $this->ids($this->find('listing', 'assume balance')));
        $this->assertArrayNotHasKey('price_note', $this->find('listing', 'CEB-12345')['results'][0]);
    }

    public function test_an_exact_code_comes_before_a_title_that_only_has_the_text_in_it(): void
    {
        $answer = $this->find('listing', 'LAH-77');

        $this->assertSame([$this->id['lah'], $this->id['near']], $this->ids($answer), 'the code first, then the title that mentions it');
    }

    public function test_every_word_of_the_text_has_to_be_in_the_title_in_any_order_and_a_slug_works_too(): void
    {
        $this->assertSame([$this->id['condo']], $this->ids($this->find('listing', 'condo lahug')));
        $this->assertSame([$this->id['condo']], $this->ids($this->find('listing', 'LAHUG   condo')));
        $this->assertSame([], $this->ids($this->find('listing', 'condo banilad')), 'both words, or nothing');

        // The address of the page is part of what a listing is called, and so is the number in its code.
        $this->assertSame([$this->id['condo']], $this->ids($this->find('listing', 'for-sale-2br-condo-in-lahug')));
        $this->assertSame([$this->id['condo']], $this->ids($this->find('listing', '12345')));
        $this->assertSame([$this->id['condo']], $this->ids($this->find('listing', '12345 condo')));
    }

    public function test_a_deleted_listing_is_not_found(): void
    {
        $found = $this->find('listing', 'sunny villa');

        $this->assertCount(1, $found['results'], 'the deleted one and the one whose property was marked deleted are gone');
        $this->assertSame('Sunny Villa Three', $found['results'][0]['name']);
    }

    public function test_a_percent_or_an_underscore_typed_is_an_ordinary_character_not_a_pattern(): void
    {
        foreach (['%%%', '___', '%ab', 'ab%'] as $text) {
            $this->assertSame([], $this->ids($this->find('listing', $text)), $text);
            $this->assertSame([], $this->ids($this->find('agent', $text)), $text);
        }
    }

    public function test_a_listing_is_asked_for_three_characters_and_the_others_for_two(): void
    {
        $this->switchTo('admins');

        // Two letters are inside thousands of listing titles and codes, and no index can serve that.
        $short = $this->tool('fh_find', ['kind' => 'listing', 'text' => 'ce'], $this->adminKey);
        $this->assertTrue($short['is_error']);
        $this->assertStringContainsString('at least 3 characters', $short['text']);

        $this->assertNotEmpty($this->find('agent', 'ma')['results'], 'two are enough for a name');
        $this->assertContains($this->id['condo'], $this->ids($this->find('listing', 'lah')), 'three are enough for a listing');
    }

    public function test_only_the_first_five_words_are_looked_for(): void
    {
        // The sixth could never be found; it is not looked for, so the five that can be still find her.
        $found = $this->find('agent', 'maria santos a a a zzzzzzzz');

        $this->assertNotEmpty($found['results']);
        $this->assertSame('Maria Santos', $found['results'][0]['name']);
    }

    // ── Agents ──────────────────────────────────────────────────────────────

    public function test_an_agent_is_found_by_name_with_status_team_office_and_the_day_they_were_last_online(): void
    {
        $answer = $this->find('agent', 'maria santos');

        $this->assertSame(['kind' => 'agent', 'count' => 2, 'more' => false], array_intersect_key($answer, array_flip(['kind', 'count', 'more'])));
        // The closest first: the whole name, then Mariano Santos, who has both words in his.
        $this->assertSame([$this->id['maria'], $this->id['mariano']], $this->ids($answer));

        $this->assertSame([
            'id' => $this->id['maria'],
            'name' => 'Maria Santos',
            'status' => 'active',
            'team' => ['id' => $this->id['zulu'], 'name' => 'Zulu Squad'],
            'office_region' => 'Cebu',
            // 01:30 on Nov 10 in Manila, stored as Nov 9 in UTC.
            'last_seen_online' => '2026-11-10',
            // The one link to show: the agent's page in the admin.
            'link' => self::SITE.'/admin/agents/'.$this->id['maria'],
            'links' => [
                'public' => self::SITE.'/agents/maria-santos-'.$this->id['maria'],
                'admin' => self::SITE.'/admin/agents/'.$this->id['maria'],
            ],
        ], $answer['results'][0]);
    }

    public function test_an_agent_is_found_whatever_their_status_but_not_once_deleted(): void
    {
        $answer = $this->find('agent', 'maria');

        // Whole first names first (Cruz before Santos), then the one whose name only starts with it.
        $this->assertSame([$this->id['cruz'], $this->id['maria'], $this->id['mariano']], $this->ids($answer));
        $this->assertSame(['inactive', 'active', 'terminated'], array_column($answer['results'], 'status'));
        $this->assertNotContains($this->id['gone'], $this->ids($answer));

        // Each opens on their page in the admin, and only the active one has a public profile (the website shows a notice for the others).
        $this->assertSame(
            [self::SITE.'/admin/agents/'.$this->id['cruz'], self::SITE.'/admin/agents/'.$this->id['maria'], self::SITE.'/admin/agents/'.$this->id['mariano']],
            array_column($answer['results'], 'link'),
        );
        $this->assertSame(
            [null, self::SITE.'/agents/maria-santos-'.$this->id['maria'], null],
            array_map(fn (array $result): ?string => $result['links']['public'], $answer['results']),
        );

        // No office region and no team are said so, not guessed.
        $mariano = $answer['results'][2];
        $this->assertNull($mariano['office_region']);
        $this->assertNull($mariano['team']);
    }

    public function test_an_agent_is_found_by_last_name_alone_and_by_the_words_in_either_order(): void
    {
        $this->assertSame([$this->id['maria'], $this->id['mariano']], $this->ids($this->find('agent', 'santos')));
        $this->assertSame([$this->id['maria'], $this->id['mariano']], $this->ids($this->find('agent', 'santos maria')));
        $this->assertSame([$this->id['cruz']], $this->ids($this->find('agent', 'CRUZ')));
    }

    public function test_an_agent_with_no_name_of_their_own_is_found_by_their_account_name(): void
    {
        $answer = $this->find('agent', 'front desk');

        $this->assertSame([$this->id['staff']], $this->ids($answer));
        $this->assertSame('Front Desk', $answer['results'][0]['name']);
    }

    // ── Teams ───────────────────────────────────────────────────────────────

    public function test_a_team_is_found_by_name_with_its_leader_and_its_members(): void
    {
        $answer = $this->find('team', 'zulu squad');

        $this->assertSame(['kind' => 'team', 'count' => 1, 'more' => false], array_intersect_key($answer, array_flip(['kind', 'count', 'more'])));
        $this->assertSame([
            'id' => $this->id['zulu'],
            'name' => 'Zulu Squad',
            'status' => 'active',
            'leader' => 'Maria Santos',
            'members' => 2,
            'members_in_report_numbers' => 2,
            // A team has no page of its own: its link opens the Agents page narrowed to it.
            'link' => self::SITE.'/admin/agents-teams/agents?team_id='.$this->id['zulu'].'&team_name=Zulu%20Squad',
            'links' => ['admin' => self::SITE.'/admin/agents-teams/teams'],
        ], $answer['results'][0]);
    }

    public function test_a_team_with_no_one_in_it_or_that_is_not_active_says_so_and_the_closest_name_comes_first(): void
    {
        $answer = $this->find('team', 'zulu');

        // The name that is the text exactly first, then the names that start with it, alphabetically.
        $this->assertSame([$this->id['zulu_solo'], $this->id['zulu_reserve'], $this->id['zulu']], $this->ids($answer));

        $this->assertSame(
            ['id' => $this->id['zulu_reserve'], 'name' => 'Zulu Reserve', 'status' => 'inactive', 'leader' => null, 'members' => 0, 'members_in_report_numbers' => 0, 'link' => self::SITE.'/admin/agents-teams/agents?team_id='.$this->id['zulu_reserve'].'&team_name=Zulu%20Reserve', 'links' => ['admin' => self::SITE.'/admin/agents-teams/teams']],
            $answer['results'][1],
        );
        $this->assertSame(['name' => 'Zulu', 'status' => 'active', 'leader' => null, 'members' => 0], array_intersect_key($answer['results'][0], array_flip(['name', 'status', 'leader', 'members'])));

        // Every word has to be in the name.
        $this->assertSame([$this->id['zulu_reserve']], $this->ids($this->find('team', 'Zulu Reserve')));
    }

    public function test_a_team_whose_only_member_is_credited_to_another_team_has_its_roster_and_the_reports_number(): void
    {
        // The shared fixture: a2 sits in Alpha and in Charlie, and the reports credit a2 to Alpha (the lower id).
        $charlie = $this->find('team', 'charlie')['results'][0];
        $alpha = $this->find('team', 'alpha')['results'][0];

        $this->assertSame(1, $charlie['members'], 'what the Teams page shows');
        $this->assertSame(0, $charlie['members_in_report_numbers'], 'what the AI Report credits to it');
        $this->assertSame(2, $alpha['members']);
        $this->assertSame(2, $alpha['members_in_report_numbers']);
        $this->assertSame('Agent '.$this->id['u1'], $alpha['leader']);
    }

    // ── Events ──────────────────────────────────────────────────────────────

    public function test_an_event_is_found_by_title_with_dates_and_whether_it_is_shown_and_open_for_registration(): void
    {
        $answer = $this->find('event', 'open house');

        // Still to come first, then the one that is over; the deleted ones are not there.
        $this->assertSame([$this->id['open_house'], $this->id['old_house']], $this->ids($answer));

        $this->assertSame([
            'id' => $this->id['open_house'],
            'name' => 'Mantra Open House',
            'starts_at' => '2026-11-20T09:00:00+08:00',
            'ends_at' => null,
            'when' => 'upcoming',
            'place' => 'Mantra Tower, Cebu City',
            'shown_on_website' => true,
            'registration_open' => true,
            'capacity' => 100,
            // The one link to show: the event's own editor.
            'link' => self::SITE.'/admin/events?edit='.$this->id['open_house'],
            'links' => [
                'public' => self::SITE.'/events/mantra-open-house',
                'admin' => self::SITE.'/admin/events',
            ],
        ], $answer['results'][0]);

        $over = $answer['results'][1];
        $this->assertSame('over', $over['when']);
        $this->assertSame('2025-11-20T12:00:00+08:00', $over['ends_at']);
    }

    public function test_an_agents_event_has_the_public_address_where_it_is_shown(): void
    {
        [$agent] = $this->makeAgent();
        $this->givePage($agent, 'maria-agent');
        $this->makeEvent('Agent Roadshow', '2026-11-22 09:00', ['agent_id' => $agent, 'placement' => 'both']);

        // While agents' events are on their own pages only (the default), that is where it is: not /events.
        $public = $this->find('event', 'agent roadshow')['results'][0]['links']['public'];
        $this->assertSame(self::SITE.'/website/maria-agent/events/agent-roadshow', $public);

        $this->assertTrue($this->find('event', 'agent roadshow')['results'][0]['shown_on_website']);

        // No page shows it (its agent is not active): there is no public page to give, and the website does not show it.
        DB::table('agents')->where('id', $agent)->update(['status' => 'inactive']);
        $result = $this->find('event', 'agent roadshow')['results'][0];
        $this->assertNull($result['links']['public']);
        $this->assertFalse($result['shown_on_website'], 'public, but nothing shows it');
    }

    public function test_a_hidden_event_has_no_public_link_and_the_soonest_comes_first(): void
    {
        $answer = $this->find('event', 'mantra');

        $this->assertSame([$this->id['caravan'], $this->id['open_house'], $this->id['old_house']], $this->ids($answer));

        $caravan = $answer['results'][0];
        $this->assertFalse($caravan['shown_on_website']);
        $this->assertFalse($caravan['registration_open']);
        $this->assertNull($caravan['links']['public']);
        $this->assertSame(self::SITE.'/admin/events', $caravan['links']['admin']);
        $this->assertSame(self::SITE.'/admin/events?edit='.$this->id['caravan'], $caravan['link'], 'a hidden event still opens in its editor');
    }

    public function test_an_event_that_is_on_now_says_so_and_is_shown_in_its_own_time_zone(): void
    {
        $now = $this->makeEvent('Mantra Roadshow', '2026-11-10 10:00', ['ends_at' => $this->utc('2026-11-10 18:00'), 'timezone' => 'Asia/Singapore']);

        $result = collect($this->find('event', 'roadshow')['results'])->firstWhere('id', $now);

        $this->assertSame('happening now', $result['when']);
        // 10:00 in Manila is 10:00 in Singapore too, as both are UTC+8: the offset is the zone's own.
        $this->assertSame('2026-11-10T10:00:00+08:00', $result['starts_at']);

        $other = $this->makeEvent('Mantra Webinar', '2026-11-21 09:00', ['timezone' => 'America/New_York']);
        $this->assertSame('2026-11-20T20:00:00-05:00', collect($this->find('event', 'webinar')['results'])->firstWhere('id', $other)['starts_at']);

        // A zone nobody knows is shown in Manila's.
        $odd = $this->makeEvent('Mantra Mystery', '2026-11-22 09:00', ['timezone' => 'Nowhere/Land']);
        $this->assertSame('2026-11-22T09:00:00+08:00', collect($this->find('event', 'mystery')['results'])->firstWhere('id', $odd)['starts_at']);
    }

    // ── Nothing, and too many ───────────────────────────────────────────────

    public function test_a_text_with_no_match_says_so_for_every_kind(): void
    {
        foreach (FindService::KINDS as $kind) {
            $answer = $this->find($kind, 'zzzzqx');

            $this->assertSame(['kind' => $kind, 'count' => 0, 'more' => false, 'note' => $answer['note'], 'results' => []], $answer, $kind);
            $this->assertStringContainsString('contains every word', $answer['note'], $kind);
        }
    }

    public function test_at_most_ten_come_back_and_more_says_there_were_others(): void
    {
        $maria = $this->id['maria'];

        foreach (range(1, 12) as $n) {
            $this->makeListing($maria, ['name' => "Skyline Residences Unit {$n}"]);
        }

        $answer = $this->find('listing', 'skyline');

        $this->assertSame(10, $answer['count']);
        $this->assertCount(10, $answer['results']);
        $this->assertTrue($answer['more']);
        $this->assertStringContainsString('more matches than these 10', $answer['note']);
        // Newest first.
        $this->assertSame('Skyline Residences Unit 12', $answer['results'][0]['name']);
        $this->assertSame('Skyline Residences Unit 3', $answer['results'][9]['name']);

        // Exactly ten is not "more".
        foreach (range(1, 10) as $n) {
            $this->makeListing($maria, ['name' => "Harbor View {$n}"]);
        }

        $ten = $this->find('listing', 'harbor view');
        $this->assertSame(10, $ten['count']);
        $this->assertFalse($ten['more']);
        $this->assertArrayNotHasKey('note', $ten);
    }

    public function test_more_than_ten_agents_or_events_are_cut_the_same_way(): void
    {
        foreach (range(1, 11) as $n) {
            $this->person('Pedro', "Reyes {$n}");
            $this->makeEvent("Caravan Stop {$n}", '2026-12-0'.min($n, 9).' 09:00');
        }

        $agents = $this->find('agent', 'pedro');
        $this->assertSame([10, true], [$agents['count'], $agents['more']]);

        $events = $this->find('event', 'caravan stop');
        $this->assertSame([10, true], [$events['count'], $events['more']]);
        $this->assertSame('Caravan Stop 1', $events['results'][0]['name'], 'the soonest of those still to come');
    }

    // ── Nothing it hands out is a contact detail or a picture ───────────────

    public function test_no_answer_carries_a_contact_detail_a_photo_or_an_avatar_and_every_link_is_the_websites(): void
    {
        $this->switchTo('admins');

        foreach (['agent' => 'maria', 'listing' => 'ceb-', 'team' => 'zulu', 'event' => 'mantra'] as $kind => $text) {
            $answer = $this->tool('fh_find', ['kind' => $kind, 'text' => $text], $this->adminKey);

            $this->assertFalse($answer['is_error'], $answer['text']);
            $this->assertGreaterThan(0, $answer['data']['count'], $kind);

            // Not a phone number, WhatsApp, email address, photo or avatar, in any form.
            $this->assertDoesNotMatchRegularExpression('/@|0917|0918|\+63|cdn\.example|avatar|photo|\.png|\.jpg/i', $answer['text'], $kind);

            // Not even as a key, whatever it holds.
            foreach ($this->allKeys($answer['data']) as $key) {
                $this->assertDoesNotMatchRegularExpression('/(phone|mobile|email|whats|viber|avatar|photo|image|picture|thumb)/i', $key, $kind);
            }

            // Every address in it is one of the website's own.
            preg_match_all('#https?://[^"\s]+#', $answer['text'], $links);
            $this->assertNotEmpty($links[0], $kind);

            foreach ($links[0] as $link) {
                $this->assertStringStartsWith(self::SITE.'/', $link, $kind);
            }
        }
    }

    public function test_a_contact_detail_is_not_something_a_record_can_be_found_by(): void
    {
        $this->assertSame([], $this->ids($this->find('agent', '09171234567')), 'the mobile number on the agent');
        $this->assertSame([], $this->ids($this->find('agent', '639171234567')), 'the WhatsApp number');
        $this->assertSame([], $this->ids($this->find('agent', 'maria.santos@example.com')), 'the account\'s email address');
        $this->assertSame([], $this->ids($this->find('agent', '09181234567')), 'the account\'s mobile number');
        $this->assertSame([], $this->ids($this->find('agent', 'cdn.example.test')), 'a photo address');

        // And what was typed is not repeated in the answer, nor kept on record as typed.
        $answer = $this->tool('fh_find', ['kind' => 'agent', 'text' => 'maria.santos@example.com'], $this->adminKey);
        $this->assertStringNotContainsString('maria.santos', $answer['text']);

        $kept = (string) DB::table('mcp_calls')->where('tool', 'fh_find')->orderByDesc('id')->value('arguments');
        $this->assertStringNotContainsString('maria.santos', $kept);
        $this->assertStringContainsString('[email removed]', $kept);
    }

    // ── The ask itself ──────────────────────────────────────────────────────

    public function test_arguments_are_checked_and_a_mistake_is_told_plainly(): void
    {
        $this->switchTo('admins');

        foreach ([
            [['kind' => 'user', 'text' => 'maria'], 'kind'],
            [['kind' => 'agent'], 'text'],
            [['text' => 'maria'], 'kind'],
            [['kind' => 'agent', 'text' => 'm'], 'at least 2'],
            [['kind' => 'agent', 'text' => '   m  '], 'at least 2 characters'],
            [['kind' => 'agent', 'text' => str_repeat('a', 81)], 'text'],
        ] as [$arguments, $says]) {
            $answer = $this->tool('fh_find', $arguments, $this->adminKey);

            $this->assertTrue($answer['is_error'], json_encode($arguments));
            $this->assertStringContainsString($says, $answer['text'], json_encode($arguments));
            $this->assertNull($answer['data'], json_encode($arguments));
        }

        // An argument the tool does not declare is not taken in: it cannot widen the search.
        $answer = $this->tool('fh_find', ['kind' => 'team', 'text' => 'alpha', 'status' => 'inactive', 'limit' => 500, 'include_deleted' => true], $this->adminKey);
        $this->assertFalse($answer['is_error'], $answer['text']);
        $this->assertSame(1, $answer['data']['count']);
    }

    public function test_a_call_is_on_record_with_what_was_asked_and_it_writes_nothing_else(): void
    {
        $this->switchTo('admins');

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $rows = ['users', 'agents', 'listings', 'properties', 'teams', 'team_agents', 'company_events', 'chats', 'messages'];
        $count = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), $rows);
        $before = $count();

        foreach (['agent' => 'maria', 'listing' => 'ceb', 'team' => 'al', 'event' => 'mantra'] as $kind => $text) {
            $answer = $this->tool('fh_find', ['kind' => $kind, 'text' => $text], $this->adminKey);
            $this->assertFalse($answer['is_error'], $answer['text']);
        }

        $this->assertNotEmpty($writes, 'the audit is written');

        foreach ($writes as $sql) {
            $this->assertSame(1, preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update(?:\s+or\s+\w+)?)\s+[`"\[]?(\w+)/i', $sql, $target), $sql);
            $this->assertContains($target[1], ['mcp_calls', 'mcp_keys'], 'a call wrote somewhere it should not: '.$sql);
        }

        $this->assertSame($before, $count());

        $call = DB::table('mcp_calls')->where('tool', 'fh_find')->orderByDesc('id')->first();
        $this->assertSame('ok', $call->outcome);
        $this->assertSame('admin', $call->role);
        $this->assertSame(['kind' => 'event', 'text' => 'mantra'], json_decode($call->arguments, true));
    }

    // ── The pages it points to ──────────────────────────────────────────────

    public function test_the_pages_the_admin_tools_point_to_are_built_by_mcp_links_on_the_websites_own_address(): void
    {
        $site = self::SITE;

        $this->assertSame("{$site}/events/mantra-open-house", McpLinks::companyEvent('mantra-open-house'));
        $this->assertSame("{$site}/events/a%2Fb%3Fc", McpLinks::companyEvent('a/b?c'), 'a slug is one path segment');

        $this->assertSame([
            "{$site}/admin/agents-teams/teams",
            "{$site}/admin/events",
            "{$site}/admin/listing-inquiries?tab=inquiries",
            "{$site}/admin/unanswered-inquiries",
            "{$site}/admin/contact-inbox",
            "{$site}/admin/buyers-link",
            "{$site}/admin/agents-teams/reactivation-requests",
            "{$site}/admin/listings-projects/unaudited",
            "{$site}/admin/listings-projects/flagged",
            "{$site}/admin/listings-projects/pending-reaudit",
            "{$site}/admin/authority-to-sell",
        ], [
            McpLinks::adminTeams(),
            McpLinks::adminEvents(),
            McpLinks::adminInquiries(),
            McpLinks::adminUnansweredInquiries(),
            McpLinks::adminContactInbox(),
            McpLinks::adminBuyerSellerLeads(),
            McpLinks::adminReactivationRequests(),
            McpLinks::adminListingsNotAudited(),
            McpLinks::adminListingsFlagged(),
            McpLinks::adminListingsForReAudit(),
            McpLinks::adminAuthorityToSell(),
        ]);

        // A local setup that points the consent page at its own website points every link too.
        config(['fhmcp.consent_url' => 'http://localhost:3131/connect/claude']);
        $this->assertSame('http://localhost:3131/admin/events', McpLinks::adminEvents());
        $this->assertSame('http://localhost:3131/events/x', McpLinks::companyEvent('x'));
    }

    /**
     * Every key anywhere in a decoded answer.
     *
     * @return list<string>
     */
    private function allKeys(array $data): array
    {
        $keys = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $keys[] = $key;
            }

            if (is_array($value)) {
                array_push($keys, ...$this->allKeys($value));
            }
        }

        return $keys;
    }

    // ── Every row says where it opens ───────────────────────────────────────

    public function test_every_result_of_every_kind_says_where_it_opens_however_the_page_address_reads(): void
    {
        foreach (['as it stands', 'with page addresses the output lock would break'] as $pass => $state) {
            if ($pass === 1) {
                $this->breakEveryListingAddress();
            }

            foreach ([['listing', 'CEB'], ['agent', 'maria'], ['team', 'zulu'], ['event', 'mantra']] as [$kind, $text]) {
                $results = $this->find($kind, $text)['results'];

                $this->assertEveryRowIsLinked($results, "fh_find {$kind}, {$state}");
                // An admin has a page for every one of them: none is left without a link.
                $this->assertNotContains(null, array_column($results, 'link'), "fh_find {$kind}, {$state}");
            }
        }
    }
}
