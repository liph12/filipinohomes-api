<?php

namespace App\Services\Audience;

use App\Models\AiEvent;
use App\Support\LeftCompany;
use App\Support\VariantUrl;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Classifies and reports AI-assistant visibility (see the ai_events
 * migration for what each kind means and why "view" is only a proxy).
 *
 * The user-agent tokens below are the ones each vendor documents. Keep the
 * VIEW/CRAWL token list in step with the `has` matcher in the web's
 * src/proxy.ts — the proxy only runs (and so only reports) for those agents.
 */
class AiVisibilityService
{
    /** User-triggered fetches: the assistant opened the page to answer someone. */
    private const VIEW_AGENTS = [
        'ChatGPT-User' => 'chatgpt',
        'Perplexity-User' => 'perplexity',
        'Claude-User' => 'claude',
        'MistralAI-User' => 'mistral',
    ];

    /** Search-index crawlers: the page is being made findable inside the assistant. */
    private const CRAWL_AGENTS = [
        'OAI-SearchBot' => 'chatgpt',
        'PerplexityBot' => 'perplexity',
        'Claude-SearchBot' => 'claude',
    ];

    /**
     * utm_source / referrer-host needles for clicks. ChatGPT tags every
     * outbound link with utm_source=chatgpt.com; the rest are referrers.
     * Order matters only for overlaps — `gemini.google` must be matched
     * here, before anything generic would read it as Google search.
     * The keys double as visits.channel values (lowercase, one per
     * assistant) — the web's CHANNEL_META labels them.
     */
    private const CLICK_NEEDLES = [
        'chatgpt' => ['chatgpt', 'openai'],
        'perplexity' => ['perplexity'],
        'gemini' => ['gemini.google', 'bard.google', 'gemini'],
        'copilot' => ['copilot'],
        'claude' => ['claude.ai', 'claude'],
        'meta-ai' => ['meta.ai'],
        'deepseek' => ['deepseek'],
        'grok' => ['grok'],
        'mistral' => ['chat.mistral', 'mistral'],
    ];

    /** @return array{kind: string, source: string, agent: string}|null */
    public function classifyAgent(string $userAgent): ?array
    {
        foreach (['view' => self::VIEW_AGENTS, 'crawl' => self::CRAWL_AGENTS] as $kind => $agents) {
            foreach ($agents as $token => $source) {
                if (stripos($userAgent, $token) !== false) {
                    return ['kind' => $kind, 'source' => $source, 'agent' => $token];
                }
            }
        }

        return null;
    }

    /** The assistant a visitor came from, or null when it wasn't one. */
    public function classifyClick(?string $utmSource, ?string $referrer): ?string
    {
        $candidates = [strtolower(trim((string) $utmSource))];
        $host = strtolower((string) parse_url((string) $referrer, PHP_URL_HOST));
        if ($host !== '') {
            $candidates[] = $host;
        }

        foreach ($candidates as $haystack) {
            if ($haystack === '') {
                continue;
            }
            foreach (self::CLICK_NEEDLES as $source => $needles) {
                foreach ($needles as $needle) {
                    if (str_contains($haystack, $needle)) {
                        return $source;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Path only, lowercased (slugs are lowercase, so /Foo and /foo are one
     * page), no query/fragment, trimmed to the column width.
     */
    public function normalizePath(string $path): string
    {
        $path = strtolower((string) parse_url($path, PHP_URL_PATH));
        $path = '/'.ltrim($path, '/');
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        return substr($path, 0, 512);
    }

    public function record(string $kind, string $source, string $path, ?string $agent = null): void
    {
        AiEvent::create([
            'kind' => $kind,
            'source' => $source,
            'agent' => $agent,
            'path' => $this->normalizePath($path),
        ]);
    }

    /** Top-pages sort keys (each an aggregate column of the query). */
    public const SORTS = ['views', 'clicks', 'crawls'];

    /** Report categories: real pages, or requests from scanners posing as AI bots. */
    public const CATEGORIES = ['pages', 'suspicious'];

    /**
     * Paths no real page has, so whoever asked for them was a vulnerability
     * scanner sending an AI user-agent, not an assistant (secrets files,
     * server internals, admin panels, encoded-path tricks). LIKE patterns
     * against the stored lowercase path; `!` escapes a literal % or _.
     * Legacy pages that only look odd (/detail/…%3d, /blogs/wp-content
     * images, magazine PDFs) are real and deliberately not matched.
     */
    private const SUSPICIOUS_PATHS = [
        '/!%%',  // starts with an encoded char: /%2eenv, /%2fadmin, /%26
        '%.env%',
        '%/.%',  // dotfiles: /.git, /agents/.env
        '%../%',
        '%!%2e!%2e%',
        '/proc/%',
        '/@fs/%',
        '/!_!_vite%',
        '%/etc/passwd%',
        '/admin', '/admin/%',
        '/dashboard', '/dashboard/%',
        '/settings', '/settings/%',
        '%wp-admin%', '%wp-login%', '%xmlrpc%', '%phpmyadmin%', '%phpinfo%',
        '%/cgi-bin/%', '/actuator%', '/server-status%', '/vendor/%',
        '/id!_%',  // SSH private keys: /id_rsa, /id_ed25519
        '%dockerfile%', '%docker-compose%',
        '%.sql', '%.bak', '%.pem', '%.key', '%htaccess%', '%web.config%',
        '/!_image',  // another framework's image endpoint
        '/userfiles', '/userfiles/%',  // old upload-folder probe; no such page here
    ];

    /** Narrow an ai_events query to one report category. */
    private function inCategory($query, string $category)
    {
        $match = function ($q) {
            foreach (self::SUSPICIOUS_PATHS as $pattern) {
                $q->orWhereRaw("ai_events.path LIKE ? ESCAPE '!'", [$pattern]);
            }
        };

        return $category === 'suspicious' ? $query->where($match) : $query->whereNot($match);
    }

    /**
     * Just the totals and the daily trend of report() — what the admin dashboard's
     * AI Visibility card shows — from ONE scan of ai_events instead of report()'s
     * six (sources, trend, distinct paths, the grouped top-pages table, the listing
     * lookup, suspicious count). Same numbers: totals are the trend summed, and
     * both use report()'s 'pages' category and DATE(created_at) buckets.
     *
     * @return array{totals: array<string,int>, trend: list<array<string,mixed>>, meta: array<string,string>}
     */
    public function summary(Carbon $from, Carbon $to): array
    {
        $rows = $this->inCategory(DB::table('ai_events')->whereBetween('created_at', [$from, $to]), 'pages')
            ->select(DB::raw('DATE(created_at) as d'), 'kind', DB::raw('COUNT(*) as c'))
            ->groupBy('d', 'kind')
            ->orderBy('d')
            ->get();

        $totals = array_fill_keys(AiEvent::KINDS, 0);
        $trend = [];
        foreach ($rows as $row) {
            $totals[$row->kind] = ($totals[$row->kind] ?? 0) + (int) $row->c;
            $trend[$row->d] ??= ['date' => $row->d, 'view' => 0, 'crawl' => 0, 'click' => 0];
            $trend[$row->d][$row->kind] = (int) $row->c;
        }

        return [
            'totals' => $totals,
            'trend' => array_values($trend),
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'category' => 'pages'],
        ];
    }

    /**
     * The admin "AI Visibility" report for [from, to] (inclusive days).
     * Top pages are paginated ($perPage a page) and sorted by `$sort`.
     * `$category` picks real pages (default) or scanners posing as AI bots;
     * everything in the report is scoped to it.
     *
     * @return array<string, mixed>
     */
    public function report(Carbon $from, Carbon $to, int $page = 1, int $perPage = 50, string $sort = 'views', string $category = 'pages'): array
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'views';
        $category = in_array($category, self::CATEGORIES, true) ? $category : 'pages';
        $range = fn () => DB::table('ai_events')->whereBetween('created_at', [$from, $to]);
        $base = fn () => $this->inCategory($range(), $category);

        $countsBy = fn (string $column) => $base()
            ->select($column, 'kind', DB::raw('COUNT(*) as c'))
            ->groupBy($column, 'kind')
            ->get();

        $totals = array_fill_keys(AiEvent::KINDS, 0);
        $sources = [];
        foreach ($countsBy('source') as $row) {
            $totals[$row->kind] = ($totals[$row->kind] ?? 0) + (int) $row->c;
            $sources[$row->source] ??= ['source' => $row->source, 'view' => 0, 'crawl' => 0, 'click' => 0];
            $sources[$row->source][$row->kind] = (int) $row->c;
        }
        $sources = collect($sources)
            ->sortByDesc(fn ($s) => $s['view'] + $s['click'] * 2 + $s['crawl'] / 10)
            ->values()
            ->all();

        $trend = [];
        foreach ($base()
            ->select(DB::raw('DATE(created_at) as d'), 'kind', DB::raw('COUNT(*) as c'))
            ->groupBy('d', 'kind')
            ->orderBy('d')
            ->get() as $row) {
            $trend[$row->d] ??= ['date' => $row->d, 'view' => 0, 'crawl' => 0, 'click' => 0];
            $trend[$row->d][$row->kind] = (int) $row->c;
        }

        $totalPages = (int) $base()->distinct()->count('path');
        $lastPage = max(1, (int) ceil($totalPages / $perPage));
        $page = min(max(1, $page), $lastPage);

        // Ties fall through the other two measures, then path, so a page
        // boundary never shuffles rows between requests.
        $tieBreak = array_values(array_diff(self::SORTS, [$sort]));
        $pages = $base()
            ->select(
                'path',
                DB::raw("SUM(CASE WHEN kind = 'view' THEN 1 ELSE 0 END) as views"),
                DB::raw("SUM(CASE WHEN kind = 'click' THEN 1 ELSE 0 END) as clicks"),
                DB::raw("SUM(CASE WHEN kind = 'crawl' THEN 1 ELSE 0 END) as crawls"),
            )
            ->groupBy('path')
            ->orderByDesc($sort)
            ->orderByDesc($tieBreak[0])
            ->orderByDesc($tieBreak[1])
            ->orderBy('path')
            ->forPage($page, $perPage)
            ->get();

        // Listing pages live at the site root (/{slug}); name them so the
        // table reads "Cafe ice top shop for sale", not a bare slug.
        $slugs = $pages->pluck('path')
            ->map(fn ($p) => ltrim($p, '/'))
            ->filter(fn ($s) => $s !== '' && ! str_contains($s, '/'))
            ->values();
        $listings = $slugs->isEmpty()
            ? collect()
            : DB::table('listings')->whereIn('slug', $slugs)->whereNull('deleted_at')
                ->get(['id', 'slug', 'name', 'featured_photo', 'photos_variants_generated_at'])
                ->keyBy('slug');

        $topPages = $pages->map(function ($row) use ($listings) {
            $listing = $listings->get(ltrim($row->path, '/'));

            return [
                'path' => $row->path,
                'title' => $listing->name ?? null,
                'listing_id' => $listing->id ?? null,
                'photo' => $listing ? $this->thumbnail($listing) : null,
                'views' => (int) $row->views,
                'clicks' => (int) $row->clicks,
                'crawls' => (int) $row->crawls,
            ];
        })->all();

        return [
            'totals' => $totals,
            'sources' => $sources,
            'trend' => array_values($trend),
            'top_pages' => $topPages,
            'top_pages_meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $totalPages,
                'last_page' => $lastPage,
                'sort' => $sort,
            ],
            'suspicious_total' => $this->inCategory($range(), 'suspicious')->count(),
            'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'category' => $category],
        ];
    }

    /**
     * report()'s numbers without its trend, thumbnails or paging, in two scans of ai_events instead
     * of six: one for the totals, the per-assistant counts and the scanner count (each row is sorted
     * into real page or scanner as it is counted), one for the top pages, which also counts the
     * distinct pages. For Claude's fh_ai_visibility, which needs no chart; same rules and the same
     * figures as report() on the 'pages' category.
     *
     * @return array{totals: array<string,int>, sources: list<array<string,mixed>>, top_pages: list<array<string,mixed>>, pages_seen: int, suspicious_total: int}
     */
    public function overview(Carbon $from, Carbon $to, int $top = 15, string $sort = 'views'): array
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : 'views';
        [$suspicious, $bindings] = $this->suspiciousSql();

        $totals = array_fill_keys(AiEvent::KINDS, 0);
        $sources = [];
        $suspiciousTotal = 0;
        foreach (DB::table('ai_events')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw("source, kind, CASE WHEN {$suspicious} THEN 1 ELSE 0 END as sus, COUNT(*) as c", $bindings)
            ->groupBy('source', 'kind', 'sus')
            ->get() as $row) {
            if ((int) $row->sus === 1) {
                $suspiciousTotal += (int) $row->c;

                continue;
            }
            $totals[$row->kind] = ($totals[$row->kind] ?? 0) + (int) $row->c;
            $sources[$row->source] ??= ['source' => $row->source, 'view' => 0, 'crawl' => 0, 'click' => 0];
            $sources[$row->source][$row->kind] = ($sources[$row->source][$row->kind] ?? 0) + (int) $row->c;
        }
        $sources = collect($sources)
            ->sortByDesc(fn ($s) => $s['view'] + $s['click'] * 2 + $s['crawl'] / 10)
            ->values()
            ->all();

        $tieBreak = array_values(array_diff(self::SORTS, [$sort]));
        $pages = $this->inCategory(DB::table('ai_events')->whereBetween('created_at', [$from, $to]), 'pages')
            ->select(
                'path',
                DB::raw("SUM(CASE WHEN kind = 'view' THEN 1 ELSE 0 END) as views"),
                DB::raw("SUM(CASE WHEN kind = 'click' THEN 1 ELSE 0 END) as clicks"),
                DB::raw("SUM(CASE WHEN kind = 'crawl' THEN 1 ELSE 0 END) as crawls"),
                DB::raw('COUNT(*) OVER () as pages_seen'),
            )
            ->groupBy('path')
            ->orderByDesc($sort)
            ->orderByDesc($tieBreak[0])
            ->orderByDesc($tieBreak[1])
            ->orderBy('path')
            // A little over $top: the pages of people who have left are dropped below, and the list should still be full.
            ->limit(max(1, $top) + self::LEFT_PAGE_SLACK)
            ->get();

        $slugs = $pages->pluck('path')
            ->map(fn ($p) => ltrim($p, '/'))
            ->filter(fn ($s) => $s !== '' && ! str_contains($s, '/'))
            ->values();
        $names = $slugs->isEmpty()
            ? collect()
            : DB::table('listings')->whereIn('slug', $slugs)->whereNull('deleted_at')->pluck('name', 'slug');
        $gone = $this->pagesOfPeopleWhoLeft($pages->pluck('path')->all(), $slugs->all());

        return [
            'totals' => $totals,
            'sources' => $sources,
            'top_pages' => $pages
                ->reject(fn ($row) => isset($gone[strtolower((string) $row->path)]))
                ->take(max(1, $top))
                ->map(fn ($row) => [
                    'path' => $row->path,
                    'title' => $names->get(ltrim($row->path, '/')),
                    'views' => (int) $row->views,
                    'clicks' => (int) $row->clicks,
                    'crawls' => (int) $row->crawls,
                ])->values()->all(),
            'pages_seen' => (int) ($pages->first()->pages_seen ?? 0),
            'suspicious_total' => $suspiciousTotal,
        ];
    }

    /** How many more top pages overview() reads than it shows, to make up for the pages of people who have left. */
    private const LEFT_PAGE_SLACK = 25;

    /**
     * Which of these paths are the page of someone who has left FH (LeftCompany): a listing page (/{slug}) whose
     * owner left, or an agent profile (/agents/{name}-{id}) of an agent who left. overview() (the MCP's
     * fh_ai_visibility) neither names nor ranks them.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $slugs  the listing slugs among them
     * @return array<string, true> lowercased path => true
     */
    private function pagesOfPeopleWhoLeft(array $paths, array $slugs): array
    {
        $gone = [];

        if ($slugs !== []) {
            foreach (DB::table('listings')->whereIn('slug', $slugs)->whereIn('agent_id', LeftCompany::agentIds())->pluck('slug') as $slug) {
                $gone['/'.strtolower((string) $slug)] = true;
            }
        }

        $agentPaths = [];
        foreach ($paths as $path) {
            // The profile resolves an agent by the trailing id, whatever name comes before it.
            if (preg_match('~^/agents/(?:[^/]*-)?(\d+)$~', (string) $path, $m)) {
                $agentPaths[(int) $m[1]][] = (string) $path;
            }
        }

        if ($agentPaths !== []) {
            foreach (LeftCompany::agentIds()->whereIn('lc_a.id', array_keys($agentPaths))->pluck('lc_a.id') as $agentId) {
                foreach ($agentPaths[(int) $agentId] ?? [] as $path) {
                    $gone[strtolower($path)] = true;
                }
            }
        }

        return $gone;
    }

    /** @return array{0: string, 1: list<string>} SUSPICIOUS_PATHS as one SQL condition and its bindings */
    private function suspiciousSql(): array
    {
        $sql = '('.implode(' OR ', array_fill(0, count(self::SUSPICIOUS_PATHS), "ai_events.path LIKE ? ESCAPE '!'")).')';

        return [$sql, self::SUSPICIOUS_PATHS];
    }

    /** First listing photo, as the 320px variant when variants exist. */
    private function thumbnail(object $listing): ?string
    {
        $photos = json_decode((string) $listing->featured_photo, true);
        $url = is_array($photos) ? ($photos[0] ?? null) : null;
        if (! is_string($url) || $url === '') {
            return null;
        }

        return $listing->photos_variants_generated_at
            ? (VariantUrl::variantUrl($url, 320) ?? $url)
            : $url;
    }
}
