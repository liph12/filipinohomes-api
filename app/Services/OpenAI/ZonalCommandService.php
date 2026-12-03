<?php

namespace App\Services\OpenAI;

use App\Models\Listing;
use App\Services\AI\Claude;
use App\Services\Zonal\ZonalValueService;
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
    private const TAX_RATES = ['cgt' => 6.0, 'dst' => 1.5, 'transfer' => 0.75];

    /** More records than this that fit are a table to tap, not a pick list. */
    private const MAX_CANDIDATES = 12;

    /** Words in a listing's project or address that never identify its street ("Tower", "Avenue"). */
    private const HINT_STOP = ['STREET', 'AVENUE', 'ROAD', 'DRIVE', 'BOULEVARD', 'HIGHWAY', 'LANE', 'EXTENSION', 'NATIONAL', 'SUBDIVISION', 'VILLAGE', 'HOMES', 'TOWER', 'TOWERS', 'CONDOMINIUM', 'CONDO', 'RESIDENCES', 'RESIDENCE', 'SUITES', 'PLACE', 'PHASE', 'BLOCK', 'UNIT', 'FLOOR', 'CITY', 'PROVINCE', 'BARANGAY', 'PHILIPPINES', 'NORTH', 'SOUTH', 'EAST', 'WEST', 'CENTRAL', 'POBLACION', 'PROPER', 'HOUSE', 'LAND', 'SALE', 'RENT', 'NEAR', 'ALONG', 'INSIDE', 'CORNER', 'BEHIND', 'FRONT', 'BESIDE'];

    private Claude $claude;

    public function __construct(private readonly ZonalValueService $zonal, private readonly PriceCommandService $price)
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

        // Only a province ("zonal value in Bohol"): ask for the city, with a few to tap.
        if ($asked['city'] === '' && $asked['barangay'] === '' && $asked['street'] === '' && $asked['province'] !== '') {
            return $this->askCity($asked['province'], $req);
        }
        if ($where === '') {
            AsaQuestionLog::outcome($req, 'no_data');

            return $this->empty('Which place would you like the BIR zonal values for? Name a city, a barangay or a street — for example **"What is the zonal value in Lahug, Cebu City?"** or **"zonal value of Gorordo Avenue, Cebu City"**.', $req);
        }

        $place = $this->resolve($asked);
        if ($place === null) {
            AsaQuestionLog::outcome($req, 'no_data', $where);

            return $this->empty("I couldn't find **{$where}** in the BIR zonal value tables. Check the spelling, or tell me the city or municipality it belongs to.", $req);
        }

        $city = $this->zonal->city($place['province'], $place['city']);
        if ($city === null) {
            AsaQuestionLog::outcome($req, 'no_data', ZonalValueService::title($place['city']));
            $url = ZonalValueService::pageUrl($place['city']);

            return $this->empty(sprintf("I couldn't get the BIR zonal values for **%s** just now. Try again in a minute, or see them on [zonalvalue.ph](%s).", ZonalValueService::title($place['city']), $url), $req);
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
                return $this->answer($insight, $req);
            }
            $note = sprintf('The BIR tables have no street or building named **%s** in %s, so here is %s as a whole.', $asked['street'], ZonalValueService::title($place['barangay'] ?? $place['city']), ZonalValueService::title($place['barangay'] ?? $place['city']));
        }
        if ($place['barangay'] !== null) {
            $insight = $this->barangayInsight($place, $city, $asked, $note);
            if ($insight !== null) {
                return $this->answer($insight, $req);
            }
        } elseif ($place['wanted'] !== '' && $note === null) {
            // A district or village the BIR files under its streets ("BGC", "Salcedo Village"): search for it.
            $insight = $this->streetInsight($place, $city, ['street' => $place['wanted']] + $asked);
            if ($insight !== null) {
                return $this->answer($insight, $req);
            }
            $note = sprintf("The BIR tables don't list a barangay named **%s** in %s, so here is the whole city.", $place['wanted'], ZonalValueService::title($place['city']));
        }

        return $this->answer($this->cityInsight($city, $asked, $note), $req);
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
        $asked = ['province' => '', 'city' => '', 'barangay' => '', 'street' => '', 'land_class' => $listing['class'], 'show_all' => false, 'area_sqm' => $listing['area'] ?? 0.0, 'price' => $listing['price'] ?? 0.0, 'in_barangay' => true];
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

        return null;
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
        $lines[] = 'Every barangay is in the table below — tap one to see all of its streets.';
        if (($asked['area_sqm'] ?? 0) > 0) {
            $lines[] = sprintf('Tell me the barangay or the street and I will work out the zonal value of your %s sqm there.', self::sqm((float) $asked['area_sqm']));
        }

        $first = $barangays[0]['name'] ?? null;
        $followUps = array_values(array_filter([
            $first !== null ? ['label' => 'All streets in '.ZonalValueService::title($first), 'prompt' => sprintf('Show all zonal values in %s, %s', ZonalValueService::title($first), $cityName)] : null,
            ['label' => "What homes ask in {$cityName}", 'prompt' => "How much are houses and condos for sale in {$cityName}?"],
            ['label' => "Properties in {$cityName}", 'prompt' => "Show me properties for sale in {$cityName}"],
            ['label' => "About {$cityName}", 'prompt' => "Tell me about {$cityName} as an area"],
        ]));

        return $this->panel('city', $city, null, $stats, [
            'barangays' => $barangays,
            'barangay_count' => count($barangays),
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
        $estimate = self::estimateFor($matched, $rows, $asked, $listing);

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

        return $this->panel('barangay', $city, $place['barangay'], $stats, [
            'classes' => $classes,
            'rows' => self::compact($rows, false),
            'rows_total' => $total,
            'estimate' => $estimate,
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

        $estimate = self::estimateFor($rows, $rows, $asked, null);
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
        $bir = $this->zonal->resolveProvince($province);
        $cities = $bir !== null ? $this->zonal->citiesOf($bir) : [];
        if ($cities === []) {
            AsaQuestionLog::outcome($req, 'no_data', $province);

            return $this->empty("I couldn't find **{$province}** in the BIR zonal value tables. Which city or municipality do you mean?", $req);
        }
        // Cities first (they hold most of the records), then municipalities, alphabetically.
        usort($cities, fn (string $a, string $b) => [! str_contains($a, 'CITY'), $a] <=> [! str_contains($b, 'CITY'), $b]);
        $provinceName = ZonalValueService::title($bir);
        $picks = array_slice($cities, 0, 4);
        $names = array_map(fn (string $c) => ZonalValueService::title(rtrim($c, '*')), $picks);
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
     * @return array{province: string, city: string, barangay: string, street: string, land_class: string, show_all: bool, area_sqm: float, price: float}
     */
    public function extract(array $thread): array
    {
        $empty = ['province' => '', 'city' => '', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false, 'area_sqm' => 0.0, 'price' => 0.0];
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
                    ],
                    'required' => ['province', 'city', 'barangay', 'street', 'land_class', 'show_all', 'area_sqm', 'price'],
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
        $wants = $area !== null || $price !== null || $listing !== null;
        $class = $asked['land_class'] !== '' ? $asked['land_class'] : ($wants ? self::defaultClass($pool) : '');
        $estimate = self::estimate($rows, $pool, $class, $area, $price, $listing);
        if ($estimate === null || (! $wants && $estimate['basis'] === 'median')) {
            return null;
        }
        if ($class !== '') {
            $asked['land_class'] = $class;
        }

        return $estimate;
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
            'rates' => self::TAX_RATES,
        ];
    }

    /** "residential" is RR land, not RC condominiums; "condominium" is either kind of condo. */
    private static function rowIs(array $row, string $class): bool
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
        if ($e['rental']) {
            $lines[] = "It's for rent, so no sale taxes apply.";
        } elseif ($total !== null) {
            $price = $e['price'];
            $base = max($price ?? 0.0, $total);
            $taxes = sprintf(
                'capital gains tax **%s**, documentary stamp tax **%s**, transfer tax up to **%s**',
                self::peso($base * self::TAX_RATES['cgt'] / 100),
                self::peso($base * self::TAX_RATES['dst'] / 100),
                self::peso($base * self::TAX_RATES['transfer'] / 100),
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
            'name' => trim((string) ($r->property_name ?: $r->name)) ?: 'This listing',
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
