<?php

namespace App\Services\OpenAI;

use App\Models\Listing;
use App\Services\AI\Claude;
use App\Services\Listing\NearbyPlacesFinder;
use App\Services\Listing\PriceGuideService;
use App\Services\Office\GoogleGeocodingService;
use App\Services\Zonal\PropertyTaxes;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ASA-GPT's "what is the zonal value in Cebu City?" — BIR zonal values from the zonalvalue.ph
 * partner API, never from the model's memory.
 *
 * The model only EXTRACTS the place (province, city, barangay, a street or building, a land class,
 * and whether they want every street); every figure comes from ZonalValueService. Three shapes:
 * a city (its range, then every barangay ranked by median — each one opens its streets), a
 * barangay (its range, the typical value per land class, then every street record), or a street
 * or building searched across the city. The panel carries the tables; the text is a short summary
 * written here in a fixed shape, with the BIR disclaimer and the source.
 *
 * With a size, a price or a listing ("my 300 sqm lot on Gorordo Avenue", "zonal value of listing
 * #123") the answer goes down to THE record: the rate of that street (or building) and land class,
 * times the size, and the sale taxes on the higher of the price and that zonal value. Several
 * records that fit are a pick list in the panel; with none, the class median stands in until the
 * person taps their street.
 *
 * Also: places side by side ("Lahug vs Banilad"), what our listings for sale ask per sqm against
 * the zonal rate of the same kind of property, and the barangay where the person is (the
 * "Use my location" tap sends the point; never stored).
 */
class ZonalCommandService extends CacheService
{
    use InsightStream;

    /** Any question that names zonal values goes here, before the classifier (it is unambiguous). */
    public const PATTERN = '/\bzonal\b|\bvalor\s+zonal\b|\bbir\s+(?:land\s+)?(?:value|valuation)s?\b/iu';

    /** The kinds of land a question can narrow to ('' = all). */
    private const LAND_CLASSES = ['', 'residential', 'residential condominium', 'commercial', 'commercial condominium', 'condominium', 'agricultural', 'industrial', 'parking'];

    /** Street rows kept per answer (the largest BIR barangay has ~730). */
    private const ROW_CAP = 800;

    /** Sale taxes on the higher of the price and the zonal value, % (the listing page's and the cost answer's rates). */
    /**
     * What a zonal question asks for: the value (and the taxes of a sale, briefly), who pays what in a sale, the estate
     * tax on inherited land, the donor's tax on a gift, where a budget buys at the BIR value, or our listings priced
     * nearest the zonal value.
     */
    public const TASKS = ['value', 'sale_costs', 'estate', 'donation', 'budget', 'bargains'];

    /**
     * Tax questions with no "zonal" in them that are still about land passing on: estate and donor's tax, inherited
     * land, who pays in a sale, a title transfer. Routed here before the classifier (which files them under cost).
     */
    public const TAX_PATTERN = '/\b(?:estate|inheritance|donor\'?s|donation)\s+tax'
        .'|\b(?:inherit\w*|mana|minana|namana|panulondon|donat(?:e|ed|es|ing|ion))\b.{0,60}\b(?:tax(?:es)?|buwis|title|titulo|transfer)\b'
        .'|\b(?:tax(?:es)?|buwis|title|titulo|transfer)\b.{0,60}\b(?:inherit\w*|mana|minana|namana|panulondon|donat(?:e|ed|es|ing|ion))\b'
        .'|\bwho\s+(?:pays|will\s+pay|should\s+pay|shoulders)\b.{0,40}\b(?:tax(?:es)?|fees?|title|transfer|capital\s+gains|closing)'
        .'|\bsino\s+(?:ang\s+)?(?:magbabayad|mobayad|mubayad)\b.{0,40}\b(?:tax|buwis|titulo|title|transfer)'
        .'|\btransfer(?:ring)?\s+(?:of\s+)?(?:the\s+)?title\b|\btitle\s+transfer\b/iu';

    /** The classes a budget can be searched in, and their BIR codes (the partner API filters on one code at a time). */
    private const BUDGET_CODES = [
        'residential' => ['RR'],
        'commercial' => ['CR'],
        'residential condominium' => ['RC'],
        'commercial condominium' => ['CC'],
        'condominium' => ['RC', 'CC'],
        'industrial' => ['I'],
    ];

    /** How many of a city's barangays the bargain finder reads street by street (those with the most listings). */
    private const BARGAIN_BARANGAYS = 12;

    /** Under this share of the zonal value a price is one to check, not a bargain. */
    private const BARGAIN_FLOOR = 0.5;

    /** A listing name whose price is not the home's: rent-to-own, a cash-out, a down payment, a reservation, a monthly. */
    private const NOT_A_PRICE = '/\brent[\s-]*to[\s-]*own\b|\bassum(?:e|ing|ption)\b|\bpasalo\b|\bdown\s*payment\b|\bdp\b|\breservation\b|\bmonthly\b|\bequity\b/i';

    /** More records than this that fit are a table to tap, not a pick list. */
    private const MAX_CANDIDATES = 12;

    /** "Zonal value here / near me / where I am": the place is the person's own location. */
    public const HERE = '/\b(?:near me|around me|my (?:current )?location|where i am|where i\'m|here|dito|nandito|sa lugar ko|lugar namin|current location)\b/iu';

    /**
     * Our listings for sale compared with a zonal class: condos on their floor area, lots on their
     * lot area. Houses are left out — their price includes the house, the zonal value is the land's.
     */
    private const MARKET_KINDS = [
        ['key' => 'condo', 'label' => 'Condos', 'type' => 'Condominium', 'subtypes' => null, 'class' => 'residential condominium', 'area' => 'floor'],
        ['key' => 'residential_lot', 'label' => 'Residential lots', 'type' => 'Land', 'subtypes' => ['Residential Lot'], 'class' => 'residential', 'area' => 'lot'],
        ['key' => 'commercial_lot', 'label' => 'Commercial lots', 'type' => 'Land', 'subtypes' => ['Commercial Lot'], 'class' => 'commercial', 'area' => 'lot'],
    ];

    /** A kind needs this many listings for sale for its typical asking price to mean anything. */
    private const MARKET_MIN = 3;

    /** Words in a listing's project or address that never identify its street ("Tower", "Avenue"). */
    private const HINT_STOP = ['STREET', 'AVENUE', 'ROAD', 'DRIVE', 'BOULEVARD', 'HIGHWAY', 'LANE', 'EXTENSION', 'NATIONAL', 'SUBDIVISION', 'VILLAGE', 'HOMES', 'TOWER', 'TOWERS', 'CONDOMINIUM', 'CONDO', 'RESIDENCES', 'RESIDENCE', 'SUITES', 'PLACE', 'PHASE', 'BLOCK', 'UNIT', 'FLOOR', 'CITY', 'PROVINCE', 'BARANGAY', 'PHILIPPINES', 'NORTH', 'SOUTH', 'EAST', 'WEST', 'CENTRAL', 'POBLACION', 'PROPER', 'HOUSE', 'LAND', 'SALE', 'RENT', 'NEAR', 'ALONG', 'INSIDE', 'CORNER', 'BEHIND', 'FRONT', 'BESIDE', 'OTHER', 'LOTS', 'INTERIOR', 'RESIDENTIAL', 'COMMERCIAL', 'AGRICULTURAL'];

    /** The BIR's catch-all record for land on no listed street ("ALL OTHER LOTS", "ALL AGRICULTURAL LOTS", "INTERIOR LOTS"). */
    private const OTHERS = '/\bALL\s+OTHER\b|\bOTHER\s+LOTS?\b|\bALL\s+(?:[A-Z]+\s+)?LOTS?\b|\bINTERIOR\b/i';

    private Claude $claude;

    public function __construct(private readonly ZonalValueService $zonal, private readonly PriceCommandService $price, private readonly PriceGuideService $guide)
    {
        $this->claude = app(Claude::class);
    }

    public function replyStream(array $thread, $req): StreamedResponse
    {
        if (! $this->zonal->configured()) {
            AsaQuestionLog::outcome($req, 'no_data');

            return $this->empty("BIR zonal values aren't available right now. You can look them up on [zonalvalue.ph](https://zonalvalue.ph).", $req);
        }

        $asked = $this->extract($thread);
        $last = collect($thread)->where('role', 'user')->last();
        $said = mb_strtolower(is_array($last) ? (string) ($last['content'] ?? '') : '');
        // A street runs through several barangays: search it in one only when the question names that barangay.
        $asked['in_barangay'] = $asked['barangay'] !== '' && str_contains($said, mb_strtolower($asked['barangay']));
        $where = trim(implode(', ', array_filter([$asked['street'], $asked['barangay'], $asked['city'], $asked['province']])));

        // "Lahug vs Banilad vs Talamban": the places side by side.
        if (count($asked['places']) >= 2) {
            return $this->compareStream($asked['places'], $req);
        }
        // The "Use my location" tap sends the point; "zonal value here" asks for it.
        $point = self::pointOf($req);
        if ($point !== null || ($where === '' && preg_match(self::HERE, $said))) {
            return $this->locateStream($point, $asked, $req);
        }

        // Only a province ("zonal value in Bohol"): ask for the city, with a few to tap.
        if ($asked['city'] === '' && $asked['barangay'] === '' && $asked['street'] === '' && $asked['province'] !== '') {
            return $this->askCity($asked['province'], $req);
        }
        if ($where === '') {
            // "Who pays the taxes when I sell for ₱3M?" / "estate tax on a property worth ₱8M": on the value they give.
            if (in_array($asked['task'], ['sale_costs', 'estate', 'donation'], true)) {
                return $this->taxOnlyStream($asked, $req);
            }
            AsaQuestionLog::outcome($req, 'no_data');

            return $this->empty(match ($asked['task']) {
                'budget' => 'Which city should I search? For example **"Where in Cebu City is the zonal value under ₱20,000 per sqm?"** or **"Where in Davao City can I buy a 200 sqm lot for ₱3M at zonal value?"**',
                'bargains' => 'Which city should I look in? For example **"Which listings in Cebu City are priced nearest the zonal value?"**',
                default => 'Which place would you like the BIR zonal values for? Name a city, a barangay or a street — for example **"What is the zonal value in Lahug, Cebu City?"** or **"zonal value of Gorordo Avenue, Cebu City"**.',
            }, $req);
        }

        $found = $this->lookup($asked);
        if ($found['insight'] === null) {
            AsaQuestionLog::outcome($req, 'no_data', $found['where']);

            return $this->empty($found['text'], $req);
        }

        return $this->answer($found['insight'], $req);
    }

    /**
     * A place's answer, ASA's and the MCP server's zonal_value tool's alike: the city, barangay or
     * street insight (its panel data and text), or, when there is none, what to say instead and why
     * (`unknown`: the place is not in the BIR tables; `unavailable`: zonalvalue.ph did not answer).
     *
     * @param  array<string, mixed>  $asked  extract()'s fields, plus `in_barangay`
     * @return array{insight: ?array, text: string, where: string, reason: ?string}
     */
    public function lookup(array $asked): array
    {
        $where = trim(implode(', ', array_filter([$asked['street'], $asked['barangay'], $asked['city'], $asked['province']])));
        $place = $this->resolve($asked);
        if ($place === null) {
            return ['insight' => null, 'text' => "I couldn't find **{$where}** in the BIR zonal value tables. Check the spelling, or tell me the city or municipality it belongs to.", 'where' => $where, 'reason' => 'unknown'];
        }

        $city = $this->zonal->city($place['province'], $place['city']);
        if ($city === null) {
            $cityName = ZonalValueService::title($place['city']);

            return ['insight' => null, 'text' => sprintf("I couldn't get the BIR zonal values for **%s** just now. Try again in a minute, or see them on [zonalvalue.ph](%s).", $cityName, ZonalValueService::pageUrl($place['city'])), 'where' => $cityName, 'reason' => 'unavailable'];
        }
        // Where a budget buys, and our listings nearest the zonal value: the city, or the barangay named.
        if (in_array($asked['task'] ?? 'value', ['budget', 'bargains'], true)) {
            if ($place['barangay'] === null && $place['wanted'] !== '') {
                $named = array_values(array_filter(array_column($city['barangays'], 'name'), fn (string $n) => str_contains(ZonalValueService::norm($n), ZonalValueService::norm($place['wanted']))));
                $place['barangay'] = count($named) === 1 ? $named[0] : null;
            }

            return $asked['task'] === 'budget' ? $this->budgetInsight($place, $city, $asked) : $this->bargainsInsight($place, $city, $asked);
        }

        $note = null;
        // "Salcedo Village" when the BIR files a barangay as "BEL-AIR (SALCEDO VILLAGE)": that is the
        // barangay, not a street — when exactly one of the city's barangays carries the name.
        $named = $asked['street'] !== '' ? $asked['street'] : $place['wanted'];
        $streetQuery = self::streetQueries($named)[0] ?? '';
        $isRoad = (bool) preg_match('/\b(street|st|avenue|ave|road|rd|drive|dr|boulevard|blvd|highway|hwy|lane|extension|ext)\b\.?/i', $named);
        if ($streetQuery !== '' && ! $isRoad) {
            $named = array_values(array_filter(array_column($city['barangays'], 'name'), fn (string $n) => str_contains(ZonalValueService::norm($n), $streetQuery)));
            if ($place['barangay'] !== null && in_array($place['barangay'], $named, true)) {
                $asked['street'] = '';
            } elseif (count($named) === 1 && ($asked['street'] !== '' || $place['barangay'] === null)) {
                $place['barangay'] = $named[0];
                $asked['street'] = '';
            }
        }
        if ($asked['street'] !== '') {
            $insight = $this->streetInsight($place, $city, $asked);
            if ($insight !== null) {
                return self::found($insight);
            }
            $note = sprintf('The BIR tables have no street or building named **%s** in %s, so here is %s as a whole.', $asked['street'], ZonalValueService::title($place['barangay'] ?? $place['city']), ZonalValueService::title($place['barangay'] ?? $place['city']));
        }
        if ($place['barangay'] !== null) {
            $insight = $this->barangayInsight($place, $city, $asked, $note);
            if ($insight !== null) {
                return self::found($insight);
            }
        } elseif ($place['wanted'] !== '' && $note === null) {
            // A district or village the BIR files under its streets ("BGC", "Salcedo Village"): search for it.
            $insight = $this->streetInsight($place, $city, ['street' => $place['wanted']] + $asked);
            if ($insight !== null) {
                return self::found($insight);
            }
            $note = sprintf("The BIR tables don't list a barangay named **%s** in %s, so here is the whole city.", $place['wanted'], ZonalValueService::title($place['city']));
        }

        return self::found($this->cityInsight($city, $asked, $note));
    }

    /** @return array{insight: array, text: string, where: string, reason: null} */
    private static function found(array $insight): array
    {
        return ['insight' => $insight, 'text' => $insight['text'], 'where' => $insight['outcome_place'], 'reason' => null];
    }

    /** "What is the BIR zonal value of listing #123?" (a chip on a listing's answers): its own barangay, class, size and price. */
    public function replyStreamForListing(int $listingId, $req): StreamedResponse
    {
        if (! $this->zonal->configured()) {
            AsaQuestionLog::outcome($req, 'no_data');

            return $this->empty("BIR zonal values aren't available right now. You can look them up on [zonalvalue.ph](https://zonalvalue.ph).", $req);
        }
        $listing = $this->listingFacts($listingId);
        if ($listing === null) {
            AsaQuestionLog::outcome($req, 'no_data');

            return $this->empty("I can't find that listing any more — it may have been taken down. Ask me about its street or barangay instead, for example **\"zonal value in Lahug, Cebu City\"**.", $req);
        }
        $where = trim(implode(', ', array_filter([$listing['barangay'], $listing['city']])));
        $place = $listing['city'] !== '' ? $this->zonal->resolve($listing['province'], $listing['city'], $listing['barangay'] !== '' ? $listing['barangay'] : null) : null;
        if ($place === null) {
            AsaQuestionLog::outcome($req, 'no_data', $where);

            return $this->empty(sprintf("I couldn't find **%s** in the BIR zonal value tables, so I can't give this listing's zonal value. You can look it up on [zonalvalue.ph](https://zonalvalue.ph).", $where !== '' ? $where : 'its city'), $req);
        }
        $city = $this->zonal->city($place['province'], $place['city']);
        if ($city === null) {
            AsaQuestionLog::outcome($req, 'no_data', ZonalValueService::title($place['city']));

            return $this->empty(sprintf("I couldn't get the BIR zonal values for **%s** just now. Try again in a minute, or see them on [zonalvalue.ph](%s).", ZonalValueService::title($place['city']), ZonalValueService::pageUrl($place['city'])), $req);
        }
        $asked = ['province' => '', 'city' => '', 'barangay' => '', 'street' => '', 'land_class' => $listing['class'], 'show_all' => false, 'area_sqm' => $listing['area'] ?? 0.0, 'price' => $listing['price'] ?? 0.0, 'places' => [], 'vs_market' => false, 'in_barangay' => true];
        if ($place['barangay'] !== null) {
            $insight = $this->barangayInsight($place, $city, $asked, null, $listing);
            if ($insight !== null) {
                return $this->answer($insight, $req);
            }
        }
        $note = sprintf("The BIR tables don't list this listing's barangay%s, so here is %s as a whole.", $listing['barangay'] !== '' ? " ({$listing['barangay']})" : '', ZonalValueService::title($place['city']));

        return $this->answer($this->cityInsight($city, $asked, $note), $req);
    }

    /**
     * A listing's zonal value for its own page (GET /zonal/listing/{id}): the summary of the place
     * it is in (the block's headline and the FAQ, the map pin's barangay first), and the estimate
     * ASA's listing answer uses — its land class and area, the record its building or street
     * matches, the class's street rates to pick from, and the BIR's "all other lots" rate that
     * applies to a lot on no listed street. Null when the listing isn't public or the place is
     * unknown; `estimate` null when the barangay has no rate of the listing's class.
     *
     * @return array{zonal: array, estimate: ?array}|null
     */
    public function listingZonal(int $listingId): ?array
    {
        $listing = $this->listingFacts($listingId);
        if ($listing === null || $listing['city'] === '') {
            return null;
        }
        $summary = $this->zonal->summary($listing['province'], $listing['city'], $listing['barangay'] !== '' ? $listing['barangay'] : null);
        if ($summary === null) {
            return null;
        }
        if (($summary['barangay'] ?? null) === null) {
            return ['zonal' => $summary, 'estimate' => null];
        }
        $rows = $this->zonal->streets($summary['province'], $summary['city'], $summary['barangay'], null, self::ROW_CAP)['rows'] ?? [];
        $estimate = self::placed(self::estimate(self::listingMatches($rows, $listing), $rows, $listing['class'], $listing['area'], $listing['price'], $listing), $summary);
        if ($estimate === null) {
            return ['zonal' => $summary, 'estimate' => null];
        }
        $fits = array_values(array_filter($rows, fn (array $r) => self::rowIs($r, $listing['class'])));
        usort($fits, fn (array $a, array $b) => $b['value'] <=> $a['value']);
        $others = array_values(array_filter($fits, fn (array $r) => (bool) preg_match(self::OTHERS, (string) $r['street'])));

        return ['zonal' => $summary, 'estimate' => $estimate + [
            'streets' => self::compact($fits, false),
            'others' => $others !== [] ? self::compact([end($others)], false)[0] : null,
        ]];
    }

    /**
     * Our extraction as BIR names: the province, the city, and the barangay when the tables have
     * it — plus `wanted`, the district the person named ("" for none), so one the tables file
     * under its streets ("BGC") can still be searched for.
     *
     * @return array{province: string, city: string, barangay: ?string, wanted: string}|null
     */
    private function resolve(array $asked): ?array
    {
        $place = $asked['city'] !== '' ? $this->zonal->resolve($asked['province'], $asked['city'], $asked['barangay'] ?: null) : null;
        if ($place !== null) {
            return $place + ['wanted' => $asked['barangay']];
        }
        // A barangay without its city, or a district said where the city goes ("zonal value in Lahug",
        // "in Bonifacio Global City"): our own places know which city it is in.
        $ours = $this->price->resolvePlace(['city' => $asked['city'], 'barangay' => $asked['barangay']]);
        if ($ours !== null && ($ours['city'] ?? '') !== '') {
            $wanted = $asked['barangay'] !== '' ? $asked['barangay'] : (string) ($ours['barangay'] ?? '');
            $place = $this->zonal->resolve((string) ($ours['province'] ?? ''), (string) $ours['city'], $wanted !== '' ? $wanted : null);
            if ($place !== null && $place['barangay'] === null && $asked['barangay'] === '' && $asked['city'] !== '' && ! self::sameName($asked['city'], $place['city'])) {
                $wanted = $asked['city'];
            }

            return $place === null ? null : $place + ['wanted' => $wanted];
        }
        // A building or subdivision named with no city ("Avida Towers Riala"): the partner API needs a province, and
        // our own developments know where theirs are.
        if (($asked['street'] ?? '') !== '' && $asked['city'] === '') {
            $at = $this->projectPlace($asked['street'], $asked['province']);
            $place = $at !== null ? $this->zonal->resolve($at['province'], $at['city'], $at['barangay'] !== '' ? $at['barangay'] : null) : null;
            if ($place !== null) {
                return $place + ['wanted' => '', 'via_project' => $at['name']];
            }
        }

        return null;
    }

    /** Words in a building's name that say nothing about which one ("the Mivesa condo"). */
    private const PROJECT_STOP = ['the', 'of', 'at', 'in', 'condo', 'condominium', 'building', 'bldg', 'subdivision', 'subd', 'project', 'development', 'unit', 'units', 'zonal', 'value'];

    /**
     * Where one of our developments is, found by its name's words (all of them, as typed): its province, city and
     * barangay. Null when none fits, or when those that fit are in more than one city (then the person is asked).
     *
     * @return array{name: string, province: string, city: string, barangay: string}|null
     */
    private function projectPlace(string $name, string $province = ''): ?array
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [], fn (string $w) => mb_strlen($w) >= 3 && ! in_array($w, self::PROJECT_STOP, true)));
        if ($words === []) {
            return null;
        }
        try {
            $q = DB::table('projects')
                ->join('cities', 'cities.id', '=', 'projects.city_id')
                ->leftJoin('provinces', 'provinces.id', '=', 'cities.province_id')
                ->leftJoin('barangays', 'barangays.id', '=', 'projects.brgy_id')
                ->whereNull('projects.deleted_at');
            foreach (array_slice($words, 0, 5) as $w) {
                $q->where('projects.name', 'like', '%'.addcslashes($w, '%_\\').'%');
            }
            if ($province !== '') {
                $q->where('provinces.name', 'like', '%'.addcslashes($province, '%_\\').'%');
            }
            $rows = $q->limit(20)->get(['projects.name', 'cities.name as city', 'provinces.name as province', 'barangays.name as barangay']);
        } catch (\Throwable) {
            return null;
        }
        $cities = $rows->map(fn (object $r) => $r->province.'|'.$r->city)->unique();
        if ($rows->isEmpty() || $cities->count() > 1) {
            return null;
        }
        $r = $rows->first();

        return ['name' => (string) $r->name, 'province' => (string) $r->province, 'city' => (string) $r->city, 'barangay' => (string) ($r->barangay ?? '')];
    }

    /**
     * A point's place, for the MCP server's zonal_value (a pin, or a Google Maps link's coordinates): Google's address
     * when the server has a key for it, else the barangay most of our nearest listing pins are in.
     *
     * @return array{province: string, city: string, barangay: string, street: ?string, how: 'map'|'listings'}|null
     */
    public function placeAtPoint(float $lat, float $lng): ?array
    {
        return $this->placeAt($lat, $lng);
    }

    /** A live listing's id from its address on the website (its slug), for "zonal value of this listing" by link. */
    public function listingIdBySlug(string $slug): ?int
    {
        $id = DB::table('listings')->where('slug', $slug)->whereNull('deleted_at')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** "Taguig" and "TAGUIG CITY" are the same name; "Bonifacio Global City" and "TAGUIG CITY" are not. */
    private static function sameName(string $a, string $b): bool
    {
        $bare = fn (string $s) => trim(preg_replace('/\b(CITY OF|CITY|MUNICIPALITY OF|MUNICIPALITY)\b/', ' ', ZonalValueService::norm($s)) ?? '');

        return $bare($a) === $bare($b);
    }

    /** @return array<string, mixed> */
    private function cityInsight(array $city, array $asked, ?string $note): array
    {
        $cityName = ZonalValueService::title($city['city']);
        $stats = $city['stats'] ?? ZonalValueService::statsOf(array_column($city['barangays'], 'median'));
        $barangays = array_map(fn (array $b) => [
            'name' => $b['name'],
            'count' => $b['count'],
            'min' => $b['min'],
            'median' => $b['median'],
            'max' => $b['max'],
        ], $city['barangays']);

        $lines = [];
        if ($note !== null) {
            $lines[] = $note;
            $lines[] = '';
        }
        if ($stats !== null) {
            $lines[] = sprintf(
                'BIR zonal values in **%s** run **%s – %s per sqm**, with a median of **%s**, across %s street records in %d barangays.',
                $cityName,
                self::peso($stats['min']),
                self::peso($stats['max']),
                self::peso($stats['median']),
                number_format($city['count']),
                count($barangays),
            );
        }
        if (count($barangays) >= 4) {
            $top = array_map(fn (array $b) => sprintf('%s (%s)', ZonalValueService::title($b['name']), self::peso($b['median'])), array_slice($barangays, 0, 3));
            $low = array_map(fn (array $b) => sprintf('%s (%s)', ZonalValueService::title($b['name']), self::peso($b['median'])), array_slice(array_reverse($barangays), 0, 2));
            $lines[] = sprintf('Highest typical values: %s. Lowest: %s.', implode(', ', $top), implode(', ', $low));
        }
        $market = [];
        if ($asked['vs_market'] ?? false) {
            $market = $this->marketByBarangay($city);
            if ($market === []) {
                $lines[] = sprintf("We don't have enough listings for sale in %s yet to set asking prices against the zonal values (it takes %d condos or lots of a kind in a barangay).", $cityName, self::MARKET_MIN);
            } else {
                $lines[] = 'What our listings for sale ask per sqm against the zonal value, where we have the most:';
                foreach ($market as $m) {
                    $lines[] = sprintf('- **%s**: %s.', ZonalValueService::title($m['barangay']), self::marketParts($m['items']));
                }
            }
        }
        $lines[] = 'Every barangay is in the table below — tap one to see all of its streets.';
        if (($asked['area_sqm'] ?? 0) > 0) {
            $lines[] = sprintf('Tell me the barangay or the street and I will work out the zonal value of your %s sqm there.', self::sqm((float) $asked['area_sqm']));
        }

        $first = $barangays[0]['name'] ?? null;
        $followUps = array_values(array_filter([
            $first !== null ? ['label' => 'All streets in '.ZonalValueService::title($first), 'prompt' => sprintf('Show all zonal values in %s, %s', ZonalValueService::title($first), $cityName)] : null,
            ($asked['vs_market'] ?? false) ? null : ['label' => 'Zonal vs asking prices', 'prompt' => "How do zonal values compare with asking prices in {$cityName}?"],
            ['label' => "What homes ask in {$cityName}", 'prompt' => "How much are houses and condos for sale in {$cityName}?"],
            ['label' => "Properties in {$cityName}", 'prompt' => "Show me properties for sale in {$cityName}"],
            ['label' => "About {$cityName}", 'prompt' => "Tell me about {$cityName} as an area"],
        ]));

        return $this->panel('city', $city, null, $stats, [
            'barangays' => $barangays,
            'barangay_count' => count($barangays),
            'market_barangays' => $market !== [] ? array_map(fn (array $m) => ['barangay' => $m['barangay'], 'items' => $m['items']], $market) : null,
        ], implode("\n", $lines), $followUps, $asked, $note);
    }

    /** @return array<string, mixed>|null */
    private function barangayInsight(array $place, array $city, array $asked, ?string $note, ?array $listing = null): ?array
    {
        $streets = $this->zonal->streets($place['province'], $place['city'], $place['barangay'], null, self::ROW_CAP);
        $entry = null;
        foreach ($city['barangays'] as $b) {
            if ($b['name'] === $place['barangay']) {
                $entry = $b;
                break;
            }
        }
        $rows = $streets['rows'] ?? [];
        if ($rows === [] && $entry === null) {
            return null;
        }
        $stats = $entry !== null ? array_intersect_key($entry, array_flip(['count', 'min', 'max', 'median'])) : ZonalValueService::statsOf(array_column($rows, 'value'));
        $classes = self::classes($rows);
        $label = sprintf('%s, %s', ZonalValueService::title($place['barangay']), ZonalValueService::title($place['city']));
        $total = $streets['total'] ?? count($rows);
        // A listing's own street or building, when its project or address names one the tables have.
        $matched = $listing !== null ? self::listingMatches($rows, $listing) : [];
        $estimate = self::placed(self::estimateFor($matched, $rows, $asked, $listing), $city);

        $lines = [];
        if ($note !== null) {
            $lines[] = $note;
            $lines[] = '';
        }
        if ($listing !== null) {
            $lines[] = self::listingIntro($listing, $label);
        }
        $lines = array_merge($lines, $estimate !== null && $estimate['class_label'] !== null
            ? [...self::estimateLines($estimate, self::recordLabel($estimate, $label)), '']
            : $this->classFocus($classes, $asked['land_class'], $label));
        if ($stats !== null) {
            $lines[] = sprintf(
                'BIR zonal values in **%s** run **%s – %s per sqm**, with a median of **%s**, across %s street records.',
                $label,
                self::peso($stats['min']),
                self::peso($stats['max']),
                self::peso($stats['median']),
                number_format($stats['count']),
            );
        }
        if (count($classes) > 1) {
            $parts = array_map(fn (array $c) => sprintf('%s **%s**', mb_strtolower($c['label']), self::peso($c['median'])), array_slice($classes, 0, 4));
            $lines[] = 'Typical value by land class: '.implode(' · ', $parts).'.';
        }
        $market = $this->market($place, $rows);
        if ($market !== []) {
            $lines[] = sprintf('What our listings for sale in **%s** ask per sqm, against the zonal value: %s.', ZonalValueService::title($place['barangay']), self::marketParts($market));
        } elseif ($asked['vs_market'] ?? false) {
            $lines[] = sprintf("We don't have enough listings for sale in %s yet to set asking prices against the zonal value (it takes %d condos or lots of a kind).", ZonalValueService::title($place['barangay']), self::MARKET_MIN);
        }
        if ($rows !== []) {
            $lines[] = count($rows) < $total
                ? sprintf('The %s highest of its %s street records are in the table below — search it or filter by class.', number_format(count($rows)), number_format($total))
                : sprintf('All %s street records are in the table below — search it or filter by class.', number_format(count($rows)));
        }

        $brgy = ZonalValueService::title($place['barangay']);
        $cityName = ZonalValueService::title($place['city']);
        $followUps = $listing !== null ? array_values(array_filter([
            ['label' => 'Is it a good deal?', 'prompt' => "Is this a good deal? listing #{$listing['id']}"],
            $listing['rental'] ? null : ['label' => 'Total cost to buy', 'prompt' => "What will it really cost to buy listing #{$listing['id']}?"],
            ['label' => "All streets in {$brgy}", 'prompt' => "Show all zonal values in {$brgy}, {$cityName}"],
            ['label' => "Zonal values across {$cityName}", 'prompt' => "What is the zonal value in {$cityName}?"],
        ])) : [
            ['label' => "Zonal values across {$cityName}", 'prompt' => "What is the zonal value in {$cityName}?"],
            ['label' => "What is my property in {$brgy} worth?", 'prompt' => "What is my house and lot in {$brgy}, {$cityName} worth?"],
            ['label' => "Properties in {$brgy}", 'prompt' => "Show me properties for sale in {$brgy}, {$cityName}"],
            ['label' => "What homes ask in {$brgy}", 'prompt' => "How much are houses and condos for sale in {$brgy}, {$cityName}?"],
        ];

        if ($listing === null) {
            $followUps = array_slice([...self::taxChips($estimate, $label), ...$followUps], 0, 5);
        }

        return $this->panel('barangay', $city, $place['barangay'], $stats, [
            'classes' => $classes,
            'rows' => self::compact($rows, false),
            'rows_total' => $total,
            'estimate' => $estimate,
            'market' => $market !== [] ? $market : null,
        ], implode("\n", $lines), $followUps, $asked, $note);
    }

    /** @return array<string, mixed>|null */
    private function streetInsight(array $place, array $city, array $asked): ?array
    {
        $street = $asked['street'];
        $result = null;
        $inBarangay = $place['barangay'] !== null && ($asked['in_barangay'] ?? false);
        foreach (self::streetQueries($street) as $q) {
            $result = $this->zonal->streets($place['province'], $place['city'], $inBarangay ? $place['barangay'] : null, $q, self::ROW_CAP);
            if ($result !== null && $result['rows'] !== []) {
                break;
            }
            // In the named barangay first; the street may sit in a neighbouring one.
            if ($inBarangay) {
                $result = $this->zonal->streets($place['province'], $place['city'], null, $q, self::ROW_CAP);
                if ($result !== null && $result['rows'] !== []) {
                    break;
                }
            }
        }
        if ($result === null || $result['rows'] === []) {
            return null;
        }
        // "Gorordo Avenue" is the rows on GORORDO AVE, not Salinas Drive's "junction Gorordo" stretch.
        [$rows, $near] = self::onStreet($result['rows'], $street);
        $count = $near === [] ? $result['total'] : count($rows);
        $stats = ZonalValueService::statsOf(array_column($rows, 'value'));
        $classes = self::classes($rows);
        $cityName = ZonalValueService::title($place['city']);
        $streetLabel = ZonalValueService::title($street);
        $byBarangay = array_count_values(array_column($rows, 'barangay'));
        arsort($byBarangay);
        $mainBrgys = array_map(fn ($b) => ZonalValueService::title((string) $b), array_slice(array_keys($byBarangay), 0, 3));

        $estimate = self::placed(self::estimateFor($rows, $rows, $asked, null), $city);
        $lines = $estimate !== null && $estimate['class_label'] !== null
            ? [...self::estimateLines($estimate, self::recordLabel($estimate, $streetLabel)), '']
            : $this->classFocus($classes, $asked['land_class'], "{$streetLabel}, {$cityName}");
        $lines[] = sprintf(
            'The BIR tables have **%s record%s** for **%s** in %s, at **%s per sqm**%s%s.',
            number_format($count),
            $count === 1 ? '' : 's',
            $streetLabel,
            $cityName,
            self::range($stats['min'], $stats['max']),
            $stats['count'] > 1 ? sprintf(' (median **%s**)', self::peso($stats['median'])) : '',
            $mainBrgys !== [] ? ', in '.implode(', ', $mainBrgys) : '',
        );
        if ($near !== []) {
            $names = array_slice(array_values(array_unique(array_map(fn (array $r) => ZonalValueService::title($r['street']), $near))), 0, 3);
            $lines[] = sprintf('%s more record%s on nearby streets name it as a landmark (%s).', number_format(count($near)), count($near) === 1 ? '' : 's', implode(', ', $names));
        }
        if (count($classes) > 1) {
            $parts = array_map(fn (array $c) => sprintf('%s **%s**', mb_strtolower($c['label']), self::peso($c['median'])), array_slice($classes, 0, 4));
            $lines[] = 'Typical value by land class: '.implode(' · ', $parts).'.';
        }
        $lines[] = $estimate !== null ? 'Every match is in the table below — tap one to work out a size.' : 'Every match is in the table below.';

        $brgy = $mainBrgys[0] ?? null;
        $followUps = array_values(array_filter([
            $brgy !== null ? ['label' => "All streets in {$brgy}", 'prompt' => "Show all zonal values in {$brgy}, {$cityName}"] : null,
            ['label' => "Zonal values across {$cityName}", 'prompt' => "What is the zonal value in {$cityName}?"],
            $brgy !== null ? ['label' => "Properties in {$brgy}", 'prompt' => "Show me properties for sale in {$brgy}, {$cityName}"] : null,
        ]));

        $followUps = array_slice([...self::taxChips($estimate, "{$streetLabel}, {$cityName}"), ...$followUps], 0, 5);
        $panel = $this->panel('street', $city, $place['barangay'], $stats, [
            'classes' => $classes,
            'rows' => [...self::compact($rows, true), ...self::compact($near, true, true)],
            'rows_total' => $count + count($near),
            'street_query' => $streetLabel,
            'estimate' => $estimate,
        ], implode("\n", $lines), $followUps, $asked, null);
        $panel['data']['label'] = "{$streetLabel}, {$cityName}";

        return $panel;
    }

    /**
     * The panel data and the text, together.
     *
     * @return array{data: array<string, mixed>, text: string, follow_ups: array, outcome_place: string}
     */
    private function panel(string $scope, array $city, ?string $barangay, ?array $stats, array $extra, string $text, array $followUps, array $asked, ?string $note): array
    {
        $cityName = ZonalValueService::title($city['city']);
        $label = $barangay !== null ? ZonalValueService::title($barangay).", {$cityName}" : $cityName;
        $province = ZonalValueService::title($city['province']);

        $text .= "\n\n_Source: zonalvalue.ph. BIR zonal values are for tax purposes and may differ from market prices._";

        return [
            'data' => [
                'scope' => $scope,
                'label' => $label,
                'place' => ['province' => $city['province'], 'city' => $city['city'], 'barangay' => $barangay],
                'province_label' => $province === $cityName ? null : $province,
                'stats' => $stats,
                'class_focus' => $asked['land_class'] !== '' ? $asked['land_class'] : null,
                'show_all' => (bool) $asked['show_all'],
                'note' => $note,
                'source' => ZonalValueService::SOURCE,
                'source_url' => ZonalValueService::pageUrl($city['city'], $scope === 'barangay' ? $barangay : null),
                'disclaimer' => ZonalValueService::DISCLAIMER,
            ] + $extra,
            'text' => $text,
            'follow_ups' => $followUps,
            'outcome_place' => $label,
        ];
    }

    private function answer(array $insight, $req): StreamedResponse
    {
        AsaQuestionLog::outcome($req, 'answered', $insight['outcome_place']);

        return $this->streamInsight('zonal', 'zonal', $insight['data'], $insight['text'], $insight['follow_ups'], $req);
    }

    private function empty(string $text, $req): StreamedResponse
    {
        return $this->streamInsight('zonal', 'zonal', ['empty' => true], $text, [], $req);
    }

    private function askCity(string $province, $req): StreamedResponse
    {
        $found = $this->provinceCities($province);
        if ($found === null) {
            AsaQuestionLog::outcome($req, 'no_data', $province);

            return $this->empty("I couldn't find **{$province}** in the BIR zonal value tables. Which city or municipality do you mean?", $req);
        }
        $provinceName = $found['province'];
        $cities = $found['cities'];
        $names = array_slice($cities, 0, 4);
        AsaQuestionLog::outcome($req, 'no_data', $provinceName);

        // Not "empty": the page draws the cities as chips to tap (an empty panel shows nothing).
        return $this->streamInsight('zonal', 'zonal', ['scope' => 'choose', 'label' => $provinceName], sprintf(
            'Zonal values are set per city and barangay. Which city or municipality in **%s**? The BIR tables cover %d there, for example %s.',
            $provinceName,
            count($cities),
            implode(', ', $names),
        ), array_map(fn (string $n) => ['label' => "Zonal values in {$n}", 'prompt' => "What is the zonal value in {$n}, {$provinceName}?"], $names), $req);
    }

    /**
     * A province's cities and municipalities in the BIR tables, cities first (they hold most of the
     * records), then municipalities, alphabetically. Null when the tables have no such province.
     *
     * @return array{province: string, cities: list<string>}|null
     */
    public function provinceCities(string $province): ?array
    {
        $bir = $this->zonal->resolveProvince($province);
        $cities = $bir !== null ? $this->zonal->citiesOf($bir) : [];
        if ($cities === []) {
            return null;
        }
        usort($cities, fn (string $a, string $b) => [! str_contains($a, 'CITY'), $a] <=> [! str_contains($b, 'CITY'), $b]);

        return ['province' => ZonalValueService::title($bir), 'cities' => array_map(fn (string $c) => ZonalValueService::title(rtrim($c, '*')), $cities)];
    }

    /**
     * A sentence on the class they asked about ("residential", "condominium"…), first, when the tables have it.
     *
     * @return list<string>
     */
    private function classFocus(array $classes, string $asked, string $label): array
    {
        if ($asked === '') {
            return [];
        }
        $hits = array_values(array_filter($classes, fn (array $c) => self::classMatches($c, $asked)));
        if ($hits === []) {
            return [sprintf('The BIR tables list no %s land in **%s**; here are the classes it does have.', $asked, $label), ''];
        }
        $out = [];
        foreach ($hits as $c) {
            $out[] = sprintf(
                '**%s** in **%s**: **%s per sqm** (median **%s**, %d record%s).',
                $c['label'],
                $label,
                self::range($c['min'], $c['max']),
                self::peso($c['median']),
                $c['count'],
                $c['count'] === 1 ? '' : 's',
            );
        }
        $out[] = '';

        return $out;
    }

    private static function classMatches(array $class, string $asked): bool
    {
        return match ($asked) {
            'condominium' => str_contains($class['label'], 'condominium'),
            'residential condominium', 'commercial condominium' => mb_strtolower($class['label']) === $asked,
            default => $class['group'] === $asked,
        };
    }

    /**
     * The land classes present, each with its range: most records first.
     *
     * @return list<array{label: string, group: string, codes: list<string>, count: int, min: float, max: float, median: float}>
     */
    private static function classes(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            $c = ZonalValueService::classOf($r['code']);
            $by[$c['label']] ??= ['label' => $c['label'], 'group' => $c['group'], 'codes' => [], 'values' => []];
            $by[$c['label']]['values'][] = $r['value'];
            if ($r['code'] !== '' && ! in_array($r['code'], $by[$c['label']]['codes'], true)) {
                $by[$c['label']]['codes'][] = $r['code'];
            }
        }
        $out = [];
        foreach ($by as $c) {
            $stats = ZonalValueService::statsOf($c['values']);
            if ($stats !== null) {
                $out[] = ['label' => $c['label'], 'group' => $c['group'], 'codes' => $c['codes']] + $stats;
            }
        }
        usort($out, fn (array $a, array $b) => $b['count'] <=> $a['count'] ?: $b['median'] <=> $a['median']);

        return $out;
    }

    /** Rows as the panel needs them (short keys; the barangay only when a search spans several; n = a landmark match only). */
    private static function compact(array $rows, bool $withBarangay, bool $near = false): array
    {
        return array_map(fn (array $r) => array_filter([
            'b' => $withBarangay ? $r['barangay'] : null,
            's' => $r['street'],
            'v' => $r['vicinity'],
            'c' => $r['code'],
            'p' => $r['value'],
            'n' => $near ? 1 : null,
        ], fn ($v) => $v !== null), $rows);
    }

    /**
     * What to search the street column for: the name without "Street" / "Ave." and the like, then
     * its longest word ("A.S. Fortuna Street" → "FORTUNA"), since the BIR spells streets every way.
     *
     * @return list<string>
     */
    public static function streetQueries(string $street): array
    {
        $generic = ['STREET', 'ST', 'AVENUE', 'AVE', 'ROAD', 'RD', 'DRIVE', 'DR', 'BOULEVARD', 'BLVD', 'HIGHWAY', 'HWY', 'EXTENSION', 'EXT', 'LANE', 'LN', 'NATIONAL', 'SUBDIVISION', 'SUBD', 'VILLAGE', 'VILL', 'HOMES', 'TOWER', 'TOWERS', 'CONDOMINIUM', 'CONDO', 'THE', 'OF'];
        $words = preg_split('/[^A-Z0-9Ñ]+/u', mb_strtoupper(trim($street))) ?: [];
        $words = array_values(array_filter($words, fn (string $w) => $w !== '' && ! in_array($w, $generic, true) && mb_strlen($w) > 1));
        if ($words === []) {
            return [];
        }
        $queries = [implode(' ', $words)];
        if (count($words) > 1) {
            usort($words, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
            $queries[] = $words[0];
        }

        return array_values(array_unique($queries));
    }

    /**
     * @return array{province: string, city: string, barangay: string, street: string, land_class: string, show_all: bool, area_sqm: float, price: float, places: list<array{province: string, city: string, barangay: string}>, vs_market: bool}
     */
    public function extract(array $thread): array
    {
        $empty = ['province' => '', 'city' => '', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false, 'area_sqm' => 0.0, 'price' => 0.0, 'places' => [], 'vs_market' => false, 'task' => 'value', 'budget' => 0.0, 'max_per_sqm' => 0.0, 'conjugal' => false, 'family_home' => false];
        try {
            $response = $this->claude->function('', array_merge([[
                'role' => 'system',
                'content' => <<<'SYSTEM'
                You extract the PLACE in a question about BIR zonal values in the Philippines, for Filipino Homes.
                Use the MOST RECENT user message; earlier messages only when it refers back ("there", "that barangay", "show all of them").
                Return the province, the city or municipality, and the barangay when named. Fill the city and province when you know them from a barangay or a landmark.
                NEVER drop a place they name below the city: a district, barangay, village or business park goes in barangay (as the barangay it is in when you know it), a street, road, subdivision or building goes in street.
                Examples: "Lahug" → barangay "Lahug", city "Cebu City", province "Cebu". "BGC" / "Bonifacio Global City" → barangay "Fort Bonifacio", city "Taguig City", province "Metro Manila". "IT Park" → barangay "Apas", street "IT Park", city "Cebu City". "Mactan" → barangay "Mactan", city "Lapu-Lapu City". "Salcedo Village" → barangay "Bel-Air", city "Makati City". "Ortigas Center" → street "Ortigas", city "Pasig City".
                street: a street, road, avenue, subdivision, village or building they name ("Gorordo Avenue", "Maria Luisa", "Nivel Hills"), else "".
                land_class: when they ask about one kind of property only — "residential condominium" (a residential condo / condo unit), "commercial condominium" (an office or commercial condo unit), "condominium" (condos of either kind), "residential" (a house, lot or residential land), "commercial", "agricultural", "industrial", "parking" (a parking slot); else "".
                show_all: true when they ask to see / list / show ALL or every zonal value, street or record of a place.
                A lot, a house or a house and lot is land_class "residential" unless they say commercial, agricultural or industrial; a condo unit is "residential condominium".
                area_sqm: the size of THEIR lot or unit when they give one ("my 300 sqm lot" → 300, "a 45 square meter condo" → 45, "1 hectare" → 10000), else 0.
                price: a selling or asking price they give ("selling for ₱5M" → 5000000, "2.5 million" → 2500000), else 0.
                places: ONLY when they compare two or more places ("Lahug vs Banilad", "compare the zonal values of Makati and BGC", "which is higher, Mandaue or Lapu-Lapu?"): every place in the order named, each with its province, city and barangay filled as above; else []. Also fill province / city / barangay with the first one.
                vs_market: true when they ask how zonal values compare with market, asking, selling or listing prices.
                task: what they want. "value": the zonal value itself (the default). "sale_costs": who pays what, the taxes and fees of selling or buying, the closing costs or a title transfer in a sale. "estate": estate or inheritance tax, inherited land (mana, minana), settling an estate or putting a title in the heirs' names. "donation": donor's or donation tax, giving or donating land to someone. "budget": where they can afford, which barangays or streets fit a budget or a price per sqm at BIR value. "bargains": which of our listings are priced closest to, or below, the zonal value.
                budget: their total budget in pesos for task "budget" ("5M" → 5000000), else 0. A budget never goes in price.
                max_per_sqm: a ceiling per sqm they give ("under ₱10,000 per sqm" → 10000), else 0.
                For "estate" and "donation", a value they give for the property ("worth 8M") goes in price.
                conjugal: true when the land was owned with a husband or wife who is alive (married, conjugal or community property). family_home: true when it was the family home of the person who died.
                Leave what is not said empty. Never output zonal values.
                SYSTEM,
            ]], $thread), [
                'name' => 'extract_zonal_place',
                'description' => 'The place a zonal-value question is about.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'province' => ['type' => 'string', 'description' => 'Province (Metro Manila for NCR cities). "" if unknown.'],
                        'city' => ['type' => 'string', 'description' => 'City or municipality. "" if none.'],
                        'barangay' => ['type' => 'string', 'description' => 'Barangay / district inside the city. "" if none.'],
                        'street' => ['type' => 'string', 'description' => 'Street, road, subdivision, village or building named. "" if none.'],
                        'land_class' => ['type' => 'string', 'enum' => self::LAND_CLASSES],
                        'show_all' => ['type' => 'boolean', 'description' => 'They want every value / street listed.'],
                        'area_sqm' => ['type' => 'number', 'description' => 'Their lot or floor area in square meters; 0 if none.'],
                        'price' => ['type' => 'number', 'description' => 'A selling price they give, in pesos; 0 if none.'],
                        'places' => [
                            'type' => 'array',
                            'description' => 'Two or more places they compare, in order; [] otherwise.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'province' => ['type' => 'string'],
                                    'city' => ['type' => 'string'],
                                    'barangay' => ['type' => 'string'],
                                ],
                                'required' => ['province', 'city', 'barangay'],
                            ],
                        ],
                        'vs_market' => ['type' => 'boolean', 'description' => 'They compare zonal values with market / asking prices.'],
                        'task' => ['type' => 'string', 'enum' => self::TASKS, 'description' => 'What they want; "value" when unsure.'],
                        'budget' => ['type' => 'number', 'description' => 'Their total budget in pesos for task "budget"; 0 if none.'],
                        'max_per_sqm' => ['type' => 'number', 'description' => 'A ceiling in pesos per sqm; 0 if none.'],
                        'conjugal' => ['type' => 'boolean', 'description' => 'Owned with a living spouse (conjugal / community property).'],
                        'family_home' => ['type' => 'boolean', 'description' => 'It was the family home of the person who died.'],
                    ],
                    'required' => ['province', 'city', 'barangay', 'street', 'land_class', 'show_all', 'area_sqm', 'price', 'places', 'vs_market', 'task', 'budget', 'max_per_sqm', 'conjugal', 'family_home'],
                ],
            ]);
            $args = $response->data ?? [];
            $class = (string) ($args['land_class'] ?? '');

            return [
                'province' => trim((string) ($args['province'] ?? '')),
                'city' => trim((string) ($args['city'] ?? '')),
                'barangay' => trim((string) ($args['barangay'] ?? '')),
                'street' => trim((string) ($args['street'] ?? '')),
                'land_class' => in_array($class, self::LAND_CLASSES, true) ? $class : '',
                'show_all' => (bool) ($args['show_all'] ?? false),
                'area_sqm' => is_numeric($args['area_sqm'] ?? null) && $args['area_sqm'] > 0 && $args['area_sqm'] < 10_000_000 ? (float) $args['area_sqm'] : 0.0,
                'price' => is_numeric($args['price'] ?? null) && $args['price'] >= 10_000 ? (float) $args['price'] : 0.0,
                'places' => array_values(array_filter(array_map(
                    fn ($p) => is_array($p) ? ['province' => trim((string) ($p['province'] ?? '')), 'city' => trim((string) ($p['city'] ?? '')), 'barangay' => trim((string) ($p['barangay'] ?? ''))] : null,
                    is_array($args['places'] ?? null) ? $args['places'] : [],
                ), fn ($p) => $p !== null && ($p['city'] !== '' || $p['barangay'] !== ''))),
                'vs_market' => (bool) ($args['vs_market'] ?? false),
                'task' => in_array($args['task'] ?? null, self::TASKS, true) ? (string) $args['task'] : 'value',
                'budget' => is_numeric($args['budget'] ?? null) && $args['budget'] >= 10_000 ? (float) $args['budget'] : 0.0,
                'max_per_sqm' => is_numeric($args['max_per_sqm'] ?? null) && $args['max_per_sqm'] > 0 ? (float) $args['max_per_sqm'] : 0.0,
                'conjugal' => (bool) ($args['conjugal'] ?? false),
                'family_home' => (bool) ($args['family_home'] ?? false),
            ];
        } catch (\Throwable) {
            return $empty;
        }
    }

    /**
     * The street's own records ("GORORDO AVE"), apart from those that only name it as a landmark
     * (Salinas Drive, "junction Gorordo"). When none carry it in the street column, all are its own.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private static function onStreet(array $rows, string $street): array
    {
        $words = array_filter(explode(' ', self::streetQueries($street)[0] ?? ''));
        if ($words === []) {
            return [$rows, []];
        }
        $on = [];
        $near = [];
        foreach ($rows as $r) {
            $name = ' '.ZonalValueService::norm((string) $r['street']).' ';
            $hit = true;
            foreach ($words as $w) {
                if (! str_contains($name, $w)) {
                    $hit = false;
                    break;
                }
            }
            if ($hit) {
                $on[] = $r;
            } else {
                $near[] = $r;
            }
        }

        return $on === [] ? [$rows, []] : [$on, $near];
    }

    /**
     * The estimate an answer carries: always with a size, a price or a listing; otherwise only when
     * the records that fit are a short pick list (a street's own rates). The land class defaults to
     * residential for "my lot" questions and is written back so the table opens on it.
     *
     * @return array<string, mixed>|null
     */
    private static function estimateFor(array $rows, array $pool, array &$asked, ?array $listing): ?array
    {
        $area = (float) ($asked['area_sqm'] ?? 0) > 0 ? (float) $asked['area_sqm'] : null;
        $price = (float) ($asked['price'] ?? 0) > 0 ? (float) $asked['price'] : null;
        $task = (string) ($asked['task'] ?? 'value');
        $wants = $area !== null || $price !== null || $listing !== null || in_array($task, ['sale_costs', 'estate', 'donation'], true);
        $class = $asked['land_class'] !== '' ? $asked['land_class'] : ($wants ? self::defaultClass($pool) : '');
        $estimate = self::estimate($rows, $pool, $class, $area, $price, $listing);
        if ($estimate === null || (! $wants && $estimate['basis'] === 'median')) {
            return null;
        }
        if ($class !== '') {
            $asked['land_class'] = $class;
        }

        return [
            'purpose' => match ($task) {
                'estate', 'donation' => $task,
                default => 'sale',
            },
            'who_pays' => $task === 'sale_costs',
            'conjugal' => (bool) ($asked['conjugal'] ?? false),
            'family_home' => (bool) ($asked['family_home'] ?? false),
        ] + $estimate;
    }

    /** The estimate with the transfer tax ceiling of its place (a city or Metro Manila, or a province's town). */
    private static function placed(?array $e, array $place): ?array
    {
        if ($e !== null) {
            $e['rates'] = PropertyTaxes::rates(PropertyTaxes::transferRate((string) $place['province'], (string) $place['city']));
        }

        return $e;
    }

    /**
     * The rate(s) a property is valued at: one record (or several at the same rate) is THE rate; up
     * to MAX_CANDIDATES that differ are a pick list; more, or none, fall back to the median of the
     * class in $pool. Null when nothing of the class is there.
     *
     * @return array<string, mixed>|null
     */
    private static function estimate(array $rows, array $pool, string $class, ?float $area, ?float $price, ?array $listing): ?array
    {
        $fits = fn (array $r) => $class === '' || self::rowIs($r, $class);
        $pool = array_values(array_filter($pool, $fits));
        $candidates = [];
        foreach (array_filter($rows, $fits) as $r) {
            $candidates[implode('|', [$r['barangay'], $r['street'], $r['vicinity'], $r['code'], $r['value']])] = $r;
        }
        $candidates = array_values($candidates);
        usort($candidates, fn (array $a, array $b) => $b['value'] <=> $a['value']);
        if ($candidates !== [] && count($candidates) <= self::MAX_CANDIDATES) {
            $values = array_column($candidates, 'value');
            $basis = count(array_unique(array_map(fn ($v) => (int) round($v), $values))) === 1 ? 'record' : 'pick';
        } else {
            $values = array_column($pool !== [] ? $pool : $candidates, 'value');
            $basis = 'median';
            $candidates = [];
        }
        $stats = ZonalValueService::statsOf($values);
        if ($stats === null) {
            return null;
        }
        $labels = array_values(array_unique(array_map(fn (array $r) => ZonalValueService::classOf($r['code'])['label'], $candidates !== [] ? $candidates : $pool)));
        $label = count($labels) === 1 ? $labels[0] : ($class !== '' ? ucfirst($class) : null);
        $floor = $label !== null && (str_contains(mb_strtolower($label), 'condominium') || str_contains(mb_strtolower($label), 'parking'));

        return [
            'class' => $class !== '' ? $class : null,
            'class_label' => $label,
            'area_sqm' => $area,
            'area_kind' => $listing['area_kind'] ?? ($floor ? 'floor' : 'lot'),
            'price' => $price,
            'basis' => $basis,
            'candidates' => self::compact($candidates, true),
            'min' => $stats['min'],
            'max' => $stats['max'],
            'median' => $stats['median'],
            'count' => $stats['count'],
            'listing' => $listing === null ? null : [
                'id' => $listing['id'],
                'name' => $listing['name'],
                'asking' => $listing['asking'],
                'kind' => $listing['kind'],
            ],
            'land_only' => $listing !== null && $listing['type'] === 'House',
            'rental' => (bool) ($listing['rental'] ?? false),
            'assume' => (bool) ($listing['assume'] ?? false),
            'rates' => PropertyTaxes::rates(),
            'purpose' => 'sale',
            'who_pays' => false,
            'conjugal' => false,
            'family_home' => false,
        ];
    }

    /** "residential" is RR land, not RC condominiums; "condominium" is either kind of condo. */
    public static function rowIs(array $row, string $class): bool
    {
        $c = ZonalValueService::classOf((string) $row['code']);
        $label = mb_strtolower($c['label']);
        $condo = str_contains($label, 'condominium');

        return match ($class) {
            'condominium' => $condo,
            'residential condominium', 'commercial condominium' => $label === $class,
            'residential', 'commercial' => $c['group'] === $class && ! $condo,
            default => $c['group'] === $class,
        };
    }

    /** "My 300 sqm lot" says no class: residential land when the place has it, else residential condominium, else all. */
    private static function defaultClass(array $rows): string
    {
        foreach (['residential', 'residential condominium'] as $class) {
            foreach ($rows as $r) {
                if (self::rowIs($r, $class)) {
                    return $class;
                }
            }
        }

        return '';
    }

    /** The place an estimate's record(s) are on: "Gorordo Ave, Lahug" when they share a street, else $fallback. */
    private static function recordLabel(array $estimate, string $fallback): string
    {
        $streets = array_values(array_unique(array_column($estimate['candidates'], 's')));
        if (count($streets) !== 1 || $streets[0] === '') {
            return $fallback;
        }
        $barangays = array_values(array_unique(array_filter(array_column($estimate['candidates'], 'b'))));

        return ZonalValueService::title($streets[0]).(count($barangays) === 1 ? ', '.ZonalValueService::title($barangays[0]) : '');
    }

    /**
     * The estimate in words: the rate (or the stretch to pick, or the median), the size × rate, and
     * the sale taxes on the higher of the price and the zonal value.
     *
     * @return list<string>
     */
    private static function estimateLines(array $e, string $label): array
    {
        $cls = $e['class_label'] !== null ? mb_strtolower($e['class_label']) : null;
        if ($cls === null) {
            return [];
        }
        $unit = str_contains($cls, 'condominium') ? "{$cls} unit" : (str_contains($cls, 'parking') ? 'parking slot' : null);
        $noun = $unit !== null ? "{$unit}s" : "{$cls} land";
        $area = $e['area_sqm'];
        $sqm = $area !== null ? '**'.self::sqm($area).' sqm**' : '';
        // "A 36 sqm residential condominium unit" / "145 sqm of residential land".
        $sized = $unit !== null ? "A {$sqm} {$unit}" : "{$sqm} of {$noun}";
        $lines = [];
        $total = null;
        $about = false;
        if ($e['basis'] === 'record') {
            $rate = (float) $e['candidates'][0]['p'];
            if ($area !== null) {
                $total = $rate * $area;
                $lines[] = sprintf('%s at **%s** has a BIR zonal value of **%s** (%s per sqm).', $sized, $label, self::peso($total), self::peso($rate));
            } else {
                $lines[] = sprintf('The BIR zonal value for %s at **%s** is **%s per sqm**.', $noun, $label, self::peso($rate));
            }
        } elseif ($e['basis'] === 'pick') {
            $lines[] = sprintf(
                '**%s** has **%d %s rates** in the BIR tables, from **%s to %s per sqm**%s. Pick the one for your stretch or building in the panel for the exact figure.',
                $label,
                count($e['candidates']),
                $cls,
                self::peso($e['min']),
                self::peso($e['max']),
                $area !== null ? sprintf(', so %s comes to **%s to %s**', $sqm, self::peso($e['min'] * $area), self::peso($e['max'] * $area)) : '',
            );
        } else {
            $lines[] = sprintf(
                'BIR rates for %s in **%s** run **%s per sqm** (median **%s**)%s',
                $noun,
                $label,
                self::range($e['min'], $e['max']),
                self::peso($e['median']),
                $area !== null ? sprintf('. At the median, %s comes to about **%s** — the exact figure depends on the street: tap yours in the table below, or tell me the street.', $sqm, self::peso($e['median'] * $area)) : '.',
            );
            if ($area !== null) {
                $total = $e['median'] * $area;
                $about = true;
            }
        }
        if ($area === null) {
            $lines[] = $e['listing'] !== null
                ? sprintf("The listing doesn't give its %s area, so this is the rate per sqm.", $e['area_kind'])
                : 'Tell me the size — for example "300 sqm" — or type it in the panel, and I will work out the total and the taxes.';
        }
        $purpose = $e['purpose'] ?? 'sale';
        $transfer = (float) $e['rates']['transfer'];
        $price = $e['price'];
        if ($e['rental']) {
            $lines[] = "It's for rent, so no sale taxes apply.";
        } elseif ($purpose !== 'sale') {
            // Inherited or given: the tax is on the higher of the value they give and the zonal value.
            $value = $total !== null ? max($price ?? 0.0, $total) : $price;
            if ($value !== null) {
                $approx = $total !== null && $about && $value === $total;
                array_push($lines, '', ...($purpose === 'estate'
                    ? self::estateLines($value, $approx, $e['conjugal'], $e['family_home'], $transfer, $total === null)
                    : self::donationLines($value, $approx, $e['conjugal'], $transfer, $total === null)));
            } elseif ($e['basis'] === 'pick' && $area !== null) {
                $lines[] = sprintf('Pick the rate in the panel and the %s follows.', $purpose === 'estate' ? 'estate tax' : "donor's tax");
            }
        } elseif ($e['who_pays'] && ($total !== null || $price !== null)) {
            $note = match (true) {
                $total === null => 'the price, or the zonal value if it is higher (tell me the size for it)',
                $price === null => ($about ? 'about ' : '').'the zonal value, or the selling price if it is higher',
                $price >= $total => 'the price, since it is higher than the zonal value',
                default => 'the zonal value, since it is higher than the price',
            };
            array_push($lines, '', ...self::saleCostLines(PropertyTaxes::sale($total ?? 0.0, $price, $transfer), $note, $transfer));
        } elseif ($total !== null) {
            $base = max($price ?? 0.0, $total);
            $taxes = sprintf(
                'capital gains tax **%s**, documentary stamp tax **%s**, transfer tax up to **%s**',
                self::peso($base * $e['rates']['cgt'] / 100),
                self::peso($base * $e['rates']['dst'] / 100),
                self::peso($base * $transfer / 100),
            );
            $zonal = ($about ? 'about ' : '').self::peso($total);
            $its = $e['listing'] !== null ? 'Its asking price' : 'A selling price';
            if ($price !== null && $price >= $total) {
                $ratio = $price / $total;
                $lines[] = sprintf(
                    '%s of **%s** is %s**%s×** the zonal value, so the sale taxes are computed on the price: %s.',
                    $its,
                    self::peso($price),
                    $about ? 'about ' : '',
                    $ratio >= 10 ? number_format($ratio) : number_format($ratio, 1),
                    $taxes,
                );
            } elseif ($price !== null) {
                $lines[] = sprintf('%s of **%s** is below the zonal value, so the sale taxes are computed on the zonal value (%s): %s.', $its, self::peso($price), $zonal, $taxes);
            } elseif (! $about) {
                $lines[] = sprintf('If it sells for less than that, the sale taxes are still computed on %s: %s.', self::peso($total), $taxes);
            }
        }
        if ($e['assume']) {
            $lines[] = "Its price is the cash-out of an assume-balance deal, not the home's price, so it is left out of the tax figures.";
        }
        if ($e['land_only']) {
            $lines[] = 'That is the land only — the house itself is valued separately by the city assessor.';
        }

        return $lines;
    }

    /**
     * Who pays what in a sale, by custom: the seller's capital gains tax, the buyer's stamp tax, transfer tax,
     * registration and notary.
     *
     * @param  array<string, mixed>  $c  PropertyTaxes::sale()
     * @return list<string>
     */
    private static function saleCostLines(array $c, string $on, ?float $here): array
    {
        $part = fn (array $l): string => sprintf('%s %s%s — **%s**', mb_strtolower($l['label']), $l['about'] ? 'about ' : ($l['up_to'] ? 'up to ' : ''), self::pct($l['pct']), self::peso($l['amount']));

        return [
            sprintf('**Who pays what** on a sale, computed on **%s** (%s):', self::peso($c['base']), $on),
            sprintf('- **The seller**: %s.', implode('; ', array_map($part, $c['seller']))),
            sprintf('- **The buyer**: %s. Together about **%s**.', implode('; ', array_map($part, $c['buyer'])), self::peso($c['buyer_total'])),
            '',
            sprintf("That is the custom; the deed of sale can say otherwise. The broker's commission (usually 3–5%%) is the seller's. A seller who is a developer or in the real-estate business pays VAT and withholding tax instead of capital gains tax. The capital gains tax is due within 30 days of the notarized sale, the stamp tax by the 5th of the next month, and the transfer tax%s within 60 days.", $here !== null ? ' (up to '.self::pct($here).' here)' : ''),
        ];
    }

    /**
     * Estate tax on land that is the whole estate, in words, with what it would be if the land was conjugal when
     * that was not said.
     *
     * @return list<string>
     */
    private static function estateLines(float $value, bool $about, bool $conjugal, bool $familyHome, float $transfer, bool $statedOnly): array
    {
        $t = PropertyTaxes::estate($value, $conjugal, $familyHome, $transfer);
        $less = ['the **₱5,000,000** standard deduction'];
        if ($t['family_home_deduction'] > 0) {
            $less[] = sprintf('**%s** for the family home', self::peso($t['family_home_deduction']));
        }
        if ($t['spouse_share'] > 0) {
            $less[] = sprintf("the surviving spouse's half (**%s**)", self::peso($t['spouse_share']));
        }
        $lines = [
            sprintf('**Estate tax** (6%% for a death from 2018 on), with the land valued at %s**%s**%s:', $about ? 'about ' : '', self::peso($value), $statedOnly ? ' (the value you gave; its zonal value counts instead if it is higher)' : ''),
            sprintf('- Less %s, the net estate is **%s**.', self::listOf($less), self::peso($t['net_estate'])),
            $t['tax'] > 0
                ? sprintf('- Estate tax: **%s**.', self::peso($t['tax']))
                : "- **No estate tax is due.** The estate tax return is still filed: the BIR's eCAR is needed to transfer the title.",
            sprintf("- Putting the title in the heirs' names: transfer tax up to %s (**%s**) and registration about **%s**.", self::pct($transfer), self::peso($t['transfer_tax']), self::peso($t['registration'])),
            '',
        ];
        if (! $conjugal) {
            $half = PropertyTaxes::estate($value, true, $familyHome, $transfer);
            if ($half['tax'] !== $t['tax']) {
                $lines[] = sprintf('If the land was conjugal with a husband or wife who is still alive, only half is in the estate: the estate tax would be **%s**.', self::peso($half['tax']));
            }
        }
        $lines[] = 'This counts the land as the whole estate: other property of the deceased is added, and the ₱5M deduction is taken once. The value is the one on the date of death (today\'s zonal value is used here). A death before 2018 follows the old graduated rates. The return is due within a year of the death; later, a 25% surcharge and 12% a year interest are added.';

        return $lines;
    }

    /**
     * Donor's tax on a gift of land, in words, with the conjugal case when that was not said.
     *
     * @return list<string>
     */
    private static function donationLines(float $value, bool $about, bool $conjugal, float $transfer, bool $statedOnly): array
    {
        $t = PropertyTaxes::donation($value, $conjugal, $transfer);
        $lines = [
            sprintf("**Donor's tax** (6%% of a year's gifts above ₱250,000), with the land valued at %s**%s**%s:", $about ? 'about ' : '', self::peso($value), $statedOnly ? ' (the value you gave; its zonal value counts instead if it is higher)' : ''),
            $conjugal
                ? sprintf('- It is conjugal, so each spouse gives half, each with the ₱250,000 exemption: **%s** is taxable.', self::peso($t['taxable']))
                : sprintf('- After the ₱250,000 exemption, **%s** is taxable.', self::peso($t['taxable'])),
            $t['tax'] > 0
                ? sprintf("- Donor's tax: **%s**, paid by the donor within 30 days of the deed of donation.", self::peso($t['tax']))
                : "- **No donor's tax is due.** The donor's tax return is still filed: the BIR's eCAR is needed to transfer the title.",
            sprintf("- Putting the title in the new owner's name: transfer tax up to %s (**%s**) and registration about **%s**.", self::pct($transfer), self::peso($t['transfer_tax']), self::peso($t['registration'])),
            '',
        ];
        if (! $conjugal) {
            $both = PropertyTaxes::donation($value, true, $transfer);
            if ($both['tax'] !== $t['tax']) {
                $lines[] = sprintf("If the land is conjugal (owned with a husband or wife), each spouse gives half with their own exemption: the donor's tax would be **%s**.", self::peso($both['tax']));
            }
        }
        $lines[] = 'Other gifts by the same donor in the same year are added. The value is the higher of the zonal value and the assessor\'s on the day of the donation.';

        return $lines;
    }

    /**
     * "Who pays the taxes when I sell for ₱3M?" / "estate tax on a property worth ₱8M" with no place: the figures on
     * the value they give (the transfer tax at a city's ceiling), and an ask for the place for its zonal value.
     */
    private function taxOnlyStream(array $asked, $req): StreamedResponse
    {
        $task = $asked['task'];
        $value = $asked['price'] > 0 ? (float) $asked['price'] : null;
        if ($value === null) {
            AsaQuestionLog::outcome($req, 'no_data');

            return $this->empty(match ($task) {
                'estate' => 'Tell me where the land is and its size — for example **"estate tax on a 200 sqm lot in Lahug, Cebu City"** — or its value, and I will work out the estate tax on its BIR zonal value.',
                'donation' => 'Tell me where the land is and its size — for example **"donor\'s tax on a 150 sqm lot in Talamban, Cebu City"** — or its value, and I will work out the donor\'s tax on its BIR zonal value.',
                default => 'Tell me the selling price, and where the property is and its size — for example **"who pays the taxes on a 200 sqm lot in Lahug, Cebu City sold for ₱6M"** — and I will split the taxes and fees between the seller and the buyer.',
            }, $req);
        }
        $transfer = PropertyTaxes::TRANSFER_CITY;
        $lines = match ($task) {
            'estate' => self::estateLines($value, false, (bool) $asked['conjugal'], (bool) $asked['family_home'], $transfer, true),
            'donation' => self::donationLines($value, false, (bool) $asked['conjugal'], $transfer, true),
            default => self::saleCostLines(PropertyTaxes::sale(0.0, $value, $transfer), 'the price, or the zonal value if it is higher', null),
        };
        $lines[] = '';
        $lines[] = 'The transfer tax is up to 0.75% in a city or Metro Manila and up to 0.5% in a province\'s town. Tell me where the property is and its size, and I will check its BIR zonal value too.';
        AsaQuestionLog::outcome($req, 'answered');

        return $this->streamInsight('zonal', 'zonal', [
            'scope' => 'tax',
            'label' => match ($task) {
                'estate' => 'Estate tax',
                'donation' => "Donor's tax",
                default => 'Who pays what',
            },
            'tax' => [
                'purpose' => match ($task) {
                    'estate', 'donation' => $task,
                    default => 'sale',
                },
                'value' => $value,
                'conjugal' => (bool) $asked['conjugal'],
                'family_home' => (bool) $asked['family_home'],
                'rates' => PropertyTaxes::rates($transfer),
            ],
            'source' => ZonalValueService::SOURCE,
            'source_url' => ZonalValueService::SOURCE_URL,
            'disclaimer' => ZonalValueService::DISCLAIMER,
        ], implode("\n", $lines), [], $req);
    }

    /**
     * "Where in Cebu City is the zonal value under ₱20,000 per sqm?" / "…a 200 sqm lot for ₱5M?": the class's records at
     * or below the ceiling, by barangay (most records first), from the partner API lowest first; in a barangay, its own
     * streets. Without a size or a ceiling, what is missing.
     *
     * @return array{insight: ?array, text: string, where: string, reason: ?string}
     */
    private function budgetInsight(array $place, array $city, array $asked): array
    {
        $cityName = ZonalValueService::title($city['city']);
        $where = $place['barangay'] !== null ? ZonalValueService::title($place['barangay']).", {$cityName}" : $cityName;
        $class = $asked['land_class'] !== '' ? $asked['land_class'] : 'residential';
        $codes = self::BUDGET_CODES[$class] ?? null;
        if ($codes === null) {
            return ['insight' => null, 'text' => "The budget finder works for residential, commercial, condominium and industrial land; {$class} land has too many BIR classes to search that way. Ask for the zonal value in {$where} instead.", 'where' => $where, 'reason' => 'needs'];
        }
        $floor = str_contains($class, 'condominium');
        $thing = $floor ? 'unit' : 'lot';
        $noun = $floor ? "{$class} units" : "{$class} land";
        $area = (float) ($asked['area_sqm'] ?? 0) > 0 ? (float) $asked['area_sqm'] : null;
        $budget = (float) ($asked['budget'] ?? 0) > 0 ? (float) $asked['budget'] : ((float) ($asked['price'] ?? 0) > 0 ? (float) $asked['price'] : null);
        $max = (float) ($asked['max_per_sqm'] ?? 0) > 0 ? (float) $asked['max_per_sqm'] : ($budget !== null && $area !== null ? $budget / $area : null);
        if ($max === null) {
            return ['insight' => null, 'text' => $budget !== null
                ? sprintf('How big a %s? With **%s** I can find where it fits at BIR value once I know the size — for example **"where in %s can I buy a 200 sqm %s for %s at zonal value?"**', $thing, self::peso($budget), $cityName, $thing, self::short($budget))
                : sprintf('Tell me your budget and the size — for example **"where in %s can I buy a 200 sqm lot for ₱5M at zonal value?"** — or a ceiling per sqm, like **"where in %s is the zonal value under ₱20,000 per sqm?"**', $cityName, $cityName), 'where' => $where, 'reason' => 'needs'];
        }

        if ($place['barangay'] !== null) {
            $all = $this->zonal->streets($place['province'], $place['city'], $place['barangay'], null, self::ROW_CAP);
            if ($all === null) {
                return ['insight' => null, 'text' => "I couldn't get the BIR zonal values for **{$where}** just now. Try again in a minute.", 'where' => $where, 'reason' => 'unavailable'];
            }
            $ofClass = array_values(array_filter($all['rows'], fn (array $r) => self::rowIs($r, $class)));
            $fits = array_values(array_filter($ofClass, fn (array $r) => $r['value'] <= $max));
            $total = count($ofClass);
            $complete = true;
            $lowest = $ofClass === [] ? null : array_reduce($ofClass, fn (?array $low, array $r) => $low === null || $r['value'] < $low['value'] ? $r : $low);
        } else {
            $fits = [];
            $total = 0;
            $complete = true;
            $lowest = null;
            foreach ($codes as $code) {
                $got = $this->zonal->cheapest($place['province'], $place['city'], $code, $max);
                if ($got === null) {
                    return ['insight' => null, 'text' => "I couldn't get the BIR zonal values for **{$where}** just now. Try again in a minute.", 'where' => $where, 'reason' => 'unavailable'];
                }
                $fits = [...$fits, ...$got['rows']];
                $total += $got['total'];
                $complete = $complete && $got['complete'];
                if ($got['rows'] === [] && $got['total'] > 0) {
                    $first = $this->zonal->cheapest($place['province'], $place['city'], $code, PHP_FLOAT_MAX, 1)['rows'][0] ?? null;
                    $lowest = $first !== null && ($lowest === null || $first['value'] < $lowest['value']) ? $first : $lowest;
                }
            }
        }
        usort($fits, fn (array $a, array $b) => $b['value'] <=> $a['value']);

        $groups = [];
        foreach ($fits as $r) {
            $groups[$r['barangay']] ??= ['name' => $r['barangay'], 'count' => 0, 'min' => $r['value'], 'max' => $r['value'], 'rows' => []];
            $g = &$groups[$r['barangay']];
            $g['count']++;
            $g['min'] = min($g['min'], $r['value']);
            $g['max'] = max($g['max'], $r['value']);
            if (count($g['rows']) < 8) {
                $g['rows'][] = $r;
            }
            unset($g);
        }
        $groups = array_values($groups);
        usort($groups, fn (array $a, array $b) => [$b['count'], $b['max']] <=> [$a['count'], $a['max']]);

        $lines = [];
        $lines[] = $budget !== null && $area !== null && (float) ($asked['max_per_sqm'] ?? 0) <= 0
            ? sprintf('With **%s** for **%s sqm**, the BIR zonal value can be up to **%s per sqm** of %s.', self::peso($budget), self::sqm($area), self::peso($max), $noun)
            : sprintf('Up to **%s per sqm** of %s:', self::peso($max), $noun);
        if ($fits === []) {
            $lines[] = $lowest !== null
                ? sprintf('No %s record in **%s** is that low: the lowest is **%s per sqm** (%s, %s)%s.', $noun, $where, self::peso($lowest['value']), ZonalValueService::title($lowest['street']), ZonalValueService::title($lowest['barangay']), $budget !== null ? sprintf(', where %s is about **%s sqm** at BIR value', self::short($budget), self::sqm(floor($budget / $lowest['value']))) : '')
                : sprintf('The BIR tables list no %s in **%s**.', $noun, $where);
        } else {
            $best = $fits[0];
            $lines[] = $place['barangay'] !== null
                ? sprintf('In **%s**, **%s** of its %s %s records are at or below that.', $where, number_format(count($fits)), number_format($total), $noun)
                : sprintf('In **%s**, %s**%s** of its %s %s records are at or below that, in **%d barangays**. The most are in %s.', $where, $complete ? '' : 'at least ', number_format(count($fits)), number_format($total), $noun, count($groups), self::listOf(array_map(fn (array $g) => sprintf('**%s** (%d)', ZonalValueService::title($g['name']), $g['count']), array_slice($groups, 0, 3))));
            $lines[] = sprintf('The highest within it: **%s**, %s at **%s per sqm**%s.', ZonalValueService::title($best['street']), ZonalValueService::title($best['barangay']), self::peso($best['value']), $area !== null ? sprintf(' (%s for %s sqm)', self::peso($best['value'] * $area), self::sqm($area)) : '');
            $lines[] = 'The zonal value is the BIR\'s value for taxes, not the market price: listings usually ask more. Every barangay that fits is in the table below — tap one for its streets.';
        }

        $kind = $floor ? 'condos' : ($class === 'commercial' ? 'commercial lots' : 'lots');
        $followUps = array_map(fn (array $g) => [
            'label' => ucfirst($kind).' for sale in '.ZonalValueService::title($g['name']),
            'prompt' => sprintf('Show me %s for sale in %s, %s%s', $kind, ZonalValueService::title($g['name']), $cityName, $budget !== null ? ' under '.self::short($budget) : ''),
        ], array_slice($groups, 0, 3));
        $insight = $this->panel('budget', $city, $place['barangay'], null, [
            'budget' => [
                'amount' => $budget,
                'area_sqm' => $area,
                'max_per_sqm' => round($max, 2),
                'class' => $class,
                'class_label' => ucfirst($class),
                'fits' => count($fits),
                'total' => $total,
                'complete' => $complete,
                'lowest' => $lowest !== null ? self::compact([$lowest], true)[0] : null,
                'barangay_count' => count($groups),
                'barangays' => array_map(fn (array $g) => ['name' => $g['name'], 'count' => $g['count'], 'min' => $g['min'], 'max' => $g['max'], 'rows' => self::compact($g['rows'], false)], array_slice($groups, 0, 100)),
            ],
        ], implode("\n", $lines), $followUps, $asked, null);

        return self::found($insight);
    }

    /**
     * "Which listings in Cebu City are priced nearest the zonal value?": our condos and lots for sale (houses are left
     * out, their price includes the house), each asking price per sqm against the zonal rate of its class in its
     * barangay, and for the closest thirty against the record its building or street matches. The ten lowest.
     *
     * @return array{insight: ?array, text: string, where: string, reason: ?string}
     */
    private function bargainsInsight(array $place, array $city, array $asked): array
    {
        $cityName = ZonalValueService::title($city['city']);
        $where = $place['barangay'] !== null ? ZonalValueService::title($place['barangay']).", {$cityName}" : $cityName;
        $ours = $this->guidePlace(['province' => $city['province'], 'city' => $city['city'], 'barangay' => $place['barangay']]);
        if ($ours === null) {
            return ['insight' => null, 'text' => "We don't have listings for sale in **{$where}** to set against the zonal values yet.", 'where' => $where, 'reason' => 'needs'];
        }
        $class = $asked['land_class'];
        $kinds = array_values(array_filter(self::MARKET_KINDS, fn (array $k) => match ($class) {
            '' => true,
            'condominium', 'residential condominium' => $k['key'] === 'condo',
            'residential' => $k['key'] === 'residential_lot',
            'commercial' => $k['key'] === 'commercial_lot',
            default => false,
        }));
        try {
            $rows = $this->guide->rows((int) $ours['city_id']);
        } catch (\Throwable) {
            $rows = [];
        }
        $listings = [];
        foreach ($rows as $r) {
            if ($r['category'] !== 'For Sale' || $r['ppsqm'] === null || $r['barangay'] === null || ($place['barangay'] !== null && $r['barangay_id'] !== ($ours['barangay_id'] ?? null))) {
                continue;
            }
            foreach ($kinds as $k) {
                if ($r['type'] === $k['type'] && ($k['subtypes'] === null || in_array($r['subtype'], $k['subtypes'], true))) {
                    $listings[] = $r + ['kind' => $k];
                    break;
                }
            }
        }
        if ($listings === []) {
            return ['insight' => null, 'text' => sprintf("We don't have condos or lots for sale in **%s** with a size to set against the zonal values yet.", $where), 'where' => $where, 'reason' => 'needs'];
        }

        // Our barangays as the BIR spells them, the ones with the most listings first.
        $bir = array_column($city['barangays'], 'name');
        $counts = array_count_values(array_map(fn (array $l) => (string) $l['barangay'], $listings));
        arsort($counts);
        $birOf = [];
        foreach (array_keys($counts) as $ourName) {
            if (count($birOf) >= self::BARGAIN_BARANGAYS) {
                break;
            }
            $want = ZonalValueService::norm((string) $ourName);
            foreach ($bir as $name) {
                if (ZonalValueService::norm($name) === $want || trim(ZonalValueService::norm((string) preg_replace('/\(.*?\)/', '', $name))) === $want) {
                    $birOf[(string) $ourName] = $name;
                    break;
                }
            }
        }
        // All at once, then each from memory (a city's barangays one after another took twenty seconds).
        $this->zonal->warmStreets($city['province'], $city['city'], array_values($birOf), self::ROW_CAP);
        $zonalOf = [];
        foreach ($birOf as $ourName => $name) {
            $got = $this->zonal->streets($city['province'], $city['city'], $name, null, self::ROW_CAP);
            if ($got !== null && $got['rows'] !== []) {
                $zonalOf[(string) $ourName] = ['name' => $name, 'rows' => $got['rows']];
            }
        }

        $scored = [];
        foreach ($listings as $l) {
            $z = $zonalOf[(string) $l['barangay']] ?? null;
            $stats = $z === null ? null : ZonalValueService::statsOf(array_column(array_filter($z['rows'], fn (array $r) => self::rowIs($r, $l['kind']['class'])), 'value'));
            if ($stats === null || $stats['median'] <= 0) {
                continue;
            }
            $scored[] = $l + ['zonal' => $stats['median'], 'basis' => 'typical', 'ratio' => $l['ppsqm'] / $stats['median'], 'bir_barangay' => $z['name']];
        }
        if ($scored === []) {
            return ['insight' => null, 'text' => sprintf("The BIR tables don't have rates for the barangays of our listings in **%s**, so I can't set them against the zonal values.", $where), 'where' => $where, 'reason' => 'needs'];
        }
        usort($scored, fn (array $a, array $b) => $a['ratio'] <=> $b['ratio']);

        // Under half the zonal value is not a bargain but a price to check: a down payment, a monthly, a typo.
        $toCheck = array_values(array_filter($scored, fn (array $l) => $l['ratio'] < self::BARGAIN_FLOOR));
        $believable = array_values(array_filter($scored, fn (array $l) => $l['ratio'] >= self::BARGAIN_FLOOR));

        // The closest thirty, against their own building's or street's record when one matches.
        $items = [];
        $seen = [];
        foreach (array_slice($believable, 0, 30) as $l) {
            $facts = $this->listingFacts((int) $l['listing_id']);
            if ($facts === null) {
                continue;
            }
            $rows = $zonalOf[(string) $l['barangay']]['rows'];
            $own = array_values(array_unique(array_map(fn (array $r) => (float) $r['value'], array_filter(self::listingMatches($rows, $facts), fn (array $r) => self::rowIs($r, $l['kind']['class'])))));
            if (count($own) === 1 && $own[0] > 0) {
                $l = ['zonal' => $own[0], 'basis' => 'record', 'ratio' => $l['ppsqm'] / $own[0]] + $l;
            }
            // A cash-out, a rent-to-own or a price under half its own record's value is not what it asks for the home.
            if ($facts['assume'] || preg_match(self::NOT_A_PRICE, $facts['name']) || $l['ratio'] < self::BARGAIN_FLOOR) {
                $toCheck[] = $l;

                continue;
            }
            // The same kind, price and size in the same barangay is shown once: it is mostly one property listed twice
            // (by two agents, or twice by one), and two like units would say the same thing.
            $same = implode('|', [$facts['kind'], $l['barangay'], round((float) $l['price']), $l['sqm']]);
            if (isset($seen[$same])) {
                continue;
            }
            $seen[$same] = true;
            $items[] = [
                'id' => (int) $l['listing_id'],
                'name' => $facts['name'],
                'slug' => $facts['slug'] ?? null,
                'kind' => $facts['kind'],
                'barangay' => (string) $l['barangay'],
                'price' => round((float) $l['price']),
                'area_sqm' => $l['sqm'],
                'area_kind' => $l['kind']['area'],
                'ppsqm' => round((float) $l['ppsqm']),
                'zonal' => $l['zonal'],
                'zonal_class' => ucfirst($l['kind']['class']),
                'basis' => $l['basis'],
                'ratio' => round($l['ratio'], 2),
            ];
        }
        usort($items, fn (array $a, array $b) => $a['ratio'] <=> $b['ratio']);
        $items = array_slice($items, 0, 10);
        usort($toCheck, fn (array $a, array $b) => $a['ratio'] <=> $b['ratio']);

        $what = match (count($kinds)) {
            1 => mb_strtolower($kinds[0]['label']),
            default => 'condos and lots',
        };
        $lines = [sprintf('Our %s for sale in **%s** priced closest to the BIR zonal value, per sqm (houses are left out: their price includes the house):', $what, $where)];
        foreach (array_slice($items, 0, 5) as $i => $it) {
            $lines[] = sprintf(
                '%d. **%s** — %s in %s, **%s per sqm** of %s area, **%s×** the zonal value of %s (%s).',
                $i + 1,
                $it['name'],
                $it['kind'],
                $it['barangay'],
                self::peso($it['ppsqm']),
                $it['area_kind'],
                self::ratioText($it['ratio']),
                $it['basis'] === 'record' ? 'its building or street' : 'its class in the barangay',
                self::peso($it['zonal']),
            );
        }
        $lines[] = '';
        if ($items === []) {
            $lines[] = 'None is priced at least half its zonal value, so none is listed.';
        } elseif ($items[0]['ratio'] < 1) {
            $lines[] = 'A price below the zonal value is either a real bargain or a price to check — the BIR taxes a sale on the higher of the two.';
        }
        if ($toCheck !== []) {
            $lines[] = sprintf('%s left out as %s to check (under half the zonal value, or a rent-to-own or assume-balance price): likely a down payment, a monthly or a typo, not the price of the home.', count($toCheck) === 1 ? '1 listing was' : number_format(count($toCheck)).' listings were', count($toCheck) === 1 ? 'a price' : 'prices');
        }
        $lines[] = sprintf('Checked %s listings in %d barangays.%s', number_format(count($scored)), count(array_unique(array_column($scored, 'bir_barangay'))), $items !== [] ? ' The full list is below.' : '');
        $followUps = array_values(array_filter([
            $items !== [] ? ['label' => 'Is the first a good deal?', 'prompt' => "Is this a good deal? listing #{$items[0]['id']}"] : null,
            ['label' => "Zonal vs asking prices in {$cityName}", 'prompt' => "How do zonal values compare with asking prices in {$cityName}?"],
            ['label' => "Zonal values across {$cityName}", 'prompt' => "What is the zonal value in {$cityName}?"],
        ]));
        $insight = $this->panel('bargains', $city, $place['barangay'], null, [
            'bargains' => [
                'items' => $items,
                'checked' => count($scored),
                'barangays' => count(array_unique(array_column($scored, 'bir_barangay'))),
                'floor' => self::BARGAIN_FLOOR,
                'to_check' => count($toCheck),
                'to_check_items' => array_map(fn (array $l) => ['id' => (int) $l['listing_id'], 'barangay' => (string) $l['barangay'], 'price' => round((float) $l['price']), 'ppsqm' => round((float) $l['ppsqm']), 'zonal' => $l['zonal'], 'ratio' => round($l['ratio'], 3)], array_slice($toCheck, 0, 10)),
            ],
        ], implode("\n", $lines), $followUps, $asked, null);

        return self::found($insight);
    }

    /**
     * The other taxes on the same land, as questions to tap: who pays in a sale, the estate tax if it is inherited, the
     * donor's tax if it is given. Only with a size, and never for a rental.
     *
     * @return list<array{label: string, prompt: string}>
     */
    private static function taxChips(?array $e, string $where): array
    {
        if ($e === null || $e['area_sqm'] === null || $e['rental'] || $e['class_label'] === null) {
            return [];
        }
        $thing = sprintf('%s sqm %s', self::sqm((float) $e['area_sqm']), $e['area_kind'] === 'floor' ? 'unit' : 'lot');
        $sold = $e['price'] !== null ? ' sold for '.self::short((float) $e['price']) : '';
        $chips = [
            'who' => ['label' => 'Who pays what in a sale', 'prompt' => "Who pays the taxes on a {$thing} in {$where}{$sold}?"],
            'estate' => ['label' => 'Estate tax if inherited', 'prompt' => "Estate tax on a {$thing} in {$where}"],
            'donation' => ['label' => "Donor's tax if given", 'prompt' => "Donor's tax on a {$thing} in {$where}"],
        ];
        $skip = match ($e['purpose']) {
            'estate' => 'estate',
            'donation' => 'donation',
            default => $e['who_pays'] ? 'who' : 'donation',
        };
        unset($chips[$skip]);

        return array_values($chips);
    }

    /** "6%", "0.75%". */
    private static function pct(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2), '0'), '.').'%';
    }

    /** "₱5M", "₱750K". */
    private static function short(float $v): string
    {
        return $v >= 1_000_000 ? '₱'.rtrim(rtrim(number_format($v / 1_000_000, 2), '0'), '.').'M' : '₱'.number_format(round($v / 1000)).'K';
    }

    /** "a, b and c". */
    private static function listOf(array $parts): string
    {
        return count($parts) <= 1 ? (string) ($parts[0] ?? '') : implode(', ', array_slice($parts, 0, -1)).' and '.end($parts);
    }

    /** "**Casa Mira** (listing #123) is a townhouse for sale in **Lahug, Cebu City**, at Avida Towers." */
    private static function listingIntro(array $l, string $label): string
    {
        $kind = $l['kind'];

        return sprintf(
            '**%s** (listing #%d) is %s %s %s in **%s**%s.',
            $l['name'],
            $l['id'],
            preg_match('/^[aeiou]/i', $kind) ? 'an' : 'a',
            $kind,
            $l['rental'] ? 'for rent' : 'for sale',
            $label,
            $l['project'] !== null && ! str_contains(mb_strtolower($l['name']), mb_strtolower($l['project'])) ? ", at {$l['project']}" : '',
        );
    }

    /**
     * The listing as the zonal answer needs it: where it is (the map pin wins over the typed
     * barangay, as on the area pages), the land class and the area its rate applies to, the price
     * (none for a rental or an assume-balance cash-out), and the names to find its street by.
     *
     * @return array<string, mixed>|null
     */
    private function listingFacts(int $listingId): ?array
    {
        if (! Listing::publiclyListed()->whereKey($listingId)->exists()) {
            return null;
        }
        $r = DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->leftJoin('barangays as addr_b', 'addr_b.id', '=', 'properties.address_id')
            ->leftJoin('cities', 'cities.id', '=', DB::raw('COALESCE(properties.geo_city_id, addr_b.city_id)'))
            ->leftJoin('provinces', 'provinces.id', '=', 'cities.province_id')
            ->leftJoin('barangays as eff_b', 'eff_b.id', '=', DB::raw(
                'COALESCE(properties.geo_barangay_id, '
                .'CASE WHEN properties.geo_city_id IS NULL OR addr_b.city_id = properties.geo_city_id '
                .'THEN properties.address_id ELSE NULL END)'
            ))
            ->leftJoin('categories', 'categories.id', '=', 'listings.category_id')
            ->leftJoin('property_attributes', 'property_attributes.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes', 'property_subtypes.id', '=', 'property_attributes.property_subtype_id')
            ->leftJoin('property_types', 'property_types.id', '=', 'property_subtypes.property_type_id')
            ->leftJoin('projects', 'projects.id', '=', 'properties.project_id')
            ->where('listings.id', $listingId)
            ->select(
                'listings.id',
                'listings.name',
                'listings.slug',
                'listings.price',
                'properties.name as property_name',
                'properties.address',
                'properties.description',
                'cities.name as city',
                'provinces.name as province',
                'eff_b.name as barangay',
                'categories.name as category',
                'property_types.name as type',
                'property_subtypes.name as subtype',
                'property_attributes.floor_area',
                'property_attributes.lot_area',
                'projects.name as project',
            )
            ->first();
        if ($r === null) {
            return null;
        }
        $type = (string) ($r->type ?? '');
        $subtype = (string) ($r->subtype ?? '');
        [$class, $areaKind] = self::listingClass($type, $subtype);
        $area = (float) ($areaKind === 'floor' ? $r->floor_area : $r->lot_area);
        $category = (string) ($r->category ?? '');
        $rental = stripos($category, 'rent') !== false;
        // A cash-out is not the home's price (src/lib/assumeListing.ts): the category, or the old listings' wording.
        $assume = stripos($category, 'assume') !== false || (bool) preg_match('/assume|pasalo/i', $r->name.' '.$r->description);
        $price = (float) ($r->price ?? 0);
        $project = trim((string) ($r->project ?? ''));

        return [
            'id' => (int) $r->id,
            'slug' => $r->slug !== null ? (string) $r->slug : null,
            // A form's placeholder saved as the property's name ("Nothing Selected") is no name.
            'name' => trim((string) (preg_match('/^\s*(?:nothing selected|select(?: one)?|n\/?a|none|null|-+)?\s*$/i', (string) $r->property_name) ? $r->name : $r->property_name)) ?: 'This listing',
            'city' => (string) ($r->city ?? ''),
            'province' => (string) ($r->province ?? ''),
            'barangay' => (string) ($r->barangay ?? ''),
            'type' => $type,
            'kind' => $type === 'Condominium' ? 'condo unit' : mb_strtolower($subtype !== '' ? $subtype : ($type !== '' ? $type : 'property')),
            'class' => $class,
            'area_kind' => $areaKind,
            'area' => $area >= 10 ? $area : null,
            'price' => ! $rental && ! $assume && $price >= 100000 ? $price : null,
            'asking' => $price >= 1000 ? $price : null,
            'rental' => $rental,
            'assume' => $assume,
            'project' => $project !== '' ? $project : null,
            'hints' => array_values(array_filter([$project, (string) ($r->address ?? '')])),
        ];
    }

    /**
     * The land class a listing's BIR rate is under, and the area it applies to: a condo or an
     * office unit is valued on its floor area, everything else on its lot (a house's lot — the house
     * itself is the assessor's).
     *
     * @return array{0: string, 1: 'lot'|'floor'}
     */
    private static function listingClass(string $type, string $subtype): array
    {
        return match (true) {
            $type === 'Condominium' => ['residential condominium', 'floor'],
            $type === 'Commercial' && in_array($subtype, ['Office', 'BPO', 'Space'], true) => ['commercial condominium', 'floor'],
            $type === 'Commercial', $subtype === 'Commercial Lot' => ['commercial', 'lot'],
            $subtype === 'Agricultural Lot' => ['agricultural', 'lot'],
            $subtype === 'Industrial Lot' => ['industrial', 'lot'],
            default => ['residential', 'lot'],
        };
    }

    /**
     * The barangay's records that name the listing's building or street ("Avida Towers Riala",
     * "Gorordo Ave"): those whose street column carries the most distinctive words of its project
     * and address — never the barangay's, the city's or a word like "Tower".
     *
     * @return list<array>
     */
    public static function listingMatches(array $rows, array $listing): array
    {
        $skip = [];
        foreach ([$listing['barangay'], $listing['city'], $listing['province']] as $name) {
            foreach (explode(' ', ZonalValueService::norm((string) $name)) as $w) {
                $skip[$w] = true;
            }
        }
        $words = [];
        foreach ($listing['hints'] as $hint) {
            foreach (explode(' ', ZonalValueService::norm((string) $hint)) as $w) {
                if (mb_strlen($w) >= 4 && ! ctype_digit($w) && ! isset($skip[$w]) && ! in_array($w, self::HINT_STOP, true)) {
                    $words[$w] = true;
                }
            }
        }
        if ($words === []) {
            return [];
        }
        $best = 0;
        $out = [];
        foreach ($rows as $r) {
            $name = ' '.ZonalValueService::norm((string) $r['street']).' ';
            $score = 0;
            foreach (array_keys($words) as $w) {
                if (str_contains($name, " {$w} ")) {
                    $score++;
                }
            }
            if ($score === 0 || $score < $best) {
                continue;
            }
            if ($score > $best) {
                $best = $score;
                $out = [];
            }
            $out[] = $r;
        }

        return $out;
    }

    /** The visitor's location, sent with the "Use my location" tap (used for this answer, never stored). */
    private static function pointOf($req): ?array
    {
        $geo = $req->input('geo');
        if (! is_array($geo) || ! is_numeric($geo['lat'] ?? null) || ! is_numeric($geo['lng'] ?? null)) {
            return null;
        }

        return LandmarkLocator::philippinePoint((float) $geo['lat'], (float) $geo['lng']);
    }

    /** "Zonal value here": ask for the location (the page draws the button), or answer for the barangay at the point. */
    private function locateStream(?array $point, array $asked, $req): StreamedResponse
    {
        if ($point === null) {
            AsaQuestionLog::outcome($req, 'no_data', 'my location');

            // Not "empty": the page draws the "Use my location" button.
            return $this->streamInsight('zonal', 'zonal', ['scope' => 'locate', 'label' => 'Your location'], 'I can look up the BIR zonal values where you are. Tap **Use my location** below — your phone asks you first — or tell me the barangay or street.', [], $req);
        }
        $at = $this->placeAt($point['lat'], $point['lng']);
        $place = $at !== null ? $this->resolve(['province' => $at['province'], 'city' => $at['city'], 'barangay' => $at['barangay']]) : null;
        if ($place === null) {
            AsaQuestionLog::outcome($req, 'no_data', 'my location');

            return $this->empty("I couldn't tell which barangay you're in from your location. Tell me the barangay or the street — for example **\"zonal value in Lahug, Cebu City\"**.", $req);
        }
        $city = $this->zonal->city($place['province'], $place['city']);
        if ($city === null) {
            AsaQuestionLog::outcome($req, 'no_data', ZonalValueService::title($place['city']));

            return $this->empty(sprintf("I couldn't get the BIR zonal values for **%s** just now. Try again in a minute, or see them on [zonalvalue.ph](%s).", ZonalValueService::title($place['city']), ZonalValueService::pageUrl($place['city'])), $req);
        }
        $cityName = ZonalValueService::title($place['city']);
        $name = $place['barangay'] !== null ? ZonalValueService::title($place['barangay']).", {$cityName}" : ($at['barangay'] !== '' ? "{$at['barangay']}, {$cityName}" : $cityName);
        $note = $at['how'] === 'map'
            ? sprintf('From your location, you are in **%s**%s.', $name, $at['street'] !== null && $at['street'] !== '' ? " (on {$at['street']})" : '')
            : sprintf('From your location, you are in or near **%s** — judged from the listings around you, so check the barangay.', $name);
        if ($place['barangay'] !== null && ($insight = $this->barangayInsight($place, $city, $asked, $note)) !== null) {
            return $this->answer($insight, $req);
        }

        return $this->answer($this->cityInsight($city, $asked, $note), $req);
    }

    /**
     * The barangay at a point: Google's reverse geocoder when the server has a key; otherwise the
     * barangay most of the nearest listing pins (within 1.5 km) are in.
     *
     * @return array{province: string, city: string, barangay: string, street: ?string, how: 'map'|'listings'}|null
     */
    private function placeAt(float $lat, float $lng): ?array
    {
        $geocoder = app(GoogleGeocodingService::class);
        if ($geocoder->hasApiKey()) {
            try {
                $c = $geocoder->reverseGeocode($lat, $lng, 'zonal_chat');
                if ($c !== null && (string) ($c['locality'] ?? '') !== '') {
                    return ['province' => (string) ($c['province'] ?? ''), 'city' => (string) $c['locality'], 'barangay' => (string) ($c['sublocality'] ?? ''), 'street' => $c['route'] ?? null, 'how' => 'map'];
                }
            } catch (\Throwable) {
                // The listings around the point still know where it is.
            }
        }

        return $this->placeFromPins($lat, $lng);
    }

    /**
     * The barangay most of the nearest listing pins are in (the pin's own barangay first, as on the
     * area pages): the nine nearest within 1.5 km vote, the nearer the louder.
     *
     * @return array{province: string, city: string, barangay: string, street: null, how: 'listings'}|null
     */
    private function placeFromPins(float $lat, float $lng): ?array
    {
        $key = sprintf('zonal:at:v1:%.3f,%.3f', $lat, $lng);
        if (is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        // geo_coordinates is a JSON string ({"lat": …, "lng": …}); a malformed one is skipped, not an error.
        $coord = fn (string $k) => $sqlite
            ? "CAST(CASE WHEN json_valid(properties.geo_coordinates) THEN json_extract(properties.geo_coordinates, '$.{$k}') END AS REAL)"
            : "CAST(CASE WHEN JSON_VALID(properties.geo_coordinates) THEN JSON_UNQUOTE(JSON_EXTRACT(properties.geo_coordinates, '$.{$k}')) END AS DECIMAL(11,7))";
        $d = 0.015; // ≈ 1.6 km
        try {
            $rows = DB::table('properties')
                ->leftJoin('barangays as addr_b', 'addr_b.id', '=', 'properties.address_id')
                ->join('barangays as eff_b', 'eff_b.id', '=', DB::raw(
                    'COALESCE(properties.geo_barangay_id, '
                    .'CASE WHEN properties.geo_city_id IS NULL OR addr_b.city_id = properties.geo_city_id '
                    .'THEN properties.address_id ELSE NULL END)'
                ))
                ->join('cities', 'cities.id', '=', 'eff_b.city_id')
                ->join('provinces', 'provinces.id', '=', 'cities.province_id')
                ->whereNull('properties.deleted_at')
                ->whereNotNull('properties.geo_coordinates')
                ->whereRaw($coord('lat').' BETWEEN ? AND ?', [$lat - $d, $lat + $d])
                ->whereRaw($coord('lng').' BETWEEN ? AND ?', [$lng - $d, $lng + $d])
                ->limit(500)
                ->get([DB::raw($coord('lat').' as lat'), DB::raw($coord('lng').' as lng'), 'eff_b.name as barangay', 'cities.name as city', 'provinces.name as province']);
        } catch (\Throwable) {
            return null;
        }
        $near = [];
        foreach ($rows as $r) {
            $m = NearbyPlacesFinder::metres($lat, $lng, (float) $r->lat, (float) $r->lng);
            if ($m <= 1500) {
                $near[] = ['m' => $m, 'key' => $r->province.'|'.$r->city.'|'.$r->barangay];
            }
        }
        if ($near === []) {
            return null;
        }
        usort($near, fn (array $a, array $b) => $a['m'] <=> $b['m']);
        $votes = [];
        foreach (array_slice($near, 0, 9) as $n) {
            $votes[$n['key']] = ($votes[$n['key']] ?? 0) + 1 / ($n['m'] + 75);
        }
        arsort($votes);
        [$province, $city, $barangay] = explode('|', (string) array_key_first($votes));
        $hit = ['province' => $province, 'city' => $city, 'barangay' => $barangay, 'street' => null, 'how' => 'listings'];
        Cache::put($key, $hit, now()->addDay());

        return $hit;
    }

    /** "Lahug vs Banilad vs Talamban": each place's typical value (and per class, for a barangay), side by side. */
    private function compareStream(array $places, $req): StreamedResponse
    {
        $items = [];
        $missing = [];
        foreach (array_slice($places, 0, 4) as $p) {
            $said = trim(implode(', ', array_filter([$p['barangay'], $p['city']]))) ?: $p['province'];
            $place = $this->resolve($p);
            $city = $place !== null ? $this->zonal->city($place['province'], $place['city']) : null;
            $item = $city !== null ? $this->placeStats($place, $city) : null;
            if ($item === null) {
                $missing[] = $said;
            } elseif (! in_array($item['label'], array_column($items, 'label'), true)) {
                $items[] = $item;
            }
        }
        if (count($items) < 2) {
            AsaQuestionLog::outcome($req, 'no_data', implode(' vs ', array_map(fn ($p) => $p['barangay'] ?: $p['city'], $places)));

            return $this->empty($missing !== []
                ? sprintf("I couldn't find %s in the BIR zonal value tables, so I can't compare them. Check the spelling, or name the city each one is in.", implode(' and ', array_map(fn (string $m) => "**{$m}**", $missing)))
                : 'Name two or more different places to compare — for example **"zonal value Lahug vs Banilad vs Talamban"**.', $req);
        }
        // One city: the barangays by their own names; several: "Lahug, Cebu City".
        $oneCity = count(array_unique(array_column($items, 'city'))) === 1;
        foreach ($items as &$item) {
            $item['name'] = $oneCity || $item['scope'] === 'city' ? $item['short'] : $item['label'];
        }
        unset($item);
        $ranked = $items;
        usort($ranked, fn (array $a, array $b) => $b['stats']['median'] <=> $a['stats']['median']);
        $top = $ranked[0];
        $low = $ranked[count($ranked) - 1];

        $lines = [];
        $lines[] = 'Typical (median) BIR zonal values per sqm: '.implode(' · ', array_map(fn (array $i) => sprintf('**%s %s**', $i['name'], self::peso($i['stats']['median'])), $ranked)).'.';
        $ratio = $low['stats']['median'] > 0 ? $top['stats']['median'] / $low['stats']['median'] : null;
        if ($ratio !== null && $ratio >= 1.05) {
            $lines[] = sprintf('**%s** is the highest — **%s×** %s.', $top['name'], self::ratioText($ratio), $low['name']);
        } elseif ($ratio !== null) {
            $lines[] = 'Their typical values are about the same.';
        }
        // Per class, only where it changes the order (the panel has the full table).
        foreach (['residential' => 'residential land', 'condo' => 'residential condos', 'commercial' => 'commercial land'] as $k => $label) {
            $with = array_values(array_filter($ranked, fn (array $i) => ($i['classes'][$k] ?? null) !== null));
            usort($with, fn (array $a, array $b) => $b['classes'][$k] <=> $a['classes'][$k]);
            if (count($with) >= 2 && $with[0]['name'] !== $top['name']) {
                $lines[] = sprintf('For %s, **%s** is highest (%s).', $label, $with[0]['name'], self::peso($with[0]['classes'][$k]));
            }
        }
        if ($missing !== []) {
            $lines[] = sprintf("I couldn't find %s in the BIR tables.", implode(' or ', array_map(fn (string $m) => "**{$m}**", $missing)));
        }
        $lines[] = 'The table below has each one by land class — tap a place for every street record.';
        $lines[] = '';
        $lines[] = '_Source: zonalvalue.ph. BIR zonal values are for tax purposes and may differ from market prices._';
        $label = implode(' vs ', array_column($items, 'name'));
        AsaQuestionLog::outcome($req, 'answered', mb_substr($label, 0, 120));

        return $this->streamInsight('zonal', 'zonal', [
            'scope' => 'compare',
            'label' => $label,
            'places' => array_map(fn (array $i) => array_intersect_key($i, array_flip(['name', 'label', 'scope', 'stats', 'classes', 'prompt'])), $items),
            'stats' => null,
            'source' => ZonalValueService::SOURCE,
            'source_url' => 'https://zonalvalue.ph',
            'disclaimer' => ZonalValueService::DISCLAIMER,
        ], implode("\n", $lines), array_map(fn (array $i) => ['label' => ($i['scope'] === 'city' ? 'Zonal values across ' : 'All streets in ').$i['name'], 'prompt' => $i['prompt']], $items), $req);
    }

    /**
     * One place's figures for a side-by-side: a barangay (with its typical residential, condo and
     * commercial rates), a district the BIR files under its streets ("BGC"), or a whole city.
     *
     * @return array{label: string, short: string, city: string, scope: string, stats: array, classes: ?array, prompt: string}|null
     */
    private function placeStats(array $place, array $city): ?array
    {
        $cityName = ZonalValueService::title($city['city']);
        $rows = [];
        $stats = null;
        if ($place['barangay'] !== null) {
            foreach ($city['barangays'] as $b) {
                if ($b['name'] === $place['barangay']) {
                    $stats = array_intersect_key($b, array_flip(['count', 'min', 'max', 'median']));
                    break;
                }
            }
            $rows = $this->zonal->streets($place['province'], $place['city'], $place['barangay'], null, self::ROW_CAP)['rows'] ?? [];
            $stats ??= ZonalValueService::statsOf(array_column($rows, 'value'));
            $short = ZonalValueService::title($place['barangay']);
            $scope = 'barangay';
            $prompt = "Show all zonal values in {$short}, {$cityName}";
        } elseif ($place['wanted'] !== '') {
            foreach (self::streetQueries($place['wanted']) as $q) {
                $rows = $this->zonal->streets($place['province'], $place['city'], null, $q, self::ROW_CAP)['rows'] ?? [];
                if ($rows !== []) {
                    break;
                }
            }
            $stats = ZonalValueService::statsOf(array_column($rows, 'value'));
            $short = $place['wanted'];
            $scope = 'district';
            $prompt = "What is the zonal value of {$short}, {$cityName}?";
        }
        if ($stats === null) {
            $rows = [];
            $stats = $city['stats'] ?? ZonalValueService::statsOf(array_column($city['barangays'], 'median'));
            $short = $cityName;
            $scope = 'city';
            $prompt = "What is the zonal value in {$cityName}?";
        }
        if ($stats === null) {
            return null;
        }
        $classes = null;
        if ($rows !== []) {
            foreach (['residential' => 'residential', 'condo' => 'residential condominium', 'commercial' => 'commercial'] as $k => $class) {
                $values = array_column(array_filter($rows, fn (array $r) => self::rowIs($r, $class)), 'value');
                $classes[$k] = $values === [] ? null : ZonalValueService::statsOf($values)['median'];
            }
        }

        return [
            'label' => $scope === 'city' ? $cityName : "{$short}, {$cityName}",
            'short' => $short,
            'city' => $cityName,
            'scope' => $scope,
            'stats' => $stats,
            'classes' => $classes,
            'prompt' => $prompt,
        ];
    }

    /**
     * What our listings for sale in a barangay ask per sqm next to the zonal rate of the same kind of
     * property (MARKET_KINDS), each kind with at least MARKET_MIN listings and a zonal rate.
     *
     * @return list<array{key: string, label: string, area: string, listings: int, asking: float, zonal: float, zonal_label: string, ratio: float}>
     */
    private function market(array $place, array $rows): array
    {
        if ($rows === [] || $place['barangay'] === null) {
            return [];
        }
        $ours = $this->guidePlace($place);
        if ($ours === null) {
            return [];
        }
        try {
            $listings = array_values(array_filter($this->guide->rows((int) $ours['city_id']), fn (array $r) => $r['category'] === 'For Sale' && $r['ppsqm'] !== null && $r['barangay_id'] === $ours['barangay_id']));
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach (self::MARKET_KINDS as $k) {
            $asks = array_column(array_filter($listings, fn (array $r) => $r['type'] === $k['type'] && ($k['subtypes'] === null || in_array($r['subtype'], $k['subtypes'], true))), 'ppsqm');
            if (count($asks) < self::MARKET_MIN) {
                continue;
            }
            $zonal = ZonalValueService::statsOf(array_column(array_filter($rows, fn (array $r) => self::rowIs($r, $k['class'])), 'value'));
            $asking = PriceGuideService::percentileOf($asks, 0.5);
            if ($zonal === null || $asking === null || $zonal['median'] <= 0) {
                continue;
            }
            $out[] = [
                'key' => $k['key'],
                'label' => $k['label'],
                'area' => $k['area'],
                'listings' => count($asks),
                'asking' => round($asking),
                'zonal' => $zonal['median'],
                'zonal_label' => ucfirst($k['class']),
                'ratio' => round($asking / $zonal['median'], 2),
            ];
        }

        return $out;
    }

    /**
     * Zonal vs asking for a city: the (up to) three barangays where we have the most condos and lots
     * for sale, each with its own street records.
     *
     * @return list<array{barangay: string, items: list<array>}>
     */
    private function marketByBarangay(array $city): array
    {
        $ours = $this->guidePlace(['province' => $city['province'], 'city' => $city['city'], 'barangay' => null]);
        if ($ours === null) {
            return [];
        }
        try {
            $rows = $this->guide->rows((int) $ours['city_id']);
        } catch (\Throwable) {
            return [];
        }
        $counts = [];
        foreach ($rows as $r) {
            if ($r['category'] !== 'For Sale' || $r['ppsqm'] === null || $r['barangay'] === null) {
                continue;
            }
            foreach (self::MARKET_KINDS as $k) {
                if ($r['type'] === $k['type'] && ($k['subtypes'] === null || in_array($r['subtype'], $k['subtypes'], true))) {
                    $counts[$r['barangay']] = ($counts[$r['barangay']] ?? 0) + 1;
                }
            }
        }
        arsort($counts);
        $bir = array_column($city['barangays'], 'name');
        $out = [];
        foreach (array_slice(array_keys($counts), 0, 6) as $ourName) {
            $want = ZonalValueService::norm((string) $ourName);
            $match = null;
            foreach ($bir as $name) {
                if (ZonalValueService::norm($name) === $want || trim(ZonalValueService::norm((string) preg_replace('/\(.*?\)/', '', $name))) === $want) {
                    $match = $name;
                    break;
                }
            }
            if ($match === null) {
                continue;
            }
            $place = ['province' => $city['province'], 'city' => $city['city'], 'barangay' => $match];
            $items = $this->market($place, $this->zonal->streets($city['province'], $city['city'], $match, null, self::ROW_CAP)['rows'] ?? []);
            if ($items !== []) {
                $out[] = ['barangay' => $match, 'items' => $items];
            }
            if (count($out) === 3) {
                break;
            }
        }

        return $out;
    }

    /** Our price-guide place for a BIR city or barangay — null when we can't be sure it is the same one. */
    private function guidePlace(array $place): ?array
    {
        try {
            $ours = $this->price->resolvePlace(['city' => ZonalValueService::title($place['city']), 'barangay' => $place['barangay'] !== null ? ZonalValueService::title($place['barangay']) : '']);
        } catch (\Throwable) {
            return null; // the comparison is extra; the zonal answer stands without it
        }
        if ($ours === null || ! self::sameName((string) $ours['city'], $place['city'])) {
            return null;
        }
        if (($place['barangay'] !== null) !== (($ours['barangay'] ?? null) !== null)) {
            return null;
        }

        return $ours;
    }

    /** "condos **₱160,000** vs ₱115,000 (**1.4×**) · residential lots …" */
    private static function marketParts(array $items): string
    {
        return implode(' · ', array_map(fn (array $m) => sprintf('%s **%s** vs %s (**%s×**)', mb_strtolower($m['label']), self::peso($m['asking']), self::peso($m['zonal']), self::ratioText($m['ratio'])), $items));
    }

    private static function ratioText(float $r): string
    {
        return $r >= 10 ? number_format($r) : number_format($r, 1);
    }

    /** "300", "45.5" — a size as people write it. */
    private static function sqm(float $v): string
    {
        return floor($v) === $v ? number_format($v) : number_format($v, 1);
    }

    /** "₱24,000 – ₱200,000", or one figure when the range is a single value. */
    private static function range(float|int $min, float|int $max): string
    {
        return round($min) === round($max) ? self::peso($min) : self::peso($min).' – '.self::peso($max);
    }

    /** "₱56,000" — whole pesos (zonal values are per sqm, the decimals are noise). */
    private static function peso(float|int $v): string
    {
        return '₱'.number_format(round($v));
    }
}
