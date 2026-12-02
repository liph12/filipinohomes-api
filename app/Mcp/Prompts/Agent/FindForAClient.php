<?php

namespace App\Mcp\Prompts\Agent;

use App\Mcp\Prompts\McpPrompt;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\Agent\MyFindListings;
use App\Mcp\Tools\Agent\MyMarketPrices;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompts\Argument;

/** Live listings for a client, to forward. Offered with Leads and inquiries. */
#[Name('find_for_a_client')]
#[Title('Find listings for a client')]
#[Description('Find live listings that fit what a client is looking for, with links to forward.')]
final class FindForAClient extends McpPrompt
{
    protected function requires(): array
    {
        return [MyFindListings::class];
    }

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [new Argument('client', 'What the client is looking for: buy or rent, where, the type, the bedrooms, the budget.', true)];
    }

    protected function compose(Request $request, User $user, McpRole $role): string
    {
        $client = $this->text($request, 'client');
        $asked = $client === null
            ? 'Ask me what the client is looking for (buy or rent, where, the type of property, the bedrooms and the budget) before you search.'
            : "The client is looking for: {$client}";
        $prices = $this->offers(MyMarketPrices::class, $request)
            ? ' If the budget looks out of line for that place and type, check it with my_market_prices and tell me.'
            : '';

        return <<<TEXT
            Find listings for a client.

            {$asked}

            Search the live listings with my_find_listings. If something that matters is missing, ask me before you search. Give me up to five that fit, each with its price, its place and the link to forward to the client, and say which of them are mine.{$prices} Never give an agent's or an owner's contact details: the client gets the links.
            TEXT;
    }
}
