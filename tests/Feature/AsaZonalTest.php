<?php

namespace Tests\Feature;

use App\Services\AI\Claude;
use App\Services\OpenAI\ZonalCommandService;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
    private function ask(string $question): array
    {
        $response = $this->withoutMiddleware()->post('/api/openai/stream-reply', [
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
        $this->assertStringContainsString('**3 records** for **Gorordo Avenue** in Cebu City, at **₱90,000 – ₱225,000 per sqm** (median **₱97,500**), in Kamputhaw, Lahug', $r['text']);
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

        $this->assertMatchesRegularExpression(ZonalCommandService::PATTERN, 'magkano ang zonal sa Mandaue');
        $this->assertMatchesRegularExpression(ZonalCommandService::PATTERN, 'BIR value per sqm in Lahug');
        $this->assertDoesNotMatchRegularExpression(ZonalCommandService::PATTERN, 'condo in Lahug under 5M');
    }
}
