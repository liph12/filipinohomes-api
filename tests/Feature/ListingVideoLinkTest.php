<?php

namespace Tests\Feature;

use App\Http\Resources\ListingResource;
use App\Models\Listing;
use App\Models\User;
use App\Services\Listing\ListingFeedSwitch;
use App\Services\Listing\ListingPriceRules;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesListingChangeFixtures;
use Tests\TestCase;

/**
 * A listing's own video link (listings.video_url, ListingVideo): what an agent may save, what the listing answers with,
 * that nothing breaks before the column's migration has run on the server, and that the generated YouTube slideshow is
 * shown only once uploads are watchable (services.youtube.show_on_site).
 */
class ListingVideoLinkTest extends TestCase
{
    use CreatesListingChangeFixtures;

    private const YOUTUBE = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00', 'Asia/Manila')->utc());
        $this->createListingChangeFixtures();
        ListingFeedSwitch::flush();
        ListingPriceRules::flush();

        Schema::table('listings', function (Blueprint $table) {
            $table->string('youtube_video_id')->nullable();
            $table->string('youtube_video_status')->nullable();
            $table->timestamp('youtube_video_uploaded_at')->nullable();
        });
        // What the wizard's save writes on the property that the shared fixture leaves out.
        Schema::table('properties', function (Blueprint $table) {
            if (! Schema::hasColumn('properties', 'name')) {
                $table->string('name')->nullable();
            }
        });

        [$this->id['maria'], $this->id['maria_user']] = $this->makeAgent(['first_name' => 'Maria', 'last_name' => 'Santos'], ['name' => 'Maria Santos']);
        [$this->id['pedro'], $this->id['pedro_user']] = $this->makeAgent(['first_name' => 'Pedro', 'last_name' => 'Reyes'], ['name' => 'Pedro Reyes']);
        $this->id['listing'] = $this->makeListing($this->id['maria'], ['name' => 'Lahug Townhouse', 'price' => 5_000_000]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ListingFeedSwitch::flush();
        ListingPriceRules::flush();
        parent::tearDown();
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_15_000001_add_video_url_to_listings_table.php'))->up();
    }

    /** @param  array<string, mixed>  $body */
    private function edit(array $body, ?int $userId = null)
    {
        $this->as($userId ?? $this->id['maria_user']);

        // The listing wizard's save (FullListingController::update → ListingService::updateListing).
        return $this->putJson('/api/full-listing/'.$this->id['listing'], $body);
    }

    public function test_the_owner_saves_a_video_link_and_the_listing_answers_with_it(): void
    {
        $this->migrate();

        $this->edit(['video_url' => '  '.self::YOUTUBE.' '])->assertOk()->assertJsonPath('data.video_url', self::YOUTUBE);
        $this->assertSame(self::YOUTUBE, DB::table('listings')->where('id', $this->id['listing'])->value('video_url'));

        foreach (['https://www.facebook.com/reel/123', 'https://vt.tiktok.com/ZS123/', 'https://vimeo.com/76979871', 'https://youtu.be/dQw4w9WgXcQ'] as $link) {
            $this->edit(['video_url' => $link])->assertOk()->assertJsonPath('data.video_url', $link);
        }

        // An empty link removes it; an edit that does not send it leaves it alone.
        $this->edit(['video_url' => self::YOUTUBE])->assertOk();
        $this->edit(['price' => 4_900_000])->assertOk()->assertJsonPath('data.video_url', self::YOUTUBE);
        $this->edit(['video_url' => ''])->assertOk()->assertJsonPath('data.video_url', null);
        $this->assertNull(DB::table('listings')->where('id', $this->id['listing'])->value('video_url'));
    }

    public function test_a_link_that_is_not_a_known_video_provider_over_https_is_refused(): void
    {
        $this->migrate();

        foreach ([
            'http://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'https://youtube.com.evil.example/watch?v=1',
            'https://youtube.com@evil.example/watch?v=1',
            'https://www.youtube.com:8443/watch?v=1',
            'https://example.com/video.mp4',
            'javascript:alert(1)',
            'https://www.youtube.com/watch?v="><script>',
        ] as $bad) {
            $this->edit(['video_url' => $bad])->assertUnprocessable()->assertJsonValidationErrors('video_url');
        }
        $this->assertNull(DB::table('listings')->where('id', $this->id['listing'])->value('video_url'));
    }

    public function test_another_agent_cannot_set_it(): void
    {
        $this->migrate();

        $this->edit(['video_url' => self::YOUTUBE], $this->id['pedro_user'])->assertForbidden();
        $this->assertNull(DB::table('listings')->where('id', $this->id['listing'])->value('video_url'));
    }

    public function test_before_the_migration_has_run_a_save_with_a_link_still_works_and_keeps_nothing(): void
    {
        $this->assertFalse(Schema::hasColumn('listings', 'video_url'));

        $this->edit(['price' => 4_800_000, 'video_url' => self::YOUTUBE])->assertOk()->assertJsonPath('data.video_url', null);
        $this->assertEquals(4_800_000, DB::table('listings')->where('id', $this->id['listing'])->value('price'));
    }

    public function test_the_generated_slideshow_shows_only_once_uploads_are_watchable_and_the_link_is_on_the_page_data(): void
    {
        $this->migrate();
        DB::table('listings')->where('id', $this->id['listing'])->update(['youtube_video_id' => 'abc123XYZ_-', 'youtube_video_status' => 'uploaded', 'video_url' => self::YOUTUBE]);
        $page = fn (): array => (new ListingResource(Listing::query()->findOrFail($this->id['listing'])))->toArray(request());

        // What the listing page reads carries the agent's own link.
        $this->assertSame(self::YOUTUBE, $page()['video_url']);

        // Before the channel's audit every upload is locked private: not shown.
        config(['services.youtube.show_on_site' => false]);
        $this->assertNull($page()['youtube_video_id']);

        config(['services.youtube.show_on_site' => true]);
        $this->assertSame('abc123XYZ_-', $page()['youtube_video_id']);

        // A failed upload is never shown.
        DB::table('listings')->where('id', $this->id['listing'])->update(['youtube_video_status' => 'failed']);
        $this->assertNull($page()['youtube_video_id']);
    }
}
