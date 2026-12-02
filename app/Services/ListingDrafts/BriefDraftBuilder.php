<?php

namespace App\Services\ListingDrafts;

use App\Support\Briefs;
use App\Support\PhilippinePin;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A seller's brief turned into the start of a prepared listing: what the website's "Create listing from this brief"
 * button makes (src/lib/briefListing.ts, buildListingDraftFromBrief), made on the server, in the shape DraftComposer
 * keeps, so a lead can start a prepared listing without any of its details going through the AI.
 *
 * It is a port, and tests/Feature/BriefDraftBuilderTest holds it to the real thing: tests/Fixtures/brief-listing-parity.json
 * is what the website's builder made of a set of seller briefs (scripts/emit-brief-listing-fixture.mjs in the website), and the title,
 * the description and every mapped field must come out the same. When the website's builder changes, run that script
 * again and change this to match.
 *
 * What the draft keeps differently from the form's state:
 *  - names are FH's ids (category, type, subtype, furnishing, project, province, city, barangay), and amenities are names;
 *  - where it is is the barangay (and so its city and province), not a typed address: the brief's own ids are used when
 *    they are FH's rows, and a typed city and barangay are matched by name when there are no ids. The street is kept
 *    as written;
 *  - the form's `address` text, its `is_project` flag, its wizard step and "which brief" are not kept: the address is
 *    made again from the place and the street when the prepared listing is opened, and the lead is the column
 *    `client_brief_id`, which is not a payload;
 *  - the photos are kept as the S3 keys the brief holds (`photo_keys`), made into addresses when the form opens it,
 *    and the pin as `geo_lat` and `geo_lng`.
 * Where the website's builder gives a title with no property type ("for Sale") or a description that is only a full
 * stop, that is not kept: a prepared listing without a title asks for one.
 *
 * Reads only (the catalog, the places, the projects), and holds no state. The street, the building and the map pin are a
 * client's personal data: they go into the payload and nowhere else, and `copied` names what was taken, never what it was.
 */
final class BriefDraftBuilder
{
    /** The brief's property type: the listing's type and, where it is clear, subtype. */
    private const TYPE_MAP = [
        'house_lot' => ['type' => 'House', 'subtype' => 'House and Lot'],
        'condo' => ['type' => 'Condominium'],
        'townhouse' => ['type' => 'House', 'subtype' => 'Townhouse'],
        'lot' => ['type' => 'Land', 'subtype' => 'Residential Lot'],
        'apartment' => ['type' => 'House', 'subtype' => 'Apartment'],
        'commercial' => ['type' => 'Commercial'],
        'farm' => ['type' => 'Land', 'subtype' => 'Agricultural Lot'],
    ];

    /** A condominium's subtype is its size. */
    private const CONDO_SUBTYPE = [
        'studio' => 'Studio',
        '1' => '1 Bedroom',
        '2' => '2 Bedrooms',
        '3' => '3 Bedrooms',
        '4' => '4 Bedrooms',
    ];

    /** The noun in the generated title. */
    private const TITLE_NOUN = [
        'house_lot' => 'House and Lot',
        'condo' => 'Condominium',
        'townhouse' => 'Townhouse',
        'lot' => 'Lot',
        'apartment' => 'Apartment Building',
        'commercial' => 'Commercial Property',
        'farm' => 'Farm or Beach Property',
    ];

    private const FURNISHING_MAP = [
        'furnished' => 'Fully Furnished',
        'partly' => 'Semi Furnished',
        'unfurnished' => 'Unfurnished',
    ];

    /** Highlights that are also listing amenities; the rest go into the description. */
    private const AMENITY_MAP = [
        'pool' => 'Swimming Pool',
        'balcony' => 'Balcony',
        'garden' => 'Garden',
    ];

    private const TURNOVER_MAP = [
        'ready' => 'rfo',
        'preselling' => 'pre_selling',
    ];

    /** The owner's first-person answers, said as a listing says them. */
    private const TITLE_STATUS = [
        'clean' => 'Clean title (TCT or CCT).',
        'in_process' => 'Title in process.',
        'tax_dec' => 'Tax declaration only.',
        'mother' => 'Under a mother title.',
    ];

    private const OCCUPANCY = [
        'vacant' => 'Vacant and ready to move in.',
        'owner' => 'Owner-occupied.',
        'tenanted' => 'Currently rented out.',
    ];

    private const PARKING = [
        'none' => 0,
        '1' => 1,
        '2' => 2,
        '3_plus' => 3,
    ];

    private const OWNERSHIP = [
        'fully_paid' => 'Fully paid.',
        'bank_loan' => 'With a bank or Pag-IBIG loan still being paid.',
        'developer' => 'Still being paid to the developer.',
    ];

    /** The most a price can be: what a save is held to (SaveListingDraft::MONEY_MAX). */
    private const MONEY_MAX = 99999999999;

    /** The shortest title a prepared listing keeps (what a save is held to). */
    private const TITLE_LEAST = 10;

    /**
     * `copied` names what was taken from the lead (never what it said) and `check` what the agent should double-check,
     * with no value from the lead in it.
     *
     * @param  array<string, mixed>  $profile  the brief's answers: option keys, and the words the client typed
     * @param  list<string>  $photoKeys  the S3 keys of the photos the client sent, in order
     * @return array{payload: array<string, mixed>, copied: list<string>, photos: int, check: list<string>}
     */
    public static function build(array $profile, array $photoKeys): array
    {
        $kind = self::text($profile, 'property_type');
        $map = self::TYPE_MAP[$kind] ?? null;
        $payload = [];
        $copied = [];
        $check = [];

        $types = DraftCatalog::all()['types'];
        $typeId = $map === null ? null : self::idOf($types, $map['type']);
        $beds = self::count(self::text($profile, 'bedrooms'));
        $baths = self::count(self::text($profile, 'bathrooms'));
        $isLand = ($map['type'] ?? null) === 'Land';
        $subtypeName = $kind === 'condo' ? (self::CONDO_SUBTYPE[self::text($profile, 'bedrooms')] ?? null) : ($map['subtype'] ?? null);
        $subtypeId = $typeId === null || $subtypeName === null ? null : self::subtypeId($typeId, $subtypeName);

        // The words the client typed are cleaned like any other text a prepared listing keeps.
        $city = self::typed($profile, 'city');
        $area = Briefs::label('seller', 'area', self::text($profile, 'area')) ?? '';
        $place = $city !== '' ? $city : $area;
        $building = self::typed($profile, 'building');
        $barangay = self::typed($profile, 'barangay');
        $street = self::typed($profile, 'street');

        $noun = self::TITLE_NOUN[$kind] ?? (Briefs::label('seller', 'property_type', $kind) ?? '');
        $sizeWord = $kind === 'condo' && $beds === 0 ? 'Studio ' : ($beds !== null && $beds > 0 && ! $isLand ? "{$beds} Bedroom " : '');
        $name = trim("{$sizeWord}{$noun} for Sale".($place !== '' ? " in {$place}" : ''));

        $lot = self::text($profile, 'lot_area_sqm');
        $floor = $isLand ? '' : self::text($profile, 'floor_area_sqm');
        $features = self::list($profile, 'features');
        $extras = array_values(array_filter(
            array_map(fn (string $feature): string => Briefs::label('seller', 'features', $feature) ?? '', array_filter($features, fn (string $feature): bool => ! isset(self::AMENITY_MAP[$feature]))),
            fn (string $label): bool => $label !== '',
        ));

        $areas = implode(', ', array_filter([
            $lot !== '' ? 'Lot area '.self::thousands($lot).' sqm' : '',
            $floor !== '' ? 'floor area '.self::thousands($floor).' sqm' : '',
        ], fn (string $part): bool => $part !== ''));
        $facts = array_map(
            fn (string $fact): string => str_ends_with($fact, '.') ? $fact : $fact.'.',
            array_values(array_filter([
                $areas,
                self::FURNISHING_MAP[self::text($profile, 'furnishing')] ?? '',
                Briefs::label('seller', 'completion', self::text($profile, 'completion')) ?? '',
                $extras === [] ? '' : 'Highlights: '.implode(', ', $extras),
                self::TITLE_STATUS[self::text($profile, 'title')] ?? '',
                self::OCCUPANCY[self::text($profile, 'occupancy')] ?? '',
                self::OWNERSHIP[self::text($profile, 'ownership')] ?? '',
            ], fn (string $fact): bool => $fact !== '')),
        );
        $where = implode(', ', array_filter([$building, $barangay, $place], fn (string $part): bool => $part !== ''));
        $lead = ($sizeWord !== '' ? trim($sizeWord).' ' : '').$noun.($where !== '' ? " in {$where}" : '').'.';
        $description = trim((string) preg_replace('/\s+/u', ' ', implode(' ', [$lead, ...$facts])));

        // What the title and the description say is kept when it says something.
        if (mb_strlen($name) >= self::TITLE_LEAST) {
            $payload['name'] = $name;
            $copied[] = 'title';
        }

        if (trim($description, ' .') !== '') {
            $payload['description'] = $description;
            $copied[] = 'description';
        }

        $categoryId = self::idOf(DraftCatalog::all()['categories'], 'For Sale');

        if ($categoryId !== null) {
            $payload['category_id'] = $categoryId;
            $copied[] = 'category';
        }

        if ($typeId !== null) {
            $payload['property_type_id'] = $typeId;
            $copied[] = 'property_type';
        }

        if ($subtypeId !== null) {
            $payload['property_subtype_id'] = $subtypeId;
            $copied[] = 'property_subtype';
        }

        if ($beds !== null && ! $isLand) {
            $payload['bedroom_count'] = $beds;
            $copied[] = 'bedroom_count';
        }

        if ($baths !== null && ! $isLand) {
            $payload['bathroom_count'] = $baths;
            $copied[] = 'bathroom_count';
        }

        $parking = self::PARKING[self::text($profile, 'parking')] ?? null;

        if ($parking !== null && ! $isLand) {
            $payload['garage_count'] = $parking;
            $copied[] = 'garage_count';
        }

        if ($lot !== '' && ctype_digit($lot)) {
            $payload['lot_area'] = round((float) $lot, 2);
            $copied[] = 'lot_area';
        }

        if ($floor !== '' && ctype_digit($floor)) {
            $payload['floor_area'] = round((float) $floor, 2);
            $copied[] = 'floor_area';
        }

        $furnishingId = self::idOf(DraftCatalog::all()['furnishings'], self::FURNISHING_MAP[self::text($profile, 'furnishing')] ?? '');

        if ($furnishingId !== null) {
            $payload['furnishing_id'] = $furnishingId;
            $copied[] = 'furnishing';
        }

        $turnover = self::TURNOVER_MAP[self::text($profile, 'completion')] ?? null;

        if ($turnover !== null) {
            $payload['turnover_status'] = $turnover;
            $copied[] = 'turnover_status';
        }

        $price = self::text($profile, 'asking_price');

        if ($price !== '' && ctype_digit($price)) {
            if ((float) $price > self::MONEY_MAX) {
                $check[] = 'The asking price is more than a prepared listing keeps, so it was left out.';
            } else {
                $payload['price'] = round((float) $price, 2);
                $copied[] = 'price';
            }
        }

        $amenities = [];

        foreach ($features as $feature) {
            $own = isset(self::AMENITY_MAP[$feature]) ? self::nameOf(DraftCatalog::amenityNames(), self::AMENITY_MAP[$feature]) : null;

            if ($own !== null && ! in_array($own, $amenities, true)) {
                $amenities[] = $own;
            }
        }

        if ($amenities !== []) {
            $payload['amenities'] = $amenities;
            $copied[] = 'amenities';
        }

        // Where it is, then the development, which may say where it is when nothing else does.
        $placed = self::place($profile, $city, $barangay);
        $payload = [...$payload, ...$placed['ids']];

        if ($placed['ids'] !== []) {
            $copied[] = isset($placed['ids']['barangay_id']) ? 'barangay' : (isset($placed['ids']['city_id']) ? 'city' : 'province');
        } elseif ($city !== '' || $barangay !== '') {
            $check[] = 'The place the owner wrote could not be matched to one of FH\'s places: set it on the website.';
        }

        $project = $building === '' ? null : self::project($building);

        if ($project !== null) {
            $payload['project_id'] = $project['id'];
            $copied[] = 'project';

            $projectPlace = array_filter($project['location'], fn (mixed $id): bool => $id !== null);

            if (! isset($payload['barangay_id']) && $projectPlace !== []) {
                $payload = [...$payload, ...$projectPlace];
                $check[] = 'The place was taken from the matching project: confirm it.';
            }
        }

        if ($street !== '') {
            $payload['street'] = mb_substr($street, 0, 200);
            $copied[] = 'street';
        }

        $lat = PhilippinePin::number($profile['geo_lat'] ?? null);
        $lng = PhilippinePin::number($profile['geo_lng'] ?? null);

        if ($lat !== null && $lng !== null && PhilippinePin::inside($lat, $lng)) {
            $payload['geo_lat'] = round($lat, 6);
            $payload['geo_lng'] = round($lng, 6);
            $copied[] = 'map pin';
        }

        $keys = array_slice(array_values(array_unique(array_filter($photoKeys, fn (mixed $key): bool => is_string($key) && $key !== ''))), 0, Briefs::MAX_PHOTOS);

        if ($keys !== []) {
            $payload['photo_keys'] = $keys;
        }

        return ['payload' => $payload, 'copied' => $copied, 'photos' => count($keys), 'check' => $check];
    }

    // ── Reading the brief ───────────────────────────────────────────────────

    /** A free-text or option answer as it was stored, or "". */
    private static function text(array $profile, string $key): string
    {
        return is_string($profile[$key] ?? null) ? $profile[$key] : '';
    }

    /** What the client typed, as a prepared listing keeps text: on one line, without markup, and never a placeholder. */
    private static function typed(array $profile, string $key): string
    {
        try {
            return DraftSanitizer::text($key, self::text($profile, $key));
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    /** @return list<string> */
    private static function list(array $profile, string $key): array
    {
        return is_array($profile[$key] ?? null) ? array_values(array_filter($profile[$key], 'is_string')) : [];
    }

    /** "studio" is 0, "5_plus" is 5, "3" is 3; null when unanswered. */
    private static function count(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        if ($value === 'studio') {
            return 0;
        }

        if ($value === '5_plus') {
            return 5;
        }

        return ctype_digit($value) ? (int) $value : null;
    }

    /** A whole number with its thousands, as the site writes it ("1,200"). */
    private static function thousands(string $digits): string
    {
        return ctype_digit($digits) ? number_format((int) $digits) : $digits;
    }

    // ── Finding FH's rows ───────────────────────────────────────────────────

    /**
     * The row whose name is this one, in any case and with the spaces around it left out: the same comparison the
     * website's builder makes, and not DraftCatalog's looser one, so what is matched is what the button would match.
     *
     * @param  array<int, string>  $names
     */
    private static function idOf(array $names, string $name): ?int
    {
        $want = mb_strtolower(trim($name));

        foreach ($names as $id => $own) {
            if ($want !== '' && mb_strtolower(trim($own)) === $want) {
                return (int) $id;
            }
        }

        return null;
    }

    /** @param  list<string>  $names */
    private static function nameOf(array $names, string $name): ?string
    {
        $want = mb_strtolower(trim($name));

        foreach ($names as $own) {
            if ($want !== '' && mb_strtolower(trim($own)) === $want) {
                return $own;
            }
        }

        return null;
    }

    private static function subtypeId(int $typeId, string $name): ?int
    {
        $want = mb_strtolower(trim($name));

        foreach (DraftCatalog::all()['subtypes'] as $id => $row) {
            if ($row['type_id'] === $typeId && mb_strtolower(trim($row['name'])) === $want) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * Where the brief says it is, as FH's ids: the barangay it names when that is one of FH's (and so its city and
     * province), else the city, else what it typed matched by name, which is only taken when it is one place.
     *
     * @param  array<string, mixed>  $profile
     * @return array{ids: array<string, int>}
     */
    private static function place(array $profile, string $city, string $barangay): array
    {
        $barangayId = (int) self::text($profile, 'barangay_id');
        $cityId = (int) self::text($profile, 'city_id');

        if ($barangayId > 0) {
            $row = DB::table('barangays')->join('cities', 'cities.id', '=', 'barangays.city_id')->where('barangays.id', $barangayId)
                ->first(['barangays.id as barangay_id', 'cities.id as city_id', 'cities.province_id']);

            if ($row !== null) {
                return ['ids' => self::ids($row->province_id, $row->city_id, $row->barangay_id)];
            }
        }

        if ($cityId > 0) {
            $row = DB::table('cities')->where('id', $cityId)->first(['id as city_id', 'province_id']);

            if ($row !== null) {
                return ['ids' => self::ids($row->province_id, $row->city_id, null)];
            }
        }

        if ($city === '') {
            return ['ids' => []];
        }

        // Names only: matched the way a flyer's are, and only when they mean one place.
        $found = PlaceFinder::place(['city' => $city, 'barangay' => $barangay]);

        return ['ids' => self::ids($found['province_id'], $found['city_id'], $found['barangay_id'])];
    }

    /** @return array<string, int> */
    private static function ids(mixed $province, mixed $city, mixed $barangay): array
    {
        return array_filter([
            'province_id' => is_numeric($province) ? (int) $province : null,
            'city_id' => is_numeric($city) ? (int) $city : null,
            'barangay_id' => is_numeric($barangay) ? (int) $barangay : null,
        ], fn (mixed $id): bool => $id !== null);
    }

    /**
     * The development with this name, as the website joins a brief to one: the same name once the case and the
     * punctuation are put aside. Never one that is only like it, and never a new one.
     *
     * @return array{id: int, name: string, location: array{province_id: int|null, city_id: int|null, barangay_id: int|null}}|null
     */
    private static function project(string $building): ?array
    {
        $key = self::norm($building);
        $words = $key === '' ? [] : explode(' ', $key);

        if ($words === []) {
            return null;
        }

        // The longest word narrows the table; the comparison is then the whole name.
        usort($words, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $rows = DB::table('projects')->whereNull('deleted_at')->where('name', 'like', '%'.$words[0].'%')
            ->orderByDesc('views')->orderBy('id')->limit(100)->get(['id', 'name']);

        foreach ($rows as $row) {
            if (self::norm((string) $row->name) === $key) {
                $found = PlaceFinder::project(null, (int) $row->id, null);

                return ['id' => (int) $row->id, 'name' => (string) $row->name, 'location' => $found['location']];
            }
        }

        return null;
    }

    /** A name as the website compares one: lowercase letters and digits, the rest a single space. */
    private static function norm(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($name)));
    }
}
