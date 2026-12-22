<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\McpActor;
use App\Mcp\Tools\ReportTool;
use App\Services\Seo\SitemapStatusReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Whether the website's sitemaps are as they should be, for an admin: the latest daily sitemap:check
 * (SitemapStatusReader), which reads every sitemap as a crawler would and opens a sample of their pages. The check
 * runs on the schedule, not in the call: the ~64 files take about a minute to fetch, longer than a request may take.
 *
 * Admins only, like fh_traffic and fh_ai_visibility. It reads saved results and changes nothing.
 */
#[Name('fh_sitemap_status')]
#[Title('Filipino Homes: sitemap status')]
#[Description('Whether the website\'s sitemaps are working, from the daily check (05:30 Manila time): whether the sitemap index and each sitemap load and how fast, URLs per group (listings, projects, news, agents, blogs, locations...) and the change since the previous check, URLs that are malformed or listed twice, news articles left out because they have no slug, and a sample of listed pages opened to see that each answers 200, is not noindex, does not redirect and names itself as canonical. "bad" = wrong for search engines now; "warn" = worth a look. Pass group for that group\'s files one by one, history_days for the trend of earlier checks. It does not know whether Google indexed the pages (Search Console is not connected). Read-only.')]
final class FhSitemapStatus extends ReportTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group' => $schema->string()->description('One group\'s sitemap files one by one: listings, projects, news, agents, blogs, locations, queries, facilities, barangays, magazines, pages, offices, static, categories, images, google-news.'),
            'history_days' => $schema->integer()->min(1)->max(30)->description('Also list the checks of the last N days (files, URLs, problems), for a trend.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'group' => ['nullable', 'string', 'max:40', 'regex:/^[a-z\-]+$/'],
            'history_days' => ['nullable', 'integer', 'min:1', 'max:30'],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        return app(SitemapStatusReader::class)->status(
            isset($input['group']) ? (string) $input['group'] : null,
            (int) ($input['history_days'] ?? 0),
        );
    }
}
