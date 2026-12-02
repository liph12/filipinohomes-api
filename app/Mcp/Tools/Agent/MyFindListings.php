<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\FindListingsTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_find_listings')]
#[Title('Find listings for a client')]
#[Description('Up to 8 live listings (public, active agent, not sold or rented) that fit what a client wants, newest first, each with its price, category, type, bedrooms, baths, floor and lot area, location by province, city, barangay and development, whether it is yours, and its public page to forward. Filter by category, type, province, city, barangay, price range, bedrooms and development, or give lead_id (one of your buyer leads) to search from its budget, property types, bedrooms and areas, with why each listing fits. No contact details, photos or street addresses. Read-only.')]
final class MyFindListings extends FindListingsTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
