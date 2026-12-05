<?php

namespace App\Mcp\Apps;

use Laravel\Mcp\Enums\CacheScope;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Cacheable;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Ui\AppMeta;
use Laravel\Mcp\Server\Ui\Csp;

/**
 * The magazines as a box in the chat (an MCP App), shown with the magazines tool's answer: each issue's cover with its
 * title, city and year and a Read button, the pages a search found with their snippets and an Open button, an issue's
 * pages, or one page. It only draws what the tool answered and opens links on the website; it calls no tool and sends
 * nothing. The covers are on our S3 storage, the one place it may load images from.
 */
#[Uri('ui://filipinohomes/magazines')]
#[Description('The Filipino Homes magazines as covers with their titles, and the pages a search found, each opening the reader on the website.')]
// The same page for everyone and it holds nothing of anyone's (what it shows comes with each answer).
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class MagazinesApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.magazines', ['title' => 'Filipino Homes magazines']);
    }

    /**
     * Images from our S3 storage only. No ui.domain, as for the event cover box: one derived from the API's own host does
     * not match the connector address Claude knows (behind the website's proxy), and Claude then refuses to show the box.
     */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->csp(Csp::make()->resourceDomains(self::imageHosts()))->withoutDomain();
    }

    /** @return list<string> the addresses the covers are served from: the storage's public address and its bucket's own */
    public static function imageHosts(): array
    {
        $hosts = [];
        $url = (string) config('filesystems.disks.s3.url');
        if (preg_match('#^https://[^/]+#i', $url, $m) === 1) {
            $hosts[] = strtolower($m[0]);
        }
        $bucket = (string) config('filesystems.disks.s3.bucket');
        $region = (string) config('filesystems.disks.s3.region');
        if ($bucket !== '' && $region !== '') {
            $hosts[] = "https://{$bucket}.s3.{$region}.amazonaws.com";
        }

        return array_values(array_unique($hosts));
    }
}
