<?php

namespace Tests\Feature;

use App\Services\Seo\SitemapChecker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * sitemap:check reads a website's sitemaps as a crawler would and saves what is wrong with them (the 2026-12-22 audit,
 * automated). The website here is a fake one; each test changes one thing about it.
 */
class SitemapCheckTest extends TestCase
{
    private const SITE = 'https://site.test';

    /** @var array<string, array{0: int, 1: string}> path → status, body */
    private array $pages = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.frontend.url' => self::SITE,
            'services.homesphnews.base_url' => 'https://news.test/api',
            'services.homesphnews.key' => 'news-key',
        ]);
        (require database_path('migrations/2026_12_22_000003_create_sitemap_checks_table.php'))->up();

        $page = '<html><head><title>A page | FilipinoHomes</title><meta name="robots" content="index, follow"/><link rel="canonical" href="%s"/></head></html>';
        $this->pages = [
            '/robots.txt' => [200, "User-agent: *\nSitemap: ".self::SITE."/sitemap.xml\nSitemap: ".self::SITE."/news-sitemap.xml\n"],
            '/sitemap.xml' => [200, $this->index(['sitemap-listings-1.xml', 'sitemap-news-1.xml'])],
            '/sitemap-listings-1.xml' => [200, $this->urlset(['/house-a', '/house-b', '/house-c'])],
            '/sitemap-news-1.xml' => [200, $this->urlset(['/news/rates-rise', '/news/market-note'])],
            '/news-sitemap.xml' => [200, $this->urlset(['/news/rates-rise'])],
        ];
        foreach (['/house-a', '/house-b', '/house-c', '/news/rates-rise', '/news/market-note'] as $path) {
            $this->pages[$path] = [200, sprintf($page, self::SITE.$path)];
        }
        $this->news([['slug' => 'rates-rise', 'title' => 'Rates rise'], ['slug' => 'market-note', 'title' => 'Market note']]);
    }

    /** @param  list<string>  $files */
    private function index(array $files): string
    {
        return '<?xml version="1.0"?><sitemapindex>'.implode('', array_map(fn (string $f): string => '<sitemap><loc>'.self::SITE.'/'.$f.'</loc></sitemap>', $files)).'</sitemapindex>';
    }

    /** @param  list<string>  $paths */
    private function urlset(array $paths): string
    {
        return '<?xml version="1.0"?><urlset>'.implode('', array_map(fn (string $p): string => '<url><loc>'.(str_starts_with($p, 'http') ? $p : self::SITE.$p).'</loc></url>', $paths)).'</urlset>';
    }

    /** @param  list<array{slug: string, title: string}>  $articles */
    private function news(array $articles): void
    {
        $this->pages['news-feed'] = [200, json_encode(['data' => ['data' => $articles, 'last_page' => 1]])];
    }

    private function fake(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_starts_with($url, 'https://news.test/')) {
                [$status, $body] = $this->pages['news-feed'];

                return Http::response($body, $status, ['Content-Type' => 'application/json']);
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            [$status, $body] = $this->pages[$path] ?? [404, 'Not Found'];

            return Http::response($body, $status, $status === 301 ? ['Location' => self::SITE.'/elsewhere'] : []);
        });
    }

    /** @return array<string, mixed> */
    private function check(array $previous = [], bool $pages = true): array
    {
        $this->fake();

        return (new SitemapChecker)->run($previous, $pages);
    }

    /** @return list<string> */
    private function whats(array $result, ?string $level = null): array
    {
        return array_values(array_map(fn (array $f): string => $f['what'], array_filter($result['report']['findings'], fn (array $f): bool => $level === null || $f['level'] === $level)));
    }

    public function test_a_healthy_website_has_nothing_to_report(): void
    {
        $result = $this->check();

        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['report']['findings']);
        $this->assertSame(3, $result['sitemaps_total'], 'the two in the index and the one robots.txt adds');
        $this->assertSame(5, $result['urls_total'], 'the Google News sitemap repeats news URLs and is not counted again');
        $this->assertSame(['files' => 1, 'urls' => 3, 'failed_files' => 0], array_intersect_key($result['report']['groups']['listings'], ['files' => 1, 'urls' => 1, 'failed_files' => 1]));
        $this->assertSame(1, $result['report']['groups']['google-news']['urls']);
        $this->assertSame(['checked' => true, 'sampled' => 5, 'fine' => 5, 'blocked' => 0, 'problems' => []], $result['report']['pages']);
        $this->assertSame(['checked' => true, 'articles' => 2, 'without_slug' => 0, 'titles' => []], $result['report']['news']);
    }

    public function test_the_news_hub_listed_for_an_article_without_a_slug_is_found(): void
    {
        $this->pages['/sitemap-news-1.xml'] = [200, $this->urlset(['/news/rates-rise', '/news/', '/news/'])];
        $this->news([['slug' => 'rates-rise', 'title' => 'Rates rise'], ['slug' => '', 'title' => 'Canada healthcare'], ['slug' => ' ', 'title' => 'Digital leap']]);

        $result = $this->check(pages: false);

        $this->assertFalse($result['ok']);
        $this->assertContains('URLs that end in a slash', $this->whats($result, SitemapChecker::BAD));
        $this->assertContains('URLs listed twice in one sitemap', $this->whats($result, SitemapChecker::WARN));
        $this->assertContains('News articles with no slug', $this->whats($result, SitemapChecker::WARN));
        $this->assertSame(['checked' => true, 'articles' => 3, 'without_slug' => 2, 'titles' => ['Canada healthcare', 'Digital leap']], $result['report']['news']);
    }

    public function test_a_sitemap_or_the_index_that_does_not_load_is_reported(): void
    {
        $this->pages['/sitemap-news-1.xml'] = [500, 'boom'];
        $result = $this->check(pages: false);
        $this->assertFalse($result['ok']);
        $this->assertSame(['A sitemap did not load'], $this->whats($result, SitemapChecker::BAD));
        $this->assertSame(1, $result['report']['groups']['news']['failed_files']);

        $this->pages['/sitemap.xml'] = [503, 'down'];
        $result = $this->check(pages: false);
        $this->assertContains('The sitemap index did not load', $this->whats($result, SitemapChecker::BAD));
    }

    public function test_a_sitemap_the_website_refuses_is_a_warning_not_a_failure(): void
    {
        $this->pages['/sitemap-news-1.xml'] = [403, 'Forbidden'];

        $result = $this->check(pages: false);

        $this->assertTrue($result['ok']);
        $this->assertSame(['A sitemap refused the check'], $this->whats($result));
    }

    public function test_urls_in_two_sitemaps_and_urls_on_another_site_are_reported(): void
    {
        $this->pages['/sitemap-news-1.xml'] = [200, $this->urlset(['/news/rates-rise', '/house-a', 'https://elsewhere.test/x'])];

        $result = $this->check(pages: false);

        $this->assertContains('URLs on another site', $this->whats($result, SitemapChecker::BAD));
        $this->assertContains('URLs listed in more than one sitemap', $this->whats($result, SitemapChecker::WARN));
    }

    public function test_a_group_that_shrank_or_vanished_since_the_last_check_is_reported(): void
    {
        $result = $this->check(['listings' => 100, 'news' => 2, 'agents' => 40], pages: false);

        $whats = $this->whats($result);
        $this->assertContains('Far fewer URLs than at the last check', $whats, 'listings 100 → 3');
        $this->assertContains('A group of sitemaps is gone', $whats, 'agents');
        $this->assertCount(2, $whats, 'news 2 → 2 is not a drop');
    }

    public function test_sampled_pages_that_would_not_be_indexed_as_listed_are_reported(): void
    {
        $this->pages['/house-a'] = [200, '<html><head><title>A</title><meta name="robots" content="noindex, follow"/></head></html>'];
        $this->pages['/house-b'] = [301, ''];
        $this->pages['/house-c'] = [200, '<html><head><title>Article Not Found | FilipinoHomes</title></head></html>'];
        $this->pages['/news/market-note'] = [200, '<html><head><title>N</title><link rel="canonical" href="'.self::SITE.'/news/other"/></head></html>'];

        $result = $this->check();
        $problems = collect($result['report']['pages']['problems'])->keyBy(fn (array $p): string => (string) parse_url($p['url'], PHP_URL_PATH));

        $this->assertFalse($result['ok']);
        $this->assertSame(['is noindex'], $problems['/house-a']['issues']);
        $this->assertStringStartsWith('redirects for good', $problems['/house-b']['issues'][0]);
        $this->assertSame(['says "Article Not Found | FilipinoHomes"'], $problems['/house-c']['issues']);
        $this->assertSame(SitemapChecker::WARN, $problems['/news/market-note']['level'], 'another canonical is worth a look');
        $this->assertSame(1, $result['report']['pages']['fine']);
    }

    public function test_the_command_saves_the_check_keeps_90_days_and_a_dry_run_saves_nothing(): void
    {
        $this->fake();
        DB::table('sitemap_checks')->insert(['finished_at' => now()->subDays(91), 'report' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('sitemap:check', ['--dry-run' => true, '--no-pages' => true])->assertSuccessful();
        $this->assertSame(1, DB::table('sitemap_checks')->count());

        $this->artisan('sitemap:check', ['--no-pages' => true])->assertSuccessful();
        $row = DB::table('sitemap_checks')->first();
        $this->assertSame(1, DB::table('sitemap_checks')->count(), 'the 91-day-old check is pruned');
        $this->assertSame(1, (int) $row->ok);
        $this->assertSame(5, (int) $row->urls_total);
        $this->assertSame(['checked' => false], json_decode($row->report, true)['pages']);
    }

    public function test_files_are_grouped_by_name(): void
    {
        $this->assertSame('listings', SitemapChecker::group('sitemap-listings-12.xml'));
        $this->assertSame('offices', SitemapChecker::group('sitemap-offices.xml'));
        $this->assertSame('google-news', SitemapChecker::group('news-sitemap.xml'));
        $this->assertSame('images', SitemapChecker::group('image-sitemap.xml'));
    }
}
