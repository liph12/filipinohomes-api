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

/**
 * market_prices' answer as a box in the chat (an MCP App): the median asking price and the median per square metre,
 * the average, lowest, highest and middle half of each, how many listings they are of, the wider place when there are
 * too few, and the notes on what was counted. It only draws the answer: it calls no tool, opens nothing and loads
 * nothing.
 */
#[Uri('ui://filipinohomes/prices')]
#[Description('What Filipino Homes listings in a place ask: the median, average, range and middle half, in total and per square metre.')]
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class PricesApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.prices', ['title' => 'Market prices']);
    }

    /** No ui.domain, as for the other boxes; it loads nothing from anywhere. */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->withoutDomain();
    }
}
