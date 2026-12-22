<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Location\PinPlaceResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * GET /locations/at: the province, city and barangay of ours a map pin is in, from what OpenStreetMap names at the
 * pin. The answer is always IDs from our tables; a pin inside two of our barangays (the local name and the
 * official one around it) answers with the most local and offers the other.
 */
class PinPlaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.google_maps.geocoding_key' => '']);
        // The routes are public behind the website's guest token (the Sellers Link's owner is not signed in), so
        // every request here carries one, as the website's always do.
        config(['app.guest_api_secret' => 'test-guest-secret']);
        $this->withHeader('X-Guest-Token', $this->guestToken());

        foreach (['barangays', 'cities', 'provinces'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('provinces', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('cities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('postalcode')->nullable();
            $table->unsignedBigInteger('province_id')->nullable();
        });
        Schema::create('barangays', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('city_id');
        });

        DB::table('provinces')->insert([
            ['id' => 1, 'name' => 'Cebu'],
            ['id' => 2, 'name' => 'Bohol'],
        ]);
        DB::table('cities')->insert([
            ['id' => 10, 'name' => 'Cebu City', 'postalcode' => '6000', 'province_id' => 1],
            ['id' => 11, 'name' => 'Lapu-lapu City', 'postalcode' => '6015', 'province_id' => 1],
            ['id' => 30, 'name' => 'Carmen', 'postalcode' => null, 'province_id' => 1],
            ['id' => 31, 'name' => 'Carmen', 'postalcode' => '', 'province_id' => 2],
        ]);
        DB::table('barangays')->insert([
            ['id' => 100, 'name' => 'Guadalupe', 'city_id' => 10],
            ['id' => 101, 'name' => 'Banawa', 'city_id' => 10],
            ['id' => 102, 'name' => 'Tejero (Villa Gonzalo)', 'city_id' => 10],
            ['id' => 110, 'name' => 'Basak', 'city_id' => 11],
            ['id' => 300, 'name' => 'Poblacion', 'city_id' => 30],
            ['id' => 310, 'name' => 'Poblacion', 'city_id' => 31],
            ['id' => 311, 'name' => 'Katipunan', 'city_id' => 31],
        ]);
    }

    private function guestToken(): string
    {
        $json = json_encode(['exp' => time() + 600]);

        return base64_encode($json).'.'.hash_hmac('sha256', $json, 'test-guest-secret');
    }

    private function osm(array $address, string $label = 'Somewhere'): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response(['display_name' => $label, 'address' => $address + ['country_code' => 'ph']])]);
    }

    public function test_a_pin_is_named_by_its_most_local_barangay_and_offers_the_official_one(): void
    {
        $this->osm([
            'road' => 'Good Shepherd Road', 'neighbourhood' => 'Forest Hills', 'quarter' => 'Banawa', 'suburb' => 'Guadalupe',
            'city' => 'Cebu City', 'region' => 'Central Visayas',
        ], 'Good Shepherd Road, Forest Hills, Banawa, Guadalupe, Cebu City');

        $this->actingAs(User::factory()->make(['id' => 1]), 'sanctum')
            ->getJson('/api/locations/at?lat=10.315024&lng=123.874239')
            ->assertOk()
            ->assertExactJson([
                'found' => true,
                'province' => ['id' => 1, 'name' => 'Cebu'],
                'city' => ['id' => 10, 'name' => 'Cebu City', 'postalcode' => '6000'],
                'barangay' => ['id' => 101, 'name' => 'Banawa'],
                'alternatives' => [['id' => 100, 'name' => 'Guadalupe']],
                'street' => 'Good Shepherd Road',
                'label' => 'Good Shepherd Road, Forest Hills, Banawa, Guadalupe, Cebu City',
                'source' => 'openstreetmap',
            ]);

        // Asked once: the same pin is answered from the cache.
        app(PinPlaceResolver::class)->at(10.315024, 123.874239);
        Http::assertSentCount(1);
    }

    public function test_a_picked_search_result_is_placed_by_its_own_address_not_by_what_is_nearest_the_pin(): void
    {
        // What lies nearest the pin is a side street in Guadalupe; the result picked is on another road, in Banawa.
        $this->osm(['road' => '2nd Street', 'suburb' => 'Guadalupe', 'city' => 'Cebu City']);

        $query = http_build_query([
            'lat' => 10.315, 'lng' => 123.874, 'label' => 'A Tower, Main Avenue, Banawa, Cebu City',
            // "residential" is the development's name, never a street.
            'address' => ['residential' => 'A Tower', 'road' => 'Main Avenue', 'quarter' => 'Banawa', 'city' => 'Cebu City'],
        ]);
        $this->actingAs(User::factory()->make(['id' => 1]), 'sanctum')
            ->getJson('/api/locations/at?'.$query)
            ->assertOk()
            ->assertJsonPath('barangay.name', 'Banawa')
            ->assertJsonPath('street', 'Main Avenue')
            ->assertJsonPath('label', 'A Tower, Main Avenue, Banawa, Cebu City');
        Http::assertNothingSent();

        // A picked result that names no city of ours falls back to what is at the pin.
        $this->actingAs(User::factory()->make(['id' => 1]), 'sanctum')
            ->getJson('/api/locations/at?'.http_build_query(['lat' => 10.315, 'lng' => 123.874, 'address' => ['road' => 'Main Avenue']]))
            ->assertOk()
            ->assertJsonPath('barangay.name', 'Guadalupe')
            ->assertJsonPath('street', '2nd Street');
    }

    public function test_names_are_matched_whatever_their_spelling_of_city_and_brackets(): void
    {
        $places = app(PinPlaceResolver::class);

        $answer = $places->match(['areas' => ['Tejero'], 'cities' => ['City of Cebu'], 'provinces' => [], 'street' => null, 'label' => null]);
        $this->assertSame(102, $answer['barangay']['id']);

        $answer = $places->match(['areas' => ['Basak'], 'cities' => ['Lapu Lapu'], 'provinces' => ['Cebu'], 'street' => null, 'label' => null]);
        $this->assertSame([11, 110], [$answer['city']['id'], $answer['barangay']['id']]);

        // The city is ours, the area is not a barangay of it: the city alone.
        $answer = $places->match(['areas' => ['Forest Hills'], 'cities' => ['Cebu City'], 'provinces' => [], 'street' => 'A Road', 'label' => null]);
        $this->assertTrue($answer['found']);
        $this->assertNull($answer['barangay']);
        $this->assertSame('A Road', $answer['street']);
    }

    public function test_two_cities_of_one_name_are_told_apart_by_province_then_by_the_barangay_named(): void
    {
        $places = app(PinPlaceResolver::class);
        $carmen = ['cities' => ['Carmen'], 'street' => null, 'label' => null];

        $this->assertSame(31, $places->match($carmen + ['areas' => ['Poblacion'], 'provinces' => ['Bohol']])['city']['id']);
        $this->assertSame(31, $places->match($carmen + ['areas' => ['Katipunan'], 'provinces' => []])['city']['id']);
        $this->assertSame(30, $places->match($carmen + ['areas' => [], 'provinces' => ['Cebu']])['city']['id']);
    }

    public function test_a_pin_no_city_of_ours_can_be_named_for_is_not_found(): void
    {
        $this->osm(['city' => 'Nowhere City']);

        $this->assertFalse(app(PinPlaceResolver::class)->at(10.1, 123.1)['found']);
    }

    public function test_a_lookup_that_reached_no_map_service_is_not_remembered(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response('', 503)]);

        $answer = app(PinPlaceResolver::class)->at(10.2, 123.2);

        $this->assertFalse($answer['found']);
        $this->assertNull($answer['source']);
        $this->assertNull(Cache::get('pin-place:v2:10.20000,123.20000'));
    }

    public function test_google_names_the_pin_when_openstreetmap_does_not_answer(): void
    {
        config(['services.google_maps.geocoding_key' => 'test-key']);
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response('', 503),
            'maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [[
                'formatted_address' => 'Good Shepherd Rd, Cebu City, Cebu',
                'address_components' => [
                    ['long_name' => 'Good Shepherd Road', 'types' => ['route']],
                    ['long_name' => 'Guadalupe', 'types' => ['sublocality_level_1']],
                    ['long_name' => 'Cebu City', 'types' => ['locality']],
                    ['long_name' => 'Cebu', 'types' => ['administrative_area_level_2']],
                ],
            ]]]),
        ]);

        $answer = app(PinPlaceResolver::class)->at(10.3, 123.9);

        $this->assertSame('google', $answer['source']);
        $this->assertSame([10, 100, 'Good Shepherd Road'], [$answer['city']['id'], $answer['barangay']['id'], $answer['street']]);
    }

    public function test_barangays_are_searched_by_name_with_their_city_and_province_the_forms_city_first(): void
    {
        $user = User::factory()->make(['id' => 1]);

        // "Poblacion" is in both Carmens: the one the form is already in comes first.
        $this->actingAs($user, 'sanctum')->getJson('/api/locations/barangays?q=pobla&city_id=31')
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => 310, 'name' => 'Poblacion', 'city' => ['id' => 31, 'name' => 'Carmen', 'postalcode' => null], 'province' => ['id' => 2, 'name' => 'Bohol']],
                ['id' => 300, 'name' => 'Poblacion', 'city' => ['id' => 30, 'name' => 'Carmen', 'postalcode' => null], 'province' => ['id' => 1, 'name' => 'Cebu']],
            ]]);

        // A name that starts with the text comes before one that only contains it.
        DB::table('barangays')->insert(['id' => 120, 'name' => 'Upper Banawa', 'city_id' => 11]);
        $this->actingAs($user, 'sanctum')->getJson('/api/locations/barangays?q=banawa')
            ->assertOk()
            ->assertJsonPath('data.0.id', 101)
            ->assertJsonPath('data.1.id', 120);

        // A typed wildcard is not one; too short a text is refused.
        $this->actingAs($user, 'sanctum')->getJson('/api/locations/barangays?q=%25%25')->assertOk()->assertExactJson(['data' => []]);
        $this->actingAs($user, 'sanctum')->getJson('/api/locations/barangays?q=b')->assertStatus(422);
    }

    public function test_an_owner_who_is_not_signed_in_gets_the_place_of_a_pin_and_the_barangay_search(): void
    {
        $this->osm(['suburb' => 'Guadalupe', 'city' => 'Cebu City', 'state' => 'Cebu', 'road' => 'V. Rama Avenue']);

        $this->getJson('/api/locations/at?lat=10.315024&lng=123.874239')
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('city.id', 10)
            ->assertJsonPath('barangay.id', 100);

        $this->getJson('/api/locations/barangays?q=guada')
            ->assertOk()
            ->assertJsonPath('data.0.id', 100)
            ->assertJsonPath('data.0.city.id', 10);
    }

    public function test_it_needs_the_websites_guest_token_and_a_pin_in_the_philippines(): void
    {
        $this->getJson('/api/locations/at?lat=48.85&lng=2.35')->assertStatus(422);

        $this->withoutHeader('X-Guest-Token');
        $this->getJson('/api/locations/at?lat=10.3&lng=123.9')->assertUnauthorized();
        $this->getJson('/api/locations/barangays?q=guada')->assertUnauthorized();
    }
}
