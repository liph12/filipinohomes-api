<?php

namespace App\Services\Seo;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Reads the public website's sitemaps the way a search engine does and says what is wrong with them (sitemap:check,
 * daily; fh_sitemap_status and the morning brief read the result).
 *
 * It only reads: the sitemap index, every sitemap it lists and the ones robots.txt names besides it, the news feed
 * behind the news sitemaps, and a small random sample of the pages the sitemaps list. Each file is fetched as a crawler
 * would, a few at a time, and once more when it fails. Nothing on the website or in the API is changed.
 *
 * Why it exists: the 2026-12-22 audit found, by hand, a sitemap index taking 61 s, the news hub listed 26 times
 * (articles with an empty slug), pages served noindex while listed, and a news page answering "Article Not Found".
 * Each is something this finds by itself.
 */
final class SitemapChecker
{
    /** A level: `bad` is something to fix (it is wrong for search engines now), `warn` something to look at. */
    public const BAD = 'bad';

    public const WARN = 'warn';

    /** Sitemaps that repeat URLs of the others on purpose (images of the pages, the last two days of news). */
    private const OVERLAY_GROUPS = ['images', 'google-news'];

    /** Slower than this, the index is worth a look: it answered in about 1 s after the 2026-12-22 fix. */
    private const SLOW_INDEX_SECONDS = 10.0;

    /** A group whose URL count falls this much (and by at least DROP_MIN URLs) since the last check. */
    private const DROP_SHARE = 0.20;

    private const DROP_MIN = 50;

    /** Pages opened per group, and for the listings, the largest group. */
    private const SAMPLE_PER_GROUP = 3;

    private const SAMPLE_LISTINGS = 6;

    /** At most this many example URLs are kept per kind of finding. */
    private const EXAMPLES = 5;

    private const CONCURRENCY = 5;

    private const USER_AGENT = 'Mozilla/5.0 (compatible; FilipinoHomes-SitemapCheck/1.0; +https://filipinohomes.com)';

    private string $site;

    private string $host;

    /** @var list<array{level: string, where: string, what: string, detail: string, examples?: list<string>}> */
    private array $findings = [];

    public function __construct(?string $site = null)
    {
        $this->site = rtrim($site ?? (string) config('services.frontend.url', 'https://filipinohomes.com'), '/');
        $this->host = (string) parse_url($this->site, PHP_URL_HOST);
    }

    /**
     * One check.
     *
     * @param  array<string, int>  $previousCounts  URLs per group at the last check (SitemapStatusReader::previousGroupCounts)
     * @return array<string, mixed> the report: what sitemap_checks.report holds, with `ok`, `sitemaps_total`, `urls_total` and `problems_count` beside it
     */
    public function run(array $previousCounts = [], bool $samplePages = true): array
    {
        $this->findings = [];
        $started = microtime(true);
        $startedAt = now();

        $index = $this->fetch($this->site.'/sitemap.xml', 90);
        $children = $index['ok'] ? $this->locs($index['body'], 'sitemap') : [];
        $indexRow = [
            'url' => $this->site.'/sitemap.xml',
            'status' => $index['status'],
            'seconds' => $index['seconds'],
            'sitemaps' => count($children),
        ];

        if (! $index['ok']) {
            $this->add(self::BAD, 'sitemap.xml', 'The sitemap index did not load', $this->failure($index).' Search engines cannot find any of the sitemaps it lists until it does.');
        } elseif ($children === []) {
            $this->add(self::BAD, 'sitemap.xml', 'The sitemap index lists no sitemaps', 'It loaded but holds no <sitemap> entries.');
        } elseif ($index['seconds'] > self::SLOW_INDEX_SECONDS) {
            $this->add(self::WARN, 'sitemap.xml', 'The sitemap index is slow', sprintf('It took %.1f s (about 1 s is normal). A crawler may give up on it.', $index['seconds']));
        }

        // The sitemaps robots.txt names besides the index (the image and Google News sitemaps).
        $extra = array_values(array_filter(
            $this->robotsSitemaps(),
            fn (string $url): bool => rtrim($url, '/') !== $this->site.'/sitemap.xml' && ! in_array($url, $children, true),
        ));

        $files = [];
        $urlsByGroup = [];
        $seenIn = [];

        foreach (array_chunk([...$children, ...$extra], self::CONCURRENCY) as $batch) {
            foreach ($this->fetchMany($batch, 120) as $url => $result) {
                $file = basename((string) parse_url($url, PHP_URL_PATH));
                $group = self::group($file);
                $locs = $result['ok'] ? $this->locs($result['body'], 'url') : [];

                $files[] = [
                    'file' => $file,
                    'group' => $group,
                    'status' => $result['status'],
                    'seconds' => $result['seconds'],
                    'urls' => count($locs),
                ];

                if (! $result['ok']) {
                    $blocked = in_array($result['status'], [401, 403, 429], true);
                    $this->add(
                        $blocked ? self::WARN : self::BAD,
                        $file,
                        $blocked ? 'A sitemap refused the check' : 'A sitemap did not load',
                        $this->failure($result).($blocked ? ' The website\'s bot protection may have blocked this server; check the file in a browser.' : ' Search engines get no URLs from it until it loads.'),
                    );

                    continue;
                }

                $this->checkUrls($file, $group, $locs);

                foreach ($locs as $loc) {
                    $urlsByGroup[$group][$loc] = true;

                    if (! in_array($group, self::OVERLAY_GROUPS, true)) {
                        $seenIn[$loc][$file] = true;
                    }
                }
            }
        }

        $this->checkRepeats($seenIn);

        $groups = $this->groups($files, $urlsByGroup);
        $this->checkDrops($groups, $previousCounts);

        $news = $this->newsWithoutSlug();
        $pages = $samplePages ? $this->samplePages($urlsByGroup) : ['checked' => false];

        $mainUrls = 0;
        foreach ($urlsByGroup as $group => $urls) {
            if (! in_array($group, self::OVERLAY_GROUPS, true)) {
                $mainUrls += count($urls);
            }
        }

        $bad = count(array_filter($this->findings, fn (array $f): bool => $f['level'] === self::BAD));

        return [
            'ok' => $bad === 0,
            'sitemaps_total' => count($files),
            'urls_total' => $mainUrls,
            'problems_count' => count($this->findings),
            'started_at' => $startedAt,
            'finished_at' => now(),
            'report' => [
                'site' => $this->site,
                'seconds' => round(microtime(true) - $started, 1),
                'index' => $indexRow,
                'groups' => $groups,
                'files' => $files,
                'findings' => $this->findings,
                'news' => $news,
                'pages' => $pages,
            ],
        ];
    }

    /**
     * The group a sitemap file belongs to: sitemap-listings-12.xml → listings, news-sitemap.xml → google-news,
     * image-sitemap.xml → images, sitemap-offices.xml → offices.
     */
    public static function group(string $file): string
    {
        $name = preg_replace('/\.xml$/', '', $file) ?? $file;

        return match ($name) {
            'news-sitemap' => 'google-news',
            'image-sitemap' => 'images',
            default => preg_replace(['/^sitemap-/', '/-\d+$/'], '', $name) ?? $name,
        };
    }

    // ── What is wrong with the URLs ─────────────────────────────────────────

    /** @param  list<string>  $locs */
    private function checkUrls(string $file, string $group, array $locs): void
    {
        $issues = [];
        $note = function (string $kind, string $loc) use (&$issues): void {
            $issues[$kind]['count'] = ($issues[$kind]['count'] ?? 0) + 1;
            if (count($issues[$kind]['examples'] ?? []) < self::EXAMPLES) {
                $issues[$kind]['examples'][] = $loc;
            }
        };

        $seen = [];
        foreach ($locs as $loc) {
            $host = (string) parse_url($loc, PHP_URL_HOST);
            $path = (string) parse_url($loc, PHP_URL_PATH);

            if ($loc === '' || $loc !== trim($loc) || preg_match('/\s/', $loc)) {
                $note('blank', $loc);
            } elseif ($host !== $this->host) {
                $note('host', $loc);
            } elseif ($path !== '' && $path !== '/' && str_ends_with($path, '/')) {
                $note('slash', $loc);
            } elseif (preg_match('#/(null|undefined|NaN)(/|$)#', $path)) {
                $note('null', $loc);
            }

            if (isset($seen[$loc])) {
                $note('repeat', $loc);
            }
            $seen[$loc] = true;
        }

        $words = [
            'blank' => [self::BAD, 'Blank or spaced URLs', 'URLs that are empty or contain spaces.'],
            'host' => [self::BAD, 'URLs on another site', 'URLs whose host is not '.$this->host.'.'],
            'slash' => [self::BAD, 'URLs that end in a slash', 'Usually a page with no slug of its own (as the news hub /news/ was for articles with an empty slug): the URL is the section, not a page.'],
            'null' => [self::BAD, 'URLs with a missing part', 'URLs with "null", "undefined" or "NaN" in their path: a value the sitemap did not have.'],
            'repeat' => [self::WARN, 'URLs listed twice in one sitemap', 'The same URL more than once in the file.'],
        ];

        foreach ($issues as $kind => $issue) {
            [$level, $what, $detail] = $words[$kind];
            $this->add($level, $file, $what, $issue['count'].' '.($issue['count'] === 1 ? 'URL' : 'URLs').'. '.$detail, $issue['examples']);
        }
    }

    /** @param  array<string, array<string, true>>  $seenIn  URL → the files it is in */
    private function checkRepeats(array $seenIn): void
    {
        $repeated = array_filter($seenIn, fn (array $files): bool => count($files) > 1);

        if ($repeated === []) {
            return;
        }

        $examples = [];
        foreach (array_slice($repeated, 0, self::EXAMPLES, true) as $url => $files) {
            $examples[] = $url.' ('.implode(', ', array_keys($files)).')';
        }

        $this->add(self::WARN, 'all sitemaps', 'URLs listed in more than one sitemap', count($repeated).' URLs appear in two or more sitemaps. Harmless for Google, but it usually means a list shifted while its sitemaps were being cached, so some other URL may be missing.', $examples);
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @param  array<string, int>  $previous
     */
    private function checkDrops(array $groups, array $previous): void
    {
        foreach ($previous as $group => $before) {
            $now = (int) ($groups[$group]['urls'] ?? 0);

            if (! isset($groups[$group])) {
                if ($before > 0) {
                    $this->add(self::BAD, $group, 'A group of sitemaps is gone', "The {$group} sitemaps held {$before} URLs at the last check and are no longer listed in the index.");
                }

                continue;
            }

            $lost = $before - $now;
            if ($lost >= self::DROP_MIN && $before > 0 && $lost / $before >= self::DROP_SHARE) {
                $this->add(self::WARN, $group, 'Far fewer URLs than at the last check', sprintf('%s: %d URLs, down from %d (−%d%%). Real if many pages were taken down; otherwise a sitemap is losing URLs.', $group, $now, $before, (int) round(100 * $lost / $before)));
            }
        }
    }

    /**
     * Files and URLs per group, with the slowest file.
     *
     * @param  list<array<string, mixed>>  $files
     * @param  array<string, array<string, true>>  $urlsByGroup
     * @return array<string, array<string, mixed>>
     */
    private function groups(array $files, array $urlsByGroup): array
    {
        $groups = [];

        foreach ($files as $row) {
            $g = $row['group'];
            $groups[$g] ??= ['files' => 0, 'urls' => 0, 'failed_files' => 0, 'slowest_file' => null, 'slowest_seconds' => 0.0];
            $groups[$g]['files']++;
            if ($row['status'] !== 200) {
                $groups[$g]['failed_files']++;
            }
            if ($row['seconds'] >= $groups[$g]['slowest_seconds']) {
                $groups[$g]['slowest_file'] = $row['file'];
                $groups[$g]['slowest_seconds'] = $row['seconds'];
            }
        }

        foreach ($groups as $g => $row) {
            $groups[$g]['urls'] = count($urlsByGroup[$g] ?? []);
        }

        ksort($groups);

        return $groups;
    }

    // ── The news feed ───────────────────────────────────────────────────────

    /**
     * Articles in the news feed that have no slug: the news sitemaps leave them out (they have no URL of their own),
     * so they are not found through the sitemaps until the news team gives them one.
     *
     * @return array<string, mixed>
     */
    private function newsWithoutSlug(): array
    {
        $base = rtrim((string) config('services.homesphnews.base_url'), '/');
        $key = (string) config('services.homesphnews.key');

        if ($base === '' || $key === '') {
            return ['checked' => false, 'why' => 'The news feed is not configured on this server.'];
        }

        $articles = 0;
        $missing = [];

        try {
            for ($page = 1, $last = 1; $page <= $last && $page <= 20; $page++) {
                $response = Http::withHeaders(['X-Site-Key' => $key, 'Accept' => 'application/json'])
                    ->timeout(30)->retry(2, 2000, throw: false)
                    ->get($base.'/external/articles', ['per_page' => 100, 'page' => $page]);

                if (! $response->successful()) {
                    return ['checked' => false, 'why' => 'The news feed answered '.$response->status().'.'];
                }

                $nested = $response->json('data') ?? [];
                $rows = (array) ($nested['data'] ?? []);
                $last = (int) ($nested['last_page'] ?? 1);

                foreach ($rows as $row) {
                    $articles++;
                    if (trim((string) ($row['slug'] ?? '')) === '') {
                        $missing[] = trim((string) ($row['title'] ?? '(no title)'));
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);

            return ['checked' => false, 'why' => 'The news feed could not be read.'];
        }

        if ($missing !== []) {
            $this->add(self::WARN, 'news', 'News articles with no slug', count($missing).' published articles have an empty slug in the HomesPhNews feed, so they have no URL of their own and are left out of the news sitemaps. The news team can give them one; their links by id then redirect to it.', array_slice($missing, 0, 10));
        }

        return ['checked' => true, 'articles' => $articles, 'without_slug' => count($missing), 'titles' => array_slice($missing, 0, 10)];
    }

    // ── A sample of the pages ───────────────────────────────────────────────

    /**
     * Opens a few random URLs of each group, without following redirects, and says which of them a search engine
     * would not index as listed: not a 200, a redirect, noindex, a canonical to another URL, or a "not found" page.
     *
     * @param  array<string, array<string, true>>  $urlsByGroup
     * @return array<string, mixed>
     */
    private function samplePages(array $urlsByGroup): array
    {
        $picked = [];
        foreach ($urlsByGroup as $group => $urls) {
            if (in_array($group, self::OVERLAY_GROUPS, true) || $urls === []) {
                continue;
            }
            $n = min(count($urls), $group === 'listings' ? self::SAMPLE_LISTINGS : self::SAMPLE_PER_GROUP);
            foreach ((array) Arr::random(array_keys($urls), $n) as $url) {
                $picked[$url] = $group;
            }
        }

        $fine = 0;
        $blocked = 0;
        $problems = [];

        foreach (array_chunk(array_keys($picked), self::CONCURRENCY) as $batch) {
            foreach ($this->fetchMany($batch, 45, followRedirects: false) as $url => $result) {
                if (in_array($result['status'], [401, 403, 429], true)) {
                    $blocked++;

                    continue;
                }

                $issues = $this->pageIssues($url, $result);

                if ($issues === []) {
                    $fine++;

                    continue;
                }

                $worst = in_array(self::BAD, array_column($issues, 'level'), true) ? self::BAD : self::WARN;
                $problems[] = ['url' => $url, 'group' => $picked[$url], 'status' => $result['status'], 'level' => $worst, 'issues' => array_column($issues, 'what')];
            }
        }

        foreach ($problems as $p) {
            $this->add($p['level'], $p['group'], 'A listed page would not be indexed as listed', $p['url'].': '.implode('; ', $p['issues']).'.');
        }

        if ($blocked > 0 && $blocked === count($picked)) {
            $this->add(self::WARN, 'pages', 'The page sample was blocked', 'Every sampled page refused this server (403/429): the website\'s bot protection may be blocking it, so no page was checked.');
        }

        return ['checked' => true, 'sampled' => count($picked), 'fine' => $fine, 'blocked' => $blocked, 'problems' => $problems];
    }

    /**
     * @param  array{ok: bool, status: int, seconds: float, body: string, headers: array<string, list<string>>, error: ?string}  $result
     * @return list<array{level: string, what: string}>
     */
    private function pageIssues(string $url, array $result): array
    {
        $status = $result['status'];
        $issues = [];

        if ($status === 0) {
            return [['level' => self::BAD, 'what' => 'did not answer ('.($result['error'] ?? 'no response').')']];
        }

        if (in_array($status, [301, 308], true)) {
            return [['level' => self::BAD, 'what' => 'redirects for good to '.($result['headers']['location'][0] ?? '?').' (list the target instead)']];
        }

        if ($status >= 300 && $status < 400) {
            return [['level' => self::WARN, 'what' => 'redirects for now ('.$status.') to '.($result['headers']['location'][0] ?? '?')]];
        }

        if ($status !== 200) {
            return [['level' => self::BAD, 'what' => 'answers '.$status]];
        }

        $html = substr($result['body'], 0, 400000);

        $robots = implode(',', $result['headers']['x-robots-tag'] ?? []);
        if (preg_match_all('/<meta[^>]+name=["\']robots["\'][^>]*>/i', $html, $metas)) {
            foreach ($metas[0] as $meta) {
                $robots .= ','.(preg_match('/content=["\']([^"\']*)["\']/i', $meta, $m) ? $m[1] : '');
            }
        }
        if (stripos($robots, 'noindex') !== false) {
            $issues[] = ['level' => self::BAD, 'what' => 'is noindex'];
        }

        if (preg_match('/<title[^>]*>([^<]*)<\/title>/i', $html, $t) && preg_match('/not found|\b404\b/i', html_entity_decode($t[1]))) {
            $issues[] = ['level' => self::BAD, 'what' => 'says "'.trim(html_entity_decode($t[1])).'"'];
        }

        if (preg_match('/<link[^>]+rel=["\']canonical["\'][^>]*>/i', $html, $link) && preg_match('/href=["\']([^"\']+)["\']/i', $link[0], $href)) {
            $canonical = html_entity_decode($href[1]);
            if (rtrim($canonical, '/') !== rtrim($url, '/')) {
                $issues[] = ['level' => self::WARN, 'what' => 'names another canonical URL: '.$canonical];
            }
        }

        return $issues;
    }

    // ── Fetching ─────────────────────────────────────────────────────────────

    /** The Sitemap: lines of robots.txt. @return list<string> */
    private function robotsSitemaps(): array
    {
        $robots = $this->fetch($this->site.'/robots.txt', 30);

        if (! $robots['ok']) {
            return [];
        }

        preg_match_all('/^\s*sitemap:\s*(\S+)\s*$/im', $robots['body'], $m);

        return array_values(array_unique(array_filter($m[1], fn (string $url): bool => parse_url($url, PHP_URL_HOST) === $this->host)));
    }

    /** The <loc> of each <sitemap> (an index) or <url> (a sitemap) entry, decoded. @return list<string> */
    private function locs(string $xml, string $entry): array
    {
        preg_match_all('/<'.$entry.'>\s*<loc>(.*?)<\/loc>/s', $xml, $m);

        return array_map(fn (string $loc): string => html_entity_decode($loc, ENT_QUOTES | ENT_XML1), $m[1]);
    }

    /** @return array{ok: bool, status: int, seconds: float, body: string, headers: array<string, list<string>>, error: ?string} */
    private function fetch(string $url, int $timeout): array
    {
        return $this->fetchMany([$url], $timeout)[$url];
    }

    /**
     * Several URLs at once, each fetched once more (alone) when it fails.
     *
     * @param  list<string>  $urls
     * @return array<string, array{ok: bool, status: int, seconds: float, body: string, headers: array<string, list<string>>, error: ?string}>
     */
    private function fetchMany(array $urls, int $timeout, bool $followRedirects = true): array
    {
        $out = [];
        $starts = [];

        $responses = Http::pool(function (Pool $pool) use ($urls, $timeout, $followRedirects, &$starts) {
            $requests = [];
            foreach ($urls as $url) {
                $starts[$url] = microtime(true);
                $request = $pool->as($url)->withHeaders(['User-Agent' => self::USER_AGENT])->timeout($timeout)->connectTimeout(15);
                $requests[] = ($followRedirects ? $request : $request->withoutRedirecting())->get($url);
            }

            return $requests;
        });

        foreach ($urls as $url) {
            $result = $this->result($responses[$url] ?? null, $starts[$url] ?? microtime(true));

            // A failure is tried once more, alone: a cold page or a blip is common, and a crawler retries too.
            if (! $result['ok'] && ! in_array($result['status'], [301, 302, 303, 307, 308, 401, 403, 404, 410, 429], true)) {
                sleep(2);
                $start = microtime(true);
                try {
                    $request = Http::withHeaders(['User-Agent' => self::USER_AGENT])->timeout($timeout)->connectTimeout(15);
                    $retry = ($followRedirects ? $request : $request->withoutRedirecting())->get($url);
                } catch (Throwable $e) {
                    $retry = $e;
                }
                $result = $this->result($retry, $start);
            }

            $out[$url] = $result;
        }

        return $out;
    }

    /** @return array{ok: bool, status: int, seconds: float, body: string, headers: array<string, list<string>>, error: ?string} */
    private function result(mixed $response, float $start): array
    {
        $seconds = round(microtime(true) - $start, 2);

        if (! $response instanceof Response) {
            $error = $response instanceof Throwable ? class_basename($response) : 'no response';

            return ['ok' => false, 'status' => 0, 'seconds' => $seconds, 'body' => '', 'headers' => [], 'error' => $error];
        }

        $headers = array_change_key_case($response->headers(), CASE_LOWER);
        $status = $response->status();

        return [
            'ok' => $status === 200,
            'status' => $status,
            'seconds' => $seconds,
            'body' => $status === 200 ? $response->body() : '',
            'headers' => $headers,
            'error' => null,
        ];
    }

    /** @param  array{status: int, seconds: float, error: ?string}  $result */
    private function failure(array $result): string
    {
        return $result['status'] === 0
            ? 'It did not answer ('.($result['error'] ?? 'no response').', after '.$result['seconds'].' s).'
            : 'It answered '.$result['status'].'.';
    }

    /** @param  list<string>  $examples */
    private function add(string $level, string $where, string $what, string $detail, array $examples = []): void
    {
        $this->findings[] = ['level' => $level, 'where' => $where, 'what' => $what, 'detail' => $detail] + ($examples === [] ? [] : ['examples' => $examples]);
    }
}
