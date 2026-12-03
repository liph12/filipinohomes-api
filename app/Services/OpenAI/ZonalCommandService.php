<?php

namespace App\Services\OpenAI;

use App\Services\AI\Claude;
use App\Services\Zonal\ZonalValueService;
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
    private function barangayInsight(array $place, array $city, array $asked, ?string $note): ?array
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

        $lines = [];
        if ($note !== null) {
            $lines[] = $note;
            $lines[] = '';
        }
        $lines = array_merge($lines, $this->classFocus($classes, $asked['land_class'], $label));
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
        $followUps = [
            ['label' => "Zonal values across {$cityName}", 'prompt' => "What is the zonal value in {$cityName}?"],
            ['label' => "What is my property in {$brgy} worth?", 'prompt' => "What is my house and lot in {$brgy}, {$cityName} worth?"],
            ['label' => "Properties in {$brgy}", 'prompt' => "Show me properties for sale in {$brgy}, {$cityName}"],
            ['label' => "What homes ask in {$brgy}", 'prompt' => "How much are houses and condos for sale in {$brgy}, {$cityName}?"],
        ];

        return $this->panel('barangay', $city, $place['barangay'], $stats, [
            'classes' => $classes,
            'rows' => self::compact($rows, false),
            'rows_total' => $total,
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
        $rows = $result['rows'];
        $stats = ZonalValueService::statsOf(array_column($rows, 'value'));
        $classes = self::classes($rows);
        $cityName = ZonalValueService::title($place['city']);
        $streetLabel = ZonalValueService::title($street);
        $byBarangay = array_count_values(array_column($rows, 'barangay'));
        arsort($byBarangay);
        $mainBrgys = array_map(fn ($b) => ZonalValueService::title((string) $b), array_slice(array_keys($byBarangay), 0, 3));

        $lines = $this->classFocus($classes, $asked['land_class'], "{$streetLabel}, {$cityName}");
        $lines[] = sprintf(
            'The BIR tables have **%s record%s** for **%s** in %s, at **%s per sqm**%s%s.',
            number_format($result['total']),
            $result['total'] === 1 ? '' : 's',
            $streetLabel,
            $cityName,
            self::range($stats['min'], $stats['max']),
            $stats['count'] > 1 ? sprintf(' (median **%s**)', self::peso($stats['median'])) : '',
            $mainBrgys !== [] ? ', in '.implode(', ', $mainBrgys) : '',
        );
        if (count($classes) > 1) {
            $parts = array_map(fn (array $c) => sprintf('%s **%s**', mb_strtolower($c['label']), self::peso($c['median'])), array_slice($classes, 0, 4));
            $lines[] = 'Typical value by land class: '.implode(' · ', $parts).'.';
        }
        $lines[] = 'Every match is in the table below.';

        $brgy = $mainBrgys[0] ?? null;
        $followUps = array_values(array_filter([
            $brgy !== null ? ['label' => "All streets in {$brgy}", 'prompt' => "Show all zonal values in {$brgy}, {$cityName}"] : null,
            ['label' => "Zonal values across {$cityName}", 'prompt' => "What is the zonal value in {$cityName}?"],
            $brgy !== null ? ['label' => "Properties in {$brgy}", 'prompt' => "Show me properties for sale in {$brgy}, {$cityName}"] : null,
        ]));

        $panel = $this->panel('street', $city, $place['barangay'], $stats, [
            'classes' => $classes,
            'rows' => self::compact($rows, true),
            'rows_total' => $result['total'],
            'street_query' => $streetLabel,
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

    /** Rows as the panel needs them (short keys; the barangay only when a search spans several). */
    private static function compact(array $rows, bool $withBarangay): array
    {
        return array_map(fn (array $r) => array_filter([
            'b' => $withBarangay ? $r['barangay'] : null,
            's' => $r['street'],
            'v' => $r['vicinity'],
            'c' => $r['code'],
            'p' => $r['value'],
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
     * @return array{province: string, city: string, barangay: string, street: string, land_class: string, show_all: bool}
     */
    public function extract(array $thread): array
    {
        $empty = ['province' => '', 'city' => '', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false];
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
                Leave what is not said empty. Never output values or prices.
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
                    ],
                    'required' => ['province', 'city', 'barangay', 'street', 'land_class', 'show_all'],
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
            ];
        } catch (\Throwable) {
            return $empty;
        }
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
