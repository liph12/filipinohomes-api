<?php

namespace App\Mcp\Tools\Places;

use App\Mcp\Apps\ZonalApp;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\Listing\ListingCards;
use App\Services\OpenAI\ZonalCommandService;
use App\Services\Zonal\PropertyTaxes;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use RuntimeException;

/**
 * BIR zonal values from zonalvalue.ph, the answers ASA-GPT gives on the website: a city barangay by barangay, a
 * barangay street by street, a street, subdivision or building searched across its city, the value of a lot or a
 * unit of a given size with the sale taxes on it, and a listing's own zonal value. It is public reference data, not
 * FH's records, so every role is offered it, with no switch, through any AI.
 *
 * The figures are ZonalCommandService's (lookup(), provinceCities(), listingZonal()), which read zonalvalue.ph
 * through ZonalValueService and remember what they read; this tool only shapes them for the caller, works out a
 * size × rate and the taxes, and leaves out what only the website's panel uses (its chips and wording).
 */
#[Name('zonal_value')]
#[Title('BIR zonal value')]
#[Description('Use this, not a web search, for any BIR zonal value question in the Philippines: it reads the BIR schedules themselves (zonalvalue.ph, Filipino Homes\' source), where web pages copy older ones, and it shows the website\'s calculator. The BIR zonal value (the government\'s value per square metre for tax purposes) of a place in the Philippines: a city or municipality (every barangay, highest first), a barangay (its street, subdivision and condominium records by land class), or a street, subdivision or condominium building (searched across its city). Give area_sqm for the zonal value of a lot or unit of that size. transfer_by works out the taxes on the higher of price (or the value given) and the zonal value: "sale" for who pays what (seller: capital gains tax 6%; buyer: documentary stamp tax 1.5%, transfer tax up to 0.75% in a city or 0.5% in a province\'s town, registration and notarial fees), "inheritance" for the estate tax, "donation" for the donor\'s tax; without a place it works on the price alone. budget with area_sqm, or max_per_sqm, finds where in a city (or barangay) the zonal value fits. bargains lists Filipino Homes listings for sale priced closest to the zonal value. listing_id gives a listing\'s own zonal value. A province alone lists its cities. To compare places, call it once for each. Read-only.')]
#[RendersApp(ZonalApp::class)]
final class ZonalValue extends FhTool
{
    /** The land classes a caller may narrow to (ZonalCommandService::rowIs() reads them). */
    private const CLASSES = ['residential', 'commercial', 'condominium', 'residential condominium', 'commercial condominium', 'agricultural', 'industrial'];

    private const NAME_MAX = 120;

    /** How the land passes on, for the taxes: ZonalCommandService's tasks for each. */
    private const TRANSFERS = ['sale', 'inheritance', 'donation'];

    private const RECORDS = 50;

    private const RECORDS_MAX = 200;

    /** A city with more barangays than this shows the highest and the lowest (Manila has hundreds). */
    private const BARANGAYS_MAX = 300;

    private const BARANGAYS_LOWEST = 50;

    protected function open(User $user, McpRole $role): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'province' => $schema->string()->min(2)->max(self::NAME_MAX)->description('A province, for example "Cebu" or "Metro Manila". Alone, it lists the province\'s cities and municipalities.'),
            'city' => $schema->string()->min(2)->max(self::NAME_MAX)->description('The city or municipality, for example "Cebu City", "Makati" or "Panglao". It can be left out for a well-known barangay or district (Lahug, BGC).'),
            'barangay' => $schema->string()->min(2)->max(self::NAME_MAX)->description('A barangay, or a district or village the person names (Lahug, BGC, Salcedo Village).'),
            'street' => $schema->string()->min(2)->max(self::NAME_MAX)->description('A street, road, subdivision or condominium building, for example "Gorordo Avenue" or "Avida Towers Riala". Give its city too.'),
            'land_class' => $schema->string()->enum(self::CLASSES)->description('Only this land class. A lot or a house and lot is residential (the house itself is not in the zonal value), a condo unit is residential condominium, an office unit commercial condominium. Leave out for every class.'),
            'area_sqm' => $schema->number()->min(1)->max(10000000)->description('The lot area (land, a house and lot) or the floor area (a condo or office unit) in square metres, for the zonal value of that size.'),
            'price' => $schema->number()->min(1)->max(100000000000)->description('A selling price in pesos, for the sale taxes and how it compares with the zonal value.'),
            'latitude' => $schema->number()->min(4)->max(22)->description('A point\'s latitude, with longitude, for the zonal value where it is (a pin, or the numbers in a Google Maps link: ".../@10.3304,123.9066,..." or "?q=10.3304,123.9066"). A short maps.app.goo.gl link has none in it: ask for the coordinates or the long link.'),
            'longitude' => $schema->number()->min(116)->max(127)->description('The point\'s longitude, with latitude.'),
            'listing' => $schema->string()->min(3)->max(300)->description('A Filipino Homes listing by its link on the website ("https://filipinohomes.com/japanese-inspired-2-storey-homes-design") or the last part of it, for its own zonal value, as listing_id does.'),
            'listing_id' => $schema->integer()->min(1)->description('A Filipino Homes listing\'s id, for the zonal value of the listing itself: its place, land class, area and asking price are the listing\'s. The other arguments are then not used.'),
            'asking_prices' => $schema->boolean()->description('Also set what Filipino Homes listings for sale ask per sqm against the zonal value, for a city (its barangays with the most listings). A barangay answer has it whenever there are enough listings.'),
            'transfer_by' => $schema->string()->enum(self::TRANSFERS)->description('The taxes to work out: "sale" (who pays what), "inheritance" (estate tax, for a death from 2018 on) or "donation" (donor\'s tax). With area_sqm, or a price (the value given for an inheritance or a donation).'),
            'conjugal' => $schema->boolean()->description('For an inheritance or a donation: the land was owned with a husband or wife who is alive (conjugal or community property), so half is theirs.'),
            'family_home' => $schema->boolean()->description('For an inheritance: it was the family home of the person who died (a deduction of up to ₱10,000,000).'),
            'budget' => $schema->number()->min(10000)->max(100000000000)->description('A total budget in pesos: with area_sqm, where in the city (or barangay) the zonal value of that size fits it.'),
            'max_per_sqm' => $schema->number()->min(1)->max(10000000)->description('A ceiling in pesos per sqm: where in the city (or barangay) the zonal value is at or below it.'),
            'bargains' => $schema->boolean()->description('List the Filipino Homes condos and lots for sale in the city (or barangay) priced closest to their zonal value, and how many were left out as prices to check.'),
            'records' => $schema->integer()->min(1)->max(self::RECORDS_MAX)->default(self::RECORDS)->description('How many street records (for a budget, barangays) to return, highest value first (default '.self::RECORDS.', up to '.self::RECORDS_MAX.').'),
        ];
    }

    protected function rules(): array
    {
        $name = ['nullable', 'string', 'min:2', 'max:'.self::NAME_MAX];

        return [
            'province' => $name,
            'city' => $name,
            'barangay' => $name,
            'street' => $name,
            'land_class' => ['nullable', 'string', Rule::in(self::CLASSES)],
            'area_sqm' => ['nullable', 'numeric', 'min:1', 'max:10000000'],
            'price' => ['nullable', 'numeric', 'min:1', 'max:100000000000'],
            'latitude' => ['nullable', 'numeric', 'min:4', 'max:22', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'min:116', 'max:127', 'required_with:latitude'],
            'listing' => ['nullable', 'string', 'min:3', 'max:300'],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'asking_prices' => ['nullable', 'boolean'],
            'transfer_by' => ['nullable', 'string', Rule::in(self::TRANSFERS)],
            'conjugal' => ['nullable', 'boolean'],
            'family_home' => ['nullable', 'boolean'],
            'budget' => ['nullable', 'numeric', 'min:10000', 'max:100000000000'],
            'max_per_sqm' => ['nullable', 'numeric', 'min:1', 'max:10000000'],
            'bargains' => ['nullable', 'boolean'],
            'records' => ['nullable', 'integer', 'min:1', 'max:'.self::RECORDS_MAX],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        if (! app(ZonalValueService::class)->configured()) {
            throw new RuntimeException('BIR zonal values are not available right now. They can be looked up on https://zonalvalue.ph.');
        }
        $zonal = app(ZonalCommandService::class);
        $limit = (int) ($input['records'] ?? self::RECORDS);

        if (isset($input['listing']) && ! isset($input['listing_id'])) {
            $id = $zonal->listingIdBySlug(self::slugOf((string) $input['listing']));
            if ($id === null) {
                throw new InvalidArgumentException('No Filipino Homes listing has that link. Give its whole link from the website, or its id.');
            }
            $input['listing_id'] = $id;
        }
        if (isset($input['listing_id'])) {
            return $this->listing($zonal, (int) $input['listing_id'], $limit);
        }

        $text = fn (string $key): string => trim((string) ($input[$key] ?? ''));
        $asked = [
            'province' => $text('province'),
            'city' => $text('city'),
            'barangay' => $text('barangay'),
            'street' => $text('street'),
            'land_class' => (string) ($input['land_class'] ?? ''),
            'show_all' => false,
            'area_sqm' => (float) ($input['area_sqm'] ?? 0),
            'price' => (float) ($input['price'] ?? 0),
            'places' => [],
            'vs_market' => (bool) ($input['asking_prices'] ?? false),
            'task' => match (true) {
                (bool) ($input['bargains'] ?? false) => 'bargains',
                isset($input['budget']) || isset($input['max_per_sqm']) => 'budget',
                default => match ($input['transfer_by'] ?? null) {
                    'sale' => 'sale_costs',
                    'inheritance' => 'estate',
                    'donation' => 'donation',
                    default => 'value',
                },
            },
            'budget' => (float) ($input['budget'] ?? 0),
            'max_per_sqm' => (float) ($input['max_per_sqm'] ?? 0),
            'conjugal' => (bool) ($input['conjugal'] ?? false),
            'family_home' => (bool) ($input['family_home'] ?? false),
        ];
        // A point (a pin, a map link's coordinates): its barangay, and its street when Google's address has one.
        $located = null;
        if (isset($input['latitude'], $input['longitude'])) {
            $at = $zonal->placeAtPoint((float) $input['latitude'], (float) $input['longitude']);
            if ($at === null) {
                throw new InvalidArgumentException('That point is not near any listing of ours and the server cannot look its address up, so its barangay is not known. Give the barangay or the street and the city.');
            }
            $asked = ['province' => $at['province'], 'city' => $at['city'], 'barangay' => $at['barangay'], 'street' => (string) ($at['street'] ?? '')] + $asked;
            $located = [
                'latitude' => (float) $input['latitude'],
                'longitude' => (float) $input['longitude'],
                'found' => array_filter(['barangay' => $at['barangay'], 'city' => $at['city'], 'street' => $at['street']]),
                'how' => $at['how'] === 'map'
                    ? 'From the address Google gives for the point.'
                    : 'From the barangay of our listings nearest the point (within 1.5 km), not its exact address: check the barangay with the person, and ask for the street for its exact rate.',
            ];
        }
        // A street is looked for in the barangay named with it first, then across the city.
        $asked['in_barangay'] = $asked['barangay'] !== '';

        if ($asked['task'] === 'budget' && $asked['max_per_sqm'] <= 0 && $asked['area_sqm'] <= 0) {
            throw new InvalidArgumentException('Give area_sqm with the budget (the size of the lot or unit), or max_per_sqm instead, to find where it fits.');
        }
        if ($asked['city'] === '' && $asked['barangay'] === '' && $asked['street'] === '') {
            if (in_array($asked['task'], ['sale_costs', 'estate', 'donation'], true) && $asked['price'] > 0) {
                return $this->taxOnly($asked);
            }
            if ($asked['province'] === '') {
                throw new InvalidArgumentException('Name a place: a city or municipality, a barangay, or a street or building with its city. Or give a listing_id, or a price with transfer_by for the taxes alone.');
            }

            return $this->province($zonal, $asked['province']);
        }

        $found = $zonal->lookup($asked);
        if ($found['insight'] === null) {
            throw match ($found['reason']) {
                'unavailable' => new RuntimeException("zonalvalue.ph did not answer for {$found['where']} just now. Try again in a minute, or see https://zonalvalue.ph."),
                'needs' => new InvalidArgumentException(self::plain($found['text'])),
                default => new InvalidArgumentException("The BIR zonal value tables have no place called {$found['where']}. Check the spelling, or give the city or municipality it is in."),
            };
        }

        $answer = $this->place($found['insight']['data'], $limit);
        if ($located !== null) {
            $answer = ['located' => $located] + $answer;
        }
        if ($asked['city'] === '' && $asked['street'] !== '' && $located === null) {
            $answer['notes'][] = sprintf('No city was given: %s is where our developments list has %s.', $answer['city'], $asked['street']);
        }
        if ($answer['scope'] === 'city' && $asked['area_sqm'] > 0) {
            $answer['notes'][] = 'A zonal value for a size needs the barangay, or the street or building: a city\'s values run too wide. Ask again with one.';
        }

        return $answer;
    }

    /** @return array<string, mixed> */
    private function province(ZonalCommandService $zonal, string $province): array
    {
        $found = $zonal->provinceCities($province);
        if ($found === null) {
            throw new InvalidArgumentException("The BIR zonal value tables have no province called {$province}. Check the spelling, or name the city or municipality.");
        }

        return [
            'scope' => 'province',
            'place' => $found['province'],
            'cities' => $found['cities'],
            'notes' => ['Zonal values are set per city and barangay. Ask again with one of these cities, and a barangay or street for a closer figure.'],
        ] + self::source(null);
    }

    /**
     * A city, barangay or street answer (the insight's panel data), shaped for the caller.
     *
     * @return array<string, mixed>
     */
    private function place(array $d, int $limit): array
    {
        $place = $d['place'];
        $class = $d['class_focus'];
        $out = [
            'scope' => $d['scope'],
            'place' => $d['label'],
            'province' => ZonalValueService::title($place['province']),
            'city' => ZonalValueService::title($place['city']),
            'barangay' => $place['barangay'] !== null ? ZonalValueService::title($place['barangay']) : null,
            'notes' => $d['note'] !== null ? [self::plain($d['note'])] : [],
            'per_sqm' => self::stats($d['stats']),
        ];
        if (! empty($d['classes'])) {
            $out['classes'] = array_map(fn (array $c): array => [
                'class' => $c['label'],
                'codes' => $c['codes'],
                'records' => $c['count'],
                'min' => $c['min'],
                'median' => $c['median'],
                'max' => $c['max'],
            ], $d['classes']);
        }
        if ($class !== null) {
            $out['land_class'] = $class;
        }

        $estimate = self::estimate($d['estimate'] ?? null);
        if ($estimate !== null) {
            $out['estimate'] = $estimate;
        }

        if (isset($d['barangays'])) {
            $barangays = array_map(fn (array $b): array => [
                'barangay' => ZonalValueService::title($b['name']),
                'records' => $b['count'],
                'min' => $b['min'],
                'median' => $b['median'],
                'max' => $b['max'],
            ], $d['barangays']);
            $out['barangays_total'] = count($barangays);
            if (count($barangays) > self::BARANGAYS_MAX) {
                $out['notes'][] = sprintf('The %d barangays with the highest and the %d with the lowest typical values are listed; %d in between are left out. Ask for a barangay by name for its own.', self::BARANGAYS_MAX - self::BARANGAYS_LOWEST, self::BARANGAYS_LOWEST, count($barangays) - self::BARANGAYS_MAX);
                $barangays = [...array_slice($barangays, 0, self::BARANGAYS_MAX - self::BARANGAYS_LOWEST), ...array_slice($barangays, -self::BARANGAYS_LOWEST)];
            }
            $out['barangays'] = $barangays;
        }

        if (isset($d['rows'])) {
            $rows = $d['rows'];
            if ($class !== null) {
                $rows = array_values(array_filter($rows, fn (array $r): bool => ZonalCommandService::rowIs(['code' => (string) ($r['c'] ?? '')], $class)));
            }
            $out['records_total'] = $d['rows_total'] ?? count($d['rows']);
            if ($class !== null) {
                $out['records_of_the_class'] = count($rows);
            }
            $out['records'] = self::records(array_slice($rows, 0, $limit));
            if (count($rows) > $limit) {
                $out['notes'][] = sprintf('The %d highest of %d records are listed. Ask with a street, a land class or more records for the rest.', $limit, count($rows));
            }
        }

        if (isset($d['budget'])) {
            $b = $d['budget'];
            $out['budget'] = [
                'budget' => $b['amount'],
                'area_sqm' => $b['area_sqm'],
                'max_per_sqm' => $b['max_per_sqm'],
                'class' => $b['class_label'],
                'records_within' => $b['fits'],
                'records_of_the_class' => $b['total'],
                'complete' => $b['complete'],
                'lowest' => $b['lowest'] !== null ? self::records([$b['lowest']])[0] : null,
                'barangays_within' => $b['barangay_count'] ?? count($b['barangays']),
                'barangays' => array_map(fn (array $g): array => [
                    'barangay' => ZonalValueService::title($g['name']),
                    'records_within' => $g['count'],
                    'min' => $g['min'],
                    'max' => $g['max'],
                    'highest_records' => self::records(array_slice($g['rows'], 0, 3)),
                ], array_slice($b['barangays'], 0, $limit)),
            ];
            if (! $b['complete']) {
                $out['notes'][] = 'Only the first records were read, so the counts are at least these.';
            }
            $out['notes'][] = 'The zonal value is the BIR\'s value for taxes, not the market price: listings usually ask more.';
        }
        if (isset($d['bargains'])) {
            $b = $d['bargains'];
            // Each listing's main photo, as its card on the website shows it.
            $cards = app(ListingCards::class)->of(array_column($b['items'], 'id'));
            $out['bargains'] = [
                'listings' => array_map(fn (array $it): array => [
                    'id' => $it['id'],
                    'name' => $it['name'],
                    'photo' => $cards[$it['id']]['photo'] ?? null,
                    // A live listing's public page, unless the last lock would break the address (a number in it).
                    'link' => RecordLinks::listingPublicPage($it['slug'], true),
                    'kind' => $it['kind'],
                    'barangay' => $it['barangay'],
                    'price' => $it['price'],
                    'area_sqm' => $it['area_sqm'],
                    'area_kind' => $it['area_kind'],
                    'asking_per_sqm' => $it['ppsqm'],
                    'zonal_per_sqm' => $it['zonal'],
                    'zonal_of' => $it['basis'] === 'record' ? 'its building or street' : 'the typical rate of its class in the barangay',
                    'asking_is_times_zonal' => $it['ratio'],
                ], $b['items']),
                'listings_checked' => $b['checked'],
                'barangays_checked' => $b['barangays'],
                'prices_to_check' => $b['to_check'],
                'prices_to_check_lowest' => $b['to_check_items'],
            ];
            $out['notes'][] = sprintf('Condos and lots for sale only (a house\'s price includes the house). A price under %s× its zonal value is a price to check (a down payment, a monthly or a typo), not a bargain, and so is a rent-to-own or assume-balance price.', $b['floor']);
        }

        $market = self::market($d['market'] ?? null);
        if ($market !== []) {
            $out['asking_vs_zonal'] = $market;
        }
        if (! empty($d['market_barangays'])) {
            $out['asking_vs_zonal'] = array_map(fn (array $m): array => [
                'barangay' => ZonalValueService::title($m['barangay']),
                'kinds' => self::market($m['items']),
            ], $d['market_barangays']);
        }

        return $out + self::source($d['source_url'] ?? null);
    }

    /**
     * A listing's own zonal value: its place, the record its building or street matches (or the rates of its class to
     * pick from), its size and asking price, and the taxes.
     *
     * @return array<string, mixed>
     */
    private function listing(ZonalCommandService $zonal, int $listingId, int $limit): array
    {
        $found = $zonal->listingZonal($listingId);
        if ($found === null) {
            throw new InvalidArgumentException('That listing is not public, or the BIR zonal value tables do not have its city. Ask with its barangay and city instead.');
        }
        $summary = $found['zonal'];
        $e = $found['estimate'];
        $stats = $summary['barangay_stats'] ?? $summary['city_stats'] ?? null;
        $out = [
            'scope' => 'listing',
            'place' => implode(', ', array_filter([
                $summary['barangay'] !== null ? ZonalValueService::title($summary['barangay']) : null,
                ZonalValueService::title($summary['city']),
            ])),
            'province' => ZonalValueService::title($summary['province']),
            'city' => ZonalValueService::title($summary['city']),
            'barangay' => $summary['barangay'] !== null ? ZonalValueService::title($summary['barangay']) : null,
            'notes' => [],
            'per_sqm' => $stats !== null ? self::stats($stats) : null,
        ];
        if ($summary['barangay'] === null) {
            $out['notes'][] = 'The BIR tables do not list the listing\'s barangay, so these are the city\'s values.';
        }
        if ($e === null) {
            $out['notes'][] = 'The BIR tables have no rate of this listing\'s land class in its barangay.';

            return $out + self::source($summary['source_url'] ?? null);
        }

        $out['listing'] = [
            'id' => $e['listing']['id'] ?? $listingId,
            'name' => $e['listing']['name'] ?? null,
            'kind' => $e['listing']['kind'] ?? null,
            'asking_price' => $e['listing']['asking'] ?? null,
        ];
        $out['estimate'] = self::estimate($e);
        if (($e['basis'] ?? null) === 'median') {
            $streets = $e['streets'] ?? [];
            $out['records_of_the_class'] = count($streets);
            $out['records'] = self::records(array_slice($streets, 0, $limit));
            if (($e['others'] ?? null) !== null) {
                $out['all_other_lots'] = self::records([$e['others']])[0];
                $out['notes'][] = 'A lot on none of the listed streets is valued at the "all other lots" rate.';
            }
        }

        return $out + self::source($summary['source_url'] ?? null);
    }

    /**
     * The estimate in numbers: the rate (one record, several to pick from, or the class median), the size × rate, and
     * the sale taxes on the higher of the price and the zonal value.
     *
     * @return array<string, mixed>|null
     */
    private static function estimate(?array $e): ?array
    {
        if ($e === null || ($e['class_label'] ?? null) === null) {
            return null;
        }
        $basis = $e['basis'];
        $area = $e['area_sqm'] !== null ? (float) $e['area_sqm'] : null;
        $price = $e['price'] !== null ? (float) $e['price'] : null;
        $rate = $basis === 'record' ? (float) $e['candidates'][0]['p'] : null;

        $out = [
            'class' => $e['class_label'],
            'basis' => $basis,
            'means' => match ($basis) {
                'record' => 'One BIR rate applies: this is the zonal value.',
                'pick' => 'The street or building has several BIR rates (by stretch, corner or interior lot, or class). Show them and ask which one is the property\'s.',
                default => 'No one record matched, so this is the typical rate of the class in the place, not the property\'s own. Say so, and ask for the street, subdivision or building.',
            },
            'rate_per_sqm' => $rate,
            'rates_per_sqm' => ['min' => $e['min'], 'median' => $e['median'], 'max' => $e['max'], 'records' => $e['count']],
            // What the chat box's calculator works from (PropertyTaxes' rates, the same as the website's panel).
            'purpose' => $e['purpose'] ?? 'sale',
            'conjugal' => (bool) ($e['conjugal'] ?? false),
            'family_home' => (bool) ($e['family_home'] ?? false),
            'tax_rates' => $e['rates'],
        ];
        if ($e['candidates'] !== []) {
            $out['records'] = self::records($e['candidates']);
        }
        $out['area_sqm'] = $area;
        $out['area_kind'] = $e['area_kind'];

        // The zonal value of the size: exact, a range to pick from, or about (the median).
        [$low, $high] = match (true) {
            $area === null => [null, null],
            $basis === 'record' => [$rate * $area, $rate * $area],
            $basis === 'pick' => [$e['min'] * $area, $e['max'] * $area],
            default => [$e['median'] * $area, $e['median'] * $area],
        };
        if ($low !== null) {
            $out['zonal_value'] = match ($basis) {
                'record' => round($low, 2),
                'pick' => ['min' => round($low, 2), 'max' => round($high, 2)],
                default => ['about' => round($low, 2), 'min' => round($e['min'] * $area, 2), 'max' => round($e['max'] * $area, 2)],
            };
        }
        if ($price !== null) {
            $out['price'] = $price;
            if ($low !== null && $low > 0) {
                $out['price_vs_zonal'] = $low === $high ? round($price / $low, 2) : ['min' => round($price / $high, 2), 'max' => round($price / $low, 2)];
            }
        }

        if ($e['rental']) {
            $out['taxes'] = null;
            $out['tax_note'] = 'It is for rent, so no sale taxes apply.';
        } elseif ($e['assume']) {
            $out['taxes'] = null;
            $out['tax_note'] = 'Its price is the cash-out of an assume-balance deal, not the home\'s price, so it is not a base for the sale taxes.';
        } elseif ($low !== null || $price !== null) {
            $out['taxes'] = self::taxes($e, $price, $low, $high, $basis !== 'record' && $basis !== 'pick');
        }
        if ($e['land_only']) {
            $out['land_only'] = 'That is the land only: the house itself is valued separately by the city assessor.';
        }

        return $out;
    }

    /**
     * The taxes for how the land passes on (the estimate's purpose: a sale, an inheritance or a donation), on the higher
     * of the price or value given and the zonal value: one set when that is one figure, the lowest and the highest when
     * the rate is still to be picked, and "at least" on the price when the size is not known. PropertyTaxes does the
     * arithmetic, as for ASA and the website's panel.
     *
     * @param  array<string, mixed>  $e  the estimate
     * @return array<string, mixed>
     */
    private static function taxes(array $e, ?float $price, ?float $low, ?float $high, bool $about): array
    {
        $purpose = (string) ($e['purpose'] ?? 'sale');
        $rates = $e['rates'];
        $transfer = (float) $rates['transfer'];
        $one = fn (float $zonal, bool $conjugal): array => match ($purpose) {
            'estate' => PropertyTaxes::estate(max($price ?? 0.0, $zonal), $conjugal, (bool) $e['family_home'], $transfer),
            'donation' => PropertyTaxes::donation(max($price ?? 0.0, $zonal), $conjugal, $transfer),
            default => (function () use ($zonal, $price, $transfer, $about): array {
                $sale = PropertyTaxes::sale($zonal, $price, $transfer);
                if ($about && $sale['computed_on'] === 'zonal value') {
                    $sale['computed_on'] = 'zonal value (about)';
                }

                return $sale;
            })(),
        };
        $out = ['kind' => match ($purpose) {
            'estate' => 'inheritance (estate tax)',
            'donation' => 'donation (donor\'s tax)',
            default => 'sale (who pays what)',
        }] + self::ratesFor($purpose, $rates);

        if ($low === null) {
            $out += $one(0.0, (bool) $e['conjugal']) + ['at_least' => true, 'note' => 'Without the area the zonal value of the property is not known: if it is higher than the price or value given, the taxes are computed on it instead.'];
        } elseif ($low === $high || ($price !== null && $price >= $high)) {
            $out += $one($high, (bool) $e['conjugal']);
        } else {
            $out += ['lowest' => $one($low, (bool) $e['conjugal']), 'highest' => $one($high, (bool) $e['conjugal']), 'note' => 'The taxes depend on which rate is the property\'s.'];
        }
        // Land owned with a living spouse is half theirs (an inheritance), or two gifts of half (a donation).
        if ($purpose !== 'sale' && ! $e['conjugal'] && ! isset($out['lowest'])) {
            $alt = $one($low ?? 0.0, true);
            if ($alt['tax'] !== ($out['tax'] ?? null)) {
                $out['if_conjugal'] = ['tax' => $alt['tax'], 'note' => $purpose === 'estate' ? 'If the land was conjugal with a spouse who is alive, only half is in the estate.' : 'If the land is conjugal, each spouse gives half, each with the ₱250,000 exemption.'];
            }
        }
        $out['notes'] = match ($purpose) {
            'estate' => ['Counts the land as the whole estate: other property is added and the ₱5M standard deduction is taken once.', 'The value is the one on the date of death (today\'s zonal value is used). A death before 2018 follows the old graduated rates.', 'The return is due within a year of the death; later, a 25% surcharge and 12% a year interest are added. With no tax due, the return is still filed for the eCAR that transfers the title.'],
            'donation' => ['Other gifts by the same donor in the same year are added.', 'Paid by the donor within 30 days of the deed of donation. With no tax due, the return is still filed for the eCAR that transfers the title.'],
            default => ['Who pays which is the custom; the deed of sale can say otherwise. The broker\'s commission (usually 3-5%) is the seller\'s.', 'A seller who is a developer or in the real-estate business pays VAT and withholding tax instead of capital gains tax.', 'Capital gains tax within 30 days of the notarized sale, documentary stamp tax by the 5th of the next month, transfer tax within 60 days.'],
        };

        return $out;
    }

    /**
     * The rates that apply, in words.
     *
     * @param  array<string, float|int>  $rates  PropertyTaxes::rates()
     * @return array<string, mixed>
     */
    private static function ratesFor(string $purpose, array $rates): array
    {
        return ['rates' => match ($purpose) {
            'estate' => ['estate_tax_percent' => $rates['estate'], 'standard_deduction' => $rates['estate_standard'], 'family_home_deduction_up_to' => $rates['family_home_cap'], 'transfer_tax_up_to_percent' => $rates['transfer'], 'registration_about_percent' => $rates['registration']],
            'donation' => ['donors_tax_percent' => $rates['donor'], 'exempt_per_donor_per_year' => $rates['donor_exempt'], 'transfer_tax_up_to_percent' => $rates['transfer'], 'registration_about_percent' => $rates['registration']],
            default => ['capital_gains_tax_percent' => $rates['cgt'], 'documentary_stamp_tax_percent' => $rates['dst'], 'transfer_tax_up_to_percent' => $rates['transfer'], 'registration_about_percent' => $rates['registration'], 'notarial_about_percent' => $rates['notarial']],
        }];
    }

    /**
     * A price (or the value of an inheritance or a gift) with no place: the taxes on it alone, at a city's transfer tax
     * ceiling, and a note that the zonal value counts instead when it is higher.
     *
     * @return array<string, mixed>
     */
    private function taxOnly(array $asked): array
    {
        $purpose = match ($asked['task']) {
            'estate', 'donation' => $asked['task'],
            default => 'sale',
        };
        $e = ['purpose' => $purpose, 'rates' => PropertyTaxes::rates(PropertyTaxes::TRANSFER_CITY), 'conjugal' => $asked['conjugal'], 'family_home' => $asked['family_home']];

        return [
            'scope' => 'taxes',
            'price' => $asked['price'],
            'taxes' => self::taxes($e, $asked['price'], null, null, false),
            'notes' => ['No place was given, so this is on the price or value alone, with the transfer tax at a city\'s ceiling (0.75%; up to 0.5% in a province\'s town). Give the place and the size for its zonal value, which counts instead when it is higher.'],
        ] + self::source(null);
    }

    /** @return array{min: float, median: float, max: float, records: int}|null */
    private static function stats(?array $stats): ?array
    {
        if ($stats === null) {
            return null;
        }

        return ['min' => $stats['min'], 'median' => $stats['median'], 'max' => $stats['max'], 'records' => (int) ($stats['count'] ?? 0)];
    }

    /**
     * Street records as ZonalCommandService keeps them (b barangay, s street, v vicinity, c class code, p value, n a
     * record that only names the street as a landmark), in words.
     *
     * @return list<array<string, mixed>>
     */
    private static function records(array $rows): array
    {
        return array_map(fn (array $r): array => array_filter([
            'barangay' => isset($r['b']) ? ZonalValueService::title((string) $r['b']) : null,
            'street' => $r['s'] ?? null,
            'vicinity' => $r['v'] ?? null,
            'class' => ZonalValueService::classOf((string) ($r['c'] ?? ''))['label'],
            'code' => $r['c'] ?? null,
            'per_sqm' => $r['p'] ?? null,
            'landmark_only' => isset($r['n']) ? true : null,
        ], fn (mixed $v): bool => $v !== null && $v !== ''), $rows);
    }

    /** @return list<array<string, mixed>> */
    private static function market(?array $items): array
    {
        return array_map(fn (array $m): array => [
            'kind' => $m['label'],
            'listings' => $m['listings'],
            'median_asking_per_sqm' => $m['asking'],
            'per_sqm_of' => $m['area'] === 'floor' ? 'floor area' : 'lot area',
            'zonal_median_per_sqm' => $m['zonal'],
            'zonal_class' => $m['zonal_label'],
            'asking_is_times_zonal' => $m['ratio'],
        ], $items ?? []);
    }

    /** @return array{source: string, page: string, disclaimer: string} */
    private static function source(?string $page): array
    {
        return ['source' => ZonalValueService::SOURCE, 'page' => $page ?? ZonalValueService::SOURCE_URL, 'disclaimer' => ZonalValueService::DISCLAIMER];
    }

    /** A listing's slug from its link ("https://filipinohomes.com/some-listing?x=1" → "some-listing") or the slug itself. */
    private static function slugOf(string $link): string
    {
        $path = (string) (parse_url(trim($link), PHP_URL_PATH) ?? trim($link));
        $parts = array_values(array_filter(explode('/', $path), fn (string $p) => $p !== ''));

        return strtolower((string) end($parts));
    }

    /** The panel's note without its bold marks. */
    private static function plain(string $text): string
    {
        return str_replace('**', '', $text);
    }
}
