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
 * The BIR zonal values as a box in the chat (an MCP App), shown with zonal_value's answer, as the website's zonal panel
 * draws them: the range, the land classes, the street records (searchable, by class; a tap prices a lot on that rate),
 * the calculator (size, price, sold / inherited / donated, with the same taxes as PropertyTaxes), a city's barangays (a
 * tap opens that barangay's streets in the box, through zonal_value itself), a budget, bargains, and the taxes on a
 * price alone. It reads nothing but zonal_value, which only reads, and loads nothing but the bargains' listing photos
 * from our own photo storage.
 */
#[Uri('ui://filipinohomes/zonal')]
#[Description('BIR zonal values as in the website\'s panel: the street records, the land classes, and a calculator for a size, a price and the taxes of a sale, an inheritance or a donation.')]
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class ZonalApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.zonal', ['title' => 'BIR zonal value']);
    }

    /**
     * The bargains' listing photos from our S3 storage, as the listing cards load them. No ui.domain, as for the other
     * boxes: one from the API's host would not match the connector address Claude knows.
     */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->csp(Csp::make()->resourceDomains(MagazinesApp::imageHosts()))->withoutDomain();
    }
}
