<?php

namespace App\Services\Dashboard;

use App\Models\PageBuilder;
use App\Services\User\ClientInsightsService;
use App\Support\LeadChannel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The agent main dashboard's pulse: the admin dashboard's cards (OwnerPulseService) for ONE agent's
 * own listings and inquiries — GET /user/dashboard/pulse/{section}. The site-wide cards (traffic, AI
 * visibility, the agent force, where visitors come from, most active) have no agent version.
 *
 * "Own" is: listings whose listings.agent_id is the agent, and client inquiries that are the agent's
 * to answer (ClientInsightsService — the conversation's assigned agent for a listing inquiry, the
 * chat's target for a direct one; agent-to-agent inquiries are not counted).
 *
 * Days are Manila days. They are bucketed here in PHP — one agent's rows are few — so nothing depends
 * on the database's time-zone functions.
 */
class AgentPulseService
{
    private const TZ = 'Asia/Manila';

    private const DEALS = ['sold', 'rented', 'leased'];

    /** Rows in "Recent deals" and "Most viewed listings" (they show ~5 and scroll for the rest). */
    private const ROWS = 20;

    /** One per dashboard card, each served on its own so a card shows as soon as its data is ready. */
    public const SECTIONS = ['overview', 'leads', 'replies', 'shelf', 'deals', 'views', 'pages', 'sources'];

    public function __construct(private ClientInsightsService $clients, private AgentViewDays $agentViews) {}

    /**
     * One card's data. $agentId is the caller's agents.id (null when they have no agent profile:
     * every listing figure is then zero); $userId is their users.id, which inquiries are addressed to.
     */
    public function section(string $name, ?int $agentId, int $userId): array
    {
        $today = CarbonImmutable::now(self::TZ)->startOfDay();

        return match ($name) {
            'overview' => $this->overview($today, $agentId, $userId),
            'leads' => $this->leads($today, $agentId, $userId),
            // All time, the same rules as the admin's "Did the agent reply?".
            'replies' => $this->clients->repliesForAgent($userId),
            'shelf' => $this->shelf($agentId),
            'deals' => $this->recentDeals($agentId),
            'views' => $this->views($today->subDays(29), $agentId),
            'pages' => $this->pages($today, $agentId, $userId),
            'sources' => $this->sources($today->subDays(29), $today, $agentId),
            default => throw new \InvalidArgumentException("Unknown pulse section [{$name}]"),
        };
    }

    /** Performance Overview (the last 30 days, per day) and This Month against the same days last month. */
    private function overview(CarbonImmutable $today, ?int $agentId, int $userId): array
    {
        $from30 = $today->subDays(29);
        $mtdStart = $today->startOfMonth();
        $days = $today->day;
        $prevStart = $mtdStart->subMonth();
        $prevEnd = $prevStart->addDays(min($days, $prevStart->daysInMonth) - 1);
        $from = $prevStart->lt($from30) ? $prevStart : $from30;
        $between = [$from->utc(), $today->endOfDay()->utc()];

        $inquiries = $this->clients->inquiriesForAgent($userId, $between);

        $byDay = [
            'listings' => $this->perDay($this->listings($agentId)->whereBetween('listings.created_at', $between)->pluck('listings.created_at')),
            'inquiries' => $this->perDay($inquiries->pluck('created_at')),
            // Nobody but the client has written (the assistant's automatic reply is not an answer).
            'unreplied' => $this->perDay($inquiries->filter(fn ($r) => $r->status !== null && ! $r->anyone_replied)->pluck('created_at')),
            'deals' => $this->dealDays($agentId, $from, $today),
            'views' => $this->viewDays($agentId, $from, $today),
        ];
        // Their public profile and their website, counted per day since agent_view_days was added.
        $pages = $agentId ? $this->agentViews->perDay($agentId, $from->toDateString(), $today->toDateString()) : [];
        $byDay['profile_views'] = $pages[AgentViewDays::PROFILE] ?? [];
        $byDay['website_views'] = $pages[AgentViewDays::WEBSITE] ?? [];

        $series = [];
        for ($d = $from30; $d->lte($today); $d = $d->addDay()) {
            $k = $d->toDateString();
            $series[] = [
                'date' => $k,
                'listings' => $byDay['listings'][$k] ?? 0,
                'inquiries' => $byDay['inquiries'][$k] ?? 0,
                'deals' => $byDay['deals'][$k] ?? 0,
                'views' => $byDay['views'][$k] ?? 0,
                'profile_views' => $byDay['profile_views'][$k] ?? 0,
                'website_views' => $byDay['website_views'][$k] ?? 0,
            ];
        }

        $month = function (CarbonImmutable $start, CarbonImmutable $end) use ($byDay): array {
            $out = [];
            foreach (['listings', 'inquiries', 'unreplied', 'deals', 'views', 'profile_views', 'website_views'] as $metric) {
                $out[$metric] = 0;
                for ($d = $start; $d->lte($end); $d = $d->addDay()) {
                    $out[$metric] += $byDay[$metric][$d->toDateString()] ?? 0;
                }
            }

            return $out;
        };

        return [
            'as_of' => CarbonImmutable::now(self::TZ)->toIso8601String(),
            'series' => $series,
            'month' => ['current' => $month($mtdStart, $today), 'previous' => $month($prevStart, $prevEnd), 'days' => $days],
        ];
    }

    /**
     * Lead handling, last 30 days: the inquiries sent to the agent, how many reached them and they
     * answered or have not, how many still wait for review, and their usual first-reply time (the
     * stored response metric, the one the admin's card takes its median from).
     */
    private function leads(CarbonImmutable $today, ?int $agentId, int $userId): array
    {
        $rows = $this->clients->inquiriesForAgent($userId, [$today->subDays(29)->utc(), $today->endOfDay()->utc()]);
        $reached = $rows->filter(fn ($r) => ClientInsightsService::reached($r));
        $answered = $reached->filter(fn ($r) => $r->agent_replied)->count();
        $unanswered = $reached->count() - $answered;

        $metric = $agentId
            ? DB::table('agents')->where('id', $agentId)->first(['median_first_response_seconds', 'response_sample_size'])
            : null;

        return [
            'inquiries_30d' => $rows->count(),
            'answered_30d' => $answered,
            'unanswered_30d' => $unanswered,
            'answered_pct' => $reached->count() > 0 ? (int) round($answered / $reached->count() * 100) : null,
            'pending_review' => $rows->where('status', 'pending')->count(),
            'median_first_response_seconds' => $metric && $metric->response_sample_size > 0 && $metric->median_first_response_seconds !== null
                ? (int) $metric->median_first_response_seconds
                : null,
        ];
    }

    /** Live listings (public, active property) by category, and how many are new in the last 7 days. */
    private function shelf(?int $agentId): array
    {
        $rows = $this->listings($agentId)
            ->where('listings.visibility', 'public')->where('properties.status', 'active')
            ->selectRaw('categories.name as category, COUNT(*) as n, SUM(CASE WHEN listings.created_at >= ? THEN 1 ELSE 0 END) as new7', [now()->subDays(7)])
            ->groupBy('categories.name')->get()->keyBy('category');

        return array_map(fn ($c) => ['category' => $c, 'live' => (int) ($rows[$c]->n ?? 0), 'new_7d' => (int) ($rows[$c]->new7 ?? 0)], $this->categories());
    }

    /**
     * Every listing category, in the table's own order (For Sale, For Rent, Foreclosed, Assume Balance,
     * and whatever is added later) — read, not listed here, so a new one is never left out.
     *
     * @return array<int, string>
     */
    private function categories(): array
    {
        return DB::table('categories')->orderBy('id')->pluck('name')->all();
    }

    /** The agent's latest listings marked sold, rented or leased. */
    private function recentDeals(?int $agentId): array
    {
        return $this->deals($agentId)
            ->leftJoin('categories', 'categories.id', '=', 'listings.category_id')
            ->orderByDesc('properties.status_change_date')->orderByDesc('properties.id')
            ->limit(self::ROWS)
            ->get(['properties.status', 'properties.status_change_date as date', 'listings.name', 'listings.slug', 'listings.price', 'categories.name as category'])
            ->map(fn ($r) => [
                'status' => $r->status,
                'date' => substr((string) $r->date, 0, 10),
                'listing' => $r->name,
                'slug' => $r->slug,
                'price' => $r->price !== null ? (float) $r->price : null,
                'category' => $r->category,
            ])->all();
    }

    /**
     * The agent's most viewed listings — all time (listings.clicks) and over the last 30 days
     * (listing_view_days, empty until it has history) — and their views in total.
     */
    private function views(CarbonImmutable $from30, ?int $agentId): array
    {
        $own = fn () => $this->own(
            DB::table('listings')->leftJoin('categories', 'categories.id', '=', 'listings.category_id')->whereNull('listings.deleted_at'),
            $agentId,
        );
        $row = fn ($r) => [
            'id' => (int) $r->id,
            'listing' => $r->name,
            'slug' => $r->slug,
            'category' => $r->category,
            'price' => $r->price !== null ? (float) $r->price : null,
            'views' => (int) $r->views,
        ];

        $allTime = $own()->where('listings.clicks', '>', 0)
            ->orderByDesc('listings.clicks')->orderBy('listings.id')->limit(self::ROWS)
            ->get(['listings.id', 'listings.name', 'listings.slug', 'listings.price', 'categories.name as category', 'listings.clicks as views']);

        $recent = collect();
        $since = null;
        if (Schema::hasTable('listing_view_days')) {
            $since = DB::table('listing_view_days')->min('date');
            // The agent's listing ids first (the listing_id index), then the few that come out on top.
            $ids = $this->listingIds($agentId);
            $top = $ids === [] ? collect() : DB::table('listing_view_days')
                ->whereIntegerInRaw('listing_id', $ids)->where('date', '>=', $from30->toDateString())
                ->selectRaw('listing_id, SUM(views) as views')->groupBy('listing_id')
                ->orderByDesc('views')->orderBy('listing_id')->limit(self::ROWS)->pluck('views', 'listing_id');
            if ($top->isNotEmpty()) {
                $details = $own()->whereIntegerInRaw('listings.id', $top->keys()->all())
                    ->get(['listings.id', 'listings.name', 'listings.slug', 'listings.price', 'categories.name as category'])->keyBy('id');
                $recent = $top->map(function ($views, $id) use ($details) {
                    $listing = $details[$id] ?? null;
                    if ($listing !== null) {
                        $listing->views = $views;
                    }

                    return $listing;
                })->filter()->values();
            }
        }

        return [
            'total' => (int) $own()->sum('listings.clicks'),
            'tracked_since' => $since !== null ? substr((string) $since, 0, 10) : null,
            'top' => ['all_time' => $allTime->map($row)->all(), 'last_30d' => $recent->map($row)->all()],
        ];
    }

    /**
     * The agent's two pages of their own — their public profile and their website — each with how
     * often it was opened, how many direct inquiries were sent from it, and whether those were answered.
     *
     * A direct inquiry is a message a client sent to the agent rather than about a listing; where it
     * was sent from (chats.source) is recorded since 2026-10-20, so older ones are `unrecorded` and
     * belong to neither page. Replies follow the rules of "Did you reply?".
     */
    private function pages(CarbonImmutable $today, ?int $agentId, int $userId): array
    {
        $from30 = $today->subDays(29);
        $ever = $this->clients->repliesForAgent($userId);
        $recent = $this->clients->repliesForAgent($userId, [$from30->utc(), $today->endOfDay()->utc()]);

        $viewDays = $agentId ? $this->agentViews->perDay($agentId, $from30->toDateString(), $today->toDateString()) : [];
        $inquiries = fn (string $place) => $ever['places'][$place] + [
            'total' => array_sum($ever['places'][$place]),
            'last_30d' => array_sum($recent['places'][$place]),
            // Median minutes to the agent's first reply, of the ones they replied to.
            'median_minutes' => $ever['speed'][$place]['median_minutes'],
        ];
        // The website keeps its own running total (older than the daily counts); the profile has only
        // what agent_view_days has counted, so it says since when.
        $sites = $agentId ? PageBuilder::query()->where('agent_id', $agentId) : null;

        return [
            'profile' => [
                'views' => [
                    'total' => $agentId ? $this->agentViews->total($agentId, AgentViewDays::PROFILE) : 0,
                    'last_30d' => array_sum($viewDays[AgentViewDays::PROFILE] ?? []),
                    'since' => $this->agentViews->since(AgentViewDays::PROFILE),
                ],
                // Every tap on their card in the agents directory and on their profile's contact buttons: a count of
                // its own, never part of the views and not limited to one a day. Counted from the day it was added.
                'clicks' => [
                    'total' => $agentId ? $this->agentViews->total($agentId, AgentViewDays::PROFILE_CLICK) : 0,
                    'since' => $this->agentViews->since(AgentViewDays::PROFILE_CLICK),
                ],
                'inquiries' => $inquiries('agent_profile'),
            ],
            'website' => [
                'has_site' => $sites ? (clone $sites)->exists() : false,
                'views' => [
                    'total' => $sites ? (int) (clone $sites)->sum('impressions') : 0,
                    'last_30d' => array_sum($viewDays[AgentViewDays::WEBSITE] ?? []),
                    'since' => $this->agentViews->since(AgentViewDays::WEBSITE),
                ],
                // A different count from the views, kept apart so the two are never read as one: every opening of the
                // website and every tap on its card in the agents directory or on its contact buttons
                // (page_builder.clicks), with no one-a-day limit. The public pages show the views (impressions), the
                // same figure as `views.total` above.
                'clicks' => ['total' => $sites ? (int) (clone $sites)->sum('clicks') : 0],
                'inquiries' => $inquiries('agent_website'),
            ],
            'unrecorded' => array_sum($ever['places']['agent_unrecorded']),
            // Where "last 30 days" starts (a Manila date).
            'window_start' => $from30->toDateString(),
        ];
    }

    /**
     * Traffic Source, last 30 days: where the people who opened the agent's listings, their profile
     * and their website came from — each counted view under its visitor's channel (agent_view_sources,
     * the admin Traffic Source's channels). Known from the day the table was added (`since`).
     */
    private function sources(CarbonImmutable $from30, CarbonImmutable $today, ?int $agentId): array
    {
        $rows = $agentId ? $this->agentViews->sources($agentId, $from30->toDateString(), $today->toDateString()) : [];
        $surface = function (string $key) use ($rows): array {
            $channels = $rows[$key] ?? [];
            // Most views first; the name settles a tie, so the order never flickers.
            uksort($channels, fn ($a, $b) => [$channels[$b], $a] <=> [$channels[$a], $b]);

            return [
                'total' => array_sum($channels),
                'channels' => array_map(
                    fn ($channel) => ['channel' => $channel, 'label' => LeadChannel::label($channel), 'views' => $channels[$channel]],
                    array_keys($channels),
                ),
            ];
        };

        return [
            'window_start' => $from30->toDateString(),
            'since' => $this->agentViews->sourcesSince(),
            AgentViewDays::LISTING => $surface(AgentViewDays::LISTING),
            AgentViewDays::PROFILE => $surface(AgentViewDays::PROFILE),
            AgentViewDays::WEBSITE => $surface(AgentViewDays::WEBSITE),
        ];
    }

    // ── The agent's own rows ────────────────────────────────────────────────

    /**
     * Narrows a query on `listings` to the agent's. With no agent profile it matches nothing — said
     * outright, because where('agent_id', null) compiles to IS NULL and would match orphaned rows.
     */
    private function own($query, ?int $agentId)
    {
        return $agentId ? $query->where('listings.agent_id', $agentId) : $query->whereRaw('1 = 0');
    }

    /** The agent's listings as the dashboard counts them: not deleted, whatever their category. */
    private function listings(?int $agentId)
    {
        return $this->own(DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            ->whereNull('listings.deleted_at')->whereNull('properties.deleted_at')
            ->where('properties.status', '!=', 'deleted'), $agentId);
    }

    /**
     * The ids of the agent's listings (not deleted) — what a query on another table is narrowed by.
     *
     * @return array<int, int>
     */
    private function listingIds(?int $agentId): array
    {
        return $agentId
            ? DB::table('listings')->where('agent_id', $agentId)->whereNull('deleted_at')->pluck('id')->all()
            : [];
    }

    /** The agent's closed deals: a property marked sold / rented / leased, dated by when it was. */
    private function deals(?int $agentId)
    {
        return $this->own(DB::table('properties')
            ->join('listings', 'listings.property_id', '=', 'properties.id')
            ->whereNull('properties.deleted_at')->whereNull('listings.deleted_at')
            ->whereIn('properties.status', self::DEALS)->whereNotNull('properties.status_change_date'), $agentId);
    }

    /** @return array<string, int> date → deals closed that day */
    private function dealDays(?int $agentId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        // Keyed by property, so one sold through two listings is one deal.
        $dates = $this->deals($agentId)
            ->where('properties.status_change_date', '>=', $from->toDateString())
            ->where('properties.status_change_date', '<', $to->addDay()->toDateString())
            ->pluck('properties.status_change_date', 'properties.id');
        foreach ($dates as $date) {
            $k = substr((string) $date, 0, 10);
            $out[$k] = ($out[$k] ?? 0) + 1;
        }

        return $out;
    }

    /** @return array<string, int> date → views of the agent's listings that day */
    private function viewDays(?int $agentId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ids = $this->listingIds($agentId);
        if ($ids === [] || ! Schema::hasTable('listing_view_days')) {
            return [];
        }

        $out = [];
        // By the agent's listing ids (the listing_id index), not by date: a date range alone reads
        // every listing's rows for those days, the whole site's.
        $rows = DB::table('listing_view_days')
            ->whereIntegerInRaw('listing_id', $ids)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('date as d, SUM(views) as n')
            ->groupBy('date')->get();
        foreach ($rows as $r) {
            $out[substr((string) $r->d, 0, 10)] = (int) $r->n;
        }

        return $out;
    }

    /**
     * Counts UTC timestamps by the Manila day they fall on.
     *
     * @return array<string, int>
     */
    private function perDay(iterable $timestamps): array
    {
        $out = [];
        foreach ($timestamps as $at) {
            $k = CarbonImmutable::parse((string) $at, 'UTC')->setTimezone(self::TZ)->toDateString();
            $out[$k] = ($out[$k] ?? 0) + 1;
        }

        return $out;
    }
}
