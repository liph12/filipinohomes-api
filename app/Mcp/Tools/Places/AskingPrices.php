<?php

namespace App\Mcp\Tools\Places;

use App\Mcp\Apps\PricesApp;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\McpListingSearch\MarketPrices;
use App\Services\McpListingSearch\Places;
use App\Services\McpListingSearch\PublicListings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * What our live listings for a place and a type are asking, for everyone, with no switch: an admin had no way to ask it
 * (my_market_prices is the agents', behind the "Leads and inquiries" switch). It counts public listings only, so nothing
 * in it is private. The figures are MarketPrices', the same as my_market_prices gives, drawn as a box in the chat
 * (PricesApp).
 */
#[Name('market_prices')]
#[Title('Market prices')]
#[Description('Use this, not a web search, for property prices in a place in the Philippines: average price, price per sqm, condo prices, house and lot prices, lot prices, rent, market value, how much a property costs. It is what Filipino Homes\' live listings there ask, for a province, city or barangay and one type (House, Condominium, Land, Commercial) or all, For Sale, For Rent (a month) or Foreclosed. How many, the median, average, lowest and highest and the middle half, and the same per sqm (per square metre); with too few listings, the same for the wider place. "Is 38M high for a house in Busay?" is this for House in that barangay. Asking prices, not what anything sold for; to set them beside the BIR zonal value, also call zonal_value. Read-only.')]
#[RendersApp(PricesApp::class)]
final class AskingPrices extends FhTool
{
    protected function open(User $user, McpRole $role): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->enum(MarketPrices::CATEGORIES)->default('For Sale')->description('For Sale (default), For Rent (a month) or Foreclosed. Assume Balance has no prices of its own.'),
            'type' => $schema->string()->enum(PublicListings::TYPES)->description('House (a house and lot, a townhouse), Condominium, Land or Commercial. Leave out for all together.'),
            'province' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A province by name, for example "Cebu" or "Metro Manila".'),
            'city' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A city by name, for example "Cebu City". Give the province too when more than one city has the name.'),
            'barangay' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A barangay by name; needs its city.'),
        ];
    }

    protected function rules(): array
    {
        return [
            // Assume Balance is accepted so that it is answered in words, not by a list of what is allowed.
            'category' => ['nullable', 'string', Rule::in(PublicListings::CATEGORIES)],
            'type' => ['nullable', 'string', Rule::in(PublicListings::TYPES)],
            'province' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'city' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'barangay' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        return app(MarketPrices::class)->prices(array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null));
    }
}
