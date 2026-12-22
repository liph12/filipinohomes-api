<?php

namespace App\Services\Seo;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The saved sitemap checks (sitemap_checks, written by sitemap:check), read for fh_sitemap_status, the system status
 * and the morning brief, and for the next check to compare its counts with.
 *
 * Works before the table exists (the migration is run by hand after a deploy): it then says no check has run.
 */
final class SitemapStatusReader
{
    /** Older than this, the latest check is itself a problem: the daily run has stopped. */
    public const STALE_HOURS = 36;

    private const MANILA = 'Asia/Manila';

    public function available(): bool
    {
        return Schema::hasTable('sitemap_checks');
    }

    /** The latest finished check, or null. */
    public function latest(): ?object
    {
        if (! $this->available()) {
            return null;
        }

        return DB::table('sitemap_checks')->whereNotNull('finished_at')->orderByDesc('finished_at')->orderByDesc('id')->first();
    }

    /**
     * URLs per group at the latest check, for the next check to measure a drop against.
     *
     * @return array<string, int>
     */
    public function previousGroupCounts(): array
    {
        $report = $this->report($this->latest());

        return array_map(fn (array $g): int => (int) ($g['urls'] ?? 0), (array) ($report['groups'] ?? []));
    }

    /**
     * The short form, for the system status and the morning brief.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $row = $this->latest();

        if ($row === null) {
            return ['checked' => false, 'note' => 'No sitemap check has run yet (sitemap:check, daily).'];
        }

        $report = $this->report($row);
        $finished = Carbon::parse($row->finished_at);
        [$bad, $warn] = $this->levels($report);

        return [
            'checked' => true,
            'checked_at' => $finished->copy()->setTimezone(self::MANILA)->toIso8601String(),
            'stale' => $finished->lt(now()->subHours(self::STALE_HOURS)),
            'ok' => (bool) $row->ok,
            'sitemap_files' => (int) $row->sitemaps_total,
            'urls' => (int) $row->urls_total,
            'bad' => $bad,
            'warn' => $warn,
            'first_bad' => collect((array) ($report['findings'] ?? []))->firstWhere('level', SitemapChecker::BAD)['what'] ?? null,
        ];
    }

    /**
     * The full answer of fh_sitemap_status.
     *
     * @return array<string, mixed>
     */
    public function status(?string $group = null, int $historyDays = 0): array
    {
        $row = $this->latest();

        if ($row === null) {
            return [
                'checked' => false,
                'note' => 'No sitemap check has run yet. It runs daily at 05:30 (sitemap:check on the server that runs the schedule); until the first run there is nothing to report.',
            ];
        }

        $report = $this->report($row);
        $finished = Carbon::parse($row->finished_at);
        $previous = $this->before($row);
        [$bad, $warn] = $this->levels($report);
        $groups = (array) ($report['groups'] ?? []);

        $answer = [
            'checked' => true,
            'checked_at' => $finished->copy()->setTimezone(self::MANILA)->toIso8601String(),
            'hours_ago' => (int) floor($finished->diffInMinutes(now(), true) / 60),
            'stale' => $finished->lt(now()->subHours(self::STALE_HOURS))
                ? 'The latest check is more than '.self::STALE_HOURS.' hours old: the daily sitemap:check has stopped running.'
                : false,
            'ok' => (bool) $row->ok,
            'site' => $report['site'] ?? null,
            'totals' => [
                'sitemap_files' => (int) $row->sitemaps_total,
                'urls' => (int) $row->urls_total,
                'index_seconds' => $report['index']['seconds'] ?? null,
                'index_status' => $report['index']['status'] ?? null,
                'bad' => $bad,
                'warn' => $warn,
                'check_took_seconds' => $report['seconds'] ?? null,
            ],
            'groups' => array_map(fn (string $name, array $g): array => [
                'group' => $name,
                'files' => $g['files'] ?? 0,
                'urls' => $g['urls'] ?? 0,
                'change_since_previous_check' => isset($previous[$name]) ? (int) ($g['urls'] ?? 0) - $previous[$name] : null,
                'failed_files' => $g['failed_files'] ?? 0,
                'slowest_file' => $g['slowest_file'] ?? null,
                'slowest_seconds' => $g['slowest_seconds'] ?? null,
            ], array_keys($groups), $groups),
            'problems' => array_values((array) ($report['findings'] ?? [])),
            'page_sample' => $report['pages'] ?? ['checked' => false],
            'news_without_slug' => $report['news'] ?? ['checked' => false],
            'not_covered' => 'Whether Google has crawled or indexed these URLs: Search Console is not connected. This check reads the sitemaps as a crawler would and opens a few of their pages; it does not know what Google did with them.',
            'how_checked' => 'Daily at 05:30 Manila time: the sitemap index, every sitemap it lists and those robots.txt names, each URL checked for shape and repeats, the URL count per group compared with the previous check, the news feed searched for articles with no slug, and a few random pages of each group opened (3 a group, 6 of the listings) without following redirects. "bad" = wrong for search engines now; "warn" = worth a look.',
        ];

        if ($group !== null && $group !== '') {
            $files = array_values(array_filter((array) ($report['files'] ?? []), fn (array $f): bool => ($f['group'] ?? '') === $group));
            $answer['group_files'] = $files === []
                ? ['note' => 'No sitemap of the group "'.$group.'" at this check. Groups: '.implode(', ', array_keys($groups)).'.']
                : $files;
        }

        if ($historyDays > 0) {
            $answer['history'] = DB::table('sitemap_checks')
                ->whereNotNull('finished_at')
                ->where('finished_at', '>=', now()->subDays($historyDays))
                ->orderByDesc('finished_at')
                ->limit(60)
                ->get(['finished_at', 'ok', 'sitemaps_total', 'urls_total', 'problems_count'])
                ->map(fn (object $r): array => [
                    'checked_at' => Carbon::parse($r->finished_at)->setTimezone(self::MANILA)->toIso8601String(),
                    'ok' => (bool) $r->ok,
                    'sitemap_files' => (int) $r->sitemaps_total,
                    'urls' => (int) $r->urls_total,
                    'problems' => (int) $r->problems_count,
                ])->all();
        }

        return $answer;
    }

    /** @return array<string, mixed> */
    private function report(?object $row): array
    {
        if ($row === null || $row->report === null) {
            return [];
        }

        return (array) json_decode((string) $row->report, true);
    }

    /** URLs per group at the check before this one. @return array<string, int> */
    private function before(object $row): array
    {
        $earlier = DB::table('sitemap_checks')
            ->whereNotNull('finished_at')
            ->where('finished_at', '<', $row->finished_at)
            ->orderByDesc('finished_at')
            ->first();

        return array_map(fn (array $g): int => (int) ($g['urls'] ?? 0), (array) ($this->report($earlier)['groups'] ?? []));
    }

    /** @return array{int, int} bad, warn */
    private function levels(array $report): array
    {
        $levels = array_count_values(array_column((array) ($report['findings'] ?? []), 'level'));

        return [(int) ($levels[SitemapChecker::BAD] ?? 0), (int) ($levels[SitemapChecker::WARN] ?? 0)];
    }
}
