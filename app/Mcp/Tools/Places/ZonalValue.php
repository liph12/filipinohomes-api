<?php

namespace App\Mcp\Tools\Places;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\OpenAI\ZonalCommandService;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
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
#[Description('The BIR zonal value (the government\'s value per square metre for tax purposes, from zonalvalue.ph) of a place in the Philippines: a city or municipality (every barangay, highest first), a barangay (its street, subdivision and condominium records by land class), or a street, subdivision or condominium building (searched across its city). Give area_sqm for the zonal value of a lot or unit of that size, price for the sale taxes (capital gains tax 6% and documentary stamp tax 1.5% on the higher of the price and the zonal value, transfer tax up to 0.75%), or listing_id for a Filipino Homes listing\'s own zonal value. A province alone lists its cities. To compare places, call it once for each. Read-only.')]
final class ZonalValue extends FhTool
{
    /** The land classes a caller may narrow to (ZonalCommandService::rowIs() reads them). */
    private const CLASSES = ['residential', 'commercial', 'condominium', 'residential condominium', 'commercial condominium', 'agricultural', 'industrial'];

    private const NAME_MAX = 120;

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
            'listing_id' => $schema->integer()->min(1)->description('A Filipino Homes listing\'s id, for the zonal value of the listing itself: its place, land class, area and asking price are the listing\'s. The other arguments are then not used.'),
            'asking_prices' => $schema->boolean()->description('Also set what Filipino Homes listings for sale ask per sqm against the zonal value, for a city (its barangays with the most listings). A barangay answer has it whenever there are enough listings.'),
            'records' => $schema->integer()->min(1)->max(self::RECORDS_MAX)->default(self::RECORDS)->description('How many street records to return, highest value first (default '.self::RECORDS.', up to '.self::RECORDS_MAX.').'),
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
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'asking_prices' => ['nullable', 'boolean'],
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
        ];
        // A street is looked for in the barangay named with it first, then across the city.
        $asked['in_barangay'] = $asked['barangay'] !== '';

        if ($asked['city'] === '' && $asked['barangay'] === '' && $asked['street'] === '') {
            if ($asked['province'] === '') {
                throw new InvalidArgumentException('Name a place: a city or municipality, a barangay, or a street or building with its city. Or give a listing_id.');
            }

            return $this->province($zonal, $asked['province']);
        }

        $found = $zonal->lookup($asked);
        if ($found['insight'] === null) {
            throw $found['reason'] === 'unavailable'
                ? new RuntimeException("zonalvalue.ph did not answer for {$found['where']} just now. Try again in a minute, or see https://zonalvalue.ph.")
                : new InvalidArgumentException("The BIR zonal value tables have no place called {$found['where']}. Check the spelling, or give the city or municipality it is in.");
        }

        $answer = $this->place($found['insight']['data'], $limit);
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
            $out['sale_taxes'] = null;
            $out['tax_note'] = 'It is for rent, so no sale taxes apply.';
        } elseif ($e['assume']) {
            $out['sale_taxes'] = null;
            $out['tax_note'] = 'Its price is the cash-out of an assume-balance deal, not the home\'s price, so it is not a base for the sale taxes.';
        } elseif ($low !== null || $price !== null) {
            $out['sale_taxes'] = self::taxes($e['rates'], $price, $low, $high, $basis !== 'record' && $basis !== 'pick');
        }
        if ($e['land_only']) {
            $out['land_only'] = 'That is the land only: the house itself is valued separately by the city assessor.';
        }

        return $out;
    }

    /**
     * The sale taxes on the higher of the price and the zonal value: one set when that is one figure, the lowest and the
     * highest when the rate is still to be picked, and "at least" on the price when the size is not known.
     *
     * @param  array{cgt: float, dst: float, transfer: float}  $rates  percent
     * @return array<string, mixed>
     */
    private static function taxes(array $rates, ?float $price, ?float $low, ?float $high, bool $about): array
    {
        $on = fn (float $base, string $what): array => [
            'computed_on' => $what,
            'base' => round($base, 2),
            'capital_gains_tax' => round($base * $rates['cgt'] / 100, 2),
            'documentary_stamp_tax' => round($base * $rates['dst'] / 100, 2),
            'transfer_tax_up_to' => round($base * $rates['transfer'] / 100, 2),
        ];
        $pick = fn (float $zonal): array => $price !== null && $price >= $zonal ? $on($price, 'price') : $on($zonal, $about ? 'zonal value (about)' : 'zonal value');
        $out = ['rates_percent' => ['capital_gains_tax' => $rates['cgt'], 'documentary_stamp_tax' => $rates['dst'], 'transfer_tax_up_to' => $rates['transfer']]];

        if ($low === null) {
            return $out + $on((float) $price, 'price') + ['at_least' => true, 'note' => 'Without the area the zonal value of the property is not known: if it is higher than the price, the taxes are computed on it instead.'];
        }
        if ($low === $high || ($price !== null && $price >= $high)) {
            return $out + $pick($high);
        }

        return $out + ['lowest' => $pick($low), 'highest' => $pick($high), 'note' => 'The taxes depend on which rate is the property\'s.'];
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

    /** The panel's note without its bold marks. */
    private static function plain(string $text): string
    {
        return str_replace('**', '', $text);
    }
}
