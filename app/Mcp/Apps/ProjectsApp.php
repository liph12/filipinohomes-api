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
 * find_projects' answer as development cards in the chat (an MCP App): each with its cover photo, place, live units
 * (for sale, for rent, foreclosed), their price ranges, bedrooms, floor areas and kinds, and an Open button for its page
 * on the website. It only draws the answer and opens links; it calls no tool, and loads images only from our S3 storage.
 */
#[Uri('ui://filipinohomes/projects')]
#[Description('Filipino Homes developments as cards: place, live units, price ranges, and a button to open each on the website.')]
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class ProjectsApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.projects', ['title' => 'Filipino Homes developments']);
    }

    /** The photos from our S3 storage only (as the listing cards); no ui.domain, as for the other boxes. */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->csp(Csp::make()->resourceDomains(MagazinesApp::imageHosts()))->withoutDomain();
    }
}
