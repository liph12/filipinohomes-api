<?php

namespace App\Services\McpListingSearch;

use App\Mcp\Support\McpLinks;
use App\Services\Listing\ListingCards;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Filipino Homes' offices (the website's About > Offices) for find_offices: by name, nearest to a place, or nearest to a
 * point.
 *
 * Which offices: every row of `offices`, as the Offices page lists them (an office has no status), the headquarters
 * first and then by name with its number in order ("Osmeña, Cebu City 2" before "… 3"), as the page sorts them. A name
 * is matched word by word in the office's name and address, accents aside.
 *
 * Nearest: an office's own pin (geo_coordinates) against a point, in a straight line. The point is the one given, or
 * the middle of a place: the median of our properties' map pins in it, held to the place as Places holds a listing to
 * it (the pin's city and barangay first), rounded to about a kilometre and only from five pins or more, so that it is
 * never one property's pin (find_listings gives no pin, and distances to three offices would give it away). A
 * barangay with fewer is measured from its city; a city or province with fewer is matched by its name in the
 * offices' names and addresses instead. An office with no pin comes after the ones measured, unless its name or
 * address names the place.
 *
 * An office row is what its page shows, without its phone numbers and email address: no answer of the server carries
 * one (McpOutput drops them too), and the office's page, which is linked, has its call and email buttons.
 */
final class OfficeFinder
{
    public const DEFAULT_LIMIT = 6;

    public const MAX_LIMIT = 70;

    /** The Philippines, to leave out a pin at 0,0 or one with its latitude and longitude swapped. */
    public const LATITUDE = [4.0, 22.0];

    public const LONGITUDE = [116.0, 127.5];

    /** The most properties' pins read to find the middle of a place (the newest). */
    private const MAX_PINS = 2000;

    /** The fewest pins a middle is worked out from: fewer could be one property's own. */
    private const MIN_PINS = 5;

    /** The middle is rounded to this many decimals of a degree (two: about a kilometre). */
    private const MIDDLE_DECIMALS = 2;

    public function __construct(private readonly Places $places) {}

    /**
     * @param  array<string, mixed>  $arguments  the tool's validated arguments
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException a place the website does not have, half a point, or a place and a point together
     */
    public function find(array $arguments): array
    {
        $limit = min(self::MAX_LIMIT, max(1, (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)));
        $name = $this->clean($arguments['name'] ?? null);
        $place = $this->places->resolve($arguments['province'] ?? null, $arguments['city'] ?? null, $arguments['barangay'] ?? null);
        $point = $this->point($arguments['latitude'] ?? null, $arguments['longitude'] ?? null);
        $notes = [];

        if ($place !== null && $point !== null) {
            throw new InvalidArgumentException('Give a place or a latitude and longitude, not both.');
        }

        $offices = $this->offices();
        $total = count($offices);

        if ($name !== null) {
            $offices = array_filter($offices, fn (object $o): bool => $this->says($o, $name));
        }

        $from = $point;
        $measuredFrom = $point === null ? null : 'the point given';
        // The place's own name, the first of its label ("Lahug" of "Lahug, Cebu City, Cebu").
        $own = $place === null ? null : trim(explode(',', $place->label)[0]);

        if ($place !== null) {
            $at = $place;
            $from = $this->middleOf($place);

            if ($from === null && $place->level === 'barangay' && ($city = $this->places->wider($place)) !== null) {
                [$at, $from] = [$city, $this->middleOf($city)];
            }

            $measuredFrom = 'the middle of our listings in '.$at->label;

            if ($from === null) {
                $offices = array_filter($offices, fn (object $o): bool => $this->says($o, $own));
                $notes[] = 'We have too few listing pins in '.$place->label.' to measure from, so these are the offices whose name or address says '.$own.'.';
            }
        }

        foreach ($offices as $office) {
            $office->distance = $from !== null && $office->pin !== null ? $this->km($from, $office->pin) : null;
            // An office with no pin whose name or address names the place is in it, wherever in it: before the ones
            // measured. Any other office with no pin comes after them.
            $office->rank = $office->distance !== null ? 1 : ($own !== null && $this->says($office, $own) ? 0 : 2);
        }

        $offices = array_values($offices);
        usort($offices, fn (object $a, object $b): int => [$a->rank, $a->distance ?? 0, ...$this->order($a)] <=> [$b->rank, $b->distance ?? 0, ...$this->order($b)]);

        $more = count($offices) > $limit;
        $rows = array_map(fn (object $o): array => $this->row($o, $from !== null), array_slice($offices, 0, $limit));

        if ($rows === []) {
            $notes[] = 'No office of ours fits that.';
        }
        if ($from !== null && $rows !== []) {
            $notes[] = 'Distances are in a straight line from '.$measuredFrom.', not by road.';
        }
        if ($from !== null && in_array(null, array_column($rows, 'distance_km'), true)) {
            $notes[] = 'An office with no distance has no map pin on the website'.($own !== null ? '; one whose address names '.$own.' comes first' : '').'.';
        }
        if ($more) {
            $notes[] = 'There are more than these '.$limit.'; a bigger limit (up to '.self::MAX_LIMIT.') lists them.';
        }

        return [
            'count' => count($rows),
            'more' => $more,
            'total_offices' => $total,
            'searched_for' => array_filter([
                'name' => $name,
                'place' => $place?->label,
                'near' => $point === null ? null : ['latitude' => $point[0], 'longitude' => $point[1]],
            ], fn (mixed $value): bool => $value !== null),
            'rows' => $rows,
            'notes' => [
                ...$notes,
                'Our offices as the website\'s Offices page lists them, the headquarters first.',
                'No phone number or email address is given here: each office\'s page (link) has them, with call and email buttons.',
            ],
        ];
    }

    /**
     * Every office, with its pin when it has one in the Philippines.
     *
     * @return list<object>
     */
    private function offices(): array
    {
        return DB::table('offices')
            ->get(['id', 'name', 'slug', 'title', 'contact', 'address', 'opening_hours', 'photo', 'geo_coordinates'])
            ->map(function (object $o): object {
                $pin = json_decode((string) $o->geo_coordinates, true);
                $o->pin = is_array($pin) ? $this->inside($pin['lat'] ?? null, $pin['lng'] ?? null) : null;

                return $o;
            })
            ->all();
    }

    /**
     * The middle of a place: the median of the newest of our properties' pins in it, rounded, or null when it has too few.
     *
     * @return array{0: float, 1: float}|null
     */
    private function middleOf(Place $place): ?array
    {
        $query = DB::table('properties')->whereNull('properties.deleted_at')->whereNotNull('properties.geo_coordinates');
        $this->places->apply($query, [$place]);

        $lats = [];
        $lngs = [];
        foreach ($query->orderByDesc('properties.id')->limit(self::MAX_PINS)->pluck('properties.geo_coordinates') as $value) {
            $pin = json_decode((string) $value, true);
            $pin = is_array($pin) ? $this->inside($pin['lat'] ?? null, $pin['lng'] ?? null) : null;
            if ($pin !== null) {
                [$lats[], $lngs[]] = $pin;
            }
        }

        return count($lats) < self::MIN_PINS ? null : [round($this->median($lats), self::MIDDLE_DECIMALS), round($this->median($lngs), self::MIDDLE_DECIMALS)];
    }

    /** @return array{0: float, 1: float}|null */
    private function point(mixed $latitude, mixed $longitude): ?array
    {
        if ($latitude === null && $longitude === null) {
            return null;
        }
        if ($latitude === null || $longitude === null) {
            throw new InvalidArgumentException('Give both the latitude and the longitude.');
        }

        return $this->inside($latitude, $longitude) ?? throw new InvalidArgumentException('That point is not in the Philippines.');
    }

    /** @return array{0: float, 1: float}|null */
    private function inside(mixed $lat, mixed $lng): ?array
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }
        [$lat, $lng] = [(float) $lat, (float) $lng];

        return $lat >= self::LATITUDE[0] && $lat <= self::LATITUDE[1] && $lng >= self::LONGITUDE[0] && $lng <= self::LONGITUDE[1] ? [$lat, $lng] : null;
    }

    /** @param  list<float>  $values */
    private function median(array $values): float
    {
        sort($values);
        $n = count($values);

        return $n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    /**
     * Kilometres between two points on the earth, in a straight line (haversine).
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     */
    private function km(array $a, array $b): float
    {
        [$lat1, $lng1, $lat2, $lng2] = array_map('deg2rad', [$a[0], $a[1], $b[0], $b[1]]);
        $h = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(($lng2 - $lng1) / 2) ** 2;

        return round(2 * 6371 * asin(min(1.0, sqrt($h))), 1);
    }

    /** Whether every word of $words is in the office's name or address, accents and case aside. */
    private function says(object $office, string $words): bool
    {
        $haystack = $this->fold($office->name.' '.$office->address);

        foreach (preg_split('/[^a-z0-9]+/', $this->fold($words), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (! str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    private function fold(?string $text): string
    {
        return strtolower(Str::ascii((string) $text));
    }

    /**
     * Where the Offices page puts an office: the headquarters first, then by name without its number, then its number.
     *
     * @return array{0: bool, 1: string, 2: int, 3: string}
     */
    private function order(object $office): array
    {
        $name = trim((string) $office->name);
        preg_match('/^(.*?)\s*(\d+)$/u', $name, $m);

        return [
            strtolower(trim((string) $office->title)) !== 'headquarters',
            mb_strtolower($m[1] ?? $name),
            (int) ($m[2] ?? 0),
            mb_strtolower($name),
        ];
    }

    /** @return array<string, mixed> */
    private function row(object $o, bool $measured): array
    {
        $text = fn (mixed $value): ?string => ($value = trim((string) preg_replace('/\s+/u', ' ', (string) $value))) === '' ? null : $value;
        $address = $text($o->address);
        // "No official office address yet" is on record for an office, and is nowhere to give directions to.
        $somewhere = $address !== null && preg_match('/^(no|none|n\/?a|tba|tbd|to follow|to be)\b/i', $address) !== 1;

        $row = array_filter([
            'id' => (int) $o->id,
            // As the page writes it: "OSMEÑA, CEBU CITY 2" is "Osmeña, Cebu City 2".
            'name' => mb_convert_case((string) $text($o->name), MB_CASE_TITLE),
            'kind' => strtolower((string) $text($o->title)) === 'headquarters' ? 'Headquarters' : 'Branch office',
            'address' => $address,
            'contact_person' => $text($o->contact),
            'opening_hours' => $text($o->opening_hours),
            'photo' => ListingCards::firstPhoto($o->photo),
            'link' => $text($o->slug) === null ? null : McpLinks::office((string) $o->slug),
            'directions' => $o->pin !== null
                ? 'https://www.google.com/maps/dir/?api=1&destination='.$o->pin[0].','.$o->pin[1]
                : ($somewhere ? 'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode((string) $address) : null),
        ], fn (mixed $value): bool => $value !== null);

        // Null when it was measured from somewhere and the office has no pin.
        return $measured ? $row + ['distance_km' => $o->distance] : $row;
    }

    private function clean(mixed $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return $name === '' ? null : mb_substr($name, 0, Places::MAX_CHARS);
    }
}
