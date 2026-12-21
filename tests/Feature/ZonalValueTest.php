<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyGuestToken;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * BIR zonal values on the listing page: our place names mapped onto the BIR
 * spelling, the partner key kept server-side, one upstream call per place a day.
 */
final class ZonalValueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.zonal.key' => 'zvp_test_key', 'services.zonal.base_url' => 'https://zonal.test/api']);
    }

    /** @return array<string, mixed> */
    private function facets(): array
    {
        return [
            'zonal.test/api/facets/city-province-index' => Http::response(['pairs' => [
                ['CEBU', 'CEBU CITY'], ['CEBU', 'NAGA'], ['CEBU', 'STA. FE'], ['CEBU', 'BOLJOON, CEBU'], ['CEBU', 'SAN REMIGIO*'],
                ['NCR', 'MAKATI CITY'], ['NCR', 'PARAÑAQUE CITY'],
                ['DAVAO CITY', 'DAVAO CITY'], ['DAVAO DEL SUR', 'DIGOS CITY'],
                ['NORTH COTABATO', 'KIDAPAWAN CITY'], ['NORTH COTABATO', 'PIGCAWAYAN'], ['CEBU', 'DAANBANTAYAN'],
                ['BATAAN', 'SAMAL'], ['DAVAO DEL NORTE', 'ISLAND GARDEN CITY OF SAMAL'], ['CAVITE', 'TRECE MARTIRES CITY'],
            ]]),
            'zonal.test/api/facets/barangays*' => Http::response(['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangays' => ['LAHUG', 'BASAK PARDO', 'BASAK SAN NICOLAS', 'APAS', 'HIPODROMO', 'TUNGHA-AN', '61 - CARMEN', 'COGON CENTRAL', 'COGON PARDO']]),
        ];
    }

    private function summary(): array
    {
        return [
            'ok' => true, 'province' => 'CEBU', 'city' => 'CEBU CITY', 'count' => 4213,
            'city_stats' => ['min' => 400, 'max' => 250000, 'median' => 9500],
            'barangays' => [['barangay' => 'LAHUG', 'count' => 148, 'min' => 3500, 'max' => 165000, 'median' => 25000, 'classifications' => ['RR', 'CR', 'C-1']]],
        ];
    }

    public function test_our_place_names_resolve_to_the_bir_spelling(): void
    {
        Http::fake($this->facets());
        $zonal = app(ZonalValueService::class);

        $this->assertSame(['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG'], $zonal->resolve('Cebu', 'Cebu City', 'Lahug'));
        $this->assertSame(['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'BASAK PARDO'], $zonal->resolve('Cebu', 'Cebu City', 'Brgy. Basak Pardo'));
        $this->assertSame(['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => null], $zonal->resolve('Cebu', 'Cebu City', 'Nowhere'), 'An unknown barangay keeps the city.');
        $this->assertSame('NAGA', $zonal->resolve('Cebu', 'Naga City')['city'], 'CITY is optional on either side.');
        $this->assertSame('STA. FE', $zonal->resolve('Cebu', 'Santa Fe')['city']);
        $this->assertSame('BOLJOON, CEBU', $zonal->resolve('Cebu', 'Boljoon')['city']);
        $this->assertSame('SAN REMIGIO*', $zonal->resolve('Cebu', 'San Remigio')['city']);
        $this->assertSame(['province' => 'NCR', 'city' => 'PARAÑAQUE CITY', 'barangay' => null], $zonal->resolve('Metro Manila', 'Paranaque City'));
        $this->assertSame(['province' => 'DAVAO CITY', 'city' => 'DAVAO CITY', 'barangay' => null], $zonal->resolve('Davao del Sur', 'Davao City'), 'A highly urbanised city is its own BIR province.');
        $this->assertSame('KIDAPAWAN CITY', $zonal->resolve('Cotabato', 'Kidapawan City')['city']);
        $this->assertSame('MAKATI CITY', $zonal->resolve('', 'Makati')['city'], 'Without a province a city found in exactly one province is accepted.');
        $this->assertSame('ISLAND GARDEN CITY OF SAMAL', $zonal->resolve('Davao del Norte', 'Samal')['city'], 'Our city name the BIR spells differently.');
        $this->assertSame(['province' => 'BATAAN', 'city' => 'SAMAL', 'barangay' => null], $zonal->resolve('Bataan', 'Samal'), 'The alias is only for its province.');
        $this->assertSame('TRECE MARTIRES CITY', $zonal->resolve('Cavite', 'Trece Martirez City')['city']);
        $this->assertSame('DAANBANTAYAN', $zonal->resolve('Cebu', 'Daang-Bantayan')['city']);
        $this->assertSame('SAN REMIGIO*', $zonal->resolve('Cebu', 'San Remegio')['city']);
        $this->assertSame(['province' => 'NORTH COTABATO', 'city' => 'PIGCAWAYAN', 'barangay' => null], $zonal->resolve('Cotabato', 'Pigkawayan'));
        $this->assertSame('HIPODROMO', $zonal->resolve('Cebu', 'Cebu City', 'Hippodromo')['barangay'], 'A doubled letter.');
        $this->assertSame('TUNGHA-AN', $zonal->resolve('Cebu', 'Cebu City', 'Tunghaan')['barangay'], 'A hyphen.');
        $this->assertSame('61 - CARMEN', $zonal->resolve('Cebu', 'Cebu City', 'Carmen')['barangay'], 'The number in front of a Cagayan de Oro barangay.');
        $this->assertNull($zonal->resolve('Cebu', 'Cebu City', 'Cogon')['barangay'], 'Two barangays fit loosely: neither is taken.');
        $this->assertNull($zonal->resolve('Cebu', 'Cebu City', 'Cogon Ramos')['barangay']);
        $this->assertNull($zonal->resolve('Cebu', 'Atlantis'));
        $this->assertNull($zonal->resolve('Cebu', ''));
        $this->assertSame('https://zonalvalue.ph/zonal-value/basak-san-nicolas', ZonalValueService::pageUrl('BASAK SAN NICOLAS'));
        $this->assertSame('https://zonalvalue.ph/zonal-value/cebu-city/central-pob', ZonalValueService::pageUrl('CEBU CITY', 'CENTRAL (POB.)'));
        $this->assertSame('https://zonalvalue.ph/zonal-value/lapu-lapu-city/mactan', ZonalValueService::pageUrl('LAPU-LAPU CITY', 'MACTAN'));
    }

    public function test_the_summary_endpoint_returns_the_barangay_range_and_caches_it(): void
    {
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => Http::response($this->summary())]);

        $response = $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Lahug');

        $response->assertOk()
            ->assertJsonPath('zonal.province', 'CEBU')
            ->assertJsonPath('zonal.city', 'CEBU CITY')
            ->assertJsonPath('zonal.barangay', 'LAHUG')
            ->assertJsonPath('zonal.barangay_stats.count', 148)
            ->assertJsonPath('zonal.barangay_stats.min', 3500)
            ->assertJsonPath('zonal.barangay_stats.max', 165000)
            ->assertJsonPath('zonal.barangay_stats.median', 25000)
            ->assertJsonPath('zonal.barangay_stats.classifications', ['RR', 'CR', 'C-1'])
            ->assertJsonPath('zonal.city_stats.count', 4213)
            ->assertJsonPath('zonal.city_stats.median', 9500)
            ->assertJsonPath('zonal.source', 'zonalvalue.ph')
            ->assertJsonPath('zonal.source_url', 'https://zonalvalue.ph/zonal-value/cebu-city/lahug')
            ->assertJsonPath('zonal.disclaimer', ZonalValueService::DISCLAIMER);
        $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));

        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Lahug')->assertOk()->assertJsonPath('zonal.barangay', 'LAHUG');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/partner/zonal-summary')
            && $request->hasHeader('X-API-Key', 'zvp_test_key')
            && $request['province'] === 'CEBU' && $request['city'] === 'CEBU CITY' && $request['barangay'] === 'LAHUG');
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'zonal-summary'))->count(), 'The second request is served from cache.');
    }

    public function test_an_unknown_barangay_still_gets_the_city_figures(): void
    {
        $summary = $this->summary();
        $summary['barangays'] = [];
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => Http::response($summary)]);

        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Nowhere')
            ->assertOk()
            ->assertJsonPath('zonal.barangay', null)
            ->assertJsonPath('zonal.barangay_stats', null)
            ->assertJsonPath('zonal.city_stats.median', 9500)
            ->assertJsonPath('zonal.source_url', 'https://zonalvalue.ph/zonal-value/cebu-city');

        Http::assertSent(fn ($request) => str_contains($request->url(), '/partner/zonal-summary') && ! isset($request['barangay']));
    }

    public function test_without_a_key_or_a_match_the_answer_is_null_and_nothing_is_called(): void
    {
        config(['services.zonal.key' => null]);
        Http::fake();

        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Lahug')->assertOk()->assertJsonPath('zonal', null);
        Http::assertNothingSent();

        config(['services.zonal.key' => 'zvp_test_key']);
        Http::fake($this->facets() + ['zonal.test/api/partner/*' => Http::response([], 500)]);
        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Atlantis')->assertOk()->assertJsonPath('zonal', null);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/partner/'));

        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu')->assertStatus(422);
    }

    public function test_an_upstream_failure_is_a_null_that_is_not_remembered(): void
    {
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => Http::sequence()
            ->push(['message' => 'Invalid API key'], 403)
            ->push($this->summary()),
        ]);

        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Lahug')->assertOk()->assertJsonPath('zonal', null);
        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Lahug')->assertOk()->assertJsonPath('zonal.barangay', 'LAHUG');
    }

    public function test_a_true_miss_is_remembered(): void
    {
        $empty = $this->summary();
        $empty['count'] = 0;
        $empty['barangays'] = [];
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => Http::response($empty)]);

        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Lahug')->assertOk()->assertJsonPath('zonal', null);
        $this->withoutMiddleware()->getJson('/api/zonal/summary?province=Cebu&city=Cebu%20City&barangay=Lahug')->assertOk()->assertJsonPath('zonal', null);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'zonal-summary'))->count());
    }

    /** Cebu City with twelve barangays, highest median first as upstream sends them in any order. */
    private function citySummary(): array
    {
        $names = ['LAHUG' => 25000, 'APAS' => 18000, 'BASAK PARDO' => 6000, 'BASAK SAN NICOLAS' => 4000];
        foreach (['BUSAY' => 900, 'GUADALUPE' => 12000, 'KASAMBAGAN' => 15000, 'LUZ' => 20000, 'MABOLO' => 22000, 'PARIAN' => 9000, 'SAPANGDAKU' => 700, 'TALAMBAN' => 11000] as $n => $m) {
            $names[$n] = $m;
        }
        $rows = [];
        foreach ($names as $name => $median) {
            $rows[] = ['barangay' => $name, 'count' => 10, 'min' => $median / 2, 'max' => $median * 3, 'median' => $median, 'classifications' => ['RR', 'CR']];
        }

        return ['ok' => true, 'province' => 'CEBU', 'city' => 'CEBU CITY', 'count' => 4213, 'city_stats' => ['min' => 400, 'max' => 250000, 'median' => 9500], 'barangays' => $rows];
    }

    public function test_the_place_endpoint_gives_a_barangay_its_rank_and_a_city_its_highest_and_lowest(): void
    {
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => Http::response($this->citySummary())]);

        $this->withoutMiddleware()->getJson('/api/zonal/place?province=Cebu&city=Cebu%20City&barangay=Brgy.%20Basak%20Pardo')
            ->assertOk()
            ->assertJsonPath('zonal.city', 'CEBU CITY')
            ->assertJsonPath('zonal.barangay', 'BASAK PARDO')
            ->assertJsonPath('zonal.barangay_stats.median', 6000)
            ->assertJsonPath('zonal.barangay_stats.classifications', ['RR', 'CR'])
            ->assertJsonPath('zonal.barangay_rank', 9)
            ->assertJsonPath('zonal.barangay_count', 12)
            ->assertJsonPath('zonal.city_stats.median', 9500)
            ->assertJsonPath('zonal.source_url', 'https://zonalvalue.ph/zonal-value/cebu-city/basak-pardo');

        $response = $this->withoutMiddleware()->getJson('/api/zonal/place?province=Cebu&city=Cebu%20City')
            ->assertOk()
            ->assertJsonPath('zonal.barangay', null)
            ->assertJsonPath('zonal.barangay_stats', null)
            ->assertJsonPath('zonal.barangay_rank', null)
            ->assertJsonPath('zonal.source_url', 'https://zonalvalue.ph/zonal-value/cebu-city');
        $this->assertSame(['LAHUG', 'MABOLO', 'LUZ', 'APAS', 'KASAMBAGAN'], array_column($response->json('zonal.highest'), 'name'));
        $this->assertSame(['SAPANGDAKU', 'BUSAY', 'BASAK SAN NICOLAS', 'BASAK PARDO', 'PARIAN'], array_column($response->json('zonal.lowest'), 'name'), 'Lowest first.');
        $this->assertArrayNotHasKey('classifications', $response->json('zonal.highest.0'));
        $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));

        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'zonal-summary'))->count(), 'The city page and its barangay pages share one upstream answer.');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/partner/zonal-summary') && ! isset($request['barangay']));

        $this->withoutMiddleware()->getJson('/api/zonal/place?province=Cebu&city=Atlantis')->assertOk()->assertJsonPath('zonal', null);
        $this->withoutMiddleware()->getJson('/api/zonal/place?province=Cebu')->assertStatus(422);
    }

    public function test_a_small_city_gets_no_lowest_list_that_would_repeat_its_highest(): void
    {
        $summary = $this->citySummary();
        $summary['barangays'] = array_slice($summary['barangays'], 0, 4);
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => Http::response($summary)]);

        $this->withoutMiddleware()->getJson('/api/zonal/place?province=Cebu&city=Cebu%20City')
            ->assertOk()
            ->assertJsonCount(4, 'zonal.highest')
            ->assertJsonPath('zonal.lowest', [])
            ->assertJsonPath('zonal.barangay_count', 4);
    }

    public function test_a_fresh_load_asks_again_and_keeps_what_was_remembered_when_upstream_fails(): void
    {
        $updated = $this->citySummary();
        $updated['city_stats']['median'] = 9900;
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => Http::sequence()
            ->push($this->citySummary())
            ->push($updated)
            ->push(['message' => 'busy'], 503),
        ]);
        $zonal = app(ZonalValueService::class);

        $this->assertSame(9500, (int) $zonal->place('Cebu', 'Cebu City')['city_stats']['median']);
        $this->assertSame(9500, (int) $zonal->place('Cebu', 'Cebu City')['city_stats']['median'], 'Remembered: no second call.');
        $this->assertSame(9900, (int) $zonal->place('Cebu', 'Cebu City', null, true)['city_stats']['median'], 'Fresh: asked again.');
        $this->assertSame(9900, (int) $zonal->place('Cebu', 'Cebu City', null, true)['city_stats']['median'], 'Upstream failed: the last answer stays.');
        $this->assertSame(9900, (int) $zonal->place('Cebu', 'Cebu City')['city_stats']['median']);
        $this->assertSame(3, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'zonal-summary'))->count());
    }

    public function test_the_zonal_limiter_counts_visitors_but_not_the_websites_own_renders(): void
    {
        config(['services.zonal.key' => null, 'app.build_token' => 'build-secret']);
        $this->withoutMiddleware(VerifyGuestToken::class);

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/zonal/place?city=Cebu%20City')->assertOk();
        }
        $this->getJson('/api/zonal/place?city=Cebu%20City')->assertStatus(429);
        $this->getJson('/api/zonal/place?city=Cebu%20City', ['X-Build-Token' => 'build-secret'])->assertOk();
        $this->getJson('/api/zonal/place?city=Cebu%20City', ['X-Build-Token' => 'wrong'])->assertStatus(429);
    }
}
