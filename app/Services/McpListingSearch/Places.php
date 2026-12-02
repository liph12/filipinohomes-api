<?php

namespace App\Services\McpListingSearch;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Turns the names of a place (a province, a city, a barangay) into the website's own place ids, and holds a
 * listing query to them. The names are looked up in the registry tables (83 provinces, about 1,600 cities, and
 * the barangays of ONE city), never matched against listing text: a listing's address is free text that no
 * index serves, and the public search that matched it with `LIKE '%word%'` once took the database down.
 *
 * Where a listing is, is the public website's rule (the listing model's filter scope with city_id and barangay_id): the pin on the
 * map wins (`properties.geo_city_id`, `geo_barangay_id`); when there is none, the barangay the agent picked
 * (`properties.address_id`) and its city. Both ways are index lookups.
 */
final class Places
{
    public const MAX_CHARS = 80;

    /** The most barangay ids one statement carries to the index; a bigger place is looked up by a subquery. */
    private const MAX_ADDRESS_IDS = 3000;

    /** Other ways people say the province that has no name of its own on the website. */
    private const PROVINCE_ALIASES = ['ncr' => 'metro manila', 'national capital region' => 'metro manila', 'manila' => 'metro manila'];

    /**
     * @throws InvalidArgumentException a name the website does not have, one that is more than one place, or a barangay without its city
     */
    public function resolve(?string $province, ?string $city, ?string $barangay): ?Place
    {
        [$province, $city, $barangay] = [$this->clean($province), $this->clean($city), $this->clean($barangay)];

        if ($province === null && $city === null && $barangay === null) {
            return null;
        }

        if ($barangay !== null && $city === null) {
            throw new InvalidArgumentException('Give the city of the barangay too: many places share a barangay name.');
        }

        $provinces = $province === null ? [] : $this->provinces($province);

        if ($city === null) {
            return $this->province($province ?? '', $provinces);
        }

        $found = $this->cities($city, $provinces);
        $cityLabel = $found['name'].($found['province'] !== null ? ', '.$found['province'] : '');

        if ($barangay === null) {
            return new Place($cityLabel, 'city', $found['ids'], [], $found['province_ids'], $found['name']);
        }

        $ids = $this->barangays($barangay, $found['ids']);

        if ($ids === []) {
            throw new InvalidArgumentException('There is no barangay with that name in '.$found['name'].'.');
        }

        return new Place($this->barangayName($ids[0]).', '.$cityLabel, 'barangay', $found['ids'], $ids, $found['province_ids'], $cityLabel);
    }

    /** The place one step up (a barangay's city, a city's province), or null when there is none. */
    public function wider(Place $place): ?Place
    {
        if ($place->level === 'barangay') {
            return new Place($place->cityLabel ?? $place->label, 'city', $place->cityIds, [], $place->provinceIds, $place->cityLabel);
        }

        if ($place->level === 'city' && $place->provinceIds !== []) {
            $name = (string) DB::table('provinces')->whereIn('id', $place->provinceIds)->value('name');

            return new Place($name, 'province', $this->citiesOf($place->provinceIds), [], $place->provinceIds);
        }

        return null;
    }

    /**
     * Holds a listing query to these places: a listing is in one when it is in any. Written for the properties
     * table, which the query has to have joined.
     *
     * The rule is the website's (see the class comment): a pin's city wins, and a property with no pin is in the city of
     * the barangay its agent picked. Written the obvious way (`geo_city_id in (…) or (geo_city_id is null and
     * address_id in (…))`) MySQL cannot use an index for it and reads every property. So it is written as the same rule
     * in a form it can: a listing is a candidate when its pin is in the city OR its barangay is one of the city's (two
     * ranges on two indexes, merged), and then the pin is not in another city. A test checks the two give the same
     * listings. (It is equivalent: a pin in the city is in; with no pin, the barangay decides; a pin in another city is out.)
     *
     * @param  list<Place>  $places
     */
    public function apply(Builder $query, array $places): void
    {
        if ($places === []) {
            return;
        }

        $cities = [];
        $barangays = [];

        foreach ($places as $place) {
            $place->barangayIds === [] ? array_push($cities, ...$place->cityIds) : $barangays[] = $place;
        }

        $query->where(function (Builder $any) use ($cities, $barangays): void {
            if ($cities !== []) {
                $any->orWhere(fn (Builder $in) => $this->inCities($in, array_values(array_unique($cities))));
            }

            foreach ($barangays as $place) {
                $any->orWhere(fn (Builder $in) => $this->inBarangays($in, $place));
            }
        });
    }

    /** @param  list<int>  $cityIds */
    private function inCities(Builder $query, array $cityIds): void
    {
        $addresses = $this->addressesOf($cityIds);

        $query
            ->where(fn (Builder $candidate) => $candidate->whereIn('properties.geo_city_id', $cityIds)->orWhereIn('properties.address_id', $addresses))
            ->where(fn (Builder $pin) => $pin->whereNull('properties.geo_city_id')->orWhereIn('properties.geo_city_id', $cityIds));
    }

    private function inBarangays(Builder $query, Place $place): void
    {
        // The pin's barangay wins; the barangay the agent picked counts when there is no pin, or when the pin does not
        // put the property in another city.
        $query
            ->where(fn (Builder $candidate) => $candidate->whereIn('properties.geo_barangay_id', $place->barangayIds)->orWhereIn('properties.address_id', $place->barangayIds))
            ->where(fn (Builder $pin) => $pin->whereNull('properties.geo_barangay_id')->orWhereIn('properties.geo_barangay_id', $place->barangayIds))
            ->where(fn (Builder $city) => $city->whereNotNull('properties.geo_barangay_id')->orWhereNull('properties.geo_city_id')->orWhereIn('properties.geo_city_id', $place->cityIds));
    }

    /**
     * The ids of the barangays of these cities, for the index to look up. A very large list (a buyer who picked
     * half the country) is a subquery instead, so a statement never carries thousands of ids.
     *
     * @param  list<int>  $cityIds
     * @return list<int>|Closure(Builder): mixed
     */
    private function addressesOf(array $cityIds): array|Closure
    {
        $ids = DB::table('barangays')->whereIn('city_id', $cityIds)->limit(self::MAX_ADDRESS_IDS + 1)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if (count($ids) <= self::MAX_ADDRESS_IDS) {
            return $ids;
        }

        return fn (Builder $barangays) => $barangays->select('id')->from('barangays')->whereIn('city_id', $cityIds);
    }

    // ── The registry ────────────────────────────────────────────────────────

    /**
     * @param  list<int>  $provinceIds
     */
    private function province(string $typed, array $provinceIds): Place
    {
        $name = (string) DB::table('provinces')->whereIn('id', $provinceIds)->value('name');

        return new Place($name !== '' ? $name : $typed, 'province', $this->citiesOf($provinceIds), [], $provinceIds);
    }

    /** @return list<int> */
    private function provinces(string $typed): array
    {
        $name = mb_strtolower($typed);
        $names = array_values(array_unique([$name, self::PROVINCE_ALIASES[$name] ?? $name, preg_replace('/^province of\s+/u', '', $name) ?? $name]));

        $ids = DB::table('provinces')->whereIn(DB::raw('lower(name)'), $names)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($ids === []) {
            throw new InvalidArgumentException('The website has no province with that name. Use the usual name, for example "Cebu", "Davao del Sur" or "Metro Manila".');
        }

        return $ids;
    }

    /**
     * The city a name is. A name that is more than one city in different provinces is refused with the provinces it
     * is in (public names), so the caller asks again with the province; a city that the registry lists twice in one
     * province is one place.
     *
     * @param  list<int>  $provinceIds
     * @return array{ids: list<int>, name: string, province: string|null, province_ids: list<int>}
     */
    private function cities(string $typed, array $provinceIds): array
    {
        $rows = DB::table('cities')
            ->join('provinces', 'provinces.id', '=', 'cities.province_id')
            ->whereIn(DB::raw('lower(cities.name)'), $this->cityNames($typed))
            ->when($provinceIds !== [], fn (Builder $q) => $q->whereIn('cities.province_id', $provinceIds))
            ->orderBy('cities.id')
            ->limit(50)
            ->get(['cities.id', 'cities.name', 'cities.province_id', 'provinces.name as province']);

        if ($rows->isEmpty()) {
            throw new InvalidArgumentException('The website has no city with that name'.($provinceIds !== [] ? ' in that province' : '').'. Use the usual name, for example "Cebu City" or "Mandaue City".');
        }

        $provinces = $rows->pluck('province')->map(fn ($name): string => mb_strtolower((string) $name))->unique();

        if ($provinces->count() > 1) {
            throw new InvalidArgumentException('More than one city has that name ('.$rows->pluck('province')->unique()->take(8)->implode(', ').'). Give the province too.');
        }

        $first = $rows->first();

        return [
            'ids' => $rows->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            'name' => (string) $first->name,
            'province' => (string) $first->province,
            'province_ids' => $rows->pluck('province_id')->map(fn ($id): int => (int) $id)->unique()->values()->all(),
        ];
    }

    /**
     * The barangays of the city with that name: the one city's rows only, so the lookup is by the city's index.
     *
     * @param  list<int>  $cityIds
     * @return list<int>
     */
    private function barangays(string $typed, array $cityIds): array
    {
        $name = mb_strtolower((string) preg_replace('/^(?:barangay|brgy\.?)\s+/iu', '', $typed));

        return DB::table('barangays')
            ->whereIn('city_id', $cityIds)
            ->whereRaw('lower(name) = ?', [$name])
            ->limit(20)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function barangayName(int $id): string
    {
        return (string) DB::table('barangays')->where('id', $id)->value('name');
    }

    /**
     * @param  list<int>  $provinceIds
     * @return list<int>
     */
    private function citiesOf(array $provinceIds): array
    {
        return DB::table('cities')->whereIn('province_id', $provinceIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return list<string> the ways the registry may write a city that was typed this way ("Cebu", "city of cebu") */
    private function cityNames(string $typed): array
    {
        $name = mb_strtolower($typed);
        $core = trim((string) preg_replace('/^(?:city|municipality) of\s+|\s+(?:city|municipality)$/u', '', $name));

        return array_values(array_unique([$name, $core, $core.' city', 'city of '.$core, 'municipality of '.$core]));
    }

    private function clean(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return $name === '' ? null : mb_substr($name, 0, self::MAX_CHARS);
    }
}
