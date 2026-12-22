<?php

namespace App\Console\Commands;

use App\Services\Seo\SitemapChecker;
use App\Services\Seo\SitemapStatusReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Checks the website's sitemaps (SitemapChecker) and saves the result in sitemap_checks, for fh_sitemap_status and the
 * morning brief. Daily at 05:30 Manila time (routes/console.php). It only reads the website; rows older than 90 days
 * are pruned.
 */
class CheckSitemaps extends Command
{
    private const KEEP_DAYS = 90;

    protected $signature = 'sitemap:check
        {--dry-run : Print the result, save nothing}
        {--no-pages : Skip opening a sample of the listed pages}
        {--site= : Check another address than FRONTEND_URL (e.g. https://filipinohomes.com from a local machine)}';

    protected $description = 'Check the website\'s sitemaps (loads, URL counts, bad URLs, a page sample) and save the result for fh_sitemap_status.';

    public function handle(SitemapStatusReader $reader): int
    {
        $dry = (bool) $this->option('dry-run');

        if (! $dry && ! $reader->available()) {
            $this->error('The sitemap_checks table does not exist yet: run the migration first (or use --dry-run).');

            return self::FAILURE;
        }

        $site = $this->option('site') ? (string) $this->option('site') : null;
        $result = (new SitemapChecker($site))->run(
            $reader->available() ? $reader->previousGroupCounts() : [],
            ! $this->option('no-pages'),
        );
        $report = $result['report'];

        $this->line(sprintf(
            '%s: %d sitemap files, %d URLs, index %s in %.1f s, %d problems (%s). Took %.0f s.',
            $result['ok'] ? 'OK' : 'NOT OK',
            $result['sitemaps_total'],
            $result['urls_total'],
            $report['index']['status'],
            $report['index']['seconds'],
            $result['problems_count'],
            $report['site'],
            $report['seconds'],
        ));

        foreach ($report['groups'] as $name => $g) {
            $this->line(sprintf('  %-16s %3d files %7d URLs  slowest %s %.1f s', $name, $g['files'], $g['urls'], $g['slowest_file'], $g['slowest_seconds']));
        }

        foreach ($report['findings'] as $f) {
            $this->line(sprintf('  [%s] %s — %s: %s', $f['level'], $f['where'], $f['what'], $f['detail']));
        }

        if (($report['pages']['checked'] ?? false) === true) {
            $this->line(sprintf('  pages: %d sampled, %d fine, %d blocked, %d with problems', $report['pages']['sampled'], $report['pages']['fine'], $report['pages']['blocked'], count($report['pages']['problems'])));
        }

        if ($dry) {
            $this->info('Dry run: nothing saved.');

            return self::SUCCESS;
        }

        $now = now();
        DB::table('sitemap_checks')->insert([
            'started_at' => $result['started_at'],
            'finished_at' => $result['finished_at'],
            'ok' => $result['ok'],
            'sitemaps_total' => $result['sitemaps_total'],
            'urls_total' => $result['urls_total'],
            'problems_count' => $result['problems_count'],
            'report' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('sitemap_checks')->where('finished_at', '<', $now->copy()->subDays(self::KEEP_DAYS))->delete();

        return self::SUCCESS;
    }
}
