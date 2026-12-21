<?php

namespace App\Services\Agent;

use App\Models\Agent;
use App\Services\Inquiry\AgentSideReply;
use App\Services\Reports\Executive\PeopleQueries;
use App\Support\OfficeRegionMap;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inactive agents, as a DRY RUN. For a number of days without a sign-in it says who `agents:deactivate-dormant` would
 * deactivate and what goes with them: how many agents, how many public listings and profile pages, and how many inquiries
 * are with them. It changes nothing and has no apply step. Deactivating closes the agent's profile and locks them out; their
 * public listings stay on the website under Filipinohomes' name (Agent::LISTING_STATUSES), with the Designated Agent
 * attending to their buyers.
 *
 * "Inactive" is the AI Report's rule (PeopleQueries::dormantAgents, which is User::scopeDormantSince): an active-status agent
 * whose last heartbeat is older than the cut-off, or who has never been online and signed up before it. Agents who have left
 * (resigned, terminated, removed) are not counted: they are already out.
 *
 * One query set reads every agent inactive for at least MIN_DAYS with their numbers; every figure on the page (the chosen
 * days, the side-by-side thresholds, the regions, the rows) is then worked out from that one list, so they always agree and the
 * page costs one pass over the data, kept for five minutes.
 */
class InactiveAgentsPreviewService
{
    /** The smallest number of days the page can ask about. */
    public const MIN_DAYS = 7;

    public const MAX_DAYS = 365;

    /** The thresholds shown side by side. */
    public const COMPARE_DAYS = [14, 30, 45, 60, 90];

    public const SORTS = ['listings', 'inquiries', 'open', 'last_seen', 'name'];

    private const CACHE_TTL = 300;

    public function __construct(private readonly PeopleQueries $people) {}

    public static function clampDays(mixed $days): int
    {
        return max(self::MIN_DAYS, min(self::MAX_DAYS, (int) ($days ?: 30)));
    }

    /**
     * @param  array{region?: ?string, has_listings?: ?string, q?: ?string, sort?: ?string, dir?: ?string, page?: int, per_page?: int}  $options
     * @return array<string, mixed>
     */
    public function preview(int $days, array $options = []): array
    {
        $all = $this->inactive();
        $set = $this->since($all, $days);

        $filtered = $this->filter($set, $options);
        $sorted = $this->sort($filtered, (string) ($options['sort'] ?? 'listings'), (string) ($options['dir'] ?? 'desc'));

        $perPage = max(5, min(100, (int) ($options['per_page'] ?? 25)));
        $page = max(1, (int) ($options['page'] ?? 1));

        return [
            'days' => $days,
            'generated_at' => $all['generated_at'],
            'summary' => $this->summarize($set, $all),
            'compare' => array_map(fn (int $d) => ['days' => $d] + $this->summarize($this->since($all, $d), $all, false), self::COMPARE_DAYS),
            'regions' => $this->regions($set),
            'already_hidden' => $all['already_hidden'],
            'rows' => [
                'data' => $sorted->forPage($page, $perPage)->values()->map(fn (array $r) => $this->publicRow($r))->all(),
                'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $sorted->count(), 'last_page' => max(1, (int) ceil($sorted->count() / $perPage))],
            ],
        ];
    }

    /**
     * Every row of the chosen days, for the CSV (no paging).
     *
     * @return list<array<string, mixed>>
     */
    public function exportRows(int $days, array $options = []): array
    {
        $set = $this->filter($this->since($this->inactive(), $days), $options);

        return $this->sort($set, (string) ($options['sort'] ?? 'listings'), (string) ($options['dir'] ?? 'desc'))
            ->map(fn (array $r) => $this->publicRow($r))->values()->all();
    }

    // ── The data ────────────────────────────────────────────────────────────

    /**
     * Every agent inactive for at least MIN_DAYS, with their numbers, and the totals the shares are taken against.
     *
     * @return array<string, mixed>
     */
    private function inactive(): array
    {
        return Cache::remember('inactive-agents-preview:v1', self::CACHE_TTL, fn () => $this->load());
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        $now = Carbon::now();
        $cut30 = $now->copy()->subDays(30)->utc()->format('Y-m-d H:i:s');
        $cut90 = $now->copy()->subDays(90)->utc()->format('Y-m-d H:i:s');

        $publicListings = DB::table('listings')->selectRaw('agent_id, COUNT(*) as c')->where('visibility', 'public')->whereNull('deleted_at')->groupBy('agent_id');

        $inquiries = fn (string $cut) => DB::table('chats as ch')
            ->join('listings as l', 'l.id', '=', 'ch.type_id')
            ->where('ch.type', 'listing')->whereNull('ch.deleted_at')->where('ch.created_at', '>=', $cut)
            ->selectRaw('l.agent_id, COUNT(*) as c')->groupBy('l.agent_id');

        // Accepted conversations an agent holds, and how many of them nobody on our side has answered.
        $held = DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->where('ch.type', 'listing')->whereNull('ch.deleted_at')->whereNull('c.deleted_at')->where('c.status', 'accepted')
            ->whereNotNull('c.agent_user_id')
            ->selectRaw('c.agent_user_id, COUNT(*) as open_total, SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = c.id AND m.user_id <> ch.user_id AND '.AgentSideReply::sql('m').') THEN 1 ELSE 0 END) as open_unanswered')
            ->groupBy('c.agent_user_id');

        // The column arrives with the LR status sync's migration; a server without it shows no status.
        $lrStatus = Schema::hasColumn('agents', 'lr_employment_status') ? DB::raw('agents.lr_employment_status as lr_status') : DB::raw('NULL as lr_status');

        $rows = $this->people->dormantAgents($now, self::MIN_DAYS)
            ->leftJoinSub($publicListings, 'lc', 'lc.agent_id', '=', 'agents.id')
            ->leftJoinSub($inquiries($cut30), 'i30', 'i30.agent_id', '=', 'agents.id')
            ->leftJoinSub($inquiries($cut90), 'i90', 'i90.agent_id', '=', 'agents.id')
            ->leftJoinSub($held, 'h', 'h.agent_user_id', '=', 'agents.user_id')
            ->select([
                'agents.id as agent_id', 'agents.user_id', 'agents.first_name', 'agents.last_name', 'agents.region',
                'u.name as user_name', 'u.last_online_at', 'u.created_at as user_created_at', 'agents.mobile_no',
                DB::raw('COALESCE(lc.c, 0) as listings'), DB::raw('COALESCE(i30.c, 0) as inq30'), DB::raw('COALESCE(i90.c, 0) as inq90'),
                DB::raw('COALESCE(h.open_total, 0) as open_total'), DB::raw('COALESCE(h.open_unanswered, 0) as open_unanswered'),
                $lrStatus,
            ])
            ->get();

        $teams = $this->teams($rows->pluck('agent_id')->all());

        $list = $rows->map(function ($r) use ($teams) {
            $seen = $r->last_online_at ?? $r->user_created_at;

            return [
                'agent_id' => (int) $r->agent_id,
                'user_id' => (int) $r->user_id,
                'name' => trim(trim((string) $r->first_name).' '.trim((string) $r->last_name)) ?: (string) $r->user_name,
                'region' => $r->region ?: null,
                'region_label' => $r->region ? OfficeRegionMap::label($r->region) : null,
                'team' => $teams[(int) $r->agent_id] ?? null,
                'last_seen_at' => $r->last_online_at ? Carbon::parse($r->last_online_at)->toIso8601String() : null,
                'never_signed_in' => $r->last_online_at === null,
                'seen_at' => $seen ? Carbon::parse($seen)->getTimestamp() : null,
                'listings' => (int) $r->listings,
                'inquiries_30d' => (int) $r->inq30,
                'inquiries_90d' => (int) $r->inq90,
                'open_inquiries' => (int) $r->open_total,
                'unanswered_inquiries' => (int) $r->open_unanswered,
                'lr_status' => $r->lr_status ?: null,
            ];
        })->all();

        $activeListings = (int) DB::table('listings as l')->join('agents as a', 'a.id', '=', 'l.agent_id')
            ->where('l.visibility', 'public')->whereNull('l.deleted_at')->whereIn('a.status', Agent::LISTING_STATUSES)->whereNull('a.deleted_at')->count();

        // Hidden already: agents the site shows no profile of (an agent-role account that is inactive or deactivated, not
        // gone). Their listings are another matter: a deactivated agent's stay on the website, under Filipinohomes' name
        // (Agent::LISTING_STATUSES), so only the other hidden agents' listings are counted as hidden.
        $hidden = $this->people->agents()->whereIn('agents.status', ['inactive', 'deactivated']);
        $hiddenAgents = (int) (clone $hidden)->count();
        $hiddenListings = (int) (clone $hidden)->whereNotIn('agents.status', Agent::LISTING_STATUSES)
            ->join('listings as hl', 'hl.agent_id', '=', 'agents.id')->where('hl.visibility', 'public')->whereNull('hl.deleted_at')->count();

        return [
            'generated_at' => $now->toIso8601String(),
            'list' => $list,
            'headcount' => (int) $this->people->headcount()->count(),
            'public_listings' => $activeListings,
            'already_hidden' => ['agents' => $hiddenAgents, 'public_listings' => $hiddenListings],
        ];
    }

    /**
     * @param  list<int>  $agentIds
     * @return array<int, string>
     */
    private function teams(array $agentIds): array
    {
        $out = [];

        foreach (array_chunk($agentIds, 2000) as $chunk) {
            foreach (DB::table('team_agents as ta')->join('teams as t', 't.id', '=', 'ta.team_id')
                ->whereIn('ta.agent_id', $chunk)->where('ta.status', 'active')->orderBy('ta.id')->get(['ta.agent_id', 't.name']) as $m) {
                $out[(int) $m->agent_id] ??= (string) $m->name;
            }
        }

        return $out;
    }

    // ── The numbers ─────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $all
     * @return Collection<int, array<string, mixed>> the agents not seen for $days
     */
    private function since(array $all, int $days): Collection
    {
        $cut = Carbon::now()->subDays($days)->getTimestamp();

        // seen_at is the last heartbeat, or the sign-up date for someone never online (null = no date at all: counted).
        return collect($all['list'])->filter(fn (array $r) => $r['seen_at'] === null || $r['seen_at'] < $cut)->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $set
     * @param  array<string, mixed>  $all
     * @return array<string, mixed>
     */
    private function summarize(Collection $set, array $all, bool $full = true): array
    {
        $withListings = $set->where('listings', '>', 0);
        $listings = (int) $set->sum('listings');

        $out = [
            'agents' => $set->count(),
            'agents_percent' => $all['headcount'] > 0 ? round($set->count() / $all['headcount'] * 100, 1) : 0.0,
            'never_signed_in' => $set->where('never_signed_in', true)->count(),
            'with_public_listings' => $withListings->count(),
            'without_listings' => $set->count() - $withListings->count(),
            'public_listings' => $listings,
            'public_listings_percent' => $all['public_listings'] > 0 ? round($listings / $all['public_listings'] * 100, 1) : 0.0,
            'profile_pages' => $set->count(),
            'inquiries_30d' => (int) $set->sum('inquiries_30d'),
            'inquiries_90d' => (int) $set->sum('inquiries_90d'),
            'open_inquiries' => (int) $set->sum('open_inquiries'),
            'unanswered_inquiries' => (int) $set->sum('unanswered_inquiries'),
        ];

        if ($full) {
            $out += [
                'headcount' => $all['headcount'],
                'all_public_listings' => $all['public_listings'],
                // The few who hold most of it: what to look at first.
                'top_ten_listings_share' => $listings > 0 ? round($set->sortByDesc('listings')->take(10)->sum('listings') / $listings * 100, 1) : 0.0,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $set
     * @return list<array<string, mixed>>
     */
    private function regions(Collection $set): array
    {
        return $set->groupBy(fn (array $r) => $r['region'] ?? '')
            ->map(fn (Collection $g, string $region) => [
                'key' => $region === '' ? 'none' : $region,
                'label' => $region === '' ? 'No region' : OfficeRegionMap::label($region),
                'agents' => $g->count(),
                'with_public_listings' => $g->where('listings', '>', 0)->count(),
                'public_listings' => (int) $g->sum('listings'),
                'inquiries_90d' => (int) $g->sum('inquiries_90d'),
                'open_inquiries' => (int) $g->sum('open_inquiries'),
            ])
            ->sortByDesc('public_listings')->values()->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $set
     * @param  array<string, mixed>  $o
     * @return Collection<int, array<string, mixed>>
     */
    private function filter(Collection $set, array $o): Collection
    {
        $region = trim((string) ($o['region'] ?? ''));

        if ($region !== '') {
            $set = $set->filter(fn (array $r) => ($r['region'] ?? 'none') === $region)->values();
        }

        $has = (string) ($o['has_listings'] ?? '');

        if ($has === '1') {
            $set = $set->filter(fn (array $r) => $r['listings'] > 0)->values();
        } elseif ($has === '0') {
            $set = $set->filter(fn (array $r) => $r['listings'] === 0)->values();
        }

        $q = mb_strtolower(trim((string) ($o['q'] ?? '')));

        if ($q !== '') {
            $set = $set->filter(fn (array $r) => str_contains(mb_strtolower((string) $r['name']), $q))->values();
        }

        return $set;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $set
     * @return Collection<int, array<string, mixed>>
     */
    private function sort(Collection $set, string $sort, string $dir): Collection
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'listings';
        $key = match ($sort) {
            'inquiries' => fn (array $r) => $r['inquiries_90d'],
            'open' => fn (array $r) => $r['open_inquiries'],
            // Longest away first when descending.
            'last_seen' => fn (array $r) => -($r['seen_at'] ?? PHP_INT_MAX),
            'name' => fn (array $r) => mb_strtolower((string) $r['name']),
            default => fn (array $r) => $r['listings'],
        };

        $sign = $dir === 'asc' ? 1 : -1;
        $rows = $set->all();

        // The agent id breaks every tie, so a page never repeats or skips a row between requests.
        usort($rows, fn (array $x, array $y) => ($sign * ($key($x) <=> $key($y))) ?: ($x['agent_id'] <=> $y['agent_id']));

        return collect($rows)->values();
    }

    /** @return array<string, mixed> a row as the page sees it (no timestamps used for sorting) */
    private function publicRow(array $r): array
    {
        unset($r['seen_at']);

        return $r;
    }
}
