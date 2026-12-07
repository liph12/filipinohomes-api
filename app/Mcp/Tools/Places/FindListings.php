<?php

namespace App\Mcp\Tools\Places;

use App\Mcp\Apps\ListingsApp;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\Listing\ListingCards;
use App\Services\McpListingSearch\ListingFinder;
use App\Services\McpListingSearch\Places;
use App\Services\McpListingSearch\PublicListings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Filipino Homes' own live listings by what is wanted, for everyone: an admin's Claude had no way to search them and
 * answered "a house and lot in Cebu City, 6M up" with another portal's listings. They are public (the website and
 * ASA-GPT search them for any visitor), so every role is offered this, with no switch, through any AI.
 *
 * The search is ListingFinder's, the one my_find_listings uses (the website's own rule: public, active agent, not sold
 * or rented), without a buyer lead: searching from a lead touches client data and stays in my_find_listings, behind
 * the "Leads and inquiries" switch. As there: no contact detail or street address, and a title is boxed as what an
 * agent wrote. Unlike there, each listing has what its public page shows beyond that: its main photo and the agent who
 * listed it, by name with their public profile (ListingCards), for the cards Claude draws in the chat (ListingsApp).
 */
#[Name('find_listings')]
#[Title('Filipino Homes listings')]
#[Description('Use this, not a web search, when someone wants properties for sale or for rent: Filipino Homes\' own live listings (public, active agent, not sold or rented), where another portal\'s listings are not ours. Up to 8, newest first, each with its price, category, type, bedrooms, baths, floor and lot area, place (province, city, barangay, development), whether it is yours, and its public page on filipinohomes.com to open or forward. Filter by category, type, province, city, barangay, price range, bedrooms and development; "6M up" is min_price 6000000. Each with its main photo and the agent who listed it (name and public profile), as on the website; no contact details or street addresses. Read-only.')]
#[RendersApp(ListingsApp::class)]
final class FindListings extends FhTool
{
    protected function open(User $user, McpRole $role): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'category' => $schema->string()->enum(PublicListings::CATEGORIES)->description('For Sale, For Rent, Foreclosed or Assume Balance (its price is only the cash-out). Needed with a price range.'),
            'type' => $schema->string()->enum(PublicListings::TYPES)->description('House (a house and lot, a townhouse), Condominium, Land or Commercial.'),
            'province' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A province by name, for example "Cebu" or "Metro Manila".'),
            'city' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A city by name, for example "Cebu City". Give the province too when more than one city has the name.'),
            'barangay' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A barangay by name; needs its city.'),
            'min_price' => $schema->integer()->min(0)->description('Lowest price in pesos (a month for rent): "6M up" is 6000000.'),
            'max_price' => $schema->integer()->min(0)->description('Highest price in pesos (a month for rent).'),
            'bedrooms' => $schema->integer()->min(0)->max(10)->description('Bedrooms in a house or condominium: exactly this many (0 is a studio), or this many or more with bedrooms_or_more.'),
            'bedrooms_or_more' => $schema->boolean()->default(false)->description('With bedrooms: that many or more.'),
            'project' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A development by name, for example "Mivesa".'),
            'limit' => $schema->integer()->min(1)->max(ListingFinder::MAX_LIMIT)->default(ListingFinder::DEFAULT_LIMIT)->description('Rows to return, up to '.ListingFinder::MAX_LIMIT.' (default '.ListingFinder::DEFAULT_LIMIT.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'category' => ['nullable', 'string', Rule::in(PublicListings::CATEGORIES)],
            'type' => ['nullable', 'string', Rule::in(PublicListings::TYPES)],
            'province' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'city' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'barangay' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'min_price' => ['nullable', 'integer', 'min:0', 'max:5000000000'],
            'max_price' => ['nullable', 'integer', 'min:0', 'max:5000000000'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:10'],
            'bedrooms_or_more' => ['nullable', 'boolean'],
            'project' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.ListingFinder::MAX_LIMIT],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        $input = array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null);

        // No lead here (a lead is client data: my_find_listings). The caller's own agent row marks their listings `yours`.
        $answer = app(ListingFinder::class)->find($input, $actor->user->id, $actor->agentId);

        // What each listing's public page shows beyond the facts: its main photo, and its agent by name and profile.
        $cards = app(ListingCards::class)->of(array_map(fn (array $row): int => (int) $row['id'], $answer['rows']));
        $answer['rows'] = array_map(function (array $row) use ($cards): array {
            $card = $cards[(int) $row['id']] ?? ['photo' => null, 'agent' => null];

            return $row + [
                'photo' => $card['photo'],
                'agent' => $card['agent'] === null ? null : ['name' => $card['agent']['name'], 'profile' => McpLinks::agent($card['agent']['slug'])],
            ];
        }, $answer['rows']);

        return $answer;
    }
}
