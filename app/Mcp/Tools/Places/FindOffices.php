<?php

namespace App\Mcp\Tools\Places;

use App\Mcp\Apps\OfficesApp;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\McpListingSearch\OfficeFinder;
use App\Services\McpListingSearch\Places;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Filipino Homes' offices (About > Offices on the website) by name, nearest to a place or nearest to a point, for
 * everyone, with no switch: the Offices pages are public. The search is OfficeFinder's; each office comes with its
 * address, contact person, distance, photo, page and a directions link, drawn as cards in the chat (OfficesApp). Like
 * every answer of the server, no phone number or email address: the office's page has them.
 */
#[Name('find_offices')]
#[Title('Filipino Homes offices')]
#[Description('Use this, not a web search, for Filipino Homes\' own offices (branches and the headquarters, where to visit us, the nearest office): by name, nearest to a province, city or barangay, or nearest to a latitude and longitude (for a landmark, a street, a mall or "near me" when the person gives where they are). Each with its address, contact person, opening hours when on record, distance in km (a straight line), photo, its page on filipinohomes.com (where its phone numbers and email are, with call buttons) and a Google Maps directions link. With nothing given, all offices, the headquarters first; up to 70 lists them all. Read-only.')]
#[RendersApp(OfficesApp::class)]
final class FindOffices extends FhTool
{
    protected function open(User $user, McpRole $role): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('Words in an office\'s name or address, for example "Osmeña" or "Davao".'),
            'province' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('Nearest to a province, by name, for example "Bohol".'),
            'city' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('Nearest to a city, by name, for example "Mandaue City". Give the province too when more than one city has the name.'),
            'barangay' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('Nearest to a barangay, by name; needs its city.'),
            'latitude' => $schema->number()->min(OfficeFinder::LATITUDE[0])->max(OfficeFinder::LATITUDE[1])->description('Nearest to this point, with longitude: a landmark\'s or the person\'s own, in the Philippines. Not with a place.'),
            'longitude' => $schema->number()->min(OfficeFinder::LONGITUDE[0])->max(OfficeFinder::LONGITUDE[1])->description('The point\'s longitude, with latitude.'),
            'limit' => $schema->integer()->min(1)->max(OfficeFinder::MAX_LIMIT)->default(OfficeFinder::DEFAULT_LIMIT)->description('Offices to return, up to '.OfficeFinder::MAX_LIMIT.' (default '.OfficeFinder::DEFAULT_LIMIT.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'province' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'city' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'barangay' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'latitude' => ['nullable', 'numeric', 'between:'.OfficeFinder::LATITUDE[0].','.OfficeFinder::LATITUDE[1]],
            'longitude' => ['nullable', 'numeric', 'between:'.OfficeFinder::LONGITUDE[0].','.OfficeFinder::LONGITUDE[1]],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.OfficeFinder::MAX_LIMIT],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        return app(OfficeFinder::class)->find(array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null));
    }
}
