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
 * find_listings' answer as listing cards in the chat (an MCP App): each with its main photo, price, category and type,
 * bedrooms, baths and areas, its place and development, the agent who listed it (their profile opens), and an Open
 * button for its public page. No contact detail.
 * It only draws the answer and opens links; it calls no tool, and loads images only from our S3 storage.
 */
#[Uri('ui://filipinohomes/listings')]
#[Description('Filipino Homes listings as cards: price, type, bedrooms, area, place, and a button to open each on the website.')]
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class ListingsApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.listings', ['title' => 'Filipino Homes listings']);
    }

    /** The photos from our S3 storage only (as the magazine covers); no ui.domain, as for the other boxes. */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->csp(Csp::make()->resourceDomains(MagazinesApp::imageHosts()))->withoutDomain();
    }
}
