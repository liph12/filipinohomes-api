<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpListingSearch\MarketPrices;
use App\Services\McpListingSearch\Places;
use App\Services\McpListingSearch\PublicListings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/**
 * What listings for a place and a type are asking: how many, the median and the average, the lowest and the highest,
 * and the same per square metre, over live listings, with a plain note on what is counted and what is left out. It
 * reads public listings only, so nothing in it is private.
 *
 * The query is MarketPrices'. This is the tool around it, listed only while the "Leads and inquiries" switch lets
 * the person's role in.
 */
abstract class MarketPricesTool extends ReportTool
{
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->enum(MarketPrices::CATEGORIES)->default('For Sale')->description('For Sale (default), For Rent (a month) or Foreclosed. Assume Balance has no prices of its own.'),
            'type' => $schema->string()->enum(PublicListings::TYPES)->description('House, Condominium, Land or Commercial. Leave out for all together.'),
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
        $input = array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null);

        return app(MarketPrices::class)->prices($input);
    }
}
