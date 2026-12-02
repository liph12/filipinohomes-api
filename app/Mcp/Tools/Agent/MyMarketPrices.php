<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\MarketPricesTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_market_prices')]
#[Title('Market prices')]
#[Description('What live listings for a place and a type are asking: how many, the median, average, lowest and highest price and middle half, and the same per square metre, for For Sale, For Rent (a month) or Foreclosed, in a province, city or barangay, for one property type or all. Asking prices of live listings with a believable price; Assume Balance, private, inactive-agent, sold, rented and flagged listings are left out, and the answer says what it counted and when it was read. Read-only.')]
final class MyMarketPrices extends MarketPricesTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
