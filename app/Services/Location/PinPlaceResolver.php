<?php

namespace App\Services\Location;

use App\Services\Office\GoogleGeocodingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Which of OUR province / city / barangay rows a map pin is in, and the street it is on, so a form can fill its
 * location dropdowns from the pin instead of a person picking them by hand (a pin in one barangay with another
 * picked in the dropdown is how "Apple One Banawa Heights" came to be saved under the wrong name).
 *
 * How the place is found, in order:
 *  0. When the pin was put there by picking an OpenStreetMap search result, that result's own address: it is
 *     what the person chose, and it is not always what lies nearest the pin.
 *  1. OpenStreetMap's reverse lookup (Nominatim) names what is at the pin, from most local to least:
 *     "Forest Hills, Banawa, Guadalupe, Cebu City". Each name is matched against our own rows, so the answer is
 *     always an ID from our tables, never free text.
 *  2. If OpenStreetMap does not answer, Google's reverse lookup, when a key is configured.
 *  3. If neither names a barangay we know, our own boundary shapes: the barangay whose shape holds the pin.
 *
 * A pin is often inside two named areas that are both in our barangay list: the local name people use (Banawa)
 * and the official barangay around it (Guadalupe). The most local one is the answer; the others come back as
 * `alternatives`, so the form can offer them.
 *
 * Nominatim's usage policy: one request a second for the whole site, an identifying User-Agent, results cached,
 * no bulk use. This is only called when a person places a pin, answers are kept a month per pin (rounded to about
 * a metre), and requests are spaced at least 1.1 s apart.
 */
class PinPlaceResolver
{
    private const TTL_SECONDS = 2592000;

    /** OpenStreetMap address parts that can hold a barangay or a local area name, most local first. */
    private const AREA_PARTS = ['neighbourhood', 'quarter', 'hamlet', 'village', 'suburb', 'city_district', 'borough'];

    private const CITY_PARTS = ['city', 'town', 'municipality'];

    private const PROVINCE_PARTS = ['province', 'state', 'state_district', 'county'];

    public function __construct(private GoogleGeocodingService $google) {}

    /**
     * @return array{found: bool, province: array{id: int, name: string}|null, city: array{id: int, name: string, postalcode: string|null}|null,
     *     barangay: array{id: int, name: string}|null, alternatives: list<array{id: int, name: string}>,
     *     street: string|null, label: string|null, source: string|null}
     */
    public function at(float $lat, float $lng, ?array $picked = null, ?string $label = null): array
    {
        // A search result the person picked says where it is itself: its own street and areas are used, not those
        // of whatever road happens to lie nearest the pin (a tower on "Jose Maria Del Mar Avenue" was given the
        // side street behind it). No map service is asked, so nothing is cached.
        if ($picked !== null) {
            $answer = $this->match($this->parts($picked, $label));
            if ($answer['found']) {
                return $this->withBoundaries(['source' => 'openstreetmap'] + $answer, $lat, $lng);
            }
        }

        $key = sprintf('pin-place:v2:%.5f,%.5f', $lat, $lng);
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return $hit;
        }

        $answer = $this->resolve($lat, $lng);
        // A lookup that failed is not remembered: the next try may reach the map service.
        if ($answer['source'] !== null) {
            Cache::put($key, $answer, self::TTL_SECONDS);
        }

        return $answer;
    }

    private function resolve(float $lat, float $lng): array
    {
        $parts = $this->fromOpenStreetMap($lat, $lng);
        $source = $parts ? 'openstreetmap' : null;
        if ($parts === null) {
            $parts = $this->fromGoogle($lat, $lng);
            $source = $parts ? 'google' : null;
        }

        $answer = $this->match($parts ?? ['areas' => [], 'cities' => [], 'provinces' => [], 'street' => null, 'label' => null]);
        $answer['source'] = $source;

        return $this->withBoundaries($answer, $lat, $lng);
    }

    /** No barangay of ours was named: the one whose boundary shape holds the pin, when there is one. */
    private function withBoundaries(array $answer, float $lat, float $lng): array
    {
        if ($answer['barangay'] !== null) {
            return $answer;
        }
        $shape = $this->fromBoundaries($lat, $lng);

        return $shape === null ? $answer : ['found' => true, 'source' => $answer['source'] ?? 'boundaries'] + $shape + $answer;
    }

    /**
     * An OpenStreetMap address (its `address` object, from a search result or a reverse lookup) as the names to
     * match. The street is the road only: a "residential" part is the development's own name, not a street.
     *
     * @param  array<string, mixed>  $address
     * @return array{areas: list<string>, cities: list<string>, provinces: list<string>, street: ?string, label: ?string}
     */
    private function parts(array $address, ?string $label): array
    {
        $pick = fn (array $names) => array_values(array_filter(
            array_map(fn (string $name) => is_string($address[$name] ?? null) ? trim($address[$name]) : '', $names),
            fn (string $value) => $value !== '',
        ));

        return [
            'areas' => $pick(self::AREA_PARTS),
            'cities' => $pick(self::CITY_PARTS),
            'provinces' => $pick(self::PROVINCE_PARTS),
            'street' => $pick(['road', 'pedestrian'])[0] ?? null,
            'label' => $label !== null && trim($label) !== '' ? trim($label) : null,
        ];
    }

    /**
     * Named places → our rows. Public so it can be tested without a map service.
     *
     * @param  array{areas: list<string>, cities: list<string>, provinces: list<string>, street: ?string, label: ?string}  $parts
     */
    public function match(array $parts): array
    {
        $none = [
            'found' => false, 'province' => null, 'city' => null, 'barangay' => null, 'alternatives' => [],
            'street' => $parts['street'] ?: null, 'label' => $parts['label'] ?: null, 'source' => null,
        ];

        $city = $this->city($parts['cities'], $parts['provinces'], $parts['areas']);
        if ($city === null) {
            return $none;
        }

        $matched = $this->barangays($city->id, $parts['areas']);

        return [
            'found' => true,
            'province' => $city->province_id ? ['id' => (int) $city->province_id, 'name' => (string) $city->province] : null,
            'city' => self::cityOf($city->id, $city->name, $city->postalcode),
            'barangay' => $matched[0] ?? null,
            'alternatives' => array_slice($matched, 1),
        ] + $none;
    }

    /**
     * Our city row for the named city. Two cities can share a name ("Carmen", "San Fernando"): the province
     * settles it, then whichever of them has a barangay the pin names, then the lowest id (two rows of one name in
     * one province are the same town entered twice).
     *
     * @param  list<string>  $cities
     * @param  list<string>  $provinces
     * @param  list<string>  $areas
     */
    private function city(array $cities, array $provinces, array $areas): ?object
    {
        $wanted = array_values(array_filter(array_map([self::class, 'key'], $cities)));
        if ($wanted === []) {
            return null;
        }

        $rows = DB::table('cities as c')
            ->leftJoin('provinces as p', 'p.id', '=', 'c.province_id')
            ->where(function ($q) use ($cities) {
                foreach ($cities as $name) {
                    // A wide net by the name's main word; the exact comparison is done on the normalised key.
                    $q->orWhere('c.name', 'like', '%'.self::mainWord($name).'%');
                }
            })
            ->orderBy('c.id')
            ->get(['c.id', 'c.name', 'c.postalcode', 'c.province_id', 'p.name as province'])
            ->filter(fn ($row) => in_array(self::key($row->name), $wanted, true))
            ->values();

        if ($rows->count() > 1 && $provinces !== []) {
            $named = array_values(array_filter(array_map([self::class, 'key'], $provinces)));
            $inProvince = $rows->filter(fn ($row) => in_array(self::key((string) $row->province), $named, true))->values();
            if ($inProvince->isNotEmpty()) {
                $rows = $inProvince;
            }
        }
        if ($rows->count() > 1 && $areas !== []) {
            $withArea = $rows->filter(fn ($row) => $this->barangays((int) $row->id, $areas) !== [])->values();
            if ($withArea->isNotEmpty()) {
                $rows = $withArea;
            }
        }

        return $rows->first();
    }

    /**
     * The city's barangays the pin names, in the order given (most local first).
     *
     * @param  list<string>  $areas
     * @return list<array{id: int, name: string}>
     */
    private function barangays(int $cityId, array $areas): array
    {
        if ($areas === []) {
            return [];
        }
        $rows = DB::table('barangays')->where('city_id', $cityId)->orderBy('id')->get(['id', 'name']);

        $found = [];
        foreach ($areas as $area) {
            $wanted = self::key($area);
            if ($wanted === '') {
                continue;
            }
            foreach ($rows as $row) {
                if (isset($found[$row->id])) {
                    continue;
                }
                // "Tejero (Villa Gonzalo)" answers to "Tejero" and to the whole name.
                if (self::key($row->name) === $wanted || self::key(preg_replace('/\s*\(.*$/u', '', $row->name)) === $wanted) {
                    $found[$row->id] = ['id' => (int) $row->id, 'name' => (string) $row->name];
                    break;
                }
            }
        }

        return array_values($found);
    }

    /** @return array{areas: list<string>, cities: list<string>, provinces: list<string>, street: ?string, label: ?string}|null */
    private function fromOpenStreetMap(float $lat, float $lng): ?array
    {
        try {
            $this->waitForOpenStreetMap();
            $res = Http::withHeaders(['User-Agent' => 'FilipinoHomes-Locations/1.0 (https://filipinohomes.com)', 'Accept-Language' => 'en'])
                ->timeout(6)
                ->get('https://nominatim.openstreetmap.org/reverse', [
                    'lat' => $lat, 'lon' => $lng, 'format' => 'jsonv2', 'addressdetails' => 1, 'zoom' => 18,
                ]);
            $address = $res->ok() ? $res->json('address') : null;
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($address) || ($address['country_code'] ?? 'ph') !== 'ph') {
            return null;
        }

        return $this->parts($address, is_string($res->json('display_name')) ? $res->json('display_name') : null);
    }

    /** @return array{areas: list<string>, cities: list<string>, provinces: list<string>, street: ?string, label: ?string}|null */
    private function fromGoogle(float $lat, float $lng): ?array
    {
        // On OpenStreetMap the switch already asked it (fromOpenStreetMap above): nothing more to try.
        if (! $this->google->hasApiKey() || $this->google->onOpenStreetMap()) {
            return null;
        }
        try {
            $found = $this->google->reverseGeocode($lat, $lng, 'pin_lookup');
        } catch (\Throwable) {
            return null;
        }
        if ($found === null) {
            return null;
        }

        return [
            'areas' => array_values(array_filter([$found['sublocality'] ?? null])),
            'cities' => array_values(array_filter([$found['locality'] ?? null])),
            'provinces' => array_values(array_filter([$found['province'] ?? null])),
            'street' => $found['route'] ?? null,
            'label' => $found['formatted'] ?? null,
        ];
    }

    /**
     * The barangay whose boundary shape holds the pin. Needs a spatial database (MySQL) and loaded shapes; on
     * anything else, or with no shape there, null.
     *
     * @return array{province: array{id: int, name: string}|null, city: array{id: int, name: string, postalcode: string|null}, barangay: array{id: int, name: string}}|null
     */
    private function fromBoundaries(float $lat, float $lng): ?array
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return null;
        }
        try {
            // Shapes are stored x = longitude, y = latitude (see BoundaryEnvelopeRepository).
            $point = sprintf('POINT(%F %F)', $lng, $lat);
            $row = DB::selectOne(
                'SELECT b.id AS barangay_id, b.name AS barangay, c.id AS city_id, c.name AS city, c.postalcode AS postalcode, p.id AS province_id, p.name AS province
                 FROM boundaries s
                 JOIN barangays b ON b.id = s.barangay_id
                 JOIN cities c ON c.id = b.city_id
                 LEFT JOIN provinces p ON p.id = c.province_id
                 WHERE s.level = ? AND MBRContains(s.geom, ST_GeomFromText(?)) AND ST_Contains(s.geom, ST_GeomFromText(?))
                 LIMIT 1',
                ['barangay', $point, $point],
            );
        } catch (\Throwable) {
            return null;
        }
        if ($row === null) {
            return null;
        }

        return [
            'province' => $row->province_id ? ['id' => (int) $row->province_id, 'name' => (string) $row->province] : null,
            'city' => self::cityOf($row->city_id, $row->city, $row->postalcode),
            'barangay' => ['id' => (int) $row->barangay_id, 'name' => (string) $row->barangay],
        ];
    }

    /**
     * A city as the forms use it: the postal code comes with it, since a form that never picks the city itself
     * (it follows the barangay) has nowhere else to get it.
     *
     * @return array{id: int, name: string, postalcode: string|null}
     */
    public static function cityOf(int|string $id, string $name, mixed $postalcode): array
    {
        $postal = trim((string) $postalcode);

        return ['id' => (int) $id, 'name' => $name, 'postalcode' => $postal !== '' ? $postal : null];
    }

    /** Keeps this server's OpenStreetMap lookups at least 1.1 s apart (its usage policy: one a second). */
    private function waitForOpenStreetMap(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        $now = microtime(true);
        $last = (float) Cache::get('pin-place:osm-last', 0);
        $wait = 1.1 - ($now - $last);
        if ($wait > 0 && $wait <= 1.1) {
            usleep((int) ($wait * 1_000_000));
        }
        Cache::put('pin-place:osm-last', microtime(true), 60);
    }

    /**
     * A place name as it is compared: "Cebu City", "City of Cebu" and "cebu" are one name; so are "Biñan" and
     * "Binan", "Lapu-Lapu" and "Lapu Lapu". Digits stay ("Barangay 39-D" is not "Barangay 3").
     */
    public static function key(?string $name): string
    {
        $s = mb_strtolower(Str::ascii((string) $name));
        $s = (string) preg_replace('/\b(city|municipality) of\b/', ' ', $s);
        $s = (string) preg_replace('/\b(city|municipality)\b/', ' ', $s);
        $s = (string) preg_replace('/[^a-z0-9]+/', ' ', $s);

        return trim((string) preg_replace('/\s+/', ' ', $s));
    }

    /** The longest word of a name, for a first wide SQL match ("Cebu City" → "cebu"). */
    private static function mainWord(string $name): string
    {
        $words = array_filter(explode(' ', self::key($name)));
        usort($words, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $words[0] ?? '';
    }
}
