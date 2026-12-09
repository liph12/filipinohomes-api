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
 * find_offices' answer as office cards in the chat (an MCP App): each with its photo, kind, distance, address and contact
 * person, a Directions button (Google Maps) and an Open button for its page on the website, where its phone numbers
 * are. It only draws the answer and opens links; it calls no tool, and loads images only from our S3 storage.
 */
#[Uri('ui://filipinohomes/offices')]
#[Description('Filipino Homes offices as cards: address, contact person, distance, and buttons for directions and the office page.')]
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class OfficesApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.offices', ['title' => 'Filipino Homes offices']);
    }

    /** The photos from our S3 storage only (as the listing cards); no ui.domain, as for the other boxes. */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->csp(Csp::make()->resourceDomains(MagazinesApp::imageHosts()))->withoutDomain();
    }
}
