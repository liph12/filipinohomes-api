<?php

namespace App\Services\Zonal;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * BIR zonal values (₱ per sqm) from zonalvalue.ph's partner API, for the
 * public listing page ("BIR Zonal Value — Lahug, Cebu City: ₱24,000 – ₱200,000
 * per sqm") and ASA-GPT's "what is my property worth" answer.
 *
 * The partner API matches place names exactly as the BIR tables spell them
 * (CEBU CITY, NCR, PARAÑAQUE CITY, STA. FE), so resolve() first maps our own
 * province / city / barangay names onto theirs using the public name lists
 * (cached a week). Summaries are cached a day per place, true misses six
 * hours; an upstream error is never cached, so a bad hour hides nothing for long.
 * Server-to-server only: ZONAL_PARTNER_KEY never reaches a browser, and
 * without it summary() is null and the feature stays hidden. Never throws.
 */
final class ZonalValueService
{
    public const SOURCE = 'zonalvalue.ph';

    public const SOURCE_URL = 'https://zonalvalue.ph';

    public const DISCLAIMER = 'BIR zonal values are for tax purposes and may differ from market prices.';

    /** Our province names the BIR tables spell differently. */
    private const PROVINCE_ALIASES = [
        'METRO MANILA' => 'NCR',
        'NATIONAL CAPITAL REGION' => 'NCR',
        'MANILA' => 'NCR',
        'COTABATO' => 'NORTH COTABATO',
        'SAMAR' => 'WESTERN SAMAR',
        'COMPOSTELA VALLEY' => 'DAVAO DE ORO',
    ];

    /** Our cities the BIR tables spell differently, by our (normalised) province: Bataan's SAMAL is another town. */
    private const CITY_ALIASES = [
        'DAVAO DEL NORTE|SAMAL' => 'ISLAND GARDEN CITY OF SAMAL',
        'DAVAO DEL NORTE|SAMAL CITY' => 'ISLAND GARDEN CITY OF SAMAL',
        'CAVITE|TRECE MARTIREZ CITY' => 'TRECE MARTIRES CITY',
        'NEGROS ORIENTAL|BACUNG' => 'BACONG',
        'CEBU|DAANG BANTAYAN' => 'DAANBANTAYAN',
        'CEBU|SAN REMEGIO' => 'SAN REMIGIO',
        'NORTH COTABATO|PIGKAWAYAN' => 'PIGCAWAYAN',
    ];

    private const GROUP_LABELS = [
        'residential' => 'Residential', 'commercial' => 'Commercial', 'agricultural' => 'Agricultural',
        'industrial' => 'Industrial', 'parking' => 'Parking slot', 'institutional' => 'Institutional',
        'government' => 'Government land', 'development' => 'Priority development area', 'other' => 'Other',
    ];

    /** Abbreviations expanded before comparing names. */
    private const WORDS = [
        'STA' => 'SANTA', 'STO' => 'SANTO', 'GEN' => 'GENERAL', 'MT' => 'MOUNT',
        'FT' => 'FORT', 'POB' => 'POBLACION', 'BGY' => '', 'BRGY' => '', 'BARANGAY' => '',
    ];

    private readonly string $key;

    private readonly string $base;

    private readonly int $timeout;

    private readonly int $cacheHours;

    public function __construct()
    {
        $c = (array) config('services.zonal', []);
        $this->key = trim((string) ($c['key'] ?? ''));
        $this->base = rtrim(trim((string) ($c['base_url'] ?? '')) ?: 'https://apizonal.leuteriorealty.com/api', '/');
        $this->timeout = max(3, (int) ($c['timeout'] ?? 10));
        $this->cacheHours = max(1, (int) ($c['cache_hours'] ?? 24));
    }

    public function configured(): bool
    {
        return $this->key !== '';
    }

    /**
     * The zonal-value range for a place, or null when the key is missing, the
     * place isn't in the BIR tables, or the partner API didn't answer.
     *
     * @return array{province: string, city: string, barangay: ?string, barangay_stats: ?array{count: int, min: float, max: float, median: float, classifications: string[]}, city_stats: ?array{count: int, min: float, max: float, median: float}, source: string, source_url: string, disclaimer: string}|null
     */
    public function summary(string $province, string $city, ?string $barangay = null): ?array
    {
        if (! $this->configured() || trim($city) === '') {
            return null;
        }

        try {
            $place = $this->resolve($province, $city, $barangay);
            if ($place === null) {
                return null;
            }

            $cacheKey = 'zonal:summary:v1:'.md5(json_encode($place));
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return $cached === 'none' ? null : $cached;
            }

            $summary = $this->fetchSummary($place);
            if ($summary === false) {
                return null; // upstream trouble: not remembered, the next request tries again
            }
            Cache::put($cacheKey, $summary ?? 'none', now()->addHours($summary === null ? 6 : $this->cacheHours));

            return $summary;
        } catch (\Throwable $e) {
            Log::warning('zonal.summary.failed', ['province' => $province, 'city' => $city, 'barangay' => $barangay, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Our place names in the BIR tables' exact spelling, or null when the city
     * isn't there. The barangay is null when it isn't (the city still is).
     *
     * @return array{province: string, city: string, barangay: ?string}|null
     */
    public function resolve(string $province, string $city, ?string $barangay = null): ?array
    {
        $byProvince = [];
        foreach ($this->pairs() as $pair) {
            if (is_array($pair) && count($pair) >= 2) {
                $byProvince[(string) $pair[0]][] = (string) $pair[1];
            }
        }
        if ($byProvince === []) {
            return null;
        }

        $provinceIndex = self::index(array_keys($byProvince));
        $provinceKey = self::norm($province);
        $provinceKey = self::PROVINCE_ALIASES[$provinceKey] ?? $provinceKey;
        $cityKey = self::norm($city);
        if ($cityKey === '') {
            return null;
        }
        $cityKey = self::CITY_ALIASES[$provinceKey.'|'.$cityKey] ?? $cityKey;

        // Candidate provinces: a highly urbanised city (Davao City, General
        // Santos) is its own "province" in the BIR tables; then ours.
        $candidates = [];
        foreach ([$cityKey, self::bare($cityKey)] as $k) {
            if (isset($provinceIndex[$k])) {
                $candidates[] = $provinceIndex[$k];
            }
        }
        $named = self::match($provinceIndex, $provinceKey);
        if ($named !== null) {
            $candidates[] = $named;
        }
        if ($candidates === []) {
            // No usable province: the city is accepted when exactly one province has it.
            foreach ($byProvince as $prov => $cities) {
                if (self::match(self::index($cities), $cityKey) !== null) {
                    $candidates[] = $prov;
                }
            }
            if (count($candidates) !== 1) {
                return null;
            }
        }

        // The name exactly beats a looser match: "Quezon City" is NCR's QUEZON CITY, not the town of
        // Quezon in Quezon province, which the city-as-province rule above also catches. Without a
        // province we know, the one province that has the name exactly is it.
        $candidates = array_values(array_unique($candidates));
        $exact = fn (string $prov): bool => isset(self::index($byProvince[$prov])[$cityKey]);
        $hits = array_values(array_filter($candidates, $exact));
        if ($hits === [] && $named === null) {
            $elsewhere = array_values(array_filter(array_map('strval', array_keys($byProvince)), $exact));
            $hits = count($elsewhere) === 1 ? $elsewhere : [];
        }
        $candidates = array_values(array_unique([...$hits, ...$candidates]));

        foreach ($candidates as $prov) {
            $cityName = self::match(self::index($byProvince[$prov]), $cityKey);
            if ($cityName === null) {
                continue;
            }
            $brgy = null;
            if ($barangay !== null && self::norm($barangay) !== '') {
                $brgy = self::match(self::index($this->barangays($prov, $cityName)), self::norm($barangay));
            }

            return ['province' => $prov, 'city' => $cityName, 'barangay' => $brgy];
        }

        return null;
    }

    /**
     * A city in the BIR tables barangay by barangay, for ASA-GPT's "what is the zonal value in
     * Cebu City?": the city's range and every barangay's, names in the BIR spelling as resolve()
     * returns them. Null without a key, for a city the tables don't have, or when the partner API
     * didn't answer (that last one is not remembered). Never throws.
     *
     * $fresh (zonal:warm-places) asks upstream even when the city is remembered and keeps it two days, so
     * the pages that read it never wait; when upstream doesn't answer, what was remembered stays.
     *
     * @return array{province: string, city: string, count: int, stats: ?array{count: int, min: float, max: float, median: float}, barangays: list<array{name: string, count: int, min: float, max: float, median: float, classifications: string[]}>}|null
     */
    public function city(string $province, string $city, bool $fresh = false): ?array
    {
        if (! $this->configured() || trim($city) === '') {
            return null;
        }
        $cacheKey = 'zonal:city:v1:'.md5($province.'|'.$city);
        try {
            $cached = Cache::get($cacheKey);
            if ($cached !== null && ! $fresh) {
                return $cached === 'none' ? null : $cached;
            }

            $data = $this->partner('/partner/zonal-summary', ['province' => $province, 'city' => $city]);
            if ($data === null) {
                return is_array($cached) ? $cached : null;
            }
            $out = null;
            if ((int) ($data['count'] ?? 0) > 0) {
                $barangays = [];
                foreach ((array) ($data['barangays'] ?? []) as $row) {
                    if (is_array($row) && trim((string) ($row['barangay'] ?? '')) !== '' && (int) ($row['count'] ?? 0) > 0) {
                        $barangays[] = ['name' => (string) $row['barangay']] + self::stats($row) + [
                            'classifications' => array_values(array_filter(array_map('strval', (array) ($row['classifications'] ?? [])))),
                        ];
                    }
                }
                usort($barangays, fn (array $a, array $b) => $b['median'] <=> $a['median'] ?: strcmp($a['name'], $b['name']));
                $out = [
                    'province' => $province,
                    'city' => $city,
                    'count' => (int) $data['count'],
                    'stats' => is_array($data['city_stats'] ?? null) ? self::stats(['count' => $data['count']] + $data['city_stats']) : null,
                    'barangays' => $barangays,
                ];
            }
            Cache::put($cacheKey, $out ?? 'none', now()->addHours($out === null ? 6 : ($fresh ? max(48, $this->cacheHours) : $this->cacheHours)));

            return $out;
        } catch (\Throwable $e) {
            Log::warning('zonal.city.failed', ['province' => $province, 'city' => $city, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * A city or barangay location page's block ("BIR zonal values in Lahug, Cebu City"): the place's range
     * and median, the city's for comparison, where the barangay ranks in its city, and the city's five
     * highest and five lowest barangays by median. Read from city(), so one remembered upstream answer
     * serves a city's page and all its barangay pages. Null without a key, for a place the BIR tables
     * don't have, or when the partner API didn't answer. Never throws.
     *
     * @return array{province: string, city: string, barangay: ?string, city_stats: array{count: int, min: float, max: float, median: float}, barangay_stats: ?array{count: int, min: float, max: float, median: float, classifications: string[]}, barangay_rank: ?int, barangay_count: int, highest: list<array{name: string, count: int, min: float, max: float, median: float}>, lowest: list<array{name: string, count: int, min: float, max: float, median: float}>, source: string, source_url: string, disclaimer: string}|null
     */
    public function place(string $province, string $city, ?string $barangay = null, bool $fresh = false): ?array
    {
        if (! $this->configured() || trim($city) === '') {
            return null;
        }

        try {
            $place = $this->resolve($province, $city, $barangay);
            $data = $place === null ? null : $this->city($place['province'], $place['city'], $fresh);
            if ($data === null || $data['stats'] === null) {
                return null;
            }

            $row = null;
            $rank = null;
            foreach ($data['barangays'] as $i => $b) {
                if ($place['barangay'] !== null && $b['name'] === $place['barangay']) {
                    [$row, $rank] = [$b, $i + 1];
                    break;
                }
            }
            $brief = fn (array $b) => ['name' => $b['name'], 'count' => $b['count'], 'min' => $b['min'], 'max' => $b['max'], 'median' => $b['median']];
            $n = count($data['barangays']);
            // city() sorts by median, highest first; with ten or fewer barangays the two lists would repeat each other.
            $highest = array_map($brief, array_slice($data['barangays'], 0, 5));
            $lowest = $n > 10 ? array_map($brief, array_reverse(array_slice($data['barangays'], -5))) : [];

            return [
                'province' => $data['province'],
                'city' => $data['city'],
                'barangay' => $row['name'] ?? null,
                'city_stats' => $data['stats'],
                'barangay_stats' => $row === null ? null : ['count' => $row['count'], 'min' => $row['min'], 'max' => $row['max'], 'median' => $row['median'], 'classifications' => $row['classifications']],
                'barangay_rank' => $rank,
                'barangay_count' => $n,
                'highest' => $highest,
                'lowest' => $lowest,
                'source' => self::SOURCE,
                'source_url' => self::pageUrl($data['city'], $row['name'] ?? null),
                'disclaimer' => self::DISCLAIMER,
            ];
        } catch (\Throwable $e) {
            Log::warning('zonal.place.failed', ['province' => $province, 'city' => $city, 'barangay' => $barangay, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Street-level rows (₱ per sqm per street and class), highest first: every row of a
     * barangay, or the rows whose street, vicinity or barangay contain $q across a city (or a
     * whole province). Up to $cap rows; `total` is how many the tables hold. Null without a key
     * or when the partner API didn't answer; an empty `rows` is a true "nothing there".
     *
     * @return array{rows: list<array{barangay: string, street: string, vicinity: ?string, code: string, value: float}>, total: int}|null
     */
    public function streets(string $province, ?string $city = null, ?string $barangay = null, ?string $q = null, int $cap = 800): ?array
    {
        if (! $this->configured() || trim($province) === '') {
            return null;
        }
        $query = array_filter([
            'province' => $province,
            'city' => $city,
            'barangay' => $barangay,
            'q' => $q !== null && trim($q) !== '' ? trim($q) : null,
        ], fn ($v) => $v !== null && $v !== '');
        $cap = max(1, min(2000, $cap));
        $cacheKey = 'zonal:streets:v1:'.md5(json_encode($query).'|'.$cap);
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }

            $rows = [];
            $total = 0;
            $perPage = 100;
            for ($page = 1; $page <= (int) ceil($cap / $perPage); $page++) {
                $data = $this->partner('/partner/zonal-values', $query + ['sort' => 'value_desc', 'per_page' => $perPage, 'page' => $page]);
                if ($data === null) {
                    return null;
                }
                $total = (int) ($data['total'] ?? 0);
                foreach ((array) ($data['data'] ?? []) as $r) {
                    if (($row = self::rowOf($r)) !== null) {
                        $rows[] = $row;
                    }
                }
                if ($page >= (int) ($data['last_page'] ?? 1) || count($rows) >= $cap) {
                    break;
                }
            }
            $out = ['rows' => array_slice($rows, 0, $cap), 'total' => max($total, count($rows))];
            Cache::put($cacheKey, $out, now()->addHours($rows === [] ? 6 : $this->cacheHours));

            return $out;
        } catch (\Throwable $e) {
            Log::warning('zonal.streets.failed', ['query' => $query, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Several barangays' streets read at once (streets() reads one barangay at a time, a page at a time): each one not
     * remembered yet is asked for in parallel, and one that fits on its first page is remembered just as streets()
     * would remember it, so the streets() call after it is instant. The rest are left to streets(). Never throws.
     *
     * @param  list<string>  $barangays  BIR spellings
     */
    public function warmStreets(string $province, string $city, array $barangays, int $cap = 800): void
    {
        if (! $this->configured() || trim($province) === '' || $barangays === []) {
            return;
        }
        $cap = max(1, min(2000, $cap));
        $todo = [];
        foreach (array_unique($barangays) as $barangay) {
            $query = array_filter(['province' => $province, 'city' => $city, 'barangay' => $barangay], fn ($v) => $v !== null && $v !== '');
            $key = 'zonal:streets:v1:'.md5(json_encode($query).'|'.$cap);
            if (! Cache::has($key)) {
                $todo[$key] = $query;
            }
        }
        if ($todo === []) {
            return;
        }
        try {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $key) => $pool->as($key)->withHeaders(['X-API-Key' => $this->key])->acceptJson()->connectTimeout(5)->timeout($this->timeout)
                    ->get($this->base.'/partner/zonal-values', $todo[$key] + ['sort' => 'value_desc', 'per_page' => 100, 'page' => 1]),
                array_keys($todo),
            ));
            foreach ($responses as $key => $response) {
                $data = $response instanceof Response && $response->ok() ? $response->json() : null;
                if (! is_array($data) || (int) ($data['last_page'] ?? 1) > 1) {
                    continue;
                }
                $rows = array_values(array_filter(array_map(fn (mixed $r) => self::rowOf($r), (array) ($data['data'] ?? []))));
                Cache::put((string) $key, ['rows' => array_slice($rows, 0, $cap), 'total' => max((int) ($data['total'] ?? 0), count($rows))], now()->addHours($rows === [] ? 6 : $this->cacheHours));
            }
        } catch (\Throwable $e) {
            Log::warning('zonal.warm.failed', ['province' => $province, 'city' => $city, 'error' => $e->getMessage()]);
        }
    }

    /**
     * One partner record as the service keeps it, or null when it has no value.
     *
     * @return array{barangay: string, street: string, vicinity: ?string, code: string, value: float}|null
     */
    private static function rowOf(mixed $r): ?array
    {
        if (! is_array($r) || ! is_numeric($r['value_per_sqm'] ?? null)) {
            return null;
        }
        $vicinity = trim(preg_replace('/\s+/', ' ', (string) ($r['vicinity'] ?? '')) ?? '');

        return [
            'barangay' => trim((string) ($r['barangay'] ?? '')),
            'street' => trim(preg_replace('/\s+/', ' ', (string) ($r['street_location'] ?? '')) ?? ''),
            'vicinity' => $vicinity !== '' ? $vicinity : null,
            'code' => trim((string) ($r['classification_code'] ?? '')),
            'value' => (float) $r['value_per_sqm'],
        ];
    }

    /**
     * A city's records of one class code at or below a value per sqm, lowest first: what a budget buys.
     * Read page by page (the partner API sorts and filters by class, not by value) until a record is
     * dearer than $max or $cap rows are read; `complete` says every record at or below $max is in.
     * `total` is how many records of the class the city has. Null without a key or when the partner
     * API didn't answer.
     *
     * @return array{rows: list<array{barangay: string, street: string, vicinity: ?string, code: string, value: float}>, total: int, complete: bool}|null
     */
    public function cheapest(string $province, string $city, string $code, float $max, int $cap = 1000): ?array
    {
        if (! $this->configured() || trim($province) === '' || trim($city) === '' || $max <= 0) {
            return null;
        }
        $query = ['province' => $province, 'city' => $city, 'classification_code' => $code];
        $cap = max(1, min(2000, $cap));
        $cacheKey = 'zonal:cheapest:v1:'.md5(json_encode($query).'|'.round($max, 2).'|'.$cap);
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }

            $rows = [];
            $total = 0;
            $complete = false;
            $perPage = 100;
            for ($page = 1; $page <= (int) ceil($cap / $perPage); $page++) {
                $data = $this->partner('/partner/zonal-values', $query + ['sort' => 'value_asc', 'per_page' => $perPage, 'page' => $page]);
                if ($data === null) {
                    return null;
                }
                $total = (int) ($data['total'] ?? 0);
                foreach ((array) ($data['data'] ?? []) as $r) {
                    $row = self::rowOf($r);
                    if ($row === null) {
                        continue;
                    }
                    if ($row['value'] > $max) {
                        $complete = true;
                        break 2;
                    }
                    $rows[] = $row;
                }
                if ($page >= (int) ($data['last_page'] ?? 1)) {
                    $complete = true;
                    break;
                }
                if (count($rows) >= $cap) {
                    break;
                }
            }
            $out = ['rows' => array_slice($rows, 0, $cap), 'total' => max($total, count($rows)), 'complete' => $complete && count($rows) <= $cap];
            Cache::put($cacheKey, $out, now()->addHours($this->cacheHours));

            return $out;
        } catch (\Throwable $e) {
            Log::warning('zonal.cheapest.failed', ['query' => $query, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** The cities and municipalities of a BIR province (its exact spelling, or ours via resolveProvince()). */
    public function citiesOf(string $province): array
    {
        $out = [];
        foreach ($this->pairs() as $pair) {
            if (is_array($pair) && count($pair) >= 2 && (string) $pair[0] === $province) {
                $out[] = (string) $pair[1];
            }
        }

        return $out;
    }

    /** Our province name in the BIR spelling ("Metro Manila" → NCR), or null when the tables don't have it. */
    public function resolveProvince(string $province): ?string
    {
        $key = self::norm($province);
        $key = self::PROVINCE_ALIASES[$key] ?? $key;
        $provinces = [];
        foreach ($this->pairs() as $pair) {
            if (is_array($pair) && count($pair) >= 2) {
                $provinces[(string) $pair[0]] = true;
            }
        }

        return self::match(self::index(array_keys($provinces)), $key);
    }

    /**
     * A BIR classification code as a group and a label, the way the listing page decodes them
     * (src/lib/zonal.ts zonalClass): RR residential, RC residential condominium, CR commercial,
     * CC commercial condominium, PS parking slot, X institutional, GL government land, GP general
     * purpose, APD priority development, R1… / C1… / I… / A… by their first letter.
     *
     * @return array{group: string, label: string}
     */
    public static function classOf(string $raw): array
    {
        $code = Str::upper(trim($raw));
        $key = preg_replace('/[^A-Z0-9]/', '', $code) ?? '';
        $first = preg_split('/[^A-Z]/', $key)[0] ?? '';
        $is = fn (string $group, ?string $label = null) => ['group' => $group, 'label' => $label ?? self::GROUP_LABELS[$group]];

        return match (true) {
            $key === 'RR' => $is('residential'),
            $key === 'RC' => $is('residential', 'Residential condominium'),
            $key === 'CR' => $is('commercial'),
            $key === 'CC' => $is('commercial', 'Commercial condominium'),
            $key === 'PS' => $is('parking'),
            $key === 'X' => $is('institutional'),
            $key === 'GL' => $is('government'),
            $key === 'GP' => $is('other', 'General purpose (raw land)'),
            $key === 'APD' => $is('development'),
            (bool) preg_match('/^R\d/', $key) => $is('residential'),
            (bool) preg_match('/^C\d/', $key) => $is('commercial'),
            (bool) preg_match('/^I\d*$/', $key) => $is('industrial'),
            (bool) preg_match('/^A\d*/', $key) || (bool) preg_match('/^(AL|AGRI|COCO|CORN|RICE|SUGAR|FISH|PASTURE|ORCHARD|NIPA)/', $first),
            str_contains($code, 'AGRICULTURAL') => $is('agricultural'),
            default => $is('other', $code !== '' ? $code : 'Unclassified'),
        };
    }

    /** Short names the BIR tables write in capitals that stay capitals (src/lib/zonal.ts ZONAL_ACRONYMS). */
    private const ACRONYMS = ['NCR', 'IT', 'BGC', 'SM', 'BPI', 'BDO', 'CBP', 'BIR', 'NHA', 'GSIS', 'SSS', 'DBP', 'PNB', 'PLDT', 'MRT', 'LRT', 'EDSA', 'UP', 'AFP', 'PNP', 'II', 'III', 'IV'];

    /**
     * "LAPU-LAPU CITY" → "Lapu-Lapu City", "CENTRAL (POB.)" → "Central (Pob.)", "IT PARK" → "IT Park",
     * "CAGAYAN DE ORO CITY" → "Cagayan de Oro City", "61 - CARMEN" → "Carmen", "TO-ONG" → "To-ong" and
     * "SAN ANTONIO(POB)" → "San Antonio (Pob)" (src/lib/zonal.ts zonalTitle).
     */
    public static function title(string $name): string
    {
        $s = preg_replace('/^\d+\s*-\s*(?=\S)/', '', trim($name)) ?? trim($name);
        $s = mb_strtolower(preg_replace('/([^\s(])\(/', '$1 (', $s) ?? $s);
        $s = preg_replace_callback('/(^|[\s(\/.])(\p{Ll})/u', fn (array $m) => $m[1].mb_strtoupper($m[2]), $s) ?? $s;
        $s = preg_replace_callback('/-(\p{Ll})(?=\p{Ll}{3})/u', fn (array $m) => '-'.mb_strtoupper($m[1]), $s) ?? $s;
        $s = preg_replace_callback('/\b[A-Za-z]{2,4}\b/', fn (array $m) => in_array(strtoupper($m[0]), self::ACRONYMS, true) ? strtoupper($m[0]) : $m[0], $s) ?? $s;

        return preg_replace_callback('/(?<=\S )(De|Del) (?=\S)/', fn (array $m) => mb_strtolower($m[0]), $s) ?? $s;
    }

    /** count / min / max / median of a list of ₱ per sqm values. */
    public static function statsOf(array $values): ?array
    {
        $values = array_values(array_filter(array_map('floatval', $values), fn (float $v) => $v > 0));
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $median = $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;

        return ['count' => $n, 'min' => $values[0], 'max' => $values[$n - 1], 'median' => $median];
    }

    /** A keyed partner call: the JSON, or null when it didn't answer properly (logged). */
    private function partner(string $path, array $query): ?array
    {
        $response = Http::withHeaders(['X-API-Key' => $this->key])
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout($this->timeout)
            ->retry(2, 500, fn (\Throwable $e) => $e instanceof ConnectionException, false)
            ->get($this->base.$path, $query);

        if (! $response->ok()) {
            Log::warning('zonal.partner.http', ['path' => $path, 'status' => $response->status(), 'query' => $query, 'body' => mb_substr($response->body(), 0, 200)]);

            return null;
        }
        $data = $response->json();
        if (! is_array($data) || (array_key_exists('ok', $data) && ! $data['ok'])) {
            return null;
        }

        return $data;
    }

    /**
     * The summary for a place: null when the BIR tables have nothing for it (cached as
     * a miss), false when the partner API didn't answer properly (never cached).
     *
     * @param  array{province: string, city: string, barangay: ?string}  $place
     */
    private function fetchSummary(array $place): array|false|null
    {
        $query = ['province' => $place['province'], 'city' => $place['city']];
        if ($place['barangay'] !== null) {
            $query['barangay'] = $place['barangay'];
        }

        $response = Http::withHeaders(['X-API-Key' => $this->key])
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout($this->timeout)
            ->retry(2, 500, fn (\Throwable $e) => $e instanceof ConnectionException, false)
            ->get($this->base.'/partner/zonal-summary', $query);

        if (! $response->ok()) {
            Log::warning('zonal.summary.http', ['status' => $response->status(), 'place' => $place, 'body' => mb_substr($response->body(), 0, 200)]);

            return false;
        }

        $data = $response->json();
        if (! is_array($data) || ! ($data['ok'] ?? false)) {
            return false;
        }
        if ((int) ($data['count'] ?? 0) < 1) {
            return null;
        }

        $barangayStats = null;
        if ($place['barangay'] !== null) {
            foreach ((array) ($data['barangays'] ?? []) as $row) {
                if (is_array($row) && ($row['barangay'] ?? null) === $place['barangay'] && (int) ($row['count'] ?? 0) > 0) {
                    $barangayStats = self::stats($row) + [
                        'classifications' => array_values(array_filter(array_map('strval', (array) ($row['classifications'] ?? [])))),
                    ];
                    break;
                }
            }
        }
        $cityStats = is_array($data['city_stats'] ?? null) ? self::stats(['count' => $data['count']] + $data['city_stats']) : null;
        if ($barangayStats === null && $cityStats === null) {
            return null;
        }

        return [
            'province' => $place['province'],
            'city' => $place['city'],
            'barangay' => $barangayStats === null ? null : $place['barangay'],
            'barangay_stats' => $barangayStats,
            'city_stats' => $cityStats,
            'source' => self::SOURCE,
            'source_url' => self::pageUrl($place['city'], $barangayStats === null ? null : $place['barangay']),
            'disclaimer' => self::DISCLAIMER,
        ];
    }

    /**
     * The zonalvalue.ph page for the place — /zonal-value/{city}/{barangay}, slugs
     * made from the BIR names the way that site makes them (BASAK SAN NICOLAS →
     * basak-san-nicolas, CENTRAL (POB.) → central-pob).
     */
    public static function pageUrl(string $city, ?string $barangay = null): string
    {
        $url = self::SOURCE_URL.'/zonal-value/'.Str::slug(Str::ascii($city));

        return $barangay === null ? $url : $url.'/'.Str::slug(Str::ascii($barangay));
    }

    /** @return array{count: int, min: float, max: float, median: float} */
    private static function stats(array $row): array
    {
        return [
            'count' => (int) ($row['count'] ?? 0),
            'min' => (float) ($row['min'] ?? 0),
            'max' => (float) ($row['max'] ?? 0),
            'median' => (float) ($row['median'] ?? 0),
        ];
    }

    /** Every [PROVINCE, CITY] pair in the BIR tables (public endpoint, cached a week; never cached empty). */
    private function pairs(): array
    {
        $key = 'zonal:pairs:v1';
        $pairs = Cache::get($key);
        if (is_array($pairs) && $pairs !== []) {
            return $pairs;
        }
        $pairs = (array) ($this->facets('/facets/city-province-index', [])['pairs'] ?? []);
        if ($pairs !== []) {
            Cache::put($key, $pairs, now()->addDays(7));
        }

        return $pairs;
    }

    /** The BIR barangay names of one city (public endpoint, cached a week). */
    private function barangays(string $province, string $city): array
    {
        $key = 'zonal:barangays:v1:'.md5($province.'|'.$city);
        $names = Cache::get($key);
        if (is_array($names) && $names !== []) {
            return $names;
        }
        $names = array_values(array_filter(array_map('strval', (array) ($this->facets('/facets/barangays', ['province' => $province, 'city' => $city])['barangays'] ?? []))));
        if ($names !== []) {
            Cache::put($key, $names, now()->addDays(7));
        }

        return $names;
    }

    private function facets(string $path, array $query): array
    {
        $response = Http::acceptJson()->connectTimeout(5)->timeout($this->timeout)->get($this->base.$path, $query);
        if (! $response->ok()) {
            Log::warning('zonal.facets.http', ['path' => $path, 'status' => $response->status()]);

            return [];
        }

        return (array) $response->json();
    }

    /** Uppercase ASCII words only, abbreviations expanded: "Sta. Fe" → "SANTA FE", "Parañaque City" → "PARANAQUE CITY". */
    public static function norm(string $name): string
    {
        $s = Str::upper(Str::ascii(trim($name)));
        $s = preg_replace('/[^A-Z0-9 ]+/', ' ', $s) ?? '';
        $words = [];
        foreach (preg_split('/\s+/', trim($s)) ?: [] as $w) {
            $w = self::WORDS[$w] ?? $w;
            if ($w !== '') {
                $words[] = $w;
            }
        }

        return implode(' ', $words);
    }

    /** The name without a CITY / MUNICIPALITY word: "NAGA CITY" and "NAGA" are the same place. */
    private static function bare(string $key): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/\b(CITY OF|CITY|MUNICIPALITY OF|MUNICIPALITY|MUN)\b/', ' ', $key) ?? '') ?? '');
    }

    /** @return array<string, string> normalised name → the BIR spelling */
    private static function index(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $out[self::norm((string) $name)] ??= (string) $name;
        }

        return $out;
    }

    /**
     * The BIR name for ours: exact, then ignoring CITY, then one side starting with the other (when
     * unique), then the loose form (when unique).
     */
    private static function match(array $index, string $key): ?string
    {
        if ($key === '') {
            return null;
        }
        if (isset($index[$key])) {
            return $index[$key];
        }
        $bare = self::bare($key);
        if ($bare !== '') {
            foreach ($index as $k => $name) {
                if (self::bare($k) === $bare) {
                    return $name;
                }
            }
            $hits = [];
            foreach ($index as $k => $name) {
                $kb = self::bare($k);
                if ($kb !== '' && (str_starts_with($kb, $bare.' ') || str_starts_with($bare, $kb.' '))) {
                    $hits[$name] = true;
                }
            }
            if (count($hits) === 1) {
                return array_key_first($hits);
            }
        }
        $loose = self::loose($key);
        if ($loose !== '') {
            $hits = [];
            foreach ($index as $k => $name) {
                if (self::loose($k) === $loose) {
                    $hits[$name] = true;
                }
            }
            if (count($hits) === 1) {
                return array_key_first($hits);
            }
        }

        return null;
    }

    /**
     * The last resort: without the BIR's number in front (Cagayan de Oro's "61 - CARMEN"), spaces or
     * doubled letters, so "Carmen" is 61 - CARMEN, "Hippodromo" HIPODROMO and "Tunghaan" TUNGHA-AN.
     */
    private static function loose(string $key): string
    {
        $s = str_replace(' ', '', preg_replace('/^\d+ (?=[A-Z])/', '', self::bare($key)) ?? '');

        return preg_replace('/([A-Z])\1+/', '$1', $s) ?? '';
    }
}
