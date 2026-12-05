<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesListingFeedTables;
use Tests\TestCase;

/**
 * The listing sitemap of the website (sitemap-listings-N.xml) is built from /api/sitemap/listing-images, and drops a listing
 * whose property is not active (sold, rented, leased: their pages carry noindex) by reading `property.status`. That only
 * works while the API sends the status, so the property it loads for each listing carries it.
 */
class SitemapListingStatusTest extends TestCase
{
    use CreatesAuthTables;
    use CreatesListingFeedTables;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.guest_api_secret' => 'guest-secret']);

        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent']]);
        $this->createListingFeedTables();
    }

    private function guest(): static
    {
        $payload = json_encode(['exp' => time() + 600]);

        return $this->withHeader('X-Guest-Token', base64_encode($payload).'.'.hash_hmac('sha256', $payload, 'guest-secret'));
    }

    public function test_each_listing_of_the_image_sitemap_says_the_status_of_its_property(): void
    {
        $active = $this->feedListing(['status' => 'active']);
        $sold = $this->feedListing(['status' => 'sold']);
        $rented = $this->feedListing(['status' => 'rented']);
        $leased = $this->feedListing(['status' => 'leased']);

        $rows = collect($this->guest()->getJson('/api/sitemap/listing-images?per_page=50')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('active', $rows[$active]['property']['status']);
        $this->assertSame('sold', $rows[$sold]['property']['status']);
        $this->assertSame('rented', $rows[$rented]['property']['status']);
        $this->assertSame('leased', $rows[$leased]['property']['status']);

        // The property is still only what the sitemap needs: its id, its photos and now its status.
        $this->assertSame(['id', 'photos', 'status'], array_keys($rows[$sold]['property']));
    }

    public function test_the_status_the_website_reads_is_the_one_its_filter_keeps_a_listing_by(): void
    {
        $this->feedListing(['status' => 'active']);
        $this->feedListing(['status' => 'sold']);
        $this->feedListing(['status' => 'rented', 'visibility' => 'private']); // not in the sitemap at all

        $rows = $this->guest()->getJson('/api/sitemap/listing-images?per_page=50')->assertOk()->json('data');

        // The website's isIndexableStatus(): an empty status or "active" is indexable, anything else is not.
        $indexable = array_values(array_filter($rows, fn (array $row): bool => in_array((string) ($row['property']['status'] ?? ''), ['', 'active'], true)));

        $this->assertCount(2, $rows, 'a private listing is not in the sitemap');
        $this->assertCount(1, $indexable, 'a sold listing is not offered as indexable once the status is there to read');
    }

    public function test_reading_the_sitemap_does_not_flip_an_authority_to_sell_that_has_expired(): void
    {
        // Selecting a property loads it through the model, whose read hook saves an expired Authority to Sell: only its
        // id, photos and status are selected, so the hook has nothing to act on and nothing is written.
        Schema::table('properties', function (Blueprint $table) {
            $table->string('ats_status')->nullable()->default('approve');
            $table->date('ats_expiration_date')->nullable();
        });

        $listing = $this->feedListing(['status' => 'active']);
        $propertyId = DB::table('listings')->where('id', $listing)->value('property_id');
        DB::table('properties')->where('id', $propertyId)->update(['ats_status' => 'approve', 'ats_expiration_date' => '2020-01-01']);

        $this->guest()->getJson('/api/sitemap/listing-images?per_page=50')->assertOk();

        $this->assertSame('approve', DB::table('properties')->where('id', $propertyId)->value('ats_status'));
    }
}
