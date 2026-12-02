<?php

namespace App\Services\McpListingSearch;

use App\Mcp\Support\McpLinks;
use App\Support\Briefs;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reads what the tool was asked into a Search: the arguments, and, with `lead_id`, one of the caller's own buyer
 * leads (the brief a client filled in on the caller's Buyers & Sellers Link) read as a search.
 *
 * A lead is the caller's when it came through their link, which is the rule of the page that lists them
 * (BriefLinkController::myBriefs: `user_id` is theirs, or `agent_id` is their agent row). Anyone else's, and one that
 * does not exist, is answered the same way, in the same words, so the answer says nothing about which it is.
 * Only the columns a search needs are read (the budget and the answers on the form): never the client's name,
 * phone, email or message, and nothing a client typed is repeated, because what a client typed is data.
 *
 * What a lead's answers mean here is what the form says they mean (config/briefs.php):
 *   budget       the band's own range ("₱3M – 5M"): from its floor up to the next band's floor, the last band open-ended
 *   types        House and Lot, Condominium, Townhouse, Lot only, Apartment or building, Commercial, Farm or beach property
 *                (below: TYPES). A lead with several asks for any of them
 *   bedrooms     Studio is no bedroom, 5+ is five or more; several choices ask for any of them. Only for houses and condominiums
 *   areas        the places the form names, and the cities the client typed that the website has, any of them; "Open to
 *                suggestions" is anywhere
 * What is not searched (pre-selling or ready for occupancy, the must-haves) is said in the answer, not guessed at.
 */
final class Wishes
{
    /** A lead that is not the caller's, one that does not exist, and one that is not a number anyone has: the same words. */
    private const NO_LEAD = 'There is no buyer lead of yours with that id. Your buyer leads are on the Buyers & Sellers Link page of the website.';

    /** What a buyer's property type is on the website: [property type, its subtypes (null is all of them)]. */
    private const TYPES = [
        'house_lot' => [['House', ['House and Lot']]],
        'condo' => [['Condominium', null]],
        'townhouse' => [['House', ['Townhouse']]],
        'lot' => [['Land', ['Residential Lot']]],
        'apartment' => [['House', ['Apartment']]],
        'commercial' => [['Commercial', null]],
        'farm' => [['Land', ['Agricultural Lot', 'Beach Lot']], ['House', ['Beach House / Resort']]],
    ];

    /** Where the places the form names are on the website: a city where it names a city, a province or Metro Manila where it names those. */
    private const AREAS = [
        'metro_manila' => ['province' => 'Metro Manila', 'city' => null],
        'cebu' => ['province' => 'Cebu', 'city' => null],
        'davao' => ['province' => 'Davao del Sur', 'city' => 'Davao City'],
        'iloilo' => ['province' => 'Iloilo', 'city' => 'Iloilo City'],
        'bacolod' => ['province' => 'Negros Occidental', 'city' => 'Bacolod City'],
        'cdo' => ['province' => 'Misamis Oriental', 'city' => 'Cagayan de Oro City'],
        'pampanga' => ['province' => 'Pampanga', 'city' => null],
        'cavite' => ['province' => 'Cavite', 'city' => null],
        'laguna' => ['province' => 'Laguna', 'city' => null],
        'batangas' => ['province' => 'Batangas', 'city' => null],
        'bohol' => ['province' => 'Bohol', 'city' => null],
        'baguio' => ['province' => 'Benguet', 'city' => 'Baguio City'],
        'palawan' => ['province' => 'Palawan', 'city' => null],
    ];

    /** What the purchases are: a buyer buys at the full price (For Sale, Foreclosed), not rents and not takes over a loan. */
    private const BUYING = ['For Sale', 'Foreclosed'];

    /** The most developments one name is looked up as. */
    private const MAX_PROJECTS = 10;

    public function __construct(private readonly Catalog $catalog, private readonly Places $places) {}

    /**
     * @param  array<string, mixed>  $arguments  the tool's validated arguments
     *
     * @throws InvalidArgumentException a place, a development or a lead that is not there, or arguments that cannot go together
     */
    public function from(array $arguments, int $userId, ?int $agentId): Search
    {
        $lead = isset($arguments['lead_id']) ? $this->lead((int) $arguments['lead_id'], $userId, $agentId) : null;
        $notes = $lead['notes'] ?? [];
        $from = [];
        $replaced = [];

        // ── Category ──
        $category = isset($arguments['category']) ? (string) $arguments['category'] : null;
        $categories = $category !== null ? [$category] : ($lead !== null ? self::BUYING : []);

        // ── Price ──
        $explicit = isset($arguments['min_price']) || isset($arguments['max_price']);
        [$min, $max] = [$arguments['min_price'] ?? null, $arguments['max_price'] ?? null];

        if ($explicit && $category === null && $lead === null) {
            throw new InvalidArgumentException('Give the category with a price range: a sale price and a monthly rent cannot be compared.');
        }

        if ($min !== null && $max !== null && (int) $min > (int) $max) {
            throw new InvalidArgumentException('min_price is more than max_price.');
        }

        $budget = null;

        if ($explicit && $lead !== null && $lead['budget'] !== null) {
            $replaced[] = 'budget';
        } elseif ($lead !== null && $lead['budget'] !== null) {
            if (array_diff($categories, self::BUYING) === []) {
                [$min, $max, $budget] = [$lead['min'], $lead['max'], $lead['budget']];
                $from[] = 'budget';
            } else {
                $notes[] = 'The lead\'s budget is a purchase budget, so it was not applied to '.implode(', ', $categories).'.';
            }
        }

        // ── Types and bedrooms ──
        $type = isset($arguments['type']) ? (string) $arguments['type'] : null;
        $asksBedrooms = isset($arguments['bedrooms']);

        if ($asksBedrooms && $type !== null && ! in_array($type, PublicListings::BUILDINGS, true)) {
            throw new InvalidArgumentException('Bedrooms only apply to houses and condominiums.');
        }

        $types = [];

        if ($type !== null) {
            $clause = $this->catalog->clause($type, $type);

            if ($clause === null) {
                throw new InvalidArgumentException('The website has no property type "'.$type.'".');
            }

            $types = [$clause];

            if ($lead !== null && $lead['types'] !== []) {
                $replaced[] = 'types';
            }
        } elseif ($lead !== null && $lead['types'] !== []) {
            $types = $lead['types'];
            $from[] = 'types';
        }

        [$exact, $orMore] = [[], null];

        if ($asksBedrooms) {
            $count = (int) $arguments['bedrooms'];

            if ($arguments['bedrooms_or_more'] ?? false) {
                $orMore = $count;
            } else {
                $exact = [$count];
            }

            if ($lead !== null && ($lead['bedrooms'][0] !== [] || $lead['bedrooms'][1] !== null)) {
                $replaced[] = 'bedrooms';
            }
        } elseif ($lead !== null && ($lead['bedrooms'][0] !== [] || $lead['bedrooms'][1] !== null)) {
            [$exact, $orMore] = $lead['bedrooms'];
            $from[] = 'bedrooms';
        }

        if (($exact !== [] || $orMore !== null) && $types !== [] && ! array_filter($types, fn (TypeClause $clause): bool => $clause->buildings)) {
            [$exact, $orMore] = [[], null];
            $notes[] = 'Bedrooms were not applied: they only mean something for houses and condominiums.';
            $from = array_values(array_diff($from, ['bedrooms']));
        }

        // ── Places ──
        $named = isset($arguments['province']) || isset($arguments['city']) || isset($arguments['barangay']);
        $places = [];

        if ($named) {
            $place = $this->places->resolve($arguments['province'] ?? null, $arguments['city'] ?? null, $arguments['barangay'] ?? null);
            $places = $place === null ? [] : [$place];

            if ($lead !== null && $lead['areas'] !== []) {
                $replaced[] = 'areas';
            }
        } elseif ($lead !== null && $lead['areas'] !== []) {
            $places = $lead['areas'];
            $from[] = 'areas';
        }

        // ── A development ──
        $project = isset($arguments['project']) ? $this->project((string) $arguments['project']) : null;

        $wish = new Wish(
            categories: $categories,
            types: $types,
            minPrice: $min === null ? null : (int) $min,
            maxPrice: $max === null ? null : (int) $max,
            bedrooms: $exact,
            bedroomsFrom: $orMore,
            places: $places,
            projectIds: $project['ids'] ?? [],
        );

        if ($replaced !== []) {
            $notes[] = 'What you gave replaced the lead\'s '.implode(', ', $replaced).'.';
        }

        return new Search($wish, $notes, $lead['answer'] ?? null, $from, $project['name'] ?? null, $budget);
    }

    // ── A development ───────────────────────────────────────────────────────

    /**
     * A development by its name, in the projects table (a few hundred rows, not listing text): the exact name, then
     * names that start with it, then names that have it in them.
     *
     * @return array{ids: list<int>, name: string}
     *
     * @throws InvalidArgumentException when no development has that name
     */
    private function project(string $typed): array
    {
        $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $typed)));
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $name);

        foreach ([['=', $name], ['like', $escaped.'%'], ['like', '%'.$escaped.'%']] as [$operator, $value]) {
            $rows = DB::table('projects')
                ->whereNull('deleted_at')
                ->when($operator === '=', fn (Builder $q) => $q->whereRaw('lower(name) = ?', [$value]), fn (Builder $q) => $q->whereRaw("lower(name) like ? escape '!'", [$value]))
                ->orderBy('name')
                ->limit(self::MAX_PROJECTS)
                ->get(['id', 'name']);

            if ($rows->isNotEmpty()) {
                return ['ids' => $rows->pluck('id')->map(fn ($id): int => (int) $id)->all(), 'name' => (string) $rows->first()->name];
            }
        }

        throw new InvalidArgumentException('The website has no development with that name.');
    }

    // ── A buyer lead ────────────────────────────────────────────────────────

    /**
     * The caller's buyer lead as a search.
     *
     * @return array{min: int|null, max: int|null, budget: string|null, types: list<TypeClause>, bedrooms: array{0: list<int>, 1: int|null}, areas: list<Place>, notes: list<string>, answer: array<string, mixed>}
     *
     * @throws InvalidArgumentException when it is not a buyer lead of the caller's
     */
    private function lead(int $id, int $userId, ?int $agentId): array
    {
        // The rule of BriefLinkController::myBriefs: a brief of the caller's link.
        $row = DB::table('client_briefs')
            ->where('id', $id)
            ->where(function (Builder $mine) use ($userId, $agentId): void {
                $mine->where('user_id', $userId);

                if ($agentId !== null) {
                    $mine->orWhere('agent_id', $agentId);
                }
            })
            ->first(['id', 'kind', 'budget', 'profile']);

        if ($row === null) {
            throw new InvalidArgumentException(self::NO_LEAD);
        }

        if ($row->kind !== 'buyer') {
            throw new InvalidArgumentException('That lead is a seller\'s, not a buyer\'s, so there is nothing to find listings for. Use one of your buyer leads.');
        }

        $profile = is_array($row->profile) ? $row->profile : (json_decode((string) $row->profile, true) ?: []);
        $profile = is_array($profile) ? $profile : [];
        [$min, $max, $budget] = $this->budget($row->budget);
        $types = $this->typesOf($profile);
        $bedrooms = $this->bedroomsOf($profile);
        [$areas, $notes] = $this->areasOf($profile);

        $notSearched = array_values(array_filter([
            $this->unsearched($profile, 'completion', 'Pre-selling or ready for occupancy', ['either']),
            $this->unsearched($profile, 'must_haves', 'Must-haves'),
        ]));

        return [
            'min' => $min,
            'max' => $max,
            'budget' => $budget,
            'types' => $types,
            'bedrooms' => $bedrooms,
            'areas' => $areas,
            'notes' => $notes,
            'answer' => [
                'id' => (int) $row->id,
                'link' => McpLinks::agentBuyerLead((int) $row->id),
                'budget' => $budget,
                'wants' => array_filter([
                    'property_types' => Briefs::label('buyer', 'property_types', $profile['property_types'] ?? null),
                    'bedrooms' => Briefs::label('buyer', 'bedrooms', $profile['bedrooms'] ?? null),
                    'areas' => $areas === [] ? null : implode('; ', array_map(fn (Place $place): string => $place->label, $areas)),
                ], fn (mixed $value): bool => $value !== null && $value !== ''),
                'not_searched' => $notSearched,
            ],
        ];
    }

    /**
     * The budget band as a range: from its floor to the next band's floor (the last band has no top).
     *
     * @return array{0: int|null, 1: int|null, 2: string|null}
     */
    private function budget(?string $key): array
    {
        $bands = array_values((array) config('briefs.budget'));

        foreach ($bands as $i => [$band, $label, $floor]) {
            if ($band === $key) {
                $next = $bands[$i + 1][2] ?? null;

                return [$floor > 0 ? (int) $floor : null, $next === null ? null : (int) $next, Briefs::budgetLabel($key) ?? $label];
            }
        }

        return [null, null, null];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return list<TypeClause>
     */
    private function typesOf(array $profile): array
    {
        $clauses = [];

        foreach ((array) ($profile['property_types'] ?? []) as $key) {
            foreach (self::TYPES[$key] ?? [] as [$type, $subtypes]) {
                $label = (string) (Briefs::label('buyer', 'property_types', $key) ?? $type);
                $clause = $this->catalog->clause($label, $type, $subtypes);

                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            }
        }

        return $clauses;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array{0: list<int>, 1: int|null} the exact counts, and the count from which it is "or more"
     */
    private function bedroomsOf(array $profile): array
    {
        $exact = [];
        $from = null;

        foreach ((array) ($profile['bedrooms'] ?? []) as $key) {
            if ($key === 'studio') {
                $exact[] = 0;
            } elseif ($key === '5_plus') {
                $from = 5;
            } elseif (is_string($key) && ctype_digit($key)) {
                $exact[] = (int) $key;
            }
        }

        return [array_values(array_unique($exact)), $from];
    }

    /**
     * The places a buyer picked, and the cities they typed that the website has. "Open to suggestions" is anywhere.
     *
     * @param  array<string, mixed>  $profile
     * @return array{0: list<Place>, 1: list<string>}
     */
    private function areasOf(array $profile): array
    {
        $keys = array_values(array_filter((array) ($profile['areas'] ?? []), 'is_string'));
        $typed = array_values(array_filter((array) ($profile['areas_cities'] ?? []), 'is_string'));
        $notes = [];

        if (in_array('open', $keys, true)) {
            return [[], ['The lead is open to suggestions on the area, so no area was applied.']];
        }

        $places = [];
        $missed = 0;

        foreach ($keys as $key) {
            if (! isset(self::AREAS[$key])) {
                continue;
            }

            try {
                $place = $this->places->resolve(self::AREAS[$key]['province'], self::AREAS[$key]['city'], null);
            } catch (InvalidArgumentException) {
                $place = null;
            }

            $place === null ? $missed++ : $places[] = $place->named((string) (Briefs::label('buyer', 'areas', $key) ?? $place->label));
        }

        // What the client typed is only ever looked up, never repeated: a city that the website has comes back under its own name.
        $unplaced = 0;

        foreach (array_slice($typed, 0, 8) as $name) {
            try {
                $place = $this->places->resolve(null, $name, null);
            } catch (InvalidArgumentException) {
                $unplaced++;

                continue;
            }

            if ($place !== null) {
                $places[] = $place;
            }
        }

        if ($missed > 0) {
            $notes[] = $missed.' of the areas the lead picked could not be placed on the website, so they were not searched.';
        }

        if ($unplaced > 0) {
            $notes[] = $unplaced.' of the cities the lead typed could not be placed (the website has no city by that name, or more than one), so they were not searched.';
        }

        return [$places, $notes];
    }

    /**
     * One of the answers that is not searched, said in the form's own words ("Must-haves: Near schools, Parking").
     *
     * @param  array<string, mixed>  $profile
     * @param  list<string>  $except  answers that ask for nothing
     */
    private function unsearched(array $profile, string $question, string $title, array $except = []): ?string
    {
        $value = $profile[$question] ?? null;

        if ($value === null || $value === [] || (is_string($value) && in_array($value, $except, true))) {
            return null;
        }

        $label = Briefs::label('buyer', $question, $value);

        return $label === null ? null : $title.': '.$label;
    }
}
