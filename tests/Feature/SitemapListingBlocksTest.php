<?php

namespace Tests\Feature;

use App\Services\Project\ProjectService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesListingFeedTables;
use Tests\TestCase;

/**
 * The website's listing sitemaps are blocks of listing ids (GET /sitemap/listing-images?block=N), not pages of the
 * list: a page shifted by one whenever a listing before it was published or taken down, so a listing sat in two
 * sitemaps or in none. And the project sitemap's date comes from the project list's `lastmod`.
 */
class SitemapListingBlocksTest extends TestCase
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

    /** Public listings at the given ids (the ids in between are private listings, not in any sitemap). */
    private function listingsAt(array $ids): void
    {
        $agent = $this->feedAgent()[0];
        for ($id = 1; $id <= max($ids); $id++) {
            $made = $this->feedListing(['agent' => $agent, 'visibility' => in_array($id, $ids, true) ? 'public' : 'private']);
            $this->assertSame($id, $made);
        }
    }

    private function ids(int $block): array
    {
        return collect($this->guest()->getJson("/api/sitemap/listing-images?block={$block}&block_size=100")->assertOk()->json('data'))
            ->pluck('id')->all();
    }

    public function test_a_block_holds_the_listings_whose_id_is_in_its_range(): void
    {
        $this->listingsAt([1, 99, 100, 101, 250]);

        $this->assertSame([1, 99, 100], $this->ids(1));
        $this->assertSame([101], $this->ids(2));
        $this->assertSame([250], $this->ids(3));

        $this->guest()->getJson('/api/sitemap/listing-images?block=2&block_size=100')
            ->assertJsonPath('meta.block', 2)
            ->assertJsonPath('meta.block_size', 100)
            ->assertJsonPath('meta.last_block', 3)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_a_listing_taken_down_does_not_move_any_other_listing_to_another_block(): void
    {
        $this->listingsAt([1, 99, 100, 101, 250]);
        $before = [$this->ids(2), $this->ids(3)];

        DB::table('listings')->where('id', 1)->update(['visibility' => 'private']);

        $this->assertSame([99, 100], $this->ids(1));
        $this->assertSame($before, [$this->ids(2), $this->ids(3)]);
    }

    public function test_the_number_of_blocks_comes_without_any_rows(): void
    {
        $this->listingsAt([1, 250]);

        $this->guest()->getJson('/api/sitemap/listing-images?blocks_only=1&block_size=100')
            ->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['block_size' => 100, 'last_block' => 3]]);
    }

    public function test_without_a_block_it_is_still_the_paginated_list(): void
    {
        $this->listingsAt([1, 2, 3]);

        $this->guest()->getJson('/api/sitemap/listing-images?per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.id', 3);
    }

    public function test_a_view_of_a_project_is_counted_without_stamping_it_as_edited(): void
    {
        Schema::table('projects', fn (Blueprint $t) => $t->unsignedBigInteger('views')->nullable());
        DB::table('projects')->insert(['id' => 7, 'name' => 'Viewed', 'slug' => 'viewed', 'views' => 3, 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-02-02 00:00:00']);

        $this->guest()->postJson('/api/project/viewed/view', ['device_id' => 'device-1'])->assertOk();

        $project = DB::table('projects')->find(7);
        $this->assertSame(4, (int) $project->views);
        $this->assertSame('2025-02-02 00:00:00', $project->updated_at, 'the project sitemap dates a project by its updated_at');
    }

    public function test_a_projects_lastmod_is_its_own_edit_or_its_newest_listing_whichever_is_later(): void
    {
        // The project list selects these; the shared fixture's projects table has only what the listing feed needs.
        Schema::table('projects', function (Blueprint $t) {
            foreach (['prov_id', 'city_id', 'brgy_id', 'views'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            foreach (['street', 'mapaddress', 'complete_address', 'featured_photo', 'photos_url', 'latitude', 'longitude'] as $c) {
                $t->text($c)->nullable();
            }
        });
        DB::table('projects')->insert([
            ['id' => 1, 'name' => 'Old project, new listing', 'slug' => 'a', 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-01-01 00:00:00'],
            ['id' => 2, 'name' => 'Edited project, old listing', 'slug' => 'b', 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ]);
        $this->feedListing(['project' => 1, 'created' => '2026-11-15 08:00:00', 'updated' => now()]);
        $this->feedListing(['project' => 2, 'created' => '2025-06-01 08:00:00', 'updated' => now()]);

        $rows = collect(app(ProjectService::class)->fetchProjectsWithListingsPaginated(12)->items())->keyBy('id');

        // The listing's created_at counts, not the updated_at the hourly rotation restamps.
        $this->assertSame('2026-11-15 08:00:00', (string) $rows[1]->lastmod);
        $this->assertSame('2026-12-01 00:00:00', (string) $rows[2]->lastmod);
    }
}
