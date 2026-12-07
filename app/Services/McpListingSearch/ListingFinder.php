<?php

namespace App\Services\McpListingSearch;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What the agent tool my_find_listings answers with: up to eight LIVE listings that fit what a client wants, each
 * with the website's public page, which the agent can forward. It is kept here, outside app/Mcp, because a query does
 * not belong in a tool (the fence test reads app/Mcp for them).
 *
 * Why it is not DataLayerService::getListingsByArguments(), which the plan suggested: that search is built on the
 * Listing and Property models, whose read hooks write (a Listing saves `is_featured`, a Property flips an expired
 * Authority to Sell and saves it), and it ranks sixty cards in PHP, tops up from a map-distance search and relaxes
 * the place one notch at a time: several queries a call. This is the same public-listing rule written as one plain
 * query on named tables (PublicListings), and it does one thing: it filters and gives the newest.
 *
 * What it costs, because the public search once took the production database down (joins and `LIKE '%word%'` on
 * listing text):
 *   - Two statements for the rows and a few lookups of tiny registry tables. The first selects only listing ids:
 *     listings, properties, their attributes, the category and the agent, every join on a primary key, every filter on
 *     a column that has an index (category, subtype, price, bedrooms, the place's ids, the development's id), newest
 *     (highest id) first, LIMIT nine at most. The second reads the names of those nine, by primary key.
 *   - No `LIKE` on listing text at all. A place is found in the registry by name first and the listings are held to
 *     its ids; a development is found by name in the projects table (a few hundred rows). A free-text search of listing
 *     titles is not offered, because nothing could serve it but a scan.
 *   - The statement carries a time limit (PublicListings::select()).
 *   - It does not count. `more` says there is another match after the rows shown; how many is not asked, because
 *     counting is the whole of the work the limit saves.
 *
 * What it will not do, on purpose:
 *   - It gives no contact detail, no photo, no address and no map pin, and nothing about the listing's agent but
 *     whether it is the caller's own (`yours`). Every column is named here.
 *   - It does not write, and it does not use the Listing or Property model.
 *   - It does not repeat anything a client wrote: a lead's answers come back as the form's own option labels.
 */
final class ListingFinder
{
    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 8;

    public function __construct(private readonly Wishes $wishes, private readonly Catalog $catalog, private readonly Places $places) {}

    /**
     * @param  array<string, mixed>  $arguments  the tool's validated arguments
     * @param  int|null  $agentId  the caller's own agent row: its listings are marked `yours`
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException an ask that cannot be read (a place that is not there, a lead that is not the caller's)
     */
    public function find(array $arguments, int $userId, ?int $agentId): array
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)));
        $search = $this->wishes->from($arguments, $userId, $agentId);
        $wish = $search->wish;
        $notes = $search->notes;

        if (in_array(PublicListings::ASSUME, $wish->categories, true) && $wish->asksForPrice()) {
            $notes[] = 'For Assume Balance the price is only the cash-out, so the price range was held to the cash-out.';
        }

        if ($wish->categories === [] && ! $wish->asksForPrice()) {
            $notes[] = 'No category was given, so sale, rent, foreclosed and assume balance listings are all in it. An assume balance price is only the cash-out.';
        }

        // One more than the limit: that is how it knows there are others.
        $ids = $this->ids($wish, $limit + 1);
        $more = count($ids) > $limit;
        $rows = $this->rows(array_slice($ids, 0, $limit), $search, $agentId);

        $answer = [
            'count' => count($rows),
            'more' => $more,
            'rows' => $rows,
            'searched_for' => $this->searchedFor($search),
        ];

        if ($search->lead !== null) {
            $answer['lead'] = $search->lead;
        }

        if ($rows === []) {
            $notes[] = 'Nothing live fits that. A wider price range, another area or fewer conditions may find some.';
        } elseif ($more) {
            $notes[] = 'There are more than these '.$limit.'. Narrow it (the place, the price, the bedrooms) to see others.';
        }

        $answer['notes'] = [...$notes, 'Live listings only: public, with an active agent and not sold or rented. Newest first. Each link is the listing\'s public page, which can be forwarded to a client.'];

        return $answer;
    }

    // ── The ids ─────────────────────────────────────────────────────────────

    /** @return list<int> */
    private function ids(Wish $wish, int $limit): array
    {
        $query = PublicListings::query();
        $this->narrow($query, $wish);

        // Held to nothing an index could look up first: read the newest listings first and stop at the first rows that fit.
        $broad = $wish->places === [] && $wish->projectIds === [] && ! $wish->asksForBedrooms() && ! $wish->asksForPrice();

        return $query
            ->select(PublicListings::select(['listings.id as id'], newestFirst: $broad))
            ->orderByDesc('listings.id')
            ->limit($limit)
            ->get()
            ->map(fn (object $row): int => (int) $row->id)
            ->all();
    }

    /** Holds the query to what is wanted, on indexed columns only. */
    private function narrow(Builder $query, Wish $wish): void
    {
        if ($wish->categories !== []) {
            $query->whereIn('listings.category_id', $this->catalog->categoryIds($wish->categories) ?: [0]);
        }

        if ($wish->minPrice !== null) {
            $query->where('listings.price', '>=', $wish->minPrice);
        }

        if ($wish->maxPrice !== null) {
            $query->where('listings.price', '<=', $wish->maxPrice);
        }

        $this->kinds($query, $wish);
        $this->places->apply($query, $wish->places);

        if ($wish->projectIds !== []) {
            $query->whereIn('properties.project_id', $wish->projectIds);
        }
    }

    /**
     * The kinds of property and the bedrooms, which go together: a bedroom count means something for a house or a
     * condominium and nothing for a lot or an office, so it is asked of the buildings only. With no kind named,
     * a bedroom count means the buildings.
     */
    private function kinds(Builder $query, Wish $wish): void
    {
        if ($wish->types === []) {
            if ($wish->asksForBedrooms()) {
                $buildings = array_filter([$this->catalog->clause('House', 'House'), $this->catalog->clause('Condominium', 'Condominium')]);

                $query->whereIn('pa.property_subtype_id', array_merge(...array_map(fn (TypeClause $clause): array => $clause->subtypeIds, $buildings)) ?: [0]);
                $this->bedrooms($query, $wish);
            }

            return;
        }

        $query->where(function (Builder $any) use ($wish): void {
            foreach ($wish->types as $type) {
                $any->orWhere(function (Builder $kind) use ($type, $wish): void {
                    $kind->whereIn('pa.property_subtype_id', $type->subtypeIds);

                    if ($type->buildings && $wish->asksForBedrooms()) {
                        $this->bedrooms($kind, $wish);
                    }
                });
            }
        });
    }

    private function bedrooms(Builder $query, Wish $wish): void
    {
        $query->where(function (Builder $rooms) use ($wish): void {
            if ($wish->bedrooms !== []) {
                $rooms->whereIn('pa.bedroom_count', $wish->bedrooms);
            }

            if ($wish->bedroomsFrom !== null) {
                $rooms->orWhere('pa.bedroom_count', '>=', $wish->bedroomsFrom);
            }
        });
    }

    // ── The rows ────────────────────────────────────────────────────────────

    /**
     * The facts of these listings, in the order of the ids. It starts from the live rule again, so a listing that
     * stopped being live between the two statements is not a row.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function rows(array $ids, Search $search, ?int $agentId): array
    {
        if ($ids === []) {
            return [];
        }

        $facts = PublicListings::query()
            ->join('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->join('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            ->leftJoin('projects', function ($join): void {
                $join->on('projects.id', '=', 'properties.project_id')->whereNull('projects.deleted_at');
            })
            ->leftJoin('barangays as addr_b', 'addr_b.id', '=', 'properties.address_id')
            // Where it is, as the public search has it: the pin first, then the barangay the agent picked.
            ->leftJoin('cities', 'cities.id', '=', DB::raw('COALESCE(properties.geo_city_id, addr_b.city_id)'))
            ->leftJoin('provinces', 'provinces.id', '=', 'cities.province_id')
            ->leftJoin('barangays as eff_b', 'eff_b.id', '=', DB::raw('COALESCE(properties.geo_barangay_id, CASE WHEN properties.geo_city_id IS NULL OR addr_b.city_id = properties.geo_city_id THEN properties.address_id ELSE NULL END)'))
            ->whereIn('listings.id', $ids)
            ->get([
                'listings.id', 'listings.name', 'listings.slug', 'listings.code', 'listings.price', 'listings.agent_id',
                'categories.name as category', 'pt.name as type', 'pst.name as subtype', 'pa.property_subtype_id as subtype_id',
                'pa.bedroom_count', 'pa.bathroom_count', 'pa.floor_area', 'pa.lot_area',
                'projects.name as project',
                'cities.id as city_id', 'cities.name as city', 'provinces.name as province', 'eff_b.name as barangay',
            ])
            ->keyBy('id');

        $rows = [];

        foreach ($ids as $id) {
            $row = $facts->get($id);

            if ($row !== null) {
                $rows[] = $this->row($row, $search, $agentId);
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function row(object $row, Search $search, ?int $agentId): array
    {
        $building = in_array($row->type, PublicListings::BUILDINGS, true);

        $answer = [
            'id' => (int) $row->id,
            // Another agent wrote the title (up to 255 characters): it travels boxed, as what somebody else wrote.
            'name' => ClientText::fence((string) $row->name, 160, 'an agent') ?? ['note' => ClientText::note('an agent'), 'text' => ''],
            'code' => $row->code,
            'price' => PublicListings::money($row->price),
        ] + ($row->category === PublicListings::ASSUME ? ['price_note' => PublicListings::ASSUME_PRICE_NOTE] : []) + [
            'category' => $row->category,
            'type' => $row->type,
            'subtype' => $row->subtype,
            'bedrooms' => $building ? (int) $row->bedroom_count : null,
            'bathrooms' => $building ? (int) $row->bathroom_count : null,
            'floor_area_sqm' => PublicListings::area($row->floor_area),
            'lot_area_sqm' => PublicListings::area($row->lot_area),
            'location' => [
                'province' => $row->province,
                'city' => $row->city,
                'barangay' => $row->barangay,
                'project' => $row->project,
            ],
            // The caller's own listing. It is the one thing said about a listing's agent.
            'yours' => $agentId !== null && (int) $row->agent_id === $agentId,
            // Its public page (every listing found here is on the website). Should the last lock break that address (a
            // number in it), the caller's own listing falls back to their edit form, and another agent's has no link.
            'link' => RecordLinks::listing(McpRole::Agent, (int) $row->id, (string) $row->slug, true, $agentId !== null && (int) $row->agent_id === $agentId),
        ];

        $why = $this->why($row, $search);

        return $why === [] ? $answer : $answer + ['why_it_fits' => $why];
    }

    /**
     * Why a listing fits a lead, part by part, in the lead's own terms. Only for the parts that are still the lead's.
     *
     * @return list<string>
     */
    private function why(object $row, Search $search): array
    {
        $wish = $search->wish;
        $why = [];

        if (in_array('budget', $search->fromLead, true) && $row->price !== null) {
            $why[] = 'Its price, ₱'.number_format((float) $row->price).', is inside the budget ('.$search->budget.').';
        }

        if (in_array('types', $search->fromLead, true)) {
            foreach ($wish->types as $type) {
                if (in_array((int) $row->subtype_id, $type->subtypeIds, true)) {
                    $why[] = 'It is the kind of property the lead asked for ('.$type->label.').';

                    break;
                }
            }
        }

        if (in_array('bedrooms', $search->fromLead, true) && in_array($row->type, PublicListings::BUILDINGS, true)) {
            $why[] = (int) $row->bedroom_count === 0 ? 'It is a studio.' : 'It has '.(int) $row->bedroom_count.' bedroom'.((int) $row->bedroom_count === 1 ? '' : 's').', as the lead asked.';
        }

        if (in_array('areas', $search->fromLead, true)) {
            foreach ($wish->places as $place) {
                if ($row->city_id !== null && in_array((int) $row->city_id, $place->cityIds, true)) {
                    $why[] = 'It is in '.$place->label.', an area the lead picked.';

                    break;
                }
            }
        }

        return $why;
    }

    // ── What was searched ───────────────────────────────────────────────────

    /** @return array<string, mixed> what the search was held to, in words, so the caller can say it back */
    private function searchedFor(Search $search): array
    {
        $wish = $search->wish;

        return array_filter([
            'category' => $wish->categories === [] ? 'any' : implode(' or ', $wish->categories),
            'type' => $wish->types === [] ? null : implode(', ', array_unique(array_map(fn (TypeClause $type): string => $type->label, $wish->types))),
            'price' => $wish->asksForPrice() ? array_filter(['from' => $wish->minPrice, 'to' => $wish->maxPrice], fn (mixed $value): bool => $value !== null) : null,
            'bedrooms' => $this->bedroomsText($wish),
            'place' => $wish->places === [] ? null : implode('; ', array_map(fn (Place $place): string => $place->label, $wish->places)),
            'development' => $search->project,
        ], fn (mixed $value): bool => $value !== null);
    }

    private function bedroomsText(Wish $wish): ?string
    {
        if (! $wish->asksForBedrooms()) {
            return null;
        }

        $parts = array_map(fn (int $count): string => $count === 0 ? 'studio' : (string) $count, $wish->bedrooms);

        if ($wish->bedroomsFrom !== null) {
            $parts[] = $wish->bedroomsFrom.' or more';
        }

        return implode(', ', $parts);
    }
}
