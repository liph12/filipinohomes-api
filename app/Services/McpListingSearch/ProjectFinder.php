<?php

namespace App\Services\McpListingSearch;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpLinks;
use App\Services\Listing\ListingCards;
use App\Services\Listing\ListingPriceRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Filipino Homes' developments (the website's Projects) by name, place and the units we have in them, for find_projects.
 *
 * Which developments: the Projects directory's (ProjectService: not deleted, with at least one property of ours in it),
 * with the live units in each counted by PublicListings' rule (public, active agent, not sold or rented). An ask about
 * the units (sale or rent, a type, a price range, bedrooms) keeps only the developments with a live unit that fits, and
 * its counts and ranges are of those units. Most live units first, as the directory sorts them.
 *
 * Where a development is: its own city and barangay (projects.city_id, brgy_id), from names Places looks up. A name is
 * matched word by word in the projects table (a few hundred rows, not listing text). Agents can create developments, so
 * a name is boxed as an agent's words. Nothing of a development's contact person, phone, email or street is read.
 */
final class ProjectFinder
{
    public const DEFAULT_LIMIT = 6;

    public const MAX_LIMIT = 8;

    /** The categories a unit is asked by (Assume Balance has no price of its own). */
    public const CATEGORIES = ['For Sale', 'For Rent', 'Foreclosed'];

    /** The most kinds of unit (studio, 2 bedrooms, house and lot...) a row names. */
    private const MAX_KINDS = 8;

    public function __construct(private readonly Places $places) {}

    /**
     * @param  array<string, mixed>  $arguments  the tool's validated arguments
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException a place the website does not have, or a price range upside down
     */
    public function find(array $arguments): array
    {
        $limit = min(self::MAX_LIMIT, max(1, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)));
        $name = $this->clean($arguments['name'] ?? null);
        $place = $this->places->resolve($arguments['province'] ?? null, $arguments['city'] ?? null, $arguments['barangay'] ?? null);
        $type = isset($arguments['type']) ? (string) $arguments['type'] : null;
        $min = isset($arguments['min_price']) ? (int) $arguments['min_price'] : null;
        $max = isset($arguments['max_price']) ? (int) $arguments['max_price'] : null;
        $bedrooms = isset($arguments['bedrooms']) ? (int) $arguments['bedrooms'] : null;
        $notes = [];

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException('The lowest price is above the highest.');
        }

        // A price is a price of something: units for sale, unless another category was asked for.
        $category = isset($arguments['category']) ? (string) $arguments['category'] : null;
        if ($category === null && ($min !== null || $max !== null)) {
            $category = 'For Sale';
            $notes[] = 'The price range is of units for sale.';
        }

        $unitsAsked = $category !== null || $type !== null || $min !== null || $max !== null || $bedrooms !== null;
        $projects = $this->candidates($name, $place);
        $units = $projects === [] ? [] : $this->units(array_keys($projects), $category, $type, $min, $max, $bedrooms);

        $found = array_values(array_filter($projects, fn (object $p): bool => ! $unitsAsked || isset($units[(int) $p->id])));
        usort($found, fn (object $a, object $b): int => [($units[(int) $b->id]->units ?? 0), (int) ($b->views ?? 0), mb_strtolower((string) $a->name)] <=> [($units[(int) $a->id]->units ?? 0), (int) ($a->views ?? 0), mb_strtolower((string) $b->name)]);

        $more = count($found) > $limit;
        $found = array_slice($found, 0, $limit);
        $places = $this->placeNames($found);
        $unitPhotos = $this->unitPhotos(array_map(fn (object $p): int => (int) $p->id, array_filter($found, fn (object $p): bool => $this->ownPhoto($p) === null)));

        $rows = array_map(fn (object $p): array => $this->row($p, $units[(int) $p->id] ?? null, $places, $unitPhotos), $found);

        if ($rows === []) {
            $notes[] = 'No development of ours fits that'.($unitsAsked ? ' with a live unit that fits' : '').'.';
        }

        return [
            'count' => count($rows),
            'more' => $more,
            'searched_for' => array_filter([
                'name' => $name,
                'place' => $place?->label,
                'category' => $category,
                'type' => $type,
                'price' => $min !== null || $max !== null ? array_filter(['from' => $min, 'to' => $max], fn (?int $v): bool => $v !== null) : null,
                'bedrooms' => $bedrooms === null ? null : ($bedrooms === 0 ? 'studio' : (string) $bedrooms),
            ], fn (mixed $value): bool => $value !== null),
            'rows' => $rows,
            'notes' => [
                ...$notes,
                'Developments on the website\'s Projects page, most live units first. Live units are our public listings in it of an active agent, not sold or rented'.($unitsAsked ? '; the counts and ranges are of the ones that fit what was asked' : '').'.',
                'Prices are what those units ask (rent a month), not the developer\'s price list.',
                'To show a development\'s units, call find_listings with its name as project.',
            ],
        ];
    }

    /**
     * The developments in the place whose names have every word given, as the directory has them.
     *
     * @return array<int, object> by id
     */
    private function candidates(?string $name, ?Place $place): array
    {
        $query = DB::table('projects')
            ->whereNull('projects.deleted_at')
            ->whereExists(fn (Builder $ours) => $ours->selectRaw('1')->from('properties')->whereColumn('properties.project_id', 'projects.id')->whereNull('properties.deleted_at'));

        foreach ($name === null ? [] : preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->whereRaw("lower(projects.name) like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%']);
        }

        if ($place !== null && $place->barangayIds !== []) {
            $query->whereIn('projects.brgy_id', $place->barangayIds);
        } elseif ($place !== null) {
            $query->where(fn (Builder $in) => $in->whereIn('projects.city_id', $place->cityIds)
                ->when($place->level === 'province', fn (Builder $q) => $q->orWhere(fn (Builder $noCity) => $noCity->whereNull('projects.city_id')->whereIn('projects.prov_id', $place->provinceIds))));
        }

        return $query->get(['projects.id', 'projects.name', 'projects.slug', 'projects.featured_photo', 'projects.photos_url', 'projects.city_id', 'projects.prov_id', 'projects.brgy_id', 'projects.views'])
            ->keyBy(fn (object $p): int => (int) $p->id)
            ->all();
    }

    /**
     * The live units of these developments that fit, by development: how many of each category, the price ranges in the
     * believable bands, bedrooms, floor areas and the kinds of unit.
     *
     * @param  list<int>  $ids
     * @return array<int, object> by development id
     */
    private function units(array $ids, ?string $category, ?string $type, ?int $min, ?int $max, ?int $bedrooms): array
    {
        $band = fn (string $name, int $floor, int $ceiling, string $edge): string => "{$edge}(case when categories.name = '{$name}' and listings.price >= {$floor} and listings.price <= {$ceiling} then listings.price end)";
        [$sale, $saleTop, $rent, $rentTop] = [ListingPriceRules::SALE_PRICE_FLOOR, ListingPriceRules::SALE_PRICE_CEILING, ListingPriceRules::RENT_PRICE_FLOOR, ListingPriceRules::RENT_PRICE_CEILING];

        return PublicListings::query()
            ->join('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->join('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            ->whereIn('properties.project_id', $ids)
            ->when($category !== null, fn (Builder $q) => $q->where('categories.name', $category))
            ->when($type !== null, fn (Builder $q) => $q->where('pt.name', $type))
            ->when($min !== null, fn (Builder $q) => $q->where('listings.price', '>=', $min))
            ->when($max !== null, fn (Builder $q) => $q->where('listings.price', '<=', $max))
            ->when($bedrooms !== null, fn (Builder $q) => $q->whereIn('pt.name', PublicListings::BUILDINGS)->where('pa.bedroom_count', $bedrooms))
            ->groupBy('properties.project_id')
            ->select(PublicListings::select([
                'properties.project_id as project_id',
                DB::raw('count(*) as units'),
                DB::raw("sum(case when categories.name = 'For Sale' then 1 else 0 end) as for_sale"),
                DB::raw("sum(case when categories.name = 'For Rent' then 1 else 0 end) as for_rent"),
                DB::raw("sum(case when categories.name = 'Foreclosed' then 1 else 0 end) as foreclosed"),
                DB::raw($band('For Sale', $sale, $saleTop, 'min').' as sale_from'),
                DB::raw($band('For Sale', $sale, $saleTop, 'max').' as sale_to'),
                DB::raw($band('For Rent', $rent, $rentTop, 'min').' as rent_from'),
                DB::raw($band('For Rent', $rent, $rentTop, 'max').' as rent_to'),
                DB::raw($band('Foreclosed', $sale, $saleTop, 'min').' as foreclosed_from'),
                DB::raw($band('Foreclosed', $sale, $saleTop, 'max').' as foreclosed_to'),
                DB::raw("min(case when pt.name in ('House', 'Condominium') then pa.bedroom_count end) as beds_from"),
                DB::raw("max(case when pt.name in ('House', 'Condominium') then pa.bedroom_count end) as beds_to"),
                DB::raw('min(case when pa.floor_area >= 10 then pa.floor_area end) as floor_from'),
                DB::raw('max(case when pa.floor_area >= 10 then pa.floor_area end) as floor_to'),
                DB::raw('group_concat(distinct pt.name) as types'),
                DB::raw('group_concat(distinct pst.name) as kinds'),
            ]))
            ->get()
            ->keyBy(fn (object $u): int => (int) $u->project_id)
            ->all();
    }

    /**
     * @param  array<int, array{barangay: ?string, city: ?string, province: ?string}>  $places
     * @param  array<int, string>  $unitPhotos
     * @return array<string, mixed>
     */
    private function row(object $p, ?object $u, array $places, array $unitPhotos): array
    {
        $range = fn (mixed $from, mixed $to, bool $area = false): ?array => $from === null && $to === null ? null : [
            'from' => $area ? PublicListings::area($from) : PublicListings::money($from),
            'to' => $area ? PublicListings::area($to) : PublicListings::money($to),
        ];
        $names = fn (?string $csv, int $max): array => array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $csv))))), 0, $max);

        return [
            'id' => (int) $p->id,
            'name' => ClientText::fence((string) $p->name, 120, 'an agent') ?? ['note' => ClientText::note('an agent'), 'text' => ''],
            'place' => array_filter($places[(int) $p->id] ?? [], fn (?string $v): bool => $v !== null && $v !== ''),
            'live_units' => [
                'total' => (int) ($u->units ?? 0),
                'for_sale' => (int) ($u->for_sale ?? 0),
                'for_rent' => (int) ($u->for_rent ?? 0),
                'foreclosed' => (int) ($u->foreclosed ?? 0),
            ],
            'price' => array_filter([
                'for_sale' => $range($u->sale_from ?? null, $u->sale_to ?? null),
                'for_rent_a_month' => $range($u->rent_from ?? null, $u->rent_to ?? null),
                'foreclosed' => $range($u->foreclosed_from ?? null, $u->foreclosed_to ?? null),
            ]),
            'bedrooms' => $u === null || $u->beds_from === null ? null : ['from' => (int) $u->beds_from, 'to' => (int) $u->beds_to],
            'floor_area_sqm' => $range($u->floor_from ?? null, $u->floor_to ?? null, true),
            'types' => $names($u->types ?? null, 4),
            'unit_kinds' => $names($u->kinds ?? null, self::MAX_KINDS),
            'photo' => $this->ownPhoto($p) ?? ($unitPhotos[(int) $p->id] ?? null),
            'link' => $p->slug !== null && $p->slug !== '' ? McpLinks::project((string) $p->slug) : null,
        ];
    }

    /** The development's own cover, as its card picks it: the featured photo, else the first of its photos. */
    private function ownPhoto(object $p): ?string
    {
        return ListingCards::firstPhoto($p->featured_photo) ?? ListingCards::firstPhoto($p->photos_url);
    }

    /**
     * For a development with no photo of its own: the main photo of its newest live unit that has one.
     *
     * @param  list<int>  $ids
     * @return array<int, string> by development id
     */
    private function unitPhotos(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $photos = [];
        $rows = PublicListings::query()
            ->whereIn('properties.project_id', array_values($ids))
            ->whereNotNull('listings.featured_photo')
            ->orderByDesc('listings.id')
            ->limit(400)
            ->get(['properties.project_id', 'listings.featured_photo']);

        foreach ($rows as $row) {
            $photos[(int) $row->project_id] ??= ListingCards::firstPhoto($row->featured_photo);
        }

        return array_filter($photos);
    }

    /**
     * @param  list<object>  $projects
     * @return array<int, array{barangay: ?string, city: ?string, province: ?string}> by development id
     */
    private function placeNames(array $projects): array
    {
        $pluck = fn (string $table, string $column): array => DB::table($table)
            ->whereIn('id', array_values(array_unique(array_filter(array_map(fn (object $p): int => (int) $p->{$column}, $projects)))))
            ->pluck('name', 'id')
            ->all();
        [$barangays, $cities, $provinces] = [$pluck('barangays', 'brgy_id'), $pluck('cities', 'city_id'), $pluck('provinces', 'prov_id')];

        $out = [];
        foreach ($projects as $p) {
            $out[(int) $p->id] = [
                'barangay' => $barangays[(int) $p->brgy_id] ?? null,
                'city' => $cities[(int) $p->city_id] ?? null,
                'province' => $provinces[(int) $p->prov_id] ?? null,
            ];
        }

        return $out;
    }

    private function clean(mixed $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return $name === '' ? null : mb_substr($name, 0, Places::MAX_CHARS);
    }
}
