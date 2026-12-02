<?php

namespace Tests\Feature;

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
                ['NORTH COTABATO', 'KIDAPAWAN CITY'],
            ]]),
            'zonal.test/api/facets/barangays*' => Http::response(['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangays' => ['LAHUG', 'BASAK PARDO', 'BASAK SAN NICOLAS', 'APAS']]),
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
}
