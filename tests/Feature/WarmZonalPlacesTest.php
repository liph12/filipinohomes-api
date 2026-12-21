<?php

namespace Tests\Feature;

use App\Services\Seo\SeoCommandRegistry;
use App\Services\Zonal\ZonalValueService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * zonal:warm-places loads every location page's city (and, through it, its
 * barangays) into the cache before the pages are visited, one upstream call a city.
 */
final class WarmZonalPlacesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.zonal.key' => 'zvp_test_key', 'services.zonal.base_url' => 'https://zonal.test/api']);

        foreach (['provinces' => null, 'cities' => 'province_id', 'barangays' => 'city_id'] as $table => $parent) {
            Schema::create($table, function (Blueprint $t) use ($parent) {
                $t->id();
                $t->string('name');
                if ($parent !== null) {
                    $t->unsignedBigInteger($parent);
                }
            });
        }
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('address_id')->nullable();
            $t->unsignedBigInteger('geo_city_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('listings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('property_id');
            $t->string('visibility')->default('public');
            $t->softDeletes();
        });
        Schema::create('barangay_listing_counts', function (Blueprint $t) {
            $t->id();
            foreach (['barangay', 'city', 'province'] as $level) {
                $t->unsignedBigInteger($level.'_id');
                $t->string($level);
            }
            $t->string('category');
            $t->string('type');
            $t->unsignedInteger('total');
            $t->timestamp('computed_at')->nullable();
        });

        DB::table('provinces')->insert([['id' => 1, 'name' => 'Cebu'], ['id' => 2, 'name' => 'Metro Manila']]);
        DB::table('cities')->insert([['id' => 10, 'name' => 'Cebu City', 'province_id' => 1], ['id' => 11, 'name' => 'Makati', 'province_id' => 2], ['id' => 12, 'name' => 'Naga City', 'province_id' => 1]]);
        DB::table('barangays')->insert([['id' => 100, 'name' => 'Lahug', 'city_id' => 10], ['id' => 101, 'name' => 'Poblacion', 'city_id' => 11], ['id' => 102, 'name' => 'Tinaan', 'city_id' => 12]]);
        // Cebu City 12 listings and Makati 10 have pages; Naga's 9 don't.
        foreach ([100 => 12, 101 => 10, 102 => 9] as $barangay => $n) {
            for ($i = 0; $i < $n; $i++) {
                $property = DB::table('properties')->insertGetId(['address_id' => $barangay]);
                DB::table('listings')->insert(['property_id' => $property]);
            }
        }
        $property = DB::table('properties')->insertGetId(['address_id' => 102]);
        DB::table('listings')->insert(['property_id' => $property, 'visibility' => 'private']);
        DB::table('barangay_listing_counts')->insert([
            ['barangay_id' => 100, 'barangay' => 'Lahug', 'city_id' => 10, 'city' => 'Cebu City', 'province_id' => 1, 'province' => 'Cebu', 'category' => 'For Sale', 'type' => 'Condominium', 'total' => 12],
            ['barangay_id' => 100, 'barangay' => 'Lahug', 'city_id' => 10, 'city' => 'Cebu City', 'province_id' => 1, 'province' => 'Cebu', 'category' => 'For Rent', 'type' => 'Condominium', 'total' => 10],
            ['barangay_id' => 102, 'barangay' => 'Tinaan', 'city_id' => 12, 'city' => 'Naga City', 'province_id' => 1, 'province' => 'Cebu', 'category' => 'For Sale', 'type' => 'House', 'total' => 3],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (['barangay_listing_counts', 'listings', 'properties', 'barangays', 'cities', 'provinces'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function facets(): array
    {
        return [
            'zonal.test/api/facets/city-province-index' => Http::response(['pairs' => [['CEBU', 'CEBU CITY'], ['CEBU', 'NAGA'], ['NCR', 'MAKATI CITY']]]),
            'zonal.test/api/facets/barangays*' => Http::response(['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangays' => ['LAHUG', 'APAS']]),
        ];
    }

    private function summary(string $city): array
    {
        return ['ok' => true, 'province' => 'CEBU', 'city' => $city, 'count' => 300, 'city_stats' => ['min' => 400, 'max' => 250000, 'median' => 9500],
            'barangays' => [['barangay' => 'LAHUG', 'count' => 148, 'min' => 3500, 'max' => 165000, 'median' => 25000, 'classifications' => ['RR']]]];
    }

    public function test_every_city_with_a_page_is_loaded_once_and_its_barangays_read_the_same_answer(): void
    {
        $makati = 0;
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => function ($request) use (&$makati) {
            if ($request['city'] === 'MAKATI CITY') {
                // Its first lookup is still being computed upstream; asked again at the end, it answers.
                return ++$makati === 1 ? Http::response(['message' => 'timeout'], 504) : Http::response($this->summary('MAKATI CITY'));
            }

            return Http::response($this->summary($request['city']));
        }]);

        $this->artisan('zonal:warm-places')
            ->expectsOutputToContain('Zonal values ready for 2 of 2 cities, and 1 of 1 barangays')
            ->assertSuccessful();

        $calls = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_contains($r->url(), 'zonal-summary'));
        $this->assertSame(['CEBU CITY', 'MAKATI CITY', 'MAKATI CITY'], $calls->map(fn ($r) => $r['city'])->values()->all(), 'Naga (9 listings, its barangay below the floor) is skipped; Lahug reads Cebu City\'s answer.');

        // The pages now read from the cache: no further upstream call.
        $this->assertSame('LAHUG', app(ZonalValueService::class)->place('Cebu', 'Cebu City', 'Lahug')['barangay']);
        $this->assertSame(3, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'zonal-summary'))->count());
    }

    public function test_the_next_days_run_asks_again(): void
    {
        Http::fake($this->facets() + ['zonal.test/api/partner/zonal-summary*' => fn ($request) => Http::response($this->summary($request['city']))]);

        $this->artisan('zonal:warm-places')->assertSuccessful();
        $this->artisan('zonal:warm-places')->assertSuccessful();

        $this->assertSame(4, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'zonal-summary'))->count());
    }

    public function test_without_a_key_nothing_is_asked(): void
    {
        config(['services.zonal.key' => null]);
        Http::fake();

        $this->artisan('zonal:warm-places')->expectsOutputToContain('nothing to load')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_it_runs_daily_with_the_seo_pipeline(): void
    {
        $this->assertSame('0 6 * * *', SeoCommandRegistry::meta('zonal:warm-places')['cron']);
        $this->assertTrue(SeoCommandRegistry::isRunnable('zonal:warm-places'));
    }
}
