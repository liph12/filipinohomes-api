<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Listing\PropertyGeoResolver;
use App\Services\Maps\MapUsageRecorder;
use App\Services\Office\GoogleGeocodingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\CreatesMapTables;
use Tests\TestCase;

/** Counting Google Maps calls: the recorder, the two ways the website reports, and the geocoder that follows the switch. */
class MapUsageTest extends TestCase
{
    use CreatesMapTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMapTables();
        config(['services.google_maps.geocoding_key' => 'server-key']);
    }

    public function test_the_recorder_adds_to_one_row_per_day_and_kind_and_keeps_the_vocabulary_closed(): void
    {
        MapUsageRecorder::hit('geocoding', 'listing_save');
        MapUsageRecorder::hit('geocoding', 'listing_save', calls: 4);
        MapUsageRecorder::hit('geocoding', 'made_up_part');
        MapUsageRecorder::hit('not_a_service', 'listing_save');
        MapUsageRecorder::hit('geocoding', 'listing_save', outcome: 'error');

        $this->assertSame(3, DB::table('map_usage_days')->count());
        $this->assertSame(5, (int) DB::table('map_usage_days')->where('feature', 'listing_save')->where('outcome', 'ok')->value('calls'));
        $this->assertSame(1, (int) DB::table('map_usage_days')->where('feature', 'other')->value('calls'));
        $this->assertSame(now('Asia/Manila')->toDateString(), DB::table('map_usage_days')->value('day'));
    }

    public function test_counting_does_nothing_and_never_throws_while_the_table_is_not_migrated(): void
    {
        Schema::drop('map_usage_days');
        MapUsageRecorder::reset();

        MapUsageRecorder::hit('maps_js', 'home_map');

        $this->assertFalse(Schema::hasTable('map_usage_days'));
    }

    public function test_the_browser_reports_map_use_with_the_guest_token_and_the_audience_comes_from_who_is_signed_in(): void
    {
        $items = ['items' => [['service' => 'maps_js', 'feature' => 'listing_page_map', 'calls' => 3], ['service' => 'places_nearby', 'feature' => 'nearby_scan', 'calls' => 9]]];

        $this->postJson('/api/track/map-usage', $items)->assertUnauthorized();

        // Visitor: the browser may only report browser services (not the server-side nearby scan).
        $this->guest()->postJson('/api/track/map-usage', $items)->assertOk();
        $this->assertSame(3, $this->usage('maps_js', 'listing_page_map'));
        $this->assertSame(0, $this->usage('places_nearby'));
        $this->assertSame('visitor', DB::table('map_usage_days')->where('service', 'maps_js')->value('audience'));
        $this->assertSame('browser', DB::table('map_usage_days')->where('service', 'maps_js')->value('side'));

        Sanctum::actingAs($this->person(2));
        $this->guest()->postJson('/api/track/map-usage', ['items' => [['service' => 'maps_js', 'feature' => 'listing_page_map', 'calls' => 2]]])->assertOk();
        $this->assertSame(2, (int) DB::table('map_usage_days')->where('audience', 'agent')->sum('calls'));
    }

    public function test_one_report_is_capped_so_the_counts_cannot_be_inflated_in_one_go(): void
    {
        $one = fn (int $calls) => ['items' => [['service' => 'maps_js', 'feature' => 'home_map', 'calls' => $calls]]];

        $this->guest()->postJson('/api/track/map-usage', $one(51))->assertUnprocessable();
        $this->guest()->postJson('/api/track/map-usage', ['items' => array_fill(0, 21, $one(1)['items'][0])])->assertUnprocessable();
        $this->guest()->postJson('/api/track/map-usage', ['items' => [['service' => 'bing', 'calls' => 1]]])->assertUnprocessable();
        $this->assertSame(0, DB::table('map_usage_days')->count());
    }

    public function test_the_website_server_reports_its_google_calls_with_the_build_token(): void
    {
        $body = ['items' => [['service' => 'places_nearby', 'feature' => 'nearby_scan', 'audience' => 'agent', 'calls' => 10], ['service' => 'maps_js', 'feature' => 'home_map', 'calls' => 5]]];

        $this->postJson('/api/maps/usage', $body)->assertUnauthorized();
        $this->withHeader('X-Build-Token', 'wrong')->postJson('/api/maps/usage', $body)->assertUnauthorized();

        $this->web()->postJson('/api/maps/usage', $body)->assertOk();
        $this->assertSame(10, $this->usage('places_nearby', 'nearby_scan'));
        $this->assertSame('agent', DB::table('map_usage_days')->where('service', 'places_nearby')->value('audience'));
        $this->assertSame('server', DB::table('map_usage_days')->where('service', 'places_nearby')->value('side'));
        $this->assertSame(0, $this->usage('maps_js'));   // a server cannot report a browser map load
    }

    public function test_a_google_geocode_is_counted_under_its_part_of_the_site_and_a_failure_is_counted_as_an_error(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::sequence()
            ->push(['status' => 'OK', 'results' => [['geometry' => ['location' => ['lat' => 10.31, 'lng' => 123.89]]]]])
            ->push(['status' => 'REQUEST_DENIED'])]);

        $geocoder = app(GoogleGeocodingService::class);
        $this->assertSame(['lat' => 10.31, 'lng' => 123.89], $geocoder->geocode('IT Park, Cebu', 'facility_admin'));
        $this->assertSame(1, $this->usage('geocoding', 'facility_admin'));

        try {
            $geocoder->geocode('Somewhere', 'facility_admin');
            $this->fail('A refused Google answer should throw.');
        } catch (RuntimeException) {
        }
        $this->assertSame(1, (int) DB::table('map_usage_days')->where('outcome', 'error')->sum('calls'));
    }

    public function test_a_refusal_from_google_is_logged_with_its_reason_once_per_ten_minutes_and_never_with_the_key(): void
    {
        Cache::flush();
        Log::spy();
        $denied = ['status' => 'REQUEST_DENIED', 'error_message' => 'The provided API key is expired.'];
        Http::fake(['maps.googleapis.com/*' => Http::sequence()->push($denied)->push($denied)->push($denied)->push(['status' => 'OVER_QUERY_LIMIT'])]);
        $geocoder = app(GoogleGeocodingService::class);

        foreach ([1, 2, 3] as $attempt) {
            try {
                $geocoder->reverseGeocode(10.3, 123.9, 'backfill');
                $this->fail('A refused Google answer should throw.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('REQUEST_DENIED (The provided API key is expired.)', $e->getMessage());
                $this->assertStringNotContainsString('server-key', $e->getMessage());
            }
        }

        // Three refusals, one line, with Google's reason and no key.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'refused by Google')
            && $context === ['status' => 'REQUEST_DENIED', 'reason' => 'The provided API key is expired.']);

        // A different status is its own line, and forward lookups are logged the same way.
        try {
            $geocoder->geocode('IT Park, Cebu', 'facility_admin');
            $this->fail('A refused Google answer should throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Google Geocoding returned status OVER_QUERY_LIMIT.', $e->getMessage());
        }
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_while_the_provider_is_openstreetmap_geocoding_never_touches_google(): void
    {
        Setting::set('maps.nearby_provider', 'osm');
        Http::fake([
            'nominatim.openstreetmap.org/search*' => Http::response([['lat' => '10.3', 'lon' => '123.9']]),
            'nominatim.openstreetmap.org/reverse*' => Http::response(['display_name' => 'X, Cebu', 'address' => [
                'country_code' => 'ph', 'road' => 'Salinas Dr', 'suburb' => 'Lahug', 'city' => 'Cebu City', 'state_district' => 'Cebu',
            ]]),
        ]);

        $geocoder = app(GoogleGeocodingService::class);
        $this->assertSame(['lat' => 10.3, 'lng' => 123.9], $geocoder->geocode('IT Park, Cebu', 'facility_admin'));

        $found = $geocoder->reverseGeocode(10.3, 123.9, 'zonal_chat');
        $this->assertSame('Cebu City', $found['locality']);
        $this->assertSame('Lahug', $found['sublocality']);
        $this->assertSame('Cebu', $found['province']);
        $this->assertSame('Salinas Dr', $found['route']);
        $this->assertSame('osm', $found['source']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'googleapis.com'));
        $this->assertSame(1, $this->usage('osm_geocoding', 'facility_admin'));
        $this->assertSame(1, $this->usage('osm_geocoding', 'zonal_chat'));
        $this->assertSame(0, $this->usage('geocoding'));
    }

    public function test_a_thin_openstreetmap_answer_is_not_kept_as_done_so_the_pin_is_looked_up_again_on_google(): void
    {
        foreach (['properties' => fn (Blueprint $t) => [$t->id(), $t->text('geo_coordinates')->nullable(), $t->unsignedBigInteger('geo_city_id')->nullable(), $t->unsignedBigInteger('geo_barangay_id')->nullable(), $t->timestamp('geo_geocoded_at')->nullable()],
            'provinces' => fn (Blueprint $t) => [$t->id(), $t->string('name')],
            'cities' => fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->unsignedBigInteger('province_id')->nullable()],
            'barangays' => fn (Blueprint $t) => [$t->id(), $t->string('name'), $t->unsignedBigInteger('city_id')]] as $table => $columns) {
            Schema::create($table, $columns);
        }
        DB::table('provinces')->insert(['id' => 1, 'name' => 'Cebu']);
        DB::table('cities')->insert(['id' => 7, 'name' => 'Cebu City', 'province_id' => 1]);
        DB::table('properties')->insert([['id' => 1, 'geo_coordinates' => json_encode(['lat' => 10.3, 'lng' => 123.9])], ['id' => 2, 'geo_coordinates' => json_encode(['lat' => 10.3, 'lng' => 123.9])]]);

        Setting::set('maps.nearby_provider', 'osm');
        Http::fake(['nominatim.openstreetmap.org/reverse*' => Http::sequence()
            ->push(['address' => ['country_code' => 'ph', 'county' => 'Cebu']])                     // thin: no city
            ->push(['address' => ['country_code' => 'ph', 'city' => 'Cebu City', 'county' => 'Cebu']])]);

        $resolver = app(PropertyGeoResolver::class);
        $this->assertFalse($resolver->resolveById(1));
        $this->assertNull(DB::table('properties')->where('id', 1)->value('geo_geocoded_at'));

        $this->assertTrue($resolver->resolveById(2));
        $this->assertSame(7, (int) DB::table('properties')->where('id', 2)->value('geo_city_id'));
        $this->assertNotNull(DB::table('properties')->where('id', 2)->value('geo_geocoded_at'));
    }
}
