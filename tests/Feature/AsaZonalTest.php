<?php

namespace Tests\Feature;

use App\Services\AI\Claude;
use App\Services\Listing\PriceGuideService;
use App\Services\OpenAI\ZonalCommandService;
use App\Services\Zonal\PropertyTaxes;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Fakes\FakeClaude;
use Tests\TestCase;

/**
 * ASA-GPT's "what is the zonal value in …?": routed on the word (no classifier), the place
 * extracted by the model, every figure from the zonalvalue.ph partner API — a city barangay by
 * barangay, a barangay street by street (every page), a street searched across the city.
 */
final class AsaZonalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.zonal.key' => 'zvp_test_key', 'services.zonal.base_url' => 'https://zonal.test/api', 'openai.guest_limit' => 100]);
    }

    private static function place(array $over = []): FakeClaude
    {
        return new FakeClaude([FakeClaude::answer($over + ['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false])]);
    }

    /** The partner API: the name index, Cebu City's summary, and street rows ($rows per query, paged by 100). */
    private function fakePartner(array $streetRows = []): void
    {
        Http::fake(function (HttpRequest $r) use ($streetRows) {
            $url = $r->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if (str_contains($url, '/facets/city-province-index')) {
                return Http::response(['pairs' => [['CEBU', 'CEBU CITY'], ['CEBU', 'MANDAUE CITY'], ['BOHOL', 'TAGBILARAN CITY'], ['BOHOL', 'ALICIA'], ['BOHOL', 'PANGLAO']]]);
            }
            if (str_contains($url, '/facets/barangays')) {
                return Http::response(['barangays' => ['LAHUG', 'APAS', 'BUSAY', 'KAMPUTHAW']]);
            }
            if (str_contains($url, '/partner/zonal-summary')) {
                return Http::response([
                    'ok' => true, 'province' => 'CEBU', 'city' => 'CEBU CITY', 'count' => 2616,
                    'city_stats' => ['min' => 170, 'max' => 249000, 'median' => 28125],
                    'barangays' => [
                        ['barangay' => 'BUSAY', 'count' => 12, 'min' => 500, 'max' => 9000, 'median' => 2500, 'classifications' => ['RR', 'A1']],
                        ['barangay' => 'LAHUG', 'count' => 120, 'min' => 24000, 'max' => 200000, 'median' => 56000, 'classifications' => ['RR', 'CR', 'RC', 'PS']],
                        ['barangay' => 'APAS', 'count' => 40, 'min' => 30000, 'max' => 219500, 'median' => 80000, 'classifications' => ['CC', 'RC']],
                        ['barangay' => 'KAMPUTHAW', 'count' => 60, 'min' => 20000, 'max' => 225000, 'median' => 61000, 'classifications' => ['CR']],
                    ],
                ]);
            }
            if (str_contains($url, '/partner/zonal-values')) {
                $key = ($q['barangay'] ?? '').'|'.($q['q'] ?? '');
                $all = $streetRows[$key] ?? [];
                $page = (int) ($q['page'] ?? 1);
                $per = (int) ($q['per_page'] ?? 50);

                return Http::response([
                    'current_page' => $page,
                    'data' => array_slice($all, ($page - 1) * $per, $per),
                    'last_page' => max(1, (int) ceil(count($all) / $per)),
                    'per_page' => $per,
                    'total' => count($all),
                ]);
            }

            return Http::response([], 404);
        });
    }

    private static function row(string $barangay, string $street, string $code, float $value, ?string $vicinity = null): array
    {
        return ['province' => 'CEBU', 'city_municipality' => 'CEBU CITY', 'barangay' => $barangay, 'street_location' => $street, 'vicinity' => $vicinity, 'classification_code' => $code, 'value_per_sqm' => number_format($value, 2, '.', '')];
    }

    /** @return array{mode: ?string, meta: ?array, text: string} */
    private function ask(string $question, array $extra = []): array
    {
        $response = $this->withoutMiddleware()->post('/api/openai/stream-reply', $extra + [
            'thread' => $question,
            'messages' => [['role' => 'user', 'content' => $question]],
            'device_id' => 'zonal-test-'.uniqid(), // one device per question: the chat's spam cooldown would refuse a second one at once
        ]);
        $response->assertOk();
        $out = ['mode' => null, 'meta' => null, 'text' => ''];
        foreach (explode("\n\n", $response->streamedContent()) as $chunk) {
            $data = trim((string) preg_replace('/^data: /', '', trim($chunk)));
            if ($data === '' || $data === '[DONE]') {
                continue;
            }
            $j = json_decode($data, true);
            match ($j['type'] ?? null) {
                'mode' => $out['mode'] = $j['mode'],
                'meta' => $out['meta'] = $j,
                default => $out['text'] .= $j['text'] ?? '',
            };
        }

        return $out;
    }

    public function test_a_city_question_skips_the_classifier_and_ranks_every_barangay(): void
    {
        $this->fakePartner();
        $this->app->instance(Claude::class, $fake = self::place());

        $r = $this->ask('what is zonal value of cebu city ?');

        $fake->assertSent(1); // the extractor only: the word "zonal" routes without the classifier
        $this->assertSame('extract_zonal_place', $fake->calls[0]['function']);
        $this->assertSame('zonal', $r['mode']);
        $this->assertSame('zonal', $r['meta']['kind']);
        $d = $r['meta']['data'];
        $this->assertSame('city', $d['scope']);
        $this->assertSame('Cebu City', $d['label']);
        $this->assertSame(['APAS', 'KAMPUTHAW', 'LAHUG', 'BUSAY'], array_column($d['barangays'], 'name'), 'Highest median first.');
        $this->assertSame(4, $d['barangay_count']);
        $this->assertSame(['count' => 2616, 'min' => 170, 'max' => 249000, 'median' => 28125], array_map(fn ($v) => (int) $v, $d['stats']));
        $this->assertSame('https://zonalvalue.ph/zonal-value/cebu-city', $d['source_url']);
        $this->assertStringContainsString('**₱170 – ₱249,000 per sqm**', $r['text']);
        $this->assertStringContainsString('median of **₱28,125**', $r['text']);
        $this->assertStringContainsString('Highest typical values: Apas (₱80,000)', $r['text']);
        $this->assertStringContainsString('may differ from market prices', $r['text']);
        $this->assertSame('Show all zonal values in Apas, Cebu City', $d['follow_ups'][0]['prompt']);
        Http::assertSent(fn (HttpRequest $req) => str_contains($req->url(), '/partner/zonal-summary') && $req->header('X-API-Key') === ['zvp_test_key'] && ! str_contains($req->url(), 'barangay='));
    }

    public function test_a_barangay_lists_every_street_record_across_pages_with_its_land_classes(): void
    {
        $rows = [];
        for ($i = 0; $i < 120; $i++) {
            $code = ['RR', 'RR', 'CR', 'RC', 'PS'][$i % 5];
            $rows[] = self::row('LAHUG', "STREET {$i}", $code, 200000 - $i * 1000, $i % 2 ? 'GORORDO AVE.' : null);
        }
        $this->fakePartner(['LAHUG|' => $rows]);
        $this->app->instance(Claude::class, self::place(['barangay' => 'Lahug', 'show_all' => true, 'land_class' => 'residential condominium']));

        $r = $this->ask('Show all zonal values in Lahug, Cebu City');

        $d = $r['meta']['data'];
        $this->assertSame('barangay', $d['scope']);
        $this->assertSame('Lahug, Cebu City', $d['label']);
        $this->assertTrue($d['show_all']);
        $this->assertSame('residential condominium', $d['class_focus']);
        $this->assertCount(120, $d['rows'], 'Both pages of street rows.');
        $this->assertSame(120, $d['rows_total']);
        $this->assertSame(['s' => 'STREET 0', 'c' => 'RR', 'p' => 200000], array_map(fn ($v) => is_float($v) ? (int) $v : $v, $d['rows'][0]), 'Short keys, no barangay inside one barangay, no empty vicinity.');
        $this->assertSame('GORORDO AVE.', $d['rows'][1]['v']);
        $this->assertSame(['Residential', 'Commercial', 'Residential condominium', 'Parking slot'], array_column($d['classes'], 'label'));
        $this->assertSame(48, $d['classes'][0]['count']);
        $this->assertSame((int) $d['stats']['median'], 56000, 'The barangay headline is the summary\'s, as on the listing page.');
        $this->assertSame('https://zonalvalue.ph/zonal-value/cebu-city/lahug', $d['source_url']);
        $this->assertStringContainsString('**Residential condominium** in **Lahug, Cebu City**', $r['text']);
        $this->assertStringContainsString('All 120 street records are in the table below', $r['text']);
        Http::assertSent(fn (HttpRequest $req) => str_contains($req->url(), 'page=2'));
    }

    public function test_a_street_is_searched_across_the_city(): void
    {
        $this->fakePartner(['|GORORDO' => [
            self::row('KAMPUTHAW', 'BPI CEBU CORPORATE CENTER', 'CC', 225000, 'CBP GORORDO AVE.'),
            self::row('KAMPUTHAW', 'GORORDO AVENUE', 'CR', 97500),
            self::row('LAHUG', 'GORORDO AVENUE', 'CR', 90000),
        ]]);
        $this->app->instance(Claude::class, self::place(['street' => 'Gorordo Avenue']));

        $r = $this->ask('zonal value of Gorordo Avenue');

        $d = $r['meta']['data'];
        $this->assertSame('street', $d['scope']);
        $this->assertSame('Gorordo Avenue, Cebu City', $d['label']);
        $this->assertSame('KAMPUTHAW', $d['rows'][0]['b'], 'A search across barangays names each row\'s barangay.');
        $this->assertStringContainsString('**2 records** for **Gorordo Avenue** in Cebu City, at **₱90,000 – ₱97,500 per sqm** (median **₱93,750**), in Kamputhaw, Lahug', $r['text'], 'The street\'s own records; the building that only names it as a landmark is not one.');
        $this->assertStringContainsString('1 more record on nearby streets name it as a landmark (BPI Cebu Corporate Center)', $r['text']);
        $this->assertSame([null, null, 1], array_map(fn (array $row) => $row['n'] ?? null, $d['rows']), 'The landmark match comes last, flagged.');
        $this->assertSame('pick', $d['estimate']['basis'], 'Two commercial rates on the street: a pick list.');
        $this->assertStringContainsString('**Gorordo Avenue** has **2 commercial rates** in the BIR tables, from **₱90,000 to ₱97,500 per sqm**', $r['text']);
        $this->assertSame('Show all zonal values in Kamputhaw, Cebu City', $d['follow_ups'][0]['prompt']);
    }

    public function test_a_street_stays_in_a_barangay_only_when_the_question_names_it(): void
    {
        $rows = [
            '|GORORDO' => [self::row('KAMPUTHAW', 'GORORDO AVENUE', 'CR', 97500), self::row('LAHUG', 'GORORDO AVENUE', 'CR', 90000)],
            'LAHUG|GORORDO' => [self::row('LAHUG', 'GORORDO AVENUE', 'CR', 90000)],
        ];
        $this->fakePartner($rows);
        $extracted = FakeClaude::answer(['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Lahug', 'street' => 'Gorordo Avenue', 'land_class' => '', 'show_all' => false]);
        $this->app->instance(Claude::class, new FakeClaude([$extracted, $extracted]));

        // The extractor guessed the barangay; the question never said it: the whole city.
        $this->assertCount(2, $this->ask('zonal value of Gorordo Avenue')['meta']['data']['rows']);
        // Said in the question: that barangay only.
        $this->assertCount(1, $this->ask('zonal value of Gorordo Avenue in Lahug')['meta']['data']['rows']);
    }

    public function test_a_size_on_a_street_is_its_own_record_times_the_size_with_the_taxes(): void
    {
        $this->fakePartner(['|GORORDO' => [
            self::row('LAHUG', 'SALINAS DRIVE', 'CR', 112500, 'JUNCTION GORORDO-BBRC'),
            self::row('LAHUG', 'GORORDO AVE', 'CR', 106000, 'SALINAS-PADGET CMPD'),
            self::row('LAHUG', 'GORORDO AVE', 'RR', 87000, 'SALINAS-PADGET CMPD'),
            self::row('LAHUG', 'SALINAS DRIVE', 'RR', 74000, 'JUNCTION GORORDO-BBRC'),
        ]]);
        $this->app->instance(Claude::class, self::place(['barangay' => 'Lahug', 'street' => 'Gorordo Avenue', 'land_class' => 'residential', 'area_sqm' => 300, 'price' => 0]));

        $r = $this->ask('zonal value of my 300 sqm residential lot on Gorordo Avenue, Lahug');

        $d = $r['meta']['data'];
        $e = $d['estimate'];
        $this->assertSame('record', $e['basis'], 'One residential rate on the street itself — Salinas Drive only names it.');
        $this->assertSame([['b' => 'LAHUG', 's' => 'GORORDO AVE', 'v' => 'SALINAS-PADGET CMPD', 'c' => 'RR', 'p' => 87000]], array_map(fn (array $c) => array_map(fn ($v) => is_float($v) ? (int) $v : $v, $c), $e['candidates']));
        $this->assertEquals(300, $e['area_sqm']);
        $this->assertSame('lot', $e['area_kind']);
        $this->assertSame(['cgt' => 6, 'dst' => 1.5, 'transfer' => 0.75, 'registration' => 0.25, 'notarial' => 1], array_map(fn ($v) => $v + 0, array_intersect_key($e['rates'], array_flip(['cgt', 'dst', 'transfer', 'registration', 'notarial']))), 'A city: the transfer tax up to 0.75%.');
        $this->assertStringContainsString('**300 sqm** of residential land at **Gorordo Ave, Lahug** has a BIR zonal value of **₱26,100,000** (₱87,000 per sqm).', $r['text']);
        $this->assertStringContainsString('the sale taxes are still computed on ₱26,100,000: capital gains tax **₱1,566,000**, documentary stamp tax **₱391,500**, transfer tax up to **₱195,750**', $r['text']);
        $this->assertStringContainsString('2 more records on nearby streets name it as a landmark (Salinas Drive)', $r['text']);
        $this->assertSame('residential', $d['class_focus'], 'The table opens on the class asked about.');
        $this->assertCount(4, $d['rows']);
        $this->assertSame([null, null, 1, 1], array_map(fn (array $row) => $row['n'] ?? null, $d['rows']));
    }

    public function test_a_price_above_the_zonal_value_is_what_the_taxes_are_computed_on(): void
    {
        $this->fakePartner(['|GORORDO' => [self::row('LAHUG', 'GORORDO AVE', 'RR', 87000)]]);
        $this->app->instance(Claude::class, self::place(['street' => 'Gorordo Avenue', 'land_class' => 'residential', 'area_sqm' => 300, 'price' => 30000000]));

        $r = $this->ask('my 300 sqm lot on Gorordo Ave is selling for 30M, what is the zonal value?');

        $this->assertStringContainsString('A selling price of **₱30,000,000** is **1.1×** the zonal value, so the sale taxes are computed on the price: capital gains tax **₱1,800,000**, documentary stamp tax **₱450,000**, transfer tax up to **₱225,000**.', $r['text']);
        $this->assertEquals(30000000, $r['meta']['data']['estimate']['price']);
    }

    public function test_several_buildings_that_fit_are_a_pick_list_with_the_range_of_totals(): void
    {
        $this->fakePartner(['|NIVEL HILLS' => [
            self::row('LAHUG', '128 NIVEL HILLS TOWER 1 & 2', 'RC', 175000),
            self::row('LAHUG', '128 NIVEL HILLS TOWER 1 & 2', 'PS', 90000),
            self::row('BUSAY', 'LA NIVEA CONDOMINIUM @ NIVEL HILLS', 'RC', 120000, 'HOLY FAMILY ROAD'),
            self::row('APAS', 'LE MENDA RESIDENCES NIVEL HILLS', 'RC', 118500),
        ]]);
        $this->app->instance(Claude::class, self::place(['street' => 'Nivel Hills', 'land_class' => 'residential condominium', 'area_sqm' => 45]));

        $r = $this->ask('zonal value of a 45 sqm condo at Nivel Hills');

        $e = $r['meta']['data']['estimate'];
        $this->assertSame('pick', $e['basis']);
        $this->assertSame(['128 NIVEL HILLS TOWER 1 & 2', 'LA NIVEA CONDOMINIUM @ NIVEL HILLS', 'LE MENDA RESIDENCES NIVEL HILLS'], array_column($e['candidates'], 's'), 'The residential condo records only, highest first.');
        $this->assertSame('floor', $e['area_kind']);
        $this->assertStringContainsString('**Nivel Hills** has **3 residential condominium rates** in the BIR tables, from **₱118,500 to ₱175,000 per sqm**, so **45 sqm** comes to **₱5,332,500 to ₱7,875,000**.', $r['text']);
        $this->assertStringNotContainsString('capital gains', $r['text'], 'No taxes until a rate is picked.');
    }

    public function test_a_size_in_a_barangay_uses_the_class_median_until_a_street_is_tapped(): void
    {
        $this->fakePartner(['LAHUG|' => [
            self::row('LAHUG', 'STREET A', 'RR', 60000),
            self::row('LAHUG', 'STREET B', 'RR', 40000),
            self::row('LAHUG', 'STREET C', 'RR', 20000),
            self::row('LAHUG', 'TOWER D', 'RC', 150000),
        ]]);
        $this->app->instance(Claude::class, self::place(['barangay' => 'Lahug', 'area_sqm' => 200]));

        $r = $this->ask('zonal value of my 200 sqm lot in Lahug');

        $e = $r['meta']['data']['estimate'];
        $this->assertSame('median', $e['basis']);
        $this->assertSame('residential', $e['class'], 'A lot with no class named is residential land, not the condo rates.');
        $this->assertSame([], $e['candidates']);
        $this->assertEquals(40000, $e['median']);
        $this->assertStringContainsString('BIR rates for residential land in **Lahug, Cebu City** run **₱20,000 – ₱60,000 per sqm** (median **₱40,000**). At the median, **200 sqm** comes to about **₱8,000,000**', $r['text']);
    }

    public function test_a_listing_is_valued_on_its_own_building_class_size_and_price_without_the_model(): void
    {
        $this->listingTables();
        $condo = $this->seedListing('Condominium', '1 Bedroom', 'For Sale', 5000000, floor: 36, lot: 0, address: 'Salinas Drive Extension, Lahug', project: 'Mivesa Garden Residences', name: 'Mivesa 1BR');
        $house = $this->seedListing('House', 'House and Lot', 'For Sale', 20000000, floor: 277, lot: 145, address: 'Beverly Hills Subd, Lahug, Cebu City');
        $rental = $this->seedListing('Condominium', 'Studio', 'For Rent', 35000, floor: 24, lot: 0, address: 'Lahug, Cebu City');
        $hidden = $this->seedListing('Condominium', 'Studio', 'For Sale', 3000000, floor: 24, lot: 0, visibility: 'private');
        $this->fakePartner(['LAHUG|' => [
            self::row('LAHUG', 'MIVESA GARDEN RESIDENCES', 'RC', 107500),
            self::row('LAHUG', 'MIVESA GARDEN RESIDENCES', 'PS', 80000),
            self::row('LAHUG', 'SALINAS DRIVE EXT', 'RR', 76000),
            self::row('LAHUG', 'BEVERLY HILLS SUBD', 'RR', 44500),
            self::row('LAHUG', 'OTHER TOWER', 'RC', 150000),
        ]]);
        $this->app->instance(Claude::class, $fake = new FakeClaude([]));

        $r = $this->ask("What is the BIR zonal value of listing #{$condo}?");
        $d = $r['meta']['data'];
        $this->assertSame('zonal', $r['mode']);
        $this->assertSame('barangay', $d['scope']);
        $this->assertSame('record', $d['estimate']['basis'], 'Its project names its BIR record.');
        $this->assertSame('MIVESA GARDEN RESIDENCES', $d['estimate']['candidates'][0]['s']);
        $this->assertSame('residential condominium', $d['class_focus']);
        $this->assertSame(['id' => $condo, 'name' => 'Mivesa 1BR', 'asking' => 5000000, 'kind' => 'condo unit'], array_map(fn ($v) => is_float($v) ? (int) $v : $v, $d['estimate']['listing']));
        $this->assertStringContainsString("**Mivesa 1BR** (listing #{$condo}) is a condo unit for sale in **Lahug, Cebu City**, at Mivesa Garden Residences.", $r['text']);
        $this->assertStringContainsString('A **36 sqm** residential condominium unit at **Mivesa Garden Residences, Lahug** has a BIR zonal value of **₱3,870,000** (₱107,500 per sqm).', $r['text']);
        $this->assertStringContainsString('Its asking price of **₱5,000,000** is **1.3×** the zonal value, so the sale taxes are computed on the price: capital gains tax **₱300,000**', $r['text']);
        $this->assertSame(['Is it a good deal?', 'Total cost to buy', 'All streets in Lahug', 'Zonal values across Cebu City'], array_column($d['follow_ups'], 'label'));

        $r = $this->ask("BIR zonal value of listing #{$house}");
        $this->assertStringContainsString('**145 sqm** of residential land at **Beverly Hills Subd, Lahug** has a BIR zonal value of **₱6,452,500**', $r['text'], 'A house is valued on its lot.');
        $this->assertStringContainsString('That is the land only', $r['text']);
        $this->assertTrue($r['meta']['data']['estimate']['land_only']);

        $r = $this->ask("zonal value of listing #{$rental}");
        $e = $r['meta']['data']['estimate'];
        $this->assertSame('median', $e['basis'], 'Nothing names its building: the class median.');
        $this->assertTrue($e['rental']);
        $this->assertNull($e['price'], 'A rent is not a sale price.');
        $this->assertStringContainsString("It's for rent, so no sale taxes apply.", $r['text']);
        $this->assertSame(['Is it a good deal?', 'All streets in Lahug', 'Zonal values across Cebu City'], array_column($r['meta']['data']['follow_ups'], 'label'));

        $r = $this->ask("zonal value of listing #{$hidden}");
        $this->assertStringContainsString("can't find that listing", $r['text']);

        $fake->assertNothingSent();
    }

    public function test_a_listing_is_matched_to_its_street_on_distinctive_words_only(): void
    {
        $rows = [
            ['barangay' => 'LAHUG', 'street' => 'LAHUG ROAD', 'vicinity' => null, 'code' => 'RR', 'value' => 30000.0],
            ['barangay' => 'LAHUG', 'street' => 'J. SOLON DRIVE', 'vicinity' => null, 'code' => 'RR', 'value' => 50000.0],
            ['barangay' => 'LAHUG', 'street' => 'AVIDA TOWERS RIALA', 'vicinity' => null, 'code' => 'RC', 'value' => 120000.0],
        ];
        $listing = ['barangay' => 'Lahug', 'city' => 'Cebu City', 'province' => 'Cebu'];

        $this->assertSame(['J. SOLON DRIVE'], array_column(ZonalCommandService::listingMatches($rows, $listing + ['hints' => ['J. Solon Drive, Lahug, Cebu City']]), 'street'));
        $this->assertSame(['AVIDA TOWERS RIALA'], array_column(ZonalCommandService::listingMatches($rows, $listing + ['hints' => ['Avida Towers Riala', 'Tower 2, Lahug']]), 'street'));
        $this->assertSame([], ZonalCommandService::listingMatches($rows, $listing + ['hints' => ['Lahug, Cebu City, Philippines']]), 'The barangay\'s own name is not a street.');
    }

    public function test_places_are_compared_side_by_side_with_their_land_classes(): void
    {
        $this->fakePartner([
            'LAHUG|' => [self::row('LAHUG', 'A', 'RR', 30000), self::row('LAHUG', 'B', 'RC', 115000), self::row('LAHUG', 'C', 'CR', 57000)],
            'BUSAY|' => [self::row('BUSAY', 'D', 'RR', 2500), self::row('BUSAY', 'E', 'A1', 500)],
        ]);
        $this->app->instance(Claude::class, self::place(['barangay' => 'Lahug', 'places' => [
            ['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Lahug'],
            ['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Busay'],
            ['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Kamputhaw'],
            ['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Lahug'],
        ]]));

        $r = $this->ask('zonal value Lahug vs Busay vs Kamputhaw');

        $d = $r['meta']['data'];
        $this->assertSame('compare', $d['scope']);
        $this->assertSame('Lahug vs Busay vs Kamputhaw', $d['label'], 'In the order named, once each, by the barangay name inside one city.');
        $this->assertSame(['barangay', 'barangay', 'barangay'], array_column($d['places'], 'scope'));
        $this->assertSame(['residential' => 30000, 'condo' => 115000, 'commercial' => 57000], array_map(fn ($v) => (int) $v, $d['places'][0]['classes']));
        $this->assertNull($d['places'][2]['classes'], 'No street rows, no class figures.');
        $this->assertStringContainsString('Typical (median) BIR zonal values per sqm: **Kamputhaw ₱61,000** · **Lahug ₱56,000** · **Busay ₱2,500**.', $r['text']);
        $this->assertStringContainsString('**Kamputhaw** is the highest — **24×** Busay.', $r['text']);
        $this->assertStringContainsString('For residential land, **Lahug** is highest (₱30,000).', $r['text'], 'A class is said only where it changes the order.');
        $this->assertStringNotContainsString('residential condos', $r['text'], 'A class needs two places to compare.');
        $this->assertSame(['Show all zonal values in Lahug, Cebu City', 'Show all zonal values in Busay, Cebu City', 'Show all zonal values in Kamputhaw, Cebu City'], array_column($d['follow_ups'], 'prompt'));
    }

    public function test_here_asks_for_the_location_and_the_point_finds_the_barangay_from_the_listing_pins(): void
    {
        $this->listingTables();
        config(['services.google_maps.geocoding_key' => '']);
        DB::table('barangays')->insert(['id' => 502, 'name' => 'Apas', 'city_id' => 1]);
        $pin = fn (int $barangay, float $lat, float $lng) => DB::table('properties')->insert(['address_id' => $barangay, 'property_attribute_id' => 0, 'geo_coordinates' => json_encode(['lat' => $lat, 'lng' => $lng])]);
        $pin(501, 10.3292, 123.9001);
        $pin(501, 10.3295, 123.8998);
        $pin(501, 10.3288, 123.9005);
        $pin(502, 10.3312, 123.9060);
        DB::table('properties')->insert(['address_id' => 502, 'property_attribute_id' => 0, 'geo_coordinates' => 'not json']);
        $this->fakePartner(['LAHUG|' => [self::row('LAHUG', 'GORORDO AVE', 'RR', 87000)]]);
        $nothing = FakeClaude::answer(['province' => '', 'city' => '', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false]);
        $this->app->instance(Claude::class, new FakeClaude([$nothing, $nothing]));

        $r = $this->ask('what is the zonal value here?');
        $this->assertSame('locate', $r['meta']['data']['scope'], 'No point yet: the page draws the "Use my location" button.');
        $this->assertStringContainsString('Tap **Use my location**', $r['text']);

        $r = $this->ask('What is the zonal value where I am?', ['geo' => ['lat' => 10.3291, 'lng' => 123.9002]]);
        $d = $r['meta']['data'];
        $this->assertSame('barangay', $d['scope']);
        $this->assertSame('Lahug, Cebu City', $d['label']);
        $this->assertStringContainsString('you are in or near **Lahug, Cebu City** — judged from the listings around you', $d['note']);
    }

    public function test_a_barangay_sets_what_our_listings_ask_per_sqm_against_the_zonal_rate(): void
    {
        $this->mock(PriceGuideService::class, function ($m) {
            $m->shouldReceive('places')->andReturn([
                ['city_id' => 7, 'city' => 'Cebu City', 'province' => 'Cebu', 'barangay_id' => null, 'barangay' => null, 'listings' => 50],
                ['city_id' => 7, 'city' => 'Cebu City', 'province' => 'Cebu', 'barangay_id' => 501, 'barangay' => 'Lahug', 'listings' => 20],
            ]);
            $sale = fn (string $type, string $subtype, float $ppsqm, int $b = 501) => ['category' => 'For Sale', 'type' => $type, 'subtype' => $subtype, 'ppsqm' => $ppsqm, 'barangay_id' => $b, 'barangay' => $b === 501 ? 'Lahug' : 'Elsewhere'];
            $m->shouldReceive('rows')->with(7)->andReturn([
                $sale('Condominium', 'Studio', 150000),
                $sale('Condominium', '1 Bedroom', 160000),
                $sale('Condominium', '2 Bedrooms', 170000),
                $sale('Land', 'Residential Lot', 40000),
                $sale('Land', 'Residential Lot', 50000),
                $sale('House', 'House and Lot', 90000),
                $sale('House', 'House and Lot', 95000),
                $sale('House', 'House and Lot', 99000),
                ['category' => 'For Rent', 'type' => 'Condominium', 'subtype' => 'Studio', 'ppsqm' => 900, 'barangay_id' => 501, 'barangay' => 'Lahug'],
                $sale('Condominium', 'Studio', 300000, 999),
            ]);
        });
        $this->fakePartner(['LAHUG|' => [self::row('LAHUG', 'A', 'RR', 30000), self::row('LAHUG', 'B', 'RC', 115000), self::row('LAHUG', 'C', 'RC', 125000)]]);
        $this->app->instance(Claude::class, new FakeClaude([
            FakeClaude::answer(['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Lahug', 'street' => '', 'land_class' => '', 'show_all' => false]),
            FakeClaude::answer(['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false, 'vs_market' => true]),
        ]));

        $r = $this->ask('zonal value in Lahug');
        $market = $r['meta']['data']['market'];
        $this->assertSame(['condo'], array_column($market, 'key'), 'Two lots are too few; houses are never compared (their price includes the house).');
        $this->assertSame(3, $market[0]['listings'], 'For sale, in Lahug only.');
        $this->assertEquals(160000, $market[0]['asking']);
        $this->assertEquals(120000, $market[0]['zonal']);
        $this->assertStringContainsString('What our listings for sale in **Lahug** ask per sqm, against the zonal value: condos **₱160,000** vs ₱120,000 (**1.3×**).', $r['text']);

        $r = $this->ask('How do zonal values compare with asking prices in Cebu City?');
        $this->assertSame('city', $r['meta']['data']['scope']);
        $this->assertSame('LAHUG', $r['meta']['data']['market_barangays'][0]['barangay']);
        $this->assertStringContainsString('- **Lahug**: condos **₱160,000** vs ₱120,000 (**1.3×**).', $r['text']);
        $this->assertNotContains('Zonal vs asking prices', array_column($r['meta']['data']['follow_ups'], 'label'), 'Already answered.');
    }

    public function test_the_listing_page_gets_its_class_rates_and_the_all_other_lots_rate(): void
    {
        $this->listingTables();
        $house = $this->seedListing('House', 'House and Lot', 'For Sale', 17000000, floor: 120, lot: 300, address: 'Lahug, Cebu City, Cebu, Philippines');
        $hidden = $this->seedListing('House', 'House and Lot', 'For Sale', 9000000, floor: 90, lot: 150, visibility: 'private');
        $this->fakePartner(['LAHUG|' => [
            self::row('LAHUG', 'GORORDO AVE', 'CR', 106000),
            self::row('LAHUG', 'GORORDO AVE', 'RR', 87000),
            self::row('LAHUG', 'BEVERLY HILLS SUBD', 'RR', 44500),
            self::row('LAHUG', 'ALL OTHER LOTS', 'RR', 24000),
            self::row('LAHUG', 'MIVESA GARDEN RESIDENCES', 'RC', 107500),
        ]]);
        $this->app->instance(Claude::class, $fake = new FakeClaude([]));

        $r = $this->withoutMiddleware()->getJson("/api/zonal/listing/{$house}")->assertOk()->json();

        $this->assertSame('LAHUG', $r['zonal']['barangay'], 'The place summary the block and its FAQ show.');
        $e = $r['estimate'];
        $this->assertSame('median', $e['basis'], 'Its address names no street the tables have.');
        $this->assertSame('residential', $e['class']);
        $this->assertSame(['GORORDO AVE', 'BEVERLY HILLS SUBD', 'ALL OTHER LOTS'], array_column($e['streets'], 's'), 'Residential land only, highest first: no commercial, no condo rates.');
        $this->assertSame(['s' => 'ALL OTHER LOTS', 'c' => 'RR', 'p' => 24000], array_map(fn ($v) => is_float($v) ? (int) $v : $v, $e['others']));
        $this->assertEquals(300, $e['area_sqm']);
        $this->assertEquals(17000000, $e['price']);
        $this->assertTrue($e['land_only']);

        $this->assertSame(['zonal' => null, 'estimate' => null], $this->withoutMiddleware()->getJson("/api/zonal/listing/{$hidden}")->assertOk()->json());
        $fake->assertNothingSent();
    }

    public function test_estate_tax_is_routed_without_the_word_zonal_and_worked_out_on_the_zonal_value(): void
    {
        $this->fakePartner(['LAHUG|' => [self::row('LAHUG', 'A', 'RR', 20000), self::row('LAHUG', 'B', 'RR', 30000), self::row('LAHUG', 'C', 'RR', 40000)]]);
        $this->app->instance(Claude::class, $fake = self::place(['barangay' => 'Lahug', 'land_class' => 'residential', 'area_sqm' => 200, 'price' => 0, 'task' => 'estate']));

        $r = $this->ask('Magkano ang estate tax ng 200 sqm lot namin sa Lahug?');

        $fake->assertSent(1); // the extractor only: the tax words route here without the classifier
        $e = $r['meta']['data']['estimate'];
        $this->assertSame(['estate', false, false], [$e['purpose'], $e['conjugal'], $e['family_home']]);
        // The median ₱30,000 × 200 sqm = ₱6,000,000; less ₱5,000,000; 6%.
        $this->assertStringContainsString('**Estate tax** (6% for a death from 2018 on), with the land valued at about **₱6,000,000**:', $r['text']);
        $this->assertStringContainsString('- Less the **₱5,000,000** standard deduction, the net estate is **₱1,000,000**.', $r['text']);
        $this->assertStringContainsString('- Estate tax: **₱60,000**.', $r['text']);
        $this->assertStringContainsString('If the land was conjugal with a husband or wife who is still alive, only half is in the estate: the estate tax would be **₱0**.', $r['text']);
        $this->assertStringNotContainsString('capital gains', $r['text'], 'Not a sale.');
        $this->assertContains('Who pays the taxes on a 200 sqm lot in Lahug, Cebu City?', array_column($r['meta']['data']['follow_ups'], 'prompt'));
        $this->assertNotContains('Estate tax if inherited', array_column($r['meta']['data']['follow_ups'], 'label'), 'Already answered.');
    }

    public function test_a_donation_of_conjugal_land_is_two_donors_of_half(): void
    {
        $this->fakePartner(['|GORORDO' => [self::row('LAHUG', 'GORORDO AVE', 'RR', 40000)]]);
        $this->app->instance(Claude::class, self::place(['street' => 'Gorordo Avenue', 'land_class' => 'residential', 'area_sqm' => 300, 'price' => 0, 'task' => 'donation', 'conjugal' => true]));

        $r = $this->ask('donor\'s tax if we give our 300 sqm lot on Gorordo Avenue to our son');

        // ₱12,000,000: each spouse ₱6,000,000 less ₱250,000 → ₱11,500,000 taxable, 6%.
        $this->assertStringContainsString('- It is conjugal, so each spouse gives half, each with the ₱250,000 exemption: **₱11,500,000** is taxable.', $r['text']);
        $this->assertStringContainsString("- Donor's tax: **₱690,000**, paid by the donor within 30 days of the deed of donation.", $r['text']);
        $this->assertStringContainsString("- Putting the title in the new owner's name: transfer tax up to 0.75% (**₱90,000**) and registration about **₱30,000**.", $r['text']);
    }

    public function test_who_pays_splits_a_sale_and_without_a_place_works_on_the_price(): void
    {
        $this->fakePartner(['|GORORDO' => [self::row('LAHUG', 'GORORDO AVE', 'RR', 40000)]]);
        $this->app->instance(Claude::class, new FakeClaude([
            FakeClaude::answer(['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => '', 'street' => 'Gorordo Avenue', 'land_class' => 'residential', 'show_all' => false, 'area_sqm' => 300, 'price' => 15000000, 'task' => 'sale_costs']),
            FakeClaude::answer(['province' => '', 'city' => '', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false, 'area_sqm' => 0, 'price' => 3000000, 'task' => 'sale_costs']),
        ]));

        $r = $this->ask('Who pays the taxes when I sell my 300 sqm lot on Gorordo Avenue, Cebu City for 15M?');
        $this->assertTrue($r['meta']['data']['estimate']['who_pays']);
        $this->assertStringContainsString('**Who pays what** on a sale, computed on **₱15,000,000** (the price, since it is higher than the zonal value):', $r['text']);
        $this->assertStringContainsString('- **The seller**: capital gains tax 6% — **₱900,000**.', $r['text']);
        $this->assertStringContainsString('- **The buyer**: documentary stamp tax 1.5% — **₱225,000**; transfer tax up to 0.75% — **₱112,500**; registration fee about 0.25% — **₱37,500**; notarial fee about 1% — **₱150,000**. Together about **₱525,000**.', $r['text']);
        $this->assertStringContainsString('(up to 0.75% here)', $r['text']);

        $r = $this->ask('Who pays the taxes when I sell my lot for 3M?');
        $this->assertSame('tax', $r['meta']['data']['scope']);
        $this->assertSame(['purpose' => 'sale', 'value' => 3000000], array_map(fn ($v) => is_float($v) ? (int) $v : $v, array_intersect_key($r['meta']['data']['tax'], ['purpose' => 1, 'value' => 1])));
        $this->assertStringContainsString('- **The seller**: capital gains tax 6% — **₱180,000**.', $r['text']);
        $this->assertStringNotContainsString(' here)', $r['text'], 'No place, no "here".');
        $this->assertStringContainsString('Tell me where the property is and its size', $r['text']);
    }

    public function test_a_municipality_has_the_provincial_transfer_tax_ceiling(): void
    {
        $this->assertSame(0.75, PropertyTaxes::transferRate('CEBU', 'CEBU CITY'));
        $this->assertSame(0.75, PropertyTaxes::transferRate('NCR', 'PATEROS'));
        $this->assertSame(0.5, PropertyTaxes::transferRate('BOHOL', 'PANGLAO'));
        $this->assertSame(0.75, PropertyTaxes::transferRate('CEBU', 'CITY OF NAGA'));
    }

    public function test_the_tax_words_route_here_and_other_questions_do_not(): void
    {
        foreach (['Magkano ang estate tax ng lupa namin?', 'Donation tax on a lot', 'how much tax to transfer the title of my inherited land', 'Who pays the taxes when I sell my house?', 'sino ang magbabayad ng tax sa titulo?', 'I donated my lot to my daughter, how much tax?'] as $q) {
            $this->assertSame(1, preg_match(ZonalCommandService::TAX_PATTERN, $q), $q);
        }
        foreach (['What are the fees when buying a 5M condo?', 'who pays the association dues?', 'I inherited a house in Lahug, what is it worth?', 'condo for sale in Lahug'] as $q) {
            $this->assertSame(0, preg_match(ZonalCommandService::TAX_PATTERN, $q), $q);
        }
    }

    public function test_a_budget_finds_the_barangays_where_the_zonal_value_fits(): void
    {
        // The city's residential records, lowest first, as the partner API sorts them.
        $this->fakePartner(['|' => [
            self::row('BUSAY', 'ALL OTHER LOTS', 'RR', 2500),
            self::row('BUSAY', 'TRANSCENTRAL HWY', 'RR', 9000),
            self::row('APAS', 'APAS ROAD', 'RR', 21000),
            self::row('LAHUG', 'ESCARIO ST', 'RR', 24000),
            self::row('LAHUG', 'GORORDO AVE', 'RR', 87000),
        ]]);
        $this->app->instance(Claude::class, self::place(['land_class' => 'residential', 'area_sqm' => 200, 'price' => 0, 'task' => 'budget', 'budget' => 5000000]));

        $r = $this->ask('Where in Cebu City can I buy a 200 sqm lot for 5M at zonal value?');

        $b = $r['meta']['data']['budget'];
        $this->assertSame('budget', $r['meta']['data']['scope']);
        $this->assertEquals(25000, $b['max_per_sqm']);
        $this->assertSame([4, 5, true], [$b['fits'], $b['total'], $b['complete']], 'Read until a record passed ₱25,000.');
        $this->assertSame(['BUSAY', 'LAHUG', 'APAS'], array_column($b['barangays'], 'name'), 'Most records first, then the highest.');
        $this->assertStringContainsString('With **₱5,000,000** for **200 sqm**, the BIR zonal value can be up to **₱25,000 per sqm** of residential land.', $r['text']);
        $this->assertStringContainsString('The highest within it: **Escario St**, Lahug at **₱24,000 per sqm** (₱4,800,000 for 200 sqm).', $r['text']);
        Http::assertSent(fn (HttpRequest $req) => str_contains($req->url(), 'classification_code=RR') && str_contains($req->url(), 'sort=value_asc'));
        $this->assertSame('Show me lots for sale in Busay, Cebu City under ₱5M', $r['meta']['data']['follow_ups'][0]['prompt']);
    }

    public function test_a_budget_without_a_size_asks_for_it(): void
    {
        $this->fakePartner();
        $this->app->instance(Claude::class, self::place(['task' => 'budget', 'budget' => 5000000]));

        $r = $this->ask('Where in Cebu City can I buy land for 5M at zonal value?');

        $this->assertTrue($r['meta']['data']['empty']);
        $this->assertStringContainsString('How big a lot? With **₱5,000,000**', $r['text']);
    }

    public function test_bargains_are_our_listings_nearest_the_zonal_value_and_junk_prices_are_left_out(): void
    {
        $this->listingTables();
        $good = $this->seedListing('Condominium', '1 Bedroom', 'For Sale', 4320000, floor: 36, lot: 0, address: 'Lahug', project: 'Mivesa Garden Residences', name: 'Mivesa 1BR');
        $twin = $this->seedListing('Condominium', '1 Bedroom', 'For Sale', 4320000, floor: 36, lot: 0, address: 'Lahug', project: 'Mivesa Garden Residences', name: 'Mivesa 1BR by another agent');
        $dear = $this->seedListing('Condominium', 'Studio', 'For Sale', 6000000, floor: 24, lot: 0, address: 'Lahug', name: 'Studio');
        $rto = $this->seedListing('Condominium', 'Studio', 'For Sale', 2000000, floor: 24, lot: 0, address: 'Lahug', name: 'Rent to own studio');
        $junk = $this->seedListing('Land', 'Residential Lot', 'For Sale', 300000, floor: 0, lot: 100, address: 'Lahug', name: 'Lot');
        $this->mock(PriceGuideService::class, function ($m) use ($good, $twin, $dear, $rto, $junk) {
            $m->shouldReceive('places')->andReturn([
                ['city_id' => 7, 'city' => 'Cebu City', 'province' => 'Cebu', 'barangay_id' => null, 'barangay' => null, 'listings' => 50],
                ['city_id' => 7, 'city' => 'Cebu City', 'province' => 'Cebu', 'barangay_id' => 501, 'barangay' => 'Lahug', 'listings' => 20],
            ]);
            $sale = fn (int $id, string $type, string $subtype, float $price, float $sqm) => ['listing_id' => $id, 'category' => 'For Sale', 'type' => $type, 'subtype' => $subtype, 'price' => $price, 'sqm' => $sqm, 'ppsqm' => $price / $sqm, 'barangay_id' => 501, 'barangay' => 'Lahug'];
            $m->shouldReceive('rows')->with(7)->andReturn([
                $sale($good, 'Condominium', '1 Bedroom', 4320000, 36),
                $sale($twin, 'Condominium', '1 Bedroom', 4320000, 36),
                $sale($dear, 'Condominium', 'Studio', 6000000, 24),
                $sale($rto, 'Condominium', 'Studio', 2000000, 24),
                $sale($junk, 'Land', 'Residential Lot', 300000, 100),
                ['listing_id' => 999, 'category' => 'For Sale', 'type' => 'House', 'subtype' => 'House and Lot', 'price' => 1000000, 'sqm' => 100, 'ppsqm' => 10000, 'barangay_id' => 501, 'barangay' => 'Lahug'],
            ]);
        });
        $this->fakePartner(['LAHUG|' => [self::row('LAHUG', 'MIVESA GARDEN RESIDENCES', 'RC', 108000), self::row('LAHUG', 'OTHER TOWER', 'RC', 150000), self::row('LAHUG', 'SOME ST', 'RR', 30000)]]);
        $this->app->instance(Claude::class, self::place(['task' => 'bargains']));

        $r = $this->ask('Which listings in Cebu City are priced nearest the zonal value?');

        $b = $r['meta']['data']['bargains'];
        $this->assertSame('bargains', $r['meta']['data']['scope']);
        // Mivesa: ₱120,000 per sqm against its own building's ₱108,000; the studio ₱250,000 against the condo median.
        // The same unit at the same price, listed again, is shown once.
        $this->assertSame([$good, $dear], array_column($b['items'], 'id'));
        $this->assertSame(['record', 'typical'], array_column($b['items'], 'basis'));
        $this->assertEquals(1.11, $b['items'][0]['ratio']);
        $this->assertSame(2, $b['to_check'], 'The ₱3,000-a-sqm lot (0.1×) and the rent-to-own studio.');
        $this->assertSame(5, $b['checked'], 'The house is never compared (its price includes the house).');
        $this->assertStringContainsString('1. **Mivesa 1BR** — condo unit in Lahug, **₱120,000 per sqm** of floor area, **1.1×** the zonal value of its building or street (₱108,000).', $r['text']);
        $this->assertStringContainsString('2 listings were left out as prices to check', $r['text']);
    }

    /** The tables a listing's zonal answer reads (the full migration suite is MySQL-only). */
    private function listingTables(): void
    {
        Schema::create('agents', function (Blueprint $t) {
            $t->id();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        foreach (['provinces' => null, 'cities' => 'province_id', 'barangays' => 'city_id', 'categories' => null, 'property_types' => null, 'property_subtypes' => 'property_type_id', 'projects' => null] as $table => $parent) {
            Schema::create($table, function (Blueprint $t) use ($parent) {
                $t->id();
                $t->string('name');
                if ($parent !== null) {
                    $t->unsignedBigInteger($parent);
                }
            });
        }
        Schema::create('property_attributes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_subtype_id');
            $t->decimal('floor_area', 12, 2)->nullable();
            $t->decimal('lot_area', 12, 2)->nullable();
            $t->softDeletes();
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('address')->nullable();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('address_id')->nullable();
            $t->unsignedBigInteger('geo_city_id')->nullable();
            $t->unsignedBigInteger('geo_barangay_id')->nullable();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('property_attribute_id');
            $t->text('geo_coordinates')->nullable();
            $t->softDeletes();
        });
        Schema::create('listings', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->decimal('price', 15, 2)->nullable();
            $t->string('visibility')->default('public');
            $t->unsignedBigInteger('property_id');
            $t->unsignedBigInteger('agent_id');
            $t->unsignedBigInteger('category_id');
            $t->timestamps();
            $t->softDeletes();
        });
        $province = DB::table('provinces')->insertGetId(['name' => 'Cebu']);
        $city = DB::table('cities')->insertGetId(['name' => 'Cebu City', 'province_id' => $province]);
        DB::table('barangays')->insert(['id' => 501, 'name' => 'Lahug', 'city_id' => $city]);
        DB::table('agents')->insert(['id' => 1, 'status' => 'active']);
    }

    private function seedListing(string $type, string $subtype, string $category, float $price, float $floor, float $lot, string $address = '', ?string $project = null, string $name = 'A listing', string $visibility = 'public'): int
    {
        $typeId = DB::table('property_types')->where('name', $type)->value('id') ?? DB::table('property_types')->insertGetId(['name' => $type]);
        $subtypeId = DB::table('property_subtypes')->insertGetId(['name' => $subtype, 'property_type_id' => $typeId]);
        $categoryId = DB::table('categories')->where('name', $category)->value('id') ?? DB::table('categories')->insertGetId(['name' => $category]);
        $projectId = $project !== null ? DB::table('projects')->insertGetId(['name' => $project]) : null;
        $attributeId = DB::table('property_attributes')->insertGetId(['property_subtype_id' => $subtypeId, 'floor_area' => $floor, 'lot_area' => $lot]);
        $propertyId = DB::table('properties')->insertGetId(['name' => $name, 'address' => $address, 'address_id' => 501, 'project_id' => $projectId, 'property_attribute_id' => $attributeId]);

        return DB::table('listings')->insertGetId(['name' => $name, 'price' => $price, 'visibility' => $visibility, 'property_id' => $propertyId, 'agent_id' => 1, 'category_id' => $categoryId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_province_alone_offers_its_cities_to_tap(): void
    {
        $this->fakePartner();
        $this->app->instance(Claude::class, self::place(['province' => 'Bohol', 'city' => '']));

        $r = $this->ask('zonal value in Bohol');

        $d = $r['meta']['data'];
        $this->assertSame('choose', $d['scope']);
        $this->assertSame(['Zonal values in Tagbilaran City', 'Zonal values in Alicia', 'Zonal values in Panglao'], array_column($d['follow_ups'], 'label'), 'Cities first.');
        $this->assertStringContainsString('Which city or municipality in **Bohol**? The BIR tables cover 3 there', $r['text']);
    }

    public function test_the_classifier_can_route_here_too(): void
    {
        $this->fakePartner();
        $this->app->instance(Claude::class, $fake = new FakeClaude([
            FakeClaude::says('zonal'),
            FakeClaude::answer(['province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => '', 'street' => '', 'land_class' => '', 'show_all' => false]),
        ]));

        $r = $this->ask('How does the government value land per square meter in Cebu City for taxes?');

        $fake->assertSent(2);
        $this->assertSame('zonal', $r['mode']);
        $this->assertSame('city', $r['meta']['data']['scope']);
    }

    public function test_without_a_key_it_says_so_and_calls_nobody(): void
    {
        config(['services.zonal.key' => '']);
        Http::fake();
        $this->app->instance(Claude::class, $fake = new FakeClaude([]));

        $r = $this->ask('zonal value in Lahug');

        $this->assertSame('zonal', $r['mode']);
        $this->assertStringContainsString("aren't available right now", $r['text']);
        $fake->assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_street_names_and_bir_codes(): void
    {
        $this->assertSame(['GORORDO'], ZonalCommandService::streetQueries('Gorordo Avenue'));
        $this->assertSame(['FORTUNA'], ZonalCommandService::streetQueries('A.S. Fortuna Street'), 'Initials are dropped: the BIR writes them every way.');
        $this->assertSame(['IT PARK', 'PARK'], ZonalCommandService::streetQueries('IT Park'));
        $this->assertSame([], ZonalCommandService::streetQueries('Street'));

        $this->assertSame(['group' => 'residential', 'label' => 'Residential condominium'], ZonalValueService::classOf('RC'));
        $this->assertSame(['group' => 'commercial', 'label' => 'Commercial'], ZonalValueService::classOf('C-1'));
        $this->assertSame(['group' => 'agricultural', 'label' => 'Agricultural'], ZonalValueService::classOf('OTHER AGRICULTURAL LANDS'));
        $this->assertSame(['group' => 'parking', 'label' => 'Parking slot'], ZonalValueService::classOf('PS'));
        $this->assertSame('Central Pob (Sto. Niño Proper)', ZonalValueService::title('CENTRAL POB (STO. NIÑO PROPER)'));
        $this->assertSame('Lapu-Lapu City', ZonalValueService::title('LAPU-LAPU CITY'));
        $this->assertSame('IT Park, BGC (Fort Bonifacio)', ZonalValueService::title('IT PARK, BGC (FORT BONIFACIO)'));
        $this->assertSame('Upper Busay', ZonalValueService::title('UPPER BUSAY'));

        $this->assertMatchesRegularExpression(ZonalCommandService::HERE, 'zonal value near me');
        $this->assertMatchesRegularExpression(ZonalCommandService::HERE, 'magkano ang zonal value dito?');
        $this->assertDoesNotMatchRegularExpression(ZonalCommandService::HERE, 'zonal value in Lahug');
        $this->assertMatchesRegularExpression(ZonalCommandService::PATTERN, 'magkano ang zonal sa Mandaue');
        $this->assertMatchesRegularExpression(ZonalCommandService::PATTERN, 'BIR value per sqm in Lahug');
        $this->assertDoesNotMatchRegularExpression(ZonalCommandService::PATTERN, 'condo in Lahug under 5M');
    }
}
