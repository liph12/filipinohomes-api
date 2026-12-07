<?php

namespace App\Mcp\Tools\Places;

use App\Mcp\Apps\ProjectsApp;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\McpListingSearch\Places;
use App\Services\McpListingSearch\ProjectFinder;
use App\Services\McpListingSearch\PublicListings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Filipino Homes' developments (the website's Projects: condominiums, subdivisions) by name, place and the units we
 * have in them, for everyone, with no switch: the Projects pages are public. The search is ProjectFinder's; each
 * development comes with its live units (counts, price ranges, bedrooms, areas, kinds), its cover photo and its page,
 * drawn as cards in the chat (ProjectsApp). Its units themselves are find_listings' (its `project`).
 */
#[Name('find_projects')]
#[Title('Filipino Homes developments')]
#[Description('Use this, not a web search, for developments (projects: condominium projects, condo buildings, subdivisions, townships, pre-selling and ready for occupancy) where Filipino Homes has units: by name, province, city or barangay, and by the units in them (for sale, for rent or foreclosed, a type, a price range, bedrooms). Up to 8, most live units first, each with its place, how many live units (for sale, for rent, foreclosed), their price ranges, bedrooms, floor areas and kinds (studio, 2 bedrooms, house and lot...), its cover photo and its page on filipinohomes.com. Prices are what our units ask, not a developer\'s price list. For a development\'s units, call find_listings with its name as project. Read-only.')]
#[RendersApp(ProjectsApp::class)]
final class FindProjects extends FhTool
{
    protected function open(User $user, McpRole $role): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('Part of a development\'s name, for example "Mivesa" or "Avida Riala".'),
            'province' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A province by name, for example "Cebu" or "Metro Manila".'),
            'city' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A city by name, for example "Cebu City". Give the province too when more than one city has the name.'),
            'barangay' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A barangay by name; needs its city.'),
            'category' => $schema->string()->enum(ProjectFinder::CATEGORIES)->description('Only developments with live units For Sale, For Rent or Foreclosed. A price range alone means For Sale.'),
            'type' => $schema->string()->enum(PublicListings::TYPES)->description('Only developments with units of this type: Condominium, House (a house and lot, a townhouse), Land or Commercial.'),
            'min_price' => $schema->integer()->min(0)->description('Only developments with a unit from this price, in pesos (a month for rent): "pre-selling under 5M" is max_price 5000000.'),
            'max_price' => $schema->integer()->min(0)->description('Only developments with a unit up to this price, in pesos (a month for rent).'),
            'bedrooms' => $schema->integer()->min(0)->max(10)->description('Only developments with a unit of exactly this many bedrooms (0 is a studio).'),
            'limit' => $schema->integer()->min(1)->max(ProjectFinder::MAX_LIMIT)->default(ProjectFinder::DEFAULT_LIMIT)->description('Rows to return, up to '.ProjectFinder::MAX_LIMIT.' (default '.ProjectFinder::DEFAULT_LIMIT.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'province' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'city' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'barangay' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'category' => ['nullable', 'string', Rule::in(ProjectFinder::CATEGORIES)],
            'type' => ['nullable', 'string', Rule::in(PublicListings::TYPES)],
            'min_price' => ['nullable', 'integer', 'min:0', 'max:5000000000'],
            'max_price' => ['nullable', 'integer', 'min:0', 'max:5000000000'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:10'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.ProjectFinder::MAX_LIMIT],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        return app(ProjectFinder::class)->find(array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null));
    }
}
