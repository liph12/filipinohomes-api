<?php

namespace App\Services\Zonal;

use Illuminate\Http\Client\ConnectionException;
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

        // Candidate provinces: a highly urbanised city (Davao City, General
        // Santos) is its own "province" in the BIR tables; then ours.
        $candidates = [];
        foreach ([$cityKey, self::bare($cityKey)] as $k) {
            if (isset($provinceIndex[$k])) {
                $candidates[] = $provinceIndex[$k];
            }
        }
        if (($match = self::match($provinceIndex, $provinceKey)) !== null) {
            $candidates[] = $match;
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

        foreach (array_unique($candidates) as $prov) {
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

    /** The BIR name for ours: exact, then ignoring CITY, then one side starting with the other (when unique). */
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

        return null;
    }
}
