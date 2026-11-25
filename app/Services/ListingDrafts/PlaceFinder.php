<?php

namespace App\Services\ListingDrafts;

use App\Support\BarangayNameMatcher;
use App\Support\CityNameMatcher;
use App\Support\ProvinceCanonicalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Where a flyer says a property is, and which development it is in, as FH's own rows. Claude reads names
 * ("Lahug, Cebu City") and FH stores a barangay id (the address, the listing code's province and the SEO pages
 * all hang on it), so a name is turned into the id here, or into the few rows it could be when it is not one.
 * It never creates anything: a place or a project FH does not have stays unmatched, and is told as such.
 *
 * Reads only, and holds no state.
 */
final class PlaceFinder
{
    /** The most rows offered when a name could be more than one. */
    private const CHOICES = 6;

    /** How far a typo may be from a name (as CityNameMatcher's fuzzy pass), and the shortest name it is tried on. */
    private const TYPO = 2;

    private const TYPO_MIN = 6;

    /**
     * @param  array{province?: string|null, city?: string|null, barangay?: string|null, barangay_id?: int|null}  $named
     * @return array{province_id: int|null, city_id: int|null, barangay_id: int|null, choices: array<string, list<array<string, mixed>>>, notes: list<string>}
     *
     * @throws InvalidArgumentException when a barangay_id is not one FH has
     */
    public static function place(array $named): array
    {
        $found = ['province_id' => null, 'city_id' => null, 'barangay_id' => null, 'choices' => [], 'notes' => []];

        // An id from an earlier answer's choices settles all three.
        if (($named['barangay_id'] ?? null) !== null) {
            $row = DB::table('barangays')->join('cities', 'cities.id', '=', 'barangays.city_id')
                ->where('barangays.id', (int) $named['barangay_id'])
                ->first(['barangays.id as barangay_id', 'cities.id as city_id', 'cities.province_id']);

            if ($row === null) {
                throw new InvalidArgumentException("barangay_id {$named['barangay_id']} is not a barangay FH has. Use an id from an earlier answer's choices, or name the barangay with its city.");
            }

            return ['province_id' => (int) $row->province_id, 'city_id' => (int) $row->city_id, 'barangay_id' => (int) $row->barangay_id] + $found;
        }

        $province = self::text($named['province'] ?? null);
        $city = self::text($named['city'] ?? null);
        $barangay = self::text($named['barangay'] ?? null);

        $provinceIds = [];

        if ($province !== '') {
            $provinceIds = self::provinceIds($province);

            if ($provinceIds === []) {
                $found['notes'][] = "FH has no province called \"{$province}\".";
            } elseif (count($provinceIds) === 1) {
                $found['province_id'] = $provinceIds[0];
            }
        }

        $cityIds = [];

        if ($city !== '') {
            $matches = self::cities($city, $provinceIds);

            if ($matches === []) {
                $found['notes'][] = "FH has no city or municipality called \"{$city}\"".($province !== '' ? " in {$province}" : '').'.';
            } elseif (count($matches) === 1) {
                $found['city_id'] = $matches[0]['id'];
                $found['province_id'] = $matches[0]['province_id'];
                $cityIds = $matches[0]['ids'];
            } else {
                $found['choices']['city'] = array_map(fn (array $m): array => ['name' => $m['name'], 'province' => self::provinceName($m['province_id'])], array_slice($matches, 0, self::CHOICES));
                $found['notes'][] = "\"{$city}\" is more than one place: say which province.";
                $cityIds = array_merge(...array_column($matches, 'ids'));
            }
        }

        if ($barangay === '') {
            return $found;
        }

        if ($cityIds === [] && $provinceIds === []) {
            $found['notes'][] = "A barangay name alone does not say where it is: give its city or province too (\"{$barangay}\" was not saved).";

            return $found;
        }

        if ($cityIds === [] && $found['city_id'] === null && $city !== '') {
            // The city was named and FH does not have it: searching the whole province would only guess.
            return $found;
        }

        return self::barangay($found, $barangay, $cityIds, $provinceIds);
    }

    /**
     * The development a name means, in FH's `projects`. Never makes one.
     *
     * @return array{id: int|null, name: string|null, address: string|null, location: array{province_id: int|null, city_id: int|null, barangay_id: int|null}|null, choices: list<array<string, mixed>>}
     *
     * @throws InvalidArgumentException when a project_id is not one FH has
     */
    public static function project(?string $name, ?int $projectId, ?int $cityId): array
    {
        $none = ['id' => null, 'name' => null, 'address' => null, 'location' => null, 'choices' => []];

        if ($projectId !== null) {
            $row = DB::table('projects')->whereNull('deleted_at')->where('id', $projectId)->first(['id', 'name', 'prov_id', 'city_id', 'brgy_id', 'complete_address']);

            if ($row === null) {
                throw new InvalidArgumentException("project_id {$projectId} is not a project FH has. Use an id from an earlier answer's choices, or name the project.");
            }

            return self::projectResult($row) + $none;
        }

        $name = self::text($name);
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name)) ?: [], fn (string $word): bool => mb_strlen($word) > 1));

        if ($words === []) {
            return $none;
        }

        $query = DB::table('projects')->whereNull('deleted_at');

        foreach ($words as $word) {
            $query->where('name', 'like', '%'.$word.'%');
        }

        $rows = $query->orderByDesc('views')->limit(30)->get(['id', 'name', 'prov_id', 'city_id', 'brgy_id', 'complete_address']);

        if ($rows->isEmpty()) {
            return $none;
        }

        $want = DraftCatalog::simple($name);
        $same = $rows->filter(fn (object $row): bool => DraftCatalog::simple((string) $row->name) === $want)->values();

        if ($same->count() === 1) {
            return self::projectResult($same[0]) + $none;
        }

        if ($rows->count() === 1) {
            return self::projectResult($rows[0]) + $none;
        }

        // More than one: the ones in the city the flyer names first.
        $ordered = $rows->sortBy(fn (object $row): int => $cityId !== null && (int) $row->city_id === $cityId ? 0 : 1)->values();

        return ['choices' => $ordered->take(self::CHOICES)->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'city' => self::cityName($row->city_id === null ? null : (int) $row->city_id),
        ])->all()] + $none;
    }

    /** @return array{id: int, name: string, address: string|null, location: array{province_id: int|null, city_id: int|null, barangay_id: int|null}} */
    private static function projectResult(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            // FH's own address text for it, for a project that has no place ids.
            'address' => isset($row->complete_address) && trim((string) $row->complete_address) !== '' ? trim((string) $row->complete_address) : null,
            'location' => [
                'province_id' => $row->prov_id === null ? null : (int) $row->prov_id,
                'city_id' => $row->city_id === null ? null : (int) $row->city_id,
                'barangay_id' => $row->brgy_id === null ? null : (int) $row->brgy_id,
            ],
        ];
    }

    /**
     * @param  array{province_id: int|null, city_id: int|null, barangay_id: int|null, choices: array<string, list<array<string, mixed>>>, notes: list<string>}  $found
     * @param  list<int>  $cityIds  the cities to look in (the twin rows of one town included)
     * @param  list<int>  $provinceIds  used when no city is known
     * @return array{province_id: int|null, city_id: int|null, barangay_id: int|null, choices: array<string, list<array<string, mixed>>>, notes: list<string>}
     */
    private static function barangay(array $found, string $name, array $cityIds, array $provinceIds): array
    {
        $name = (string) preg_replace('/^(?:barangay|brgy|bgy)\.?\s+/iu', '', $name);
        $key = BarangayNameMatcher::normalize($name);

        if ($key === '') {
            return $found;
        }

        $scope = $cityIds !== [] ? $cityIds : self::cityIdsOf($provinceIds);
        $word = collect(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name)) ?: [])->filter(fn (string $w): bool => mb_strlen($w) >= 3)->sortByDesc(fn (string $w): int => mb_strlen($w))->first();

        $rows = [];

        foreach (array_chunk($scope, 400) as $chunk) {
            $query = DB::table('barangays')->whereIn('city_id', $chunk);

            if ($word !== null) {
                $query->where('name', 'like', '%'.$word.'%');
            }

            array_push($rows, ...$query->get(['id', 'name', 'city_id'])->all());
        }

        $exact = array_values(array_filter($rows, fn (object $row): bool => BarangayNameMatcher::normalize((string) $row->name) === $key));
        $hits = $exact !== [] ? $exact : array_values(array_filter($rows, function (object $row) use ($key): bool {
            $have = BarangayNameMatcher::normalize((string) $row->name);

            return strlen($key) >= 4 && (str_contains($have, $key) || str_contains($key, $have)) && strlen($have) >= 4;
        }));

        // The twin rows of one name in one city are one place to a person; a name that is in two cities is two.
        $hits = self::distinct($hits);

        if (count($hits) === 1) {
            $city = self::city((int) $hits[0]->city_id);

            return ['barangay_id' => (int) $hits[0]->id, 'city_id' => (int) $hits[0]->city_id, 'province_id' => $city['province_id'] ?? $found['province_id']] + $found;
        }

        if (count($hits) > 1) {
            $found['choices']['barangay'] = self::barangayChoices($hits);
            $found['notes'][] = "\"{$name}\" is more than one barangay: say which (by barangay_id from the choices, or give the city).";

            return $found;
        }

        $found['notes'][] = "No barangay called \"{$name}\" was found".($found['city_id'] !== null ? ' in '.self::cityName($found['city_id']) : '').'.';
        $near = self::nearest($key, $scope);

        if ($near !== []) {
            $found['choices']['barangay'] = self::barangayChoices($near);
        }

        return $found;
    }

    /**
     * The barangays of these cities nearest a name by spelling, for "did you mean".
     *
     * @param  list<int>  $scope
     * @return list<object>
     */
    private static function nearest(string $key, array $scope): array
    {
        if ($scope === [] || count($scope) > 60) {
            return [];
        }

        $close = [];

        foreach (DB::table('barangays')->whereIn('city_id', $scope)->get(['id', 'name', 'city_id']) as $row) {
            $distance = levenshtein($key, BarangayNameMatcher::normalize((string) $row->name));

            if ($distance <= 3) {
                $close[] = [$distance, $row];
            }
        }

        usort($close, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(fn (array $pair): object => $pair[1], array_slice($close, 0, self::CHOICES));
    }

    /** @param  list<object>  $rows */
    private static function barangayChoices(array $rows): array
    {
        return array_map(function (object $row): array {
            $city = self::city((int) $row->city_id);

            return ['id' => (int) $row->id, 'name' => (string) $row->name, 'city' => $city['name'] ?? null, 'province' => self::provinceName($city['province_id'] ?? null)];
        }, array_slice($rows, 0, self::CHOICES));
    }

    /**
     * One row for each name in each city.
     *
     * @param  list<object>  $rows
     * @return list<object>
     */
    private static function distinct(array $rows): array
    {
        $seen = [];

        foreach ($rows as $row) {
            $seen[$row->city_id.'|'.BarangayNameMatcher::foldKey((string) $row->name)] ??= $row;
        }

        return array_values($seen);
    }

    /** @return list<int> the provinces whose name is this one (the table has twins of a few) */
    private static function provinceIds(string $name): array
    {
        $key = ProvinceCanonicalizer::key($name);

        return array_values(array_map(
            fn (array $row): int => $row['id'],
            array_filter(self::provinces(), fn (array $row): bool => ProvinceCanonicalizer::key($row['name']) === $key),
        ));
    }

    /**
     * The towns a name could mean, a town's twin rows counted once.
     *
     * @param  list<int>  $provinceIds  limits it to these provinces when there are some
     * @return list<array{id: int, name: string, province_id: int, ids: list<int>}>
     */
    private static function cities(string $name, array $provinceIds): array
    {
        $key = CityNameMatcher::normalize($name);

        if ($key === '') {
            return [];
        }

        $pool = array_filter(self::cityRows(), fn (array $row): bool => $provinceIds === [] || in_array($row['province_id'], $provinceIds, true));
        $hits = array_filter($pool, fn (array $row): bool => CityNameMatcher::normalize($row['name']) === $key);

        if ($hits === [] && strlen($key) >= self::TYPO_MIN) {
            $hits = array_filter($pool, function (array $row) use ($key): bool {
                $have = CityNameMatcher::normalize($row['name']);

                return strlen($have) >= self::TYPO_MIN && levenshtein($key, $have) <= self::TYPO;
            });
        }

        $groups = [];

        foreach ($hits as $row) {
            $group = ProvinceCanonicalizer::key(self::provinceName($row['province_id']) ?? '').'|'.CityNameMatcher::normalize($row['name']);
            $groups[$group][] = $row;
        }

        $towns = [];

        foreach ($groups as $rows) {
            $ids = array_column($rows, 'id');
            $best = $rows[0];

            if (count($rows) > 1) {
                // The row that has the barangays is the town; the other is an empty duplicate.
                $counts = DB::table('barangays')->whereIn('city_id', $ids)->groupBy('city_id')->selectRaw('city_id, count(*) as total')->pluck('total', 'city_id');
                usort($rows, fn (array $a, array $b): int => [(int) ($counts[$b['id']] ?? 0), $a['id']] <=> [(int) ($counts[$a['id']] ?? 0), $b['id']]);
                $best = $rows[0];
            }

            $towns[] = ['id' => $best['id'], 'name' => $best['name'], 'province_id' => $best['province_id'], 'ids' => $ids];
        }

        return $towns;
    }

    /**
     * @param  list<int>  $provinceIds
     * @return list<int>
     */
    private static function cityIdsOf(array $provinceIds): array
    {
        return array_values(array_map(
            fn (array $row): int => $row['id'],
            array_filter(self::cityRows(), fn (array $row): bool => in_array($row['province_id'], $provinceIds, true)),
        ));
    }

    /** @return array{name: string, province_id: int}|null */
    private static function city(int $id): ?array
    {
        foreach (self::cityRows() as $row) {
            if ($row['id'] === $id) {
                return ['name' => $row['name'], 'province_id' => $row['province_id']];
            }
        }

        return null;
    }

    public static function cityName(?int $id): ?string
    {
        return $id === null ? null : (self::city($id)['name'] ?? null);
    }

    public static function provinceName(?int $id): ?string
    {
        foreach (self::provinces() as $row) {
            if ($row['id'] === $id) {
                return $row['name'];
            }
        }

        return null;
    }

    /** @return list<array{id: int, name: string}> */
    private static function provinces(): array
    {
        return Cache::remember('listing-drafts:provinces:v1', 3600, fn (): array => DB::table('provinces')->orderBy('id')->get(['id', 'name'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name])->all());
    }

    /** @return list<array{id: int, name: string, province_id: int}> */
    private static function cityRows(): array
    {
        return Cache::remember('listing-drafts:cities:v1', 3600, fn (): array => DB::table('cities')->orderBy('id')->get(['id', 'name', 'province_id'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name, 'province_id' => (int) $row->province_id])->all());
    }

    private static function text(?string $value): string
    {
        return trim((string) $value);
    }
}
