<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Setting;
use App\Models\User;
use App\Services\ListingDrafts\DraftSwitch;
use App\Services\Reports\Executive\MetricRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * The ready-made requests a person picks in their AI's menu. A prompt is text the person sends: it carries no data and
 * runs nothing. What matters is that it is shown only to a person who is offered every tool it names (so it follows the
 * switches by itself), that what it names is real, and that what a person types into it is kept to a length.
 */
class McpPromptsTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesListingDraftTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    /** @var array<string, int> */
    private array $id = [];

    /** @var array<string, string> */
    private array $key = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();
        $this->createListingDraftTables();

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        // a1 leads Alpha, a3 is a plain agent: u1 and u3 are their accounts.
        $this->key = [
            'admin' => $this->keyFor($this->id['admin']),
            'leader' => $this->keyFor($this->id['u1']),
            'agent' => $this->keyFor($this->id['u3']),
        ];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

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

    /** @return list<string> */
    private function prompts(string $who): array
    {
        $names = collect($this->rpc('prompts/list', [], $this->key[$who])->json('result.prompts'))->pluck('name')->all();
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function tools(string $who): array
    {
        return collect($this->rpc('tools/list', [], $this->key[$who])->json('result.tools'))->pluck('name')->all();
    }

    /** The text of a prompt, or null when the server does not have it for this person. */
    private function prompt(string $who, string $name, array $arguments = []): ?string
    {
        $response = $this->rpc('prompts/get', ['name' => $name, 'arguments' => (object) $arguments], $this->key[$who]);

        return $response->json('error') !== null || $response->json('result.isError') ? null : (string) $response->json('result.messages.0.content.text');
    }

    private function switches(string $more = 'off', string $records = 'off', string $actions = 'off', string $drafts = 'off'): void
    {
        Setting::set(Capability::More->key(), $more);
        Setting::set(Capability::Records->key(), $records);
        Setting::set(Capability::Actions->key(), $actions);
        DraftSwitch::set($drafts);
    }

    // ── Who is offered which ────────────────────────────────────────────────

    public function test_nothing_is_offered_before_sign_in(): void
    {
        $this->rpc('prompts/list')->assertUnauthorized();
    }

    public function test_with_every_switch_off_an_admin_has_the_report_that_needs_only_the_numbers_and_nobody_else_has_any(): void
    {
        $this->switches();

        $this->assertSame(['weekly_owner_report'], $this->prompts('admin'));
        $this->assertSame([], $this->prompts('leader'));
        $this->assertSame([], $this->prompts('agent'));
    }

    public function test_more_answers_adds_the_morning_check_for_an_admin_only(): void
    {
        foreach (['admins', 'on'] as $mode) {
            $this->switches(more: $mode);

            $this->assertSame(['morning_check', 'weekly_owner_report'], $this->prompts('admin'), $mode);
            $this->assertSame([], $this->prompts('leader'), $mode);
            $this->assertSame([], $this->prompts('agent'), $mode);
        }
    }

    public function test_leads_and_inquiries_adds_the_reviews_for_an_admin_and_three_for_agents_when_it_is_everyone(): void
    {
        $this->switches(records: 'admins');
        $this->assertSame(['listing_quality_review', 'quiet_agents_review', 'seller_lead_review', 'weekly_owner_report'], $this->prompts('admin'));
        $this->assertSame([], $this->prompts('agent'), 'admins only: an agent is not offered the inbox yet');

        $this->switches(records: 'on');
        $this->assertSame(['listing_quality_review', 'quiet_agents_review', 'seller_lead_review', 'weekly_owner_report'], $this->prompts('admin'));
        $this->assertSame(['find_for_a_client', 'fix_my_listings', 'reply_to_my_inquiries'], $this->prompts('agent'));
        $this->assertSame(['find_for_a_client', 'fix_my_listings', 'reply_to_my_inquiries'], $this->prompts('leader'));
    }

    public function test_a_listing_from_a_flyer_follows_the_prepared_listings_switch(): void
    {
        $this->switches();
        $this->assertNotContains('new_listing_from_flyer', $this->prompts('agent'));

        $this->switches(drafts: 'on');
        $this->assertContains('new_listing_from_flyer', $this->prompts('agent'));
        $this->assertContains('save_listing_draft', $this->tools('agent'));
    }

    public function test_a_prompt_that_is_not_offered_cannot_be_got_by_name_either(): void
    {
        $this->switches(more: 'admins');

        $this->assertNotNull($this->prompt('admin', 'morning_check'));
        $this->assertNull($this->prompt('agent', 'morning_check'));
        $this->assertNull($this->prompt('leader', 'seller_lead_review'));
        $this->assertNull($this->prompt('admin', 'seller_lead_review'), 'the switch for the records is off');
        $this->assertNull($this->prompt('admin', 'no_such_prompt'));
    }

    public function test_the_list_says_what_each_one_is_and_what_it_asks_for(): void
    {
        $this->switches(more: 'admins', records: 'admins');

        $prompts = collect($this->rpc('prompts/list', [], $this->key['admin'])->json('result.prompts'))->keyBy('name');

        $this->assertSame('Morning check', $prompts['morning_check']['title']);
        $this->assertNotSame('', $prompts['morning_check']['description']);
        $this->assertSame([], $prompts['morning_check']['arguments']);
        $this->assertSame([['name' => 'days', 'description' => $prompts['seller_lead_review']['arguments'][0]['description'], 'required' => false]], $prompts['seller_lead_review']['arguments']);
    }

    // ── What they say ───────────────────────────────────────────────────────

    public function test_a_prompt_is_a_message_from_the_person_and_changes_nothing(): void
    {
        $this->switches(more: 'admins');
        $before = [DB::table('settings')->count(), DB::table('mcp_calls')->count()];

        $response = $this->rpc('prompts/get', ['name' => 'morning_check', 'arguments' => (object) []], $this->key['admin']);

        $this->assertSame('user', $response->json('result.messages.0.role'));
        $this->assertSame('text', $response->json('result.messages.0.content.type'));
        $this->assertStringContainsString('fh_today', $response->json('result.messages.0.content.text'));
        $this->assertSame($before, [DB::table('settings')->count(), DB::table('mcp_calls')->count()]);
    }

    public function test_the_days_asked_for_are_kept_within_bounds(): void
    {
        $this->switches(records: 'admins');

        $this->assertStringContainsString('the last 7 days', (string) $this->prompt('admin', 'weekly_owner_report'));
        $this->assertStringContainsString('the last 14 days', (string) $this->prompt('admin', 'weekly_owner_report', ['days' => 14]));
        $this->assertStringContainsString('the last 30 days', (string) $this->prompt('admin', 'weekly_owner_report', ['days' => 999]));
        $this->assertStringContainsString('the last 7 days', (string) $this->prompt('admin', 'weekly_owner_report', ['days' => 'a lot']));
        $this->assertStringContainsString('the last 1 days', (string) $this->prompt('admin', 'seller_lead_review', ['days' => 0]));
        $this->assertStringContainsString('the last 90 days', (string) $this->prompt('admin', 'seller_lead_review', ['days' => 5000]));
        $this->assertStringContainsString('at least 365 days', (string) $this->prompt('admin', 'quiet_agents_review', ['days' => 9999]));
        $this->assertStringContainsString('45-day line', (string) $this->prompt('admin', 'quiet_agents_review'));
    }

    public function test_what_a_person_types_is_one_clean_line_cut_to_a_length(): void
    {
        $this->switches(records: 'on');

        $text = (string) $this->prompt('agent', 'find_for_a_client', ['client' => "a 2BR condo\u{200B} in <b>Cebu</b>\n\nunder 5M ".str_repeat('x', 900)]);

        $this->assertStringContainsString('The client is looking for: a 2BR condo in Cebu under 5M', $text);
        $this->assertStringNotContainsString("\u{200B}", $text);
        $this->assertStringNotContainsString('<b>', $text);
        $this->assertLessThan(1400, mb_strlen($text), 'the typed text is cut to 600 characters');

        $this->assertStringContainsString('Ask me what the client is looking for', (string) $this->prompt('agent', 'find_for_a_client'));
        $this->assertStringContainsString('Ask me what the client is looking for', (string) $this->prompt('agent', 'find_for_a_client', ['client' => "  \u{200B} "]));
    }

    public function test_the_weekly_report_says_which_numbers_have_no_earlier_period_as_the_registry_does(): void
    {
        $this->switches();

        $text = (string) $this->prompt('admin', 'weekly_owner_report');

        // As of now: live listings, inquiries answered, hanging inquiries, the median first reply. Not active agents, which has a span.
        $this->assertSame(1, preg_match('/no earlier period to compare with \(([^)]*)\)/', $text, $asOfNow), 'the prompt lists them');
        $this->assertSame('live listings, inquiries answered, hanging inquiries, the median first reply', $asOfNow[1]);
        $this->assertStringContainsString('active agents (agents.active)', $text, 'active agents is a number of its own');
        $this->assertSame('range', MetricRegistry::get('agents.active')['as_of']);
        $this->assertSame('now', MetricRegistry::get('inquiries.answered')['as_of']);
    }

    public function test_the_reply_prompt_mentions_saving_a_draft_only_when_the_person_has_that_tool(): void
    {
        $this->switches(records: 'on');
        $without = (string) $this->prompt('agent', 'reply_to_my_inquiries');
        $this->assertStringContainsString('my_inbox', $without);
        $this->assertStringNotContainsString('my_save_reply_draft', $without);
        $this->assertStringContainsString('You cannot send anything', $without);

        $this->switches(records: 'on', actions: 'on');
        $with = (string) $this->prompt('agent', 'reply_to_my_inquiries');
        $this->assertStringContainsString('my_save_reply_draft', $with);
        $this->assertStringNotContainsString('copy into the inquiry', $with);
    }

    public function test_the_market_prices_check_is_mentioned_only_when_the_person_has_that_tool(): void
    {
        $this->switches(records: 'on');

        $this->assertStringContainsString('my_market_prices', (string) $this->prompt('agent', 'find_for_a_client', ['client' => 'a house']));
    }

    public function test_the_listing_quality_prompts_follow_the_switch_name_their_own_tool_and_ask_for_nothing_that_changes_data(): void
    {
        $this->switches();
        $this->assertNull($this->prompt('admin', 'listing_quality_review'), 'the switch for the records is off');
        $this->assertNull($this->prompt('agent', 'fix_my_listings'));

        $this->switches(records: 'on');

        $admin = (string) $this->prompt('admin', 'listing_quality_review');
        $this->assertStringContainsString('fh_listing_quality', $admin);
        $this->assertStringContainsString('for the whole company', $admin);
        $this->assertStringContainsString('Do not change anything', $admin);
        $this->assertStringNotContainsString('my_listing_quality', $admin);

        // What the person types is their own words, one clean line cut to a length.
        $where = (string) $this->prompt('admin', 'listing_quality_review', ['where' => "the Cebu\u{200B} office <b>region</b>\n\n".str_repeat('x', 900)]);
        $this->assertStringContainsString('this part of the company: the Cebu office region', $where);
        $this->assertStringNotContainsString("\u{200B}", $where);
        $this->assertStringNotContainsString('<b>', $where);
        $this->assertLessThan(2200, mb_strlen($where));

        foreach (['agent', 'leader'] as $who) {
            $text = (string) $this->prompt($who, 'fix_my_listings');
            $this->assertStringContainsString('my_listing_quality', $text, $who);
            $this->assertStringNotContainsString('team_listing_quality', $text, $who);
            $this->assertStringNotContainsString('fh_listing_quality', $text, $who);
            $this->assertStringContainsString('Do not change anything', $text, $who);
            $this->assertStringContainsString('never invent a price', $text, $who);
        }

        // An agent's prompt is not an admin's, and the other way round.
        $this->assertNull($this->prompt('agent', 'listing_quality_review'));
        $this->assertNull($this->prompt('admin', 'fix_my_listings'));
    }

    // ── Everything a prompt names is real, and is offered to whoever is offered the prompt ──

    public function test_every_tool_and_number_a_prompt_names_is_real_and_offered_to_the_person_who_gets_it(): void
    {
        $everything = [
            'nothing' => [],
            'more' => ['more' => 'on'],
            'records admins' => ['records' => 'admins'],
            'records on' => ['records' => 'on'],
            'records and changes' => ['records' => 'on', 'actions' => 'on'],
            'all' => ['more' => 'on', 'records' => 'on', 'actions' => 'on', 'drafts' => 'on'],
        ];

        $named = 0;

        foreach ($everything as $label => $switches) {
            $this->switches(...$switches);

            foreach (array_keys($this->key) as $who) {
                $tools = $this->tools($who);

                foreach ($this->prompts($who) as $name) {
                    $text = (string) $this->prompt($who, $name, ['client' => 'a condo', 'days' => 7]);
                    $this->assertNotSame('', $text, "{$label}: {$who}: {$name}");

                    preg_match_all('/\b(?:fh|my|team)_[a-z_]+\b|\bsave_listing_draft\b/', $text, $tokens);

                    foreach (array_unique($tokens[0]) as $tool) {
                        $named++;
                        $this->assertContains($tool, $tools, "{$label}: {$who}: {$name} names {$tool}, which this person is not offered");
                    }

                    preg_match_all('/\b(?:listings|inquiries|deals|leads|agents|usage|briefs|audit|ats)\.[a-z_]+(?:\.[a-z_]+)?\b/', $text, $ids);

                    foreach (array_unique($ids[0]) as $metric) {
                        $named++;
                        $this->assertTrue(MetricRegistry::has($metric), "{$name} names the number {$metric}, which does not exist");
                    }
                }
            }
        }

        $this->assertGreaterThan(20, $named, 'the check read something');
    }

    public function test_no_prompt_names_a_tool_that_prepares_a_change_for_someone_to_confirm(): void
    {
        $this->switches(more: 'on', records: 'on', actions: 'on', drafts: 'on');

        foreach (array_keys($this->key) as $who) {
            foreach ($this->prompts($who) as $name) {
                $text = strtolower((string) $this->prompt($who, $name, ['client' => 'a condo']));

                $this->assertStringNotContainsString('_prepare', $text, "{$who}: {$name} would prepare a change");
                $this->assertDoesNotMatchRegularExpression('/\b(delete|approve|reject|publish|deactivate)\b.*\bfor me\b/', $text, "{$who}: {$name}");
            }
        }
    }
}
