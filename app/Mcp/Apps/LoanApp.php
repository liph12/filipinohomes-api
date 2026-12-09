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
 * loan_calculator's answer as a box in the chat (an MCP App): the monthly payment (or the price a budget reaches), the
 * down payment, loan, rate and term, the cash up front, the table across terms and rates, and the fees and taxes. It
 * only draws the answer, and opens the listing's page when there is one; it calls no tool and loads nothing.
 */
#[Uri('ui://filipinohomes/loan')]
#[Description('A home loan worked out: the monthly payment or the price a budget reaches, the cash up front, the fees, and a table across terms and rates.')]
#[Cacheable(ttlMs: 3_600_000, scope: CacheScope::Public)]
class LoanApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.loan', ['title' => 'Monthly payment calculator']);
    }

    /** No ui.domain, as for the other boxes; it loads nothing from anywhere. */
    public function appMeta(): AppMeta
    {
        return AppMeta::make()->withoutDomain();
    }
}
