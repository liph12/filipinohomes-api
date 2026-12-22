<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesListingFeedTables;
use Tests\TestCase;

/**
 * GET /sitemap/search-locations: free-text addresses with at least `min_total` publicly listed properties. Rewritten
 * from a per-property EXISTS (504 after 20 s on production) to joins from the public listings; these pin the rules
 * it kept: properties are counted (not listings), only what Listing::publiclyListed() shows counts, and only an
 * address whose barangay, city and province are on file.
 */
class SitemapSearchLocationsTest extends TestCase
{
    use CreatesAuthTables;
    use CreatesListingFeedTables;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent']]);
        $this->createListingFeedTables();

        DB::table('provinces')->insert(['id' => 1, 'name' => 'Cebu']);
        DB::table('cities')->insert(['id' => 10, 'name' => 'Talisay City', 'province_id' => 1]);
        DB::table('barangays')->insert(['id' => 100, 'name' => 'Tabunok', 'city_id' => 10]);
    }

    /** A public listing whose property is at this address. */
    private function at(string $address, array $o = [], ?int $barangay = 100): int
    {
        $listing = $this->feedListing($o);
        $propertyId = DB::table('listings')->where('id', $listing)->value('property_id');
        DB::table('properties')->where('id', $propertyId)->update(['address' => $address, 'address_id' => $barangay]);

        return $listing;
    }

    private function locations(string $query = ''): array
    {
        return $this->getJson('/api/sitemap/search-locations?'.$query)->assertOk()->json();
    }

    public function test_addresses_count_their_publicly_listed_properties_most_first(): void
    {
        $agent = $this->feedAgent()[0];
        foreach (range(1, 3) as $i) {
            $this->at('Talisay, Cebu, Philippines', ['agent' => $agent]);
        }
        $this->at('Tabunok, Talisay City', ['agent' => $agent]);

        $json = $this->locations();

        $this->assertSame([
            ['address' => 'Talisay, Cebu, Philippines', 'slug' => 'talisay-cebu-philippines', 'total' => 3],
            ['address' => 'Tabunok, Talisay City', 'slug' => 'tabunok-talisay-city', 'total' => 1],
        ], $json['data']);
        $this->assertSame(['current_page' => 1, 'last_page' => 1, 'total' => 2], $json['meta']);
    }

    public function test_a_property_with_two_public_listings_counts_once(): void
    {
        $listing = $this->at('Talisay, Cebu, Philippines');
        $row = (array) DB::table('listings')->find($listing);
        DB::table('listings')->insert(array_merge($row, ['id' => null, 'code' => 'T-second', 'slug' => 'second', 'category_id' => 2]));

        $this->assertSame(1, $this->locations()['data'][0]['total']);
    }

    public function test_only_what_the_public_sees_counts(): void
    {
        $this->at('Talisay, Cebu, Philippines');
        $this->at('Talisay, Cebu, Philippines', ['visibility' => 'private']);
        $this->at('Talisay, Cebu, Philippines', ['agent' => $this->feedAgent('inactive')[0]]);
        $deleted = $this->at('Talisay, Cebu, Philippines');
        DB::table('listings')->where('id', $deleted)->update(['deleted_at' => now()]);
        // No barangay on file: not a place the site can name.
        $this->at('Somewhere', [], null);

        $data = $this->locations()['data'];

        $this->assertCount(1, $data);
        $this->assertSame(1, $data[0]['total']);
    }

    public function test_min_total_and_pages(): void
    {
        foreach (['A' => 3, 'B' => 2, 'C' => 2, 'D' => 1] as $address => $count) {
            foreach (range(1, $count) as $i) {
                $this->at("Street {$address}");
            }
        }

        $this->assertSame(['Street A', 'Street B', 'Street C'], array_column($this->locations('min_total=2')['data'], 'address'));

        $page2 = $this->locations('min_total=2&per_page=2&page=2');
        $this->assertSame(['Street C'], array_column($page2['data'], 'address'));
        $this->assertSame(['current_page' => 2, 'last_page' => 2, 'total' => 3], $page2['meta']);
    }
}
