<?php

namespace Tests\Feature;

use App\Http\Controllers\ListingController;
use App\Models\Agent;
use App\Models\Listing;
use App\Models\Property;
use App\Models\User;
use App\Services\Listing\ListingFeaturing;
use App\Services\Listing\ListingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * No featuring without a valid Authority to Sell.
 *
 * A valid ATS is a file on record, approved, and not past its expiry date (the date itself counts as expired). Every
 * path that turns the featured flag ON answers to it: an agent spending a token, the admin's star, the quick edit and
 * the listing form. The public rail applies it when it is read, and the daily clean-up un-features what expired or was
 * rejected. Turning featuring OFF is never refused. Plus the two My Listings / All Listings ATS views that cut across
 * the status buckets: expiring within 30 days, and no file on record.
 *
 * "Now" is Nov 10, 2026. The shared fixture: a1 (user u1) owns L1; a3 (u3) owns L4; all Cebu/Davao, active.
 */
class ListingFeaturingTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-10 06:00:00', 'UTC'));

        $this->createExecutiveReportTables();
        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);

        Schema::create('furnishings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('nearby_facilities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
        });
        Schema::create('assume_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('listing_id');
        });
        Schema::create('conversation_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conversation_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('purged_at')->nullable();
        });
        Schema::table('property_attributes', function (Blueprint $table) {
            $table->softDeletes();
        });
        (require database_path('migrations/2026_07_07_000002_create_listing_slug_histories_table.php'))->up();
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::table('listings', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->unsignedInteger('clicks')->default(0);
            $table->boolean('is_featured')->default(false);
            $table->timestamp('featured_until')->nullable();
            $table->string('photos_migration_note')->nullable();
            $table->json('agent_edited_fields')->nullable();
            $table->json('audit_edited_fields')->nullable();
            $table->timestamp('re_submitted_at')->nullable();
        });
        // What the listing form writes through the model, beyond the report's trimmed fixture.
        foreach ([
            'created_by' => 'unsignedBigInteger', 'updated_by' => 'unsignedBigInteger', 'name' => 'string', 'address' => 'string',
            'photos' => 'json', 'amenities' => 'json', 'description' => 'text', 'ats_attachments' => 'json', 'agent_ats_remarks' => 'text',
            'reviewed_by' => 'unsignedBigInteger', 'furnishing_id' => 'unsignedBigInteger', 'turnover_status' => 'string',
            'status_remark' => 'text', 'photos_variants_generated_at' => 'timestamp',
        ] as $column => $type) {
            if (! Schema::hasColumn('properties', $column)) {
                Schema::table('properties', fn (Blueprint $table) => $table->{$type}($column)->nullable());
            }
        }
        if (! Schema::hasColumn('properties', 'is_project')) {
            Schema::table('properties', fn (Blueprint $table) => $table->boolean('is_project')->default(false));
        }
        Schema::create('feature_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('created_by');
            $table->string('token', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->unsignedBigInteger('listing_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function propertyOf(int $listingId): int
    {
        return (int) DB::table('listings')->where('id', $listingId)->value('property_id');
    }

    /** Give a listing an ATS: valid by default (a file, approved, a date well ahead). */
    private function ats(int $listingId, array $o = []): void
    {
        DB::table('properties')->where('id', $this->propertyOf($listingId))->update($o + [
            'has_ats_files' => true, 'ats_status' => 'approve', 'ats_expiration_date' => '2027-06-30', 'status' => 'active',
        ]);
    }

    private function token(int $agentId, string $expires = '2026-12-31 00:00:00'): int
    {
        static $n = 0;

        return DB::table('feature_tokens')->insertGetId([
            'agent_id' => $agentId, 'created_by' => $this->id['admin'], 'token' => 'TOKEN'.(++$n),
            'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function applyToken(int $tokenId, int $listingId): TestResponse
    {
        return $this->postJson("/api/feature-tokens/{$tokenId}/apply", ['listing_id' => $listingId]);
    }

    private function star(int $listingId, bool $on): TestResponse
    {
        return $this->patchJson("/api/listings/{$listingId}/featured", ['is_featured' => $on]);
    }

    private function featured(int $listingId): bool
    {
        return (bool) DB::table('listings')->where('id', $listingId)->value('is_featured');
    }

    /** The states that are NOT a valid ATS (or not a listing that can be featured), with the sentence each is told. */
    public static function refusals(): array
    {
        return [
            'no file on record' => [['has_ats_files' => false], [], ListingFeaturing::NO_ATS],
            'waiting for approval' => [['ats_status' => 'pending'], [], ListingFeaturing::ATS_PENDING],
            'rejected' => [['ats_status' => 'rejected'], [], ListingFeaturing::ATS_REJECTED],
            'marked expired' => [['ats_status' => 'expired'], [], ListingFeaturing::ATS_EXPIRED],
            'expires today' => [['ats_expiration_date' => '2026-11-10'], [], ListingFeaturing::ATS_EXPIRED],
            'expired yesterday, not flipped yet' => [['ats_expiration_date' => '2026-11-09'], [], ListingFeaturing::ATS_EXPIRED],
            'sold' => [['status' => 'sold'], [], 'Only an available listing can be featured. This one is marked sold.'],
            'private' => [[], ['visibility' => 'private'], ListingFeaturing::NOT_PUBLIC],
        ];
    }

    // ── The rule itself ─────────────────────────────────────────────────────

    public function test_a_valid_ats_is_a_file_an_approval_and_a_date_that_has_not_come(): void
    {
        $listing = $this->id['L1'];
        $query = fn () => Property::query()->whereKey($this->propertyOf($listing))->withValidAts()->exists();
        $model = fn () => Property::query()->findOrFail($this->propertyOf($listing))->hasValidAts();

        $this->ats($listing);
        $this->assertTrue($query());
        $this->assertTrue($model());
        $this->assertNull(ListingFeaturing::refusal(Listing::findOrFail($listing)));

        // No expiry date at all is not an expired one.
        $this->ats($listing, ['ats_expiration_date' => null]);
        $this->assertTrue($query());
        $this->assertTrue($model());

        // Tomorrow still holds; today does not.
        $this->ats($listing, ['ats_expiration_date' => '2026-11-11']);
        $this->assertTrue($query());
        $this->assertTrue($model());
        $this->ats($listing, ['ats_expiration_date' => '2026-11-10']);
        $this->assertFalse($query());

        foreach ([['has_ats_files' => false], ['ats_status' => 'pending'], ['ats_status' => 'rejected'], ['ats_status' => 'expired']] as $bad) {
            $this->ats($listing, $bad);
            $this->assertFalse($query(), json_encode($bad));
            $this->assertFalse($model(), json_encode($bad));
        }
    }

    // ── An agent spending a token ───────────────────────────────────────────

    #[DataProvider('refusals')]
    public function test_a_token_is_refused_and_not_spent_without_a_valid_ats(array $property, array $listing, string $message): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1, $property);
        if ($listing !== []) {
            DB::table('listings')->where('id', $l1)->update($listing);
        }
        $token = $this->token($this->id['a1']);

        $this->as($this->id['u1']);
        $this->applyToken($token, $l1)->assertStatus(422)->assertJsonPath('message', $message);

        $this->assertFalse($this->featured($l1));
        $row = DB::table('feature_tokens')->find($token);
        $this->assertNull($row->used_at, 'the token is still the agent\'s to use');
        $this->assertNull($row->listing_id);
    }

    public function test_a_token_features_a_listing_with_a_valid_ats(): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1);
        $token = $this->token($this->id['a1']);

        $this->as($this->id['u1']);
        $this->applyToken($token, $l1)->assertOk()->assertJsonPath('listing_id', $l1);

        $this->assertTrue($this->featured($l1));
        $this->assertNotNull(DB::table('listings')->where('id', $l1)->value('featured_until'));
        $row = DB::table('feature_tokens')->find($token);
        $this->assertNotNull($row->used_at);
        $this->assertSame($l1, (int) $row->listing_id);

        // Somebody else's listing is still not theirs to feature, whatever its ATS.
        $this->ats($this->id['L4']);
        $this->applyToken($this->token($this->id['a1']), $this->id['L4'])->assertNotFound();
    }

    // ── The admin's star ────────────────────────────────────────────────────

    #[DataProvider('refusals')]
    public function test_the_admin_star_is_refused_without_a_valid_ats(array $property, array $listing, string $message): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1, $property);
        if ($listing !== []) {
            DB::table('listings')->where('id', $l1)->update($listing);
        }

        $this->as($this->id['admin']);
        $this->star($l1, true)->assertStatus(422)->assertJsonPath('message', $message);
        $this->assertFalse($this->featured($l1));
    }

    public function test_the_admin_star_works_with_a_valid_ats_and_turning_it_off_is_never_refused(): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1);

        $this->as($this->id['admin']);
        $this->star($l1, true)->assertOk()->assertJsonPath('is_featured', true);
        $this->assertTrue($this->featured($l1));

        // The ATS lapses: the star can still be taken off.
        $this->ats($l1, ['ats_status' => 'expired', 'ats_expiration_date' => '2026-11-01']);
        $this->star($l1, false)->assertOk()->assertJsonPath('is_featured', false);
        $this->assertFalse($this->featured($l1));

        // And with no ATS at all.
        $this->ats($this->id['L4'], ['has_ats_files' => false]);
        $this->star($this->id['L4'], false)->assertOk();
    }

    public function test_the_star_is_still_an_admins_only(): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1);

        $this->as($this->id['u1']); // the owner
        $this->star($l1, true)->assertForbidden();
        $this->assertFalse($this->featured($l1));
    }

    // ── The quick edit and the listing form ─────────────────────────────────

    public function test_the_quick_edit_answers_to_the_same_rule(): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1, ['ats_status' => 'pending']);

        $this->as($this->id['admin']);
        $this->putJson('/api/listings/'.$l1, ['is_featured' => true])->assertStatus(422)->assertJsonPath('message', ListingFeaturing::ATS_PENDING);
        $this->assertFalse($this->featured($l1));

        $this->ats($l1);
        $this->putJson('/api/listings/'.$l1, ['is_featured' => true])->assertSuccessful();
        $this->assertTrue($this->featured($l1));

        // Already featured: another edit that repeats the flag is not judged again, and taking it off always works.
        $this->ats($l1, ['ats_status' => 'pending']);
        $this->putJson('/api/listings/'.$l1, ['is_featured' => true, 'name' => 'A better title'])->assertSuccessful();
        $this->putJson('/api/listings/'.$l1, ['is_featured' => false])->assertSuccessful();
        $this->assertFalse($this->featured($l1));
    }

    public function test_the_listing_form_cannot_feature_a_listing_without_a_valid_ats_and_undoes_the_whole_edit(): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1, ['ats_status' => 'pending']);
        $before = DB::table('listings')->where('id', $l1)->value('name');
        $agent = Agent::query()->findOrFail($this->id['a1']);

        try {
            app(ListingService::class)->updateListing(['is_featured' => true, 'name' => 'Renamed in the same edit'], Listing::findOrFail($l1), $agent);
            $this->fail('A listing with a pending ATS was featured through the form.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(ListingFeaturing::ATS_PENDING, $e->getMessage());
        }

        $this->assertFalse($this->featured($l1));
        $this->assertSame($before, DB::table('listings')->where('id', $l1)->value('name'), 'the rest of the edit was undone with it');

        // With a valid ATS the same edit goes through.
        $this->ats($l1);
        app(ListingService::class)->updateListing(['is_featured' => true, 'name' => 'Renamed in the same edit'], Listing::findOrFail($l1), $agent);
        $this->assertTrue($this->featured($l1));
        $this->assertSame('Renamed in the same edit', DB::table('listings')->where('id', $l1)->value('name'));

        // Featured already: an ordinary edit still saves even though the ATS has gone back to pending.
        $this->ats($l1, ['ats_status' => 'pending']);
        app(ListingService::class)->updateListing(['is_featured' => true, 'name' => 'Edited again'], Listing::findOrFail($l1), $agent);
        $this->assertSame('Edited again', DB::table('listings')->where('id', $l1)->value('name'));
    }

    public function test_an_edit_that_itself_sends_the_ats_back_to_pending_cannot_feature_in_the_same_breath(): void
    {
        $l1 = $this->id['L1'];
        $this->ats($l1);
        $agent = Agent::query()->findOrFail($this->id['a1']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(ListingFeaturing::ATS_PENDING);

        // A new expiry date re-opens the ATS review, so what this edit leaves behind is a pending ATS.
        app(ListingService::class)->updateListing(['is_featured' => true, 'ats_expiration_date' => '2028-01-01'], Listing::findOrFail($l1), $agent);
    }

    public function test_a_listing_being_made_cannot_be_featured(): void
    {
        $properties = DB::table('properties')->count();
        $listings = DB::table('listings')->count();

        try {
            app(ListingService::class)->createListing([
                'property_subtype_id' => 11, 'property_type_id' => 1, 'name' => 'A new condo', 'address' => 'Cebu City', 'price' => 3000000, 'is_featured' => true,
            ], Agent::query()->findOrFail($this->id['a1']));
            $this->fail('A new listing was featured.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(ListingFeaturing::NEW_LISTING, $e->getMessage());
        }

        $this->assertSame($properties, DB::table('properties')->count(), 'nothing was written');
        $this->assertSame($listings, DB::table('listings')->count());
    }

    // ── The public rail and the daily clean-up ──────────────────────────────

    /** @return list<int> the ids on the public featured rail */
    private function rail(): array
    {
        return app(ListingController::class)->featured(Request::create('/api/listings/featured'))->collection->pluck('id')->sort()->values()->all();
    }

    public function test_the_rail_shows_only_featured_listings_whose_ats_still_holds(): void
    {
        $valid = $this->id['L1'];
        $expired = $this->id['L3'];
        $sold = $this->id['L4'];
        $pending = $this->id['L9'];

        foreach ([$valid, $expired, $sold, $pending] as $id) {
            $this->ats($id);
            DB::table('listings')->where('id', $id)->update(['is_featured' => true, 'visibility' => 'public']);
        }
        $this->assertSame([$valid, $expired, $sold, $pending], $this->rail());

        // One lapses (the date has come, the status not flipped yet), one is sold, one goes back to pending.
        $this->ats($expired, ['ats_expiration_date' => '2026-11-10']);
        $this->ats($sold, ['status' => 'sold']);
        $this->ats($pending, ['ats_status' => 'pending']);

        $this->assertSame([$valid], $this->rail());
        // Nothing was written: they are still flagged, and come back by themselves.
        $this->assertTrue($this->featured($pending));
        $this->ats($pending);
        $this->assertSame([$valid, $pending], $this->rail());
    }

    public function test_the_daily_clean_up_unfeatures_an_expired_or_rejected_ats_and_leaves_a_pending_one(): void
    {
        $valid = $this->id['L1'];
        $expired = $this->id['L3'];
        $dated = $this->id['L4'];
        $rejected = $this->id['L6'];
        $pending = $this->id['L9'];

        foreach ([$valid, $expired, $dated, $rejected, $pending] as $id) {
            $this->ats($id);
            DB::table('listings')->where('id', $id)->update(['is_featured' => true, 'featured_until' => '2026-12-31 00:00:00']);
        }
        $this->ats($expired, ['ats_status' => 'expired']);
        $this->ats($dated, ['ats_expiration_date' => '2026-11-10']);    // the date has come, the status still says approve
        $this->ats($rejected, ['ats_status' => 'rejected']);
        $this->ats($pending, ['ats_status' => 'pending']);              // an edit re-opened its review: the token is not burned

        $this->artisan('listings:expire-featured')
            ->expectsOutputToContain('un-featured 3 more whose Authority to Sell expired or was rejected')
            ->assertSuccessful();

        $this->assertTrue($this->featured($valid));
        $this->assertTrue($this->featured($pending));
        foreach ([$expired, $dated, $rejected] as $id) {
            $this->assertFalse($this->featured($id));
            $this->assertNull(DB::table('listings')->where('id', $id)->value('featured_until'));
        }
    }

    // ── The two ATS views of the listing lists ──────────────────────────────

    public function test_all_listings_can_show_an_ats_expiring_within_thirty_days_and_no_ats_on_file(): void
    {
        // Everything starts with no file. Then: one expiring in 20 days, one in 30 (the edge), one in 31, one valid with
        // no date, one whose file is there but expired, one pending with a near date.
        DB::table('properties')->update(['has_ats_files' => false, 'ats_status' => 'approve', 'ats_expiration_date' => null]);
        $this->ats($this->id['L1'], ['ats_expiration_date' => '2026-11-30']);
        $this->ats($this->id['L3'], ['ats_expiration_date' => '2026-12-10']);
        $this->ats($this->id['L4'], ['ats_expiration_date' => '2026-12-11']);
        $this->ats($this->id['L6'], ['ats_expiration_date' => null]);
        $this->ats($this->id['L8'], ['ats_status' => 'expired', 'ats_expiration_date' => '2026-11-01']);
        $this->ats($this->id['L9'], ['ats_status' => 'pending', 'ats_expiration_date' => '2026-11-20']);

        $this->as($this->id['admin']);
        $ids = fn (array $query) => collect($this->getJson('/api/all-listings?'.http_build_query($query + ['per_page' => 50]))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$this->id['L1'], $this->id['L3']], $ids(['ats_status' => 'expiring']));

        $none = $ids(['ats_status' => 'none']);
        $this->assertNotContains($this->id['L1'], $none);
        $this->assertNotContains($this->id['L8'], $none, 'an expired ATS is a file on record');
        $this->assertContains($this->id['L2'], $none);
        $total = count($ids([]));
        $this->assertCount($total - 6, $none);

        $counts = $this->getJson('/api/all-listings?per_page=5')->assertOk()->json('counts.ats');
        $this->assertSame(2, $counts['expiring']);
        $this->assertSame($total - 6, $counts['none']);
        // The buckets there always were are counted as they always were.
        $this->assertSame(1, $counts['pending']);
        $this->assertSame(1, $counts['expired']);
    }

    public function test_my_listings_has_the_same_two_views(): void
    {
        DB::table('properties')->update(['has_ats_files' => false, 'ats_status' => 'approve', 'ats_expiration_date' => null]);
        $this->ats($this->id['L1'], ['ats_expiration_date' => '2026-11-30']);

        $this->as($this->id['u1']); // a1 owns L1, L2 and L9
        $ids = fn (string $ats) => collect($this->getJson('/api/my-listings?per_page=50&ats_status='.$ats)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$this->id['L1']], $ids('expiring'));
        $this->assertSame([$this->id['L2'], $this->id['L9']], $ids('none'));

        $counts = $this->getJson('/api/my-listings?per_page=5')->assertOk()->json('counts.ats');
        $this->assertSame(1, $counts['expiring']);
        $this->assertSame(2, $counts['none']);
    }

    public function test_the_lists_still_load_where_the_has_ats_files_column_is_missing(): void
    {
        Schema::dropColumns('properties', ['has_ats_files']);

        $this->as($this->id['admin']);
        $counts = $this->getJson('/api/all-listings?per_page=5')->assertOk()->json('counts.ats');

        $this->assertSame(0, $counts['expiring']);
        $this->assertSame(0, $counts['none']);
        $this->assertArrayHasKey('pending', $counts, 'the buckets that were always there are still counted');
    }
}
