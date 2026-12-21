<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentPulseController;
use App\Http\Controllers\AgentViewController;
use App\Http\Controllers\ListingViewController;
use App\Http\Controllers\PageBuilderController;
use App\Models\PageBuilder;
use App\Models\User;
use App\Services\Dashboard\AgentPulseService;
use App\Services\Dashboard\AgentViewDays;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The agent main dashboard's cards (AgentPulseService, GET /user/dashboard/pulse/{section}).
 *
 * What must hold: an agent sees only their own listings and the inquiries that are theirs to answer
 * (an inquiry reassigned to someone else is that agent's, an agent-to-agent one is nobody's lead), a
 * day is a Manila day, "this month" is compared with the same days of last month, and someone with no
 * agent profile gets zeros rather than everybody's orphaned rows. And the views of their public profile
 * and of their website: once per visitor per day, never a crawler, each on its own Manila day.
 *
 * "Today" is Nov 10, 2026, 2 PM Manila — so the 30 days start Oct 12, and last month's same days are
 * Oct 1 to 10.
 */
class AgentPulseTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private int $a1;

    private int $u1;

    private int $a2;

    private int $u2;

    /** @var array<string, int> */
    private array $l = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila'));

        $this->createExecutiveReportTables();
        (require database_path('migrations/2026_12_15_000002_create_agent_view_days_table.php'))->up();
        (require database_path('migrations/2026_12_15_000003_create_agent_view_sources_table.php'))->up();
        // The agent website, as far as its view counter goes.
        Schema::create('page_builder', function (Blueprint $t) {
            $t->id();
            $t->string('title')->default('');
            $t->string('slug')->unique();
            $t->unsignedBigInteger('clicks')->default(0);
            $t->unsignedBigInteger('impressions')->default(0);
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        // The columns these cards read that the Executive Report's trimmed schema leaves out.
        Schema::table('listings', fn (Blueprint $t) => $t->unsignedBigInteger('clicks')->default(0));
        Schema::table('property_attributes', function (Blueprint $t) {
            $t->unsignedInteger('bedroom_count')->nullable();
            $t->unsignedInteger('bathroom_count')->nullable();
        });
        Schema::table('agents', function (Blueprint $t) {
            $t->unsignedInteger('median_first_response_seconds')->nullable();
            $t->unsignedInteger('response_sample_size')->default(0);
        });
        Schema::create('listing_view_days', function (Blueprint $t) {
            $t->date('date');
            $t->unsignedBigInteger('listing_id');
            $t->unsignedInteger('views')->default(0);
            $t->primary(['date', 'listing_id']);
        });

        // A category added after the original three.
        DB::table('categories')->insert(['id' => 4, 'name' => 'Assume Balance']);

        [$this->a1, $this->u1] = $this->makeAgent(['median_first_response_seconds' => 5400, 'response_sample_size' => 3]);
        [$this->a2, $this->u2] = $this->makeAgent();
        $c1 = $this->makeUser(self::CLIENT);
        $c2 = $this->makeUser(self::CLIENT);
        $admin = $this->makeUser(self::ADMIN);

        // ── Agent 1's listings ──
        // Added an hour apart either side of Manila midnight: the same UTC date, two Manila days.
        $this->l['sale'] = $this->listing($this->a1, 40, ['added' => '2026-11-09 23:30']);
        $this->l['rent'] = $this->listing($this->a1, 10, ['added' => '2026-11-10 00:30', 'category' => 2]);
        $this->l['private'] = $this->listing($this->a1, 0, ['added' => '2026-10-05 10:00', 'visibility' => 'private']);
        $this->l['sold'] = $this->listing($this->a1, 5, ['added' => '2026-09-01 10:00', 'status' => 'sold', 'deal' => '2026-11-08']);
        $this->l['rented'] = $this->listing($this->a1, 0, ['added' => '2026-08-01 10:00', 'category' => 2, 'status' => 'rented', 'deal' => '2026-10-03']);
        // ── Agent 2's ──
        $this->l['other'] = $this->listing($this->a2, 99, ['added' => '2026-11-10 09:00']);
        $this->l['assume'] = $this->listing($this->a2, 0, ['added' => '2026-10-01 09:00', 'category' => 4]);

        foreach ([
            ['2026-11-09', 'sale', 7], ['2026-11-10', 'sale', 3], ['2026-11-10', 'rent', 2],
            ['2026-10-20', 'rent', 1],  // inside the 30 days, outside both month periods
            ['2026-10-05', 'sale', 4],  // last month's same days, before the 30 days
            ['2026-11-10', 'other', 50],
        ] as [$date, $key, $views]) {
            DB::table('listing_view_days')->insert(['date' => $date, 'listing_id' => $this->l[$key], 'views' => $views]);
        }

        // ── Views of agent 1's profile and website (and of agent 2's profile) ──
        foreach ([
            ['2026-11-10', $this->a1, 'profile', 4], ['2026-11-09', $this->a1, 'profile', 2],
            ['2026-10-05', $this->a1, 'profile', 3],  // last month's same days, before the 30 days
            ['2026-11-10', $this->a1, 'website', 6],
            ['2026-11-10', $this->a2, 'profile', 9],
        ] as [$date, $agentId, $surface, $views]) {
            DB::table('agent_view_days')->insert(['date' => $date, 'agent_id' => $agentId, 'surface' => $surface, 'views' => $views]);
        }
        // The website's own running total is older than the daily counts.
        DB::table('page_builder')->insert(['slug' => 'agent-one', 'agent_id' => $this->a1, 'impressions' => 120, 'clicks' => 45]);

        // ── Inquiries addressed to agent 1 ──
        $mine = ['agent_user_id' => $this->u1];
        // Answered in 30 minutes.
        $this->makeInquiry($this->l['sale'], $c1, '2026-11-10 09:00', $mine, [[$this->u1, '2026-11-10 09:30']]);
        // Reached the agent, nobody answered.
        $this->makeInquiry($this->l['sale'], $c2, '2026-11-09 10:00', $mine);
        // Still waiting for review.
        $this->makeInquiry($this->l['rent'], $c1, '2026-11-08 10:00', $mine + ['status' => 'pending']);
        // A direct message an admin answered for them.
        $this->makeDirectMessage($this->u1, $c2, '2026-11-07 10:00', [[$admin, '2026-11-07 11:00']]);
        // Last month's same days (and older than the 30 days): never answered.
        $this->makeInquiry($this->l['sale'], $c1, '2026-10-04 10:00', $mine);

        // ── Not agent 1's ──
        // On their listing, but reassigned to agent 2.
        $this->makeInquiry($this->l['sale'], $c2, '2026-11-10 10:00', ['agent_user_id' => $this->u2]);
        // Agent to agent: not a client lead.
        $this->makeInquiry($this->l['sale'], $this->u2, '2026-11-10 11:00', $mine);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function listing(int $agentId, int $clicks, array $o): int
    {
        $id = $this->makeListing($agentId, $o);
        DB::table('listings')->where('id', $id)->update(['clicks' => $clicks]);

        return $id;
    }

    private function section(string $name, ?int $agentId = null, ?int $userId = null): array
    {
        return app(AgentPulseService::class)->section($name, $agentId ?? $this->a1, $userId ?? $this->u1);
    }

    public function test_overview_is_the_agents_own_last_30_manila_days(): void
    {
        $series = collect($this->section('overview')['series'])->keyBy('date');

        $this->assertCount(30, $series);
        $this->assertSame('2026-10-12', $series->keys()->first());
        $this->assertSame('2026-11-10', $series->keys()->last());

        // The two listings share a UTC date; each lands on its own Manila day.
        $this->assertSame(['date' => '2026-11-09', 'listings' => 1, 'inquiries' => 1, 'deals' => 0, 'views' => 7, 'profile_views' => 2, 'website_views' => 0], $series['2026-11-09']);
        // Agent 2's listing, its 50 views and the two inquiries that are not agent 1's stay out.
        $this->assertSame(['date' => '2026-11-10', 'listings' => 1, 'inquiries' => 1, 'deals' => 0, 'views' => 5, 'profile_views' => 4, 'website_views' => 6], $series['2026-11-10']);
        $this->assertSame(['date' => '2026-11-08', 'listings' => 0, 'inquiries' => 1, 'deals' => 1, 'views' => 0, 'profile_views' => 0, 'website_views' => 0], $series['2026-11-08']);
        $this->assertSame(1, $series['2026-10-20']['views']);
    }

    public function test_this_month_is_compared_with_the_same_days_last_month(): void
    {
        $month = $this->section('overview')['month'];

        $this->assertSame(10, $month['days']);
        // Unreplied: the one nobody answered and the one still waiting for review.
        $this->assertSame(['listings' => 2, 'inquiries' => 4, 'unreplied' => 2, 'deals' => 1, 'views' => 12, 'profile_views' => 6, 'website_views' => 6], $month['current']);
        $this->assertSame(['listings' => 1, 'inquiries' => 1, 'unreplied' => 1, 'deals' => 1, 'views' => 4, 'profile_views' => 3, 'website_views' => 0], $month['previous']);
    }

    public function test_lead_handling_counts_what_reached_the_agent_and_what_they_answered(): void
    {
        $this->assertSame([
            'inquiries_30d' => 4,
            'answered_30d' => 1,
            // Reached them and they have not written: the unanswered one, and the one an admin answered.
            'unanswered_30d' => 2,
            'answered_pct' => 33,
            'pending_review' => 1,
            'median_first_response_seconds' => 5400,
        ], $this->section('leads'));
    }

    public function test_replies_are_all_time_and_only_the_agents_own_inquiries(): void
    {
        $replies = $this->section('replies');

        $this->assertSame(['replied' => 1, 'other_replied' => 0, 'no_reply' => 2, 'pending' => 1, 'other' => 0], $replies['places']['listing']);
        $this->assertSame(['replied' => 0, 'other_replied' => 1, 'no_reply' => 0, 'pending' => 0, 'other' => 0], $replies['places']['agent_profile']);
        $this->assertSame(['replied' => 1, 'median_minutes' => 30, 'within_hour' => 1, 'within_day' => 1], $replies['speed']['all']);

        // The reassigned inquiry is agent 2's — their only one.
        $theirs = $this->section('replies', $this->a2, $this->u2);
        $this->assertSame(1, array_sum($theirs['places']['listing']));
        $this->assertSame(1, $theirs['places']['listing']['no_reply']);
    }

    public function test_live_listings_are_the_agents_public_active_ones_by_category(): void
    {
        $this->assertSame([
            ['category' => 'For Sale', 'live' => 1, 'new_7d' => 1],
            ['category' => 'For Rent', 'live' => 1, 'new_7d' => 1],
            ['category' => 'Foreclosed', 'live' => 0, 'new_7d' => 0],
            ['category' => 'Assume Balance', 'live' => 0, 'new_7d' => 0],
        ], $this->section('shelf'));
    }

    public function test_a_category_added_after_the_first_three_is_counted_too(): void
    {
        // Agent 2's Assume Balance listing: live, and one of their two listings.
        $shelf = collect($this->section('shelf', $this->a2, $this->u2))->keyBy('category');
        $this->assertSame(['category' => 'Assume Balance', 'live' => 1, 'new_7d' => 0], $shelf['Assume Balance']);
        $this->assertSame(1, $shelf['For Sale']['live']);

        // It was added on Oct 1 — in last month's same days.
        $this->assertSame(1, $this->section('overview', $this->a2, $this->u2)['month']['previous']['listings']);
    }

    public function test_recent_deals_are_the_agents_own_newest_first(): void
    {
        $deals = $this->section('deals');

        $this->assertSame([['sold', '2026-11-08'], ['rented', '2026-10-03']], array_map(fn ($d) => [$d['status'], $d['date']], $deals));
        $this->assertSame('For Rent', $deals[1]['category']);
        $this->assertSame([], $this->section('deals', $this->a2, $this->u2));
    }

    public function test_most_viewed_listings_all_time_and_over_the_last_30_days(): void
    {
        $views = $this->section('views');

        $this->assertSame(55, $views['total']);
        $this->assertSame('2026-10-05', $views['tracked_since']);
        $this->assertSame(
            [[$this->l['sale'], 40], [$this->l['rent'], 10], [$this->l['sold'], 5]],
            array_map(fn ($r) => [$r['id'], $r['views']], $views['top']['all_time']),
        );
        // Oct 5's views are older than the 30 days.
        $this->assertSame(
            [[$this->l['sale'], 10], [$this->l['rent'], 3]],
            array_map(fn ($r) => [$r['id'], $r['views']], $views['top']['last_30d']),
        );
    }

    public function test_the_profile_and_the_website_each_have_their_views_inquiries_and_replies(): void
    {
        $c = $this->makeUser(self::CLIENT);
        // From the profile: one the agent answered in 20 minutes, one nobody answered, and an old one
        // (before the 30 days) that an admin answered. The setUp one, too — an admin answered it.
        $this->makeDirectMessage($this->u1, $c, '2026-11-09 08:00', [[$this->u1, '2026-11-09 08:20']]);
        $this->makeDirectMessage($this->u1, $c, '2026-11-08 08:00');
        $this->makeDirectMessage($this->u1, $c, '2026-09-01 08:00', [[$this->makeUser(self::ADMIN), '2026-09-01 09:00']]);
        // From the website: one, not answered.
        $this->makeDirectMessage($this->u1, $c, '2026-11-10 08:00', [], 'agent_page');
        // Before the source was recorded: belongs to neither page.
        $this->makeDirectMessage($this->u1, $c, '2026-08-01 08:00', [], null);
        // Another agent's.
        $this->makeDirectMessage($this->u2, $c, '2026-11-10 08:00');

        $pages = $this->section('pages');

        // Every profile view counted so far, the last 30 days of them, and since when they are counted.
        $this->assertSame(['total' => 9, 'last_30d' => 6, 'since' => '2026-10-05'], $pages['profile']['views']);
        $this->assertSame([
            'replied' => 1, 'other_replied' => 2, 'no_reply' => 1, 'pending' => 0, 'other' => 0,
            'total' => 4, 'last_30d' => 3, 'median_minutes' => 20,
        ], $pages['profile']['inquiries']);

        // The website's own running total, not just the days counted.
        $this->assertTrue($pages['website']['has_site']);
        $this->assertSame(['total' => 120, 'last_30d' => 6, 'since' => '2026-11-10'], $pages['website']['views']);
        // The clicks (the public pages' "views") are their own number, apart from the views.
        $this->assertSame(['total' => 45], $pages['website']['clicks']);
        $this->assertSame([
            'replied' => 0, 'other_replied' => 0, 'no_reply' => 1, 'pending' => 0, 'other' => 0,
            'total' => 1, 'last_30d' => 1, 'median_minutes' => null,
        ], $pages['website']['inquiries']);

        $this->assertSame(1, $pages['unrecorded']);
        $this->assertSame('2026-10-12', $pages['window_start']);

        // Agent 2: their own profile views and their one direct message, no website.
        $theirs = $this->section('pages', $this->a2, $this->u2);
        $this->assertSame(9, $theirs['profile']['views']['total']);
        $this->assertSame(1, $theirs['profile']['inquiries']['no_reply']);
        $this->assertFalse($theirs['website']['has_site']);
        $this->assertSame(0, $theirs['website']['views']['total']);
        $this->assertSame(0, $theirs['website']['clicks']['total']);
    }

    /**
     * A visitor's request to a tracking endpoint. `$lead` is what the page sends about where they came
     * from: their last outside arrival (as an inquiry sends it).
     */
    private function visit(string $device, string $agent = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) Chrome/131.0 Mobile Safari/537.36', ?array $lead = null): Request
    {
        $body = ['device_id' => $device] + ($lead ? ['lead' => ['last' => $lead + ['at' => '2026-11-10T01:00:00Z']]] : []);

        return Request::create('/api/track', 'POST', $body, server: ['HTTP_USER_AGENT' => $agent, 'REMOTE_ADDR' => '203.0.113.7']);
    }

    /** @return array<string, int> channel → views recorded for that agent and surface on a day */
    private function sourcesToday(int $agentId, string $surface, string $date = '2026-11-10'): array
    {
        return DB::table('agent_view_sources')->where(['date' => $date, 'agent_id' => $agentId, 'surface' => $surface])
            ->orderBy('channel')->pluck('views', 'channel')->map(fn ($n) => (int) $n)->all();
    }

    public function test_a_listing_view_counts_once_per_visitor_per_day_under_where_they_came_from(): void
    {
        $phone = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) Chrome/131.0 Mobile Safari/537.36';
        $open = fn (Request $r, ?int $id = null) => app(ListingViewController::class)($r, $id ?? $this->l['rent'], app(AgentViewDays::class))->getStatusCode();

        $this->assertSame(200, $open($this->visit('phone-a', $phone, ['utm_source' => 'facebook'])));
        $this->assertSame(200, $open($this->visit('phone-a', $phone, ['utm_source' => 'facebook']))); // the same visitor again
        $this->assertSame(200, $open($this->visit('phone-b', $phone, ['referrer_host' => 'www.google.com'])));
        $this->assertSame(200, $open($this->visit('phone-c'))); // says nothing about where they came from
        $open($this->visit('bot', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));

        // Three people: the running total (10 before), the day (2 before) and their channels.
        $this->assertSame(13, (int) DB::table('listings')->where('id', $this->l['rent'])->value('clicks'));
        $this->assertSame(5, (int) DB::table('listing_view_days')->where(['date' => '2026-11-10', 'listing_id' => $this->l['rent']])->value('views'));
        $this->assertSame(['direct' => 1, 'facebook' => 1, 'google' => 1], $this->sourcesToday($this->a1, 'listing'));

        // The same visitor on another of the agent's listings is another view.
        $open($this->visit('phone-a', $phone, ['utm_source' => 'facebook']), $this->l['sale']);
        $this->assertSame(['direct' => 1, 'facebook' => 2, 'google' => 1], $this->sourcesToday($this->a1, 'listing'));

        // An arrival over 30 days old did not bring them here today: direct.
        $old = Request::create('/api/track', 'POST', ['device_id' => 'phone-d', 'lead' => ['last' => ['utm_source' => 'facebook', 'at' => '2026-09-01T01:00:00Z']]], server: ['HTTP_USER_AGENT' => $phone]);
        $open($old);
        $this->assertSame(2, $this->sourcesToday($this->a1, 'listing')['direct']);

        $this->assertSame(404, $open($this->visit('phone-a'), 999999));
    }

    public function test_profile_and_website_views_are_filed_under_their_source_too(): void
    {
        $phone = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) Chrome/131.0 Mobile Safari/537.36';
        $views = app(AgentViewDays::class);

        app(AgentViewController::class)($this->visit('phone-a', $phone, ['click_id' => 'fbclid']), $this->a1, $views);
        app(AgentViewController::class)($this->visit('phone-b'), $this->a1, $views);
        app(PageBuilderController::class)->trackImpression($this->visit('phone-a', $phone, ['utm_source' => 'chatgpt.com']), 'agent-one');

        $this->assertSame(['direct' => 1, 'facebook' => 1], $this->sourcesToday($this->a1, 'profile'));
        $this->assertSame(['chatgpt' => 1], $this->sourcesToday($this->a1, 'website'));
    }

    public function test_traffic_source_is_the_last_30_days_by_channel_for_each_of_the_agents_pages(): void
    {
        foreach ([
            ['2026-11-10', $this->a1, 'listing', 'google', 5], ['2026-11-09', $this->a1, 'listing', 'google', 2],
            ['2026-11-10', $this->a1, 'listing', 'facebook', 3], ['2026-11-10', $this->a1, 'listing', 'direct', 3],
            ['2026-10-01', $this->a1, 'listing', 'bing', 40],   // before the 30 days
            ['2026-11-10', $this->a1, 'profile', 'direct', 2],
            ['2026-11-10', $this->a2, 'website', 'facebook', 9], // another agent's
        ] as [$date, $agentId, $surface, $channel, $views]) {
            DB::table('agent_view_sources')->insert(['date' => $date, 'agent_id' => $agentId, 'surface' => $surface, 'channel' => $channel, 'views' => $views]);
        }

        $sources = $this->section('sources');

        $this->assertSame('2026-10-12', $sources['window_start']);
        $this->assertSame('2026-10-01', $sources['since']);
        // Most views first; a tie goes by name.
        $this->assertSame([
            'total' => 13,
            'channels' => [
                ['channel' => 'google', 'label' => 'Google', 'views' => 7],
                ['channel' => 'direct', 'label' => 'Direct', 'views' => 3],
                ['channel' => 'facebook', 'label' => 'Facebook', 'views' => 3],
            ],
        ], $sources['listing']);
        $this->assertSame(['total' => 2, 'channels' => [['channel' => 'direct', 'label' => 'Direct', 'views' => 2]]], $sources['profile']);
        $this->assertSame(['total' => 0, 'channels' => []], $sources['website']);

        $nobody = app(AgentPulseService::class)->section('sources', null, $this->makeUser(self::EDITOR));
        $this->assertSame(0, $nobody['listing']['total'] + $nobody['profile']['total'] + $nobody['website']['total']);
    }

    private function viewsToday(int $agentId, string $surface, string $date = '2026-11-10'): int
    {
        return (int) DB::table('agent_view_days')->where(['date' => $date, 'agent_id' => $agentId, 'surface' => $surface])->value('views');
    }

    public function test_a_profile_view_counts_once_per_visitor_per_day(): void
    {
        $open = fn (Request $r) => app(AgentViewController::class)($r, $this->a2, app(AgentViewDays::class))->getStatusCode();

        $this->assertSame(200, $open($this->visit('phone-a')));
        $this->assertSame(200, $open($this->visit('phone-a'))); // the same visitor again
        $this->assertSame(200, $open($this->visit('phone-b')));
        // 9 were there; two new visitors.
        $this->assertSame(11, $this->viewsToday($this->a2, 'profile'));

        // Tomorrow the same visitor counts again, on tomorrow's row.
        Carbon::setTestNow(Carbon::parse('2026-11-11 08:00', 'Asia/Manila'));
        $open($this->visit('phone-a'));
        $this->assertSame(1, $this->viewsToday($this->a2, 'profile', '2026-11-11'));
        $this->assertSame(11, $this->viewsToday($this->a2, 'profile'));
    }

    public function test_a_crawler_is_not_a_view_and_an_unknown_agent_is_not_found(): void
    {
        $views = app(AgentViewDays::class);

        foreach (['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 AppleWebKit/537.36 (compatible; GPTBot/1.2)', 'Mozilla/5.0 HeadlessChrome/131.0', ''] as $n => $agent) {
            $this->assertFalse($views->recordOncePerDay($this->visit("bot-{$n}", $agent), $this->a2, AgentViewDays::PROFILE));
        }
        // A phone whose model name happens to contain "bot" is a person.
        $this->assertTrue($views->recordOncePerDay($this->visit('cubot', 'Mozilla/5.0 (Linux; Android 12; CUBOT_X50) Chrome/120.0 Mobile Safari/537.36'), $this->a2, AgentViewDays::PROFILE));
        $this->assertSame(10, $this->viewsToday($this->a2, 'profile'));

        $this->assertSame(404, app(AgentViewController::class)($this->visit('phone-a'), 999999, $views)->getStatusCode());
    }

    public function test_every_profile_click_of_a_person_counts_and_is_never_a_view(): void
    {
        $tap = fn (Request $r, ?int $agent = null) => app(AgentViewController::class)->click($r, $agent ?? $this->a2, app(AgentViewDays::class))->getStatusCode();

        $this->assertSame(200, $tap($this->visit('phone-a')));
        $this->assertSame(200, $tap($this->visit('phone-a'))); // the same device again: clicks are not limited to one a day
        $this->assertSame(200, $tap($this->visit('phone-b')));
        $this->assertSame(200, $tap($this->visit('bot-1', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'))); // answered, not counted
        $this->assertSame(404, $tap($this->visit('phone-a'), 999999));

        // Three clicks by people; the profile's views did not move, and no traffic source was filed for a click.
        $this->assertSame(3, $this->viewsToday($this->a2, 'profile_click'));
        $this->assertSame(9, $this->viewsToday($this->a2, 'profile'));
        $this->assertSame(0, DB::table('agent_view_sources')->where('surface', 'profile_click')->count());

        // On the dashboard: clicks beside the views, each its own number.
        $pages = $this->section('pages', $this->a2, $this->u2);
        $this->assertSame(['total' => 3, 'since' => '2026-11-10'], $pages['profile']['clicks']);
        $this->assertSame(9, $pages['profile']['views']['total']);
    }

    public function test_a_website_view_is_counted_on_its_day_with_the_running_total(): void
    {
        $open = fn (string $device) => app(PageBuilderController::class)->trackImpression($this->visit($device), 'agent-one');

        $open('phone-a');
        $open('phone-a'); // the same visitor again
        $open('phone-b');

        // 6 were there; the running total and today's count move together.
        $this->assertSame(8, $this->viewsToday($this->a1, 'website'));
        $this->assertSame(122, (int) DB::table('page_builder')->where('slug', 'agent-one')->value('impressions'));
        // Opening the website is a click as well, every time: three openings, three clicks (45 were there), while the
        // views above counted each device once.
        $this->assertSame(48, (int) DB::table('page_builder')->where('slug', 'agent-one')->value('clicks'));

        // A tap on a contact button afterwards is one more click, and no view.
        app(PageBuilderController::class)->trackClick($this->visit('phone-a'), 'agent-one');
        $this->assertSame(49, (int) DB::table('page_builder')->where('slug', 'agent-one')->value('clicks'));
        $this->assertSame(122, (int) DB::table('page_builder')->where('slug', 'agent-one')->value('impressions'));
    }

    public function test_every_tap_on_the_card_or_a_contact_button_is_a_click_and_adds_no_view(): void
    {
        $tap = fn (Request $r) => app(PageBuilderController::class)->trackClick($r, 'agent-one')->getStatusCode();
        $page = fn (string $column) => (int) DB::table('page_builder')->where('slug', 'agent-one')->value($column);

        $this->assertSame(200, $tap($this->visit('phone-a')));
        $this->assertSame(200, $tap($this->visit('phone-a'))); // the same device again: it counts again
        $this->assertSame(200, $tap($this->visit('phone-b')));
        $this->assertSame(200, $tap($this->visit('bot-1', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'))); // answered, not counted
        $this->assertSame(404, app(PageBuilderController::class)->trackClick($this->visit('phone-a'), 'no-such-page')->getStatusCode());

        // 45 were there; three taps by people. A tap is not a view: neither the running total nor today's views moved.
        $this->assertSame(48, $page('clicks'));
        $this->assertSame(120, $page('impressions'));
        $this->assertSame(6, $this->viewsToday($this->a1, 'website'));
    }

    public function test_a_view_is_one_a_day_for_a_device_whatever_network_it_is_on_while_every_click_counts(): void
    {
        $phone = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) Chrome/131.0 Mobile Safari/537.36';
        $from = fn (string $device, string $ip) => Request::create('/api/track', 'POST', ['device_id' => $device], server: ['HTTP_USER_AGENT' => $phone, 'REMOTE_ADDR' => $ip]);
        $open = fn (Request $r) => app(PageBuilderController::class)->trackImpression($r, 'agent-one');
        $tap = fn (Request $r) => app(PageBuilderController::class)->trackClick($r, 'agent-one');
        $page = fn (string $column) => (int) DB::table('page_builder')->where('slug', 'agent-one')->value($column);

        // The same phone at home, then on mobile data: ONE view that day. Its clicks all count: two openings, two taps.
        foreach (['203.0.113.7', '198.51.100.20'] as $ip) {
            $open($from('phone-a', $ip));
            $tap($from('phone-a', $ip));
        }
        $this->assertSame(121, $page('impressions'));
        $this->assertSame(49, $page('clicks'));

        // Another phone of the same model on the same Wi-Fi is another visitor: its own view, and two more clicks.
        $open($from('phone-b', '203.0.113.7'));
        $tap($from('phone-b', '203.0.113.7'));
        $this->assertSame(122, $page('impressions'));
        $this->assertSame(51, $page('clicks'));
    }

    public function test_most_viewed_orders_the_websites_by_their_views_and_clicks_is_a_sort_of_its_own(): void
    {
        DB::table('page_builder')->insert([
            ['slug' => 'many-views', 'agent_id' => $this->a2, 'impressions' => 900, 'clicks' => 5],
            ['slug' => 'many-clicks', 'agent_id' => $this->a2, 'impressions' => 10, 'clicks' => 500],
        ]);
        $sorted = fn (string $by) => (function () use ($by) {
            $query = PageBuilder::query();
            $this->applyPageSort($query, Request::create('/api/page/agents', 'GET', ['sort_by' => $by, 'sort_dir' => 'desc']));

            return $query->pluck('slug')->all();
        })->call(app(PageBuilderController::class));

        $this->assertSame(['many-views', 'agent-one', 'many-clicks'], $sorted('views'));
        $this->assertSame(['many-clicks', 'agent-one', 'many-views'], $sorted('clicks'));
    }

    public function test_someone_with_no_agent_profile_gets_zeros(): void
    {
        $nobody = $this->makeUser(self::EDITOR);
        $pulse = app(AgentPulseService::class);

        $overview = $pulse->section('overview', null, $nobody);
        $this->assertSame(0, array_sum(array_column($overview['series'], 'listings')));
        $this->assertSame(['listings' => 0, 'inquiries' => 0, 'unreplied' => 0, 'deals' => 0, 'views' => 0, 'profile_views' => 0, 'website_views' => 0], $overview['month']['current']);
        $this->assertSame(0, array_sum(array_column($pulse->section('shelf', null, $nobody), 'live')));
        $this->assertSame([], $pulse->section('deals', null, $nobody));
        $this->assertSame(['total' => 0, 'tracked_since' => '2026-10-05', 'top' => ['all_time' => [], 'last_30d' => []]], $pulse->section('views', null, $nobody));
        $pages = $pulse->section('pages', null, $nobody);
        $this->assertSame(['total' => 0, 'last_30d' => 0, 'since' => '2026-10-05'], $pages['profile']['views']);
        $this->assertFalse($pages['website']['has_site']);
        $this->assertSame(0, $pages['profile']['inquiries']['total'] + $pages['website']['inquiries']['total'] + $pages['unrecorded']);
        $this->assertNull($pulse->section('leads', null, $nobody)['answered_pct']);
    }

    public function test_the_endpoint_serves_the_signed_in_users_own_figures(): void
    {
        $request = Request::create('/api/user/dashboard/pulse/shelf', 'GET');
        $request->setUserResolver(fn () => User::query()->findOrFail($this->u2));

        $shelf = app(AgentPulseController::class)($request, app(AgentPulseService::class), 'shelf')->getData(true);

        // Agent 2 has one listing, live and for sale.
        $this->assertSame(['category' => 'For Sale', 'live' => 1, 'new_7d' => 1], $shelf[0]);
        $this->assertSame(0, $shelf[1]['live']);
    }
}
