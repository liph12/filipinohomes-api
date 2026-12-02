<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Models\User;
use App\Services\Listing\ListingFeedSwitch;
use App\Services\Listing\ListingPriceRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesListingChangeFixtures;
use Tests\TestCase;

/**
 * PUT /api/listings/{listing} with a price: the website's quick edit, which is how an agent changes a price from the
 * My Listings table. What it saves, the rule a price must pass (PlausibleListingPrice), what the audit says, who is
 * let in, and what a changed price does to a Verified listing's review. It pins today's behaviour, so that the service
 * the endpoint now calls (and that the change Claude prepares calls too) cannot drift from it.
 */
class ListingQuickEditPriceTest extends TestCase
{
    use CreatesListingChangeFixtures;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        $this->createListingChangeFixtures();
        ListingFeedSwitch::flush();
        ListingPriceRules::flush();

        [$this->id['maria'], $this->id['maria_user']] = $this->makeAgent(['first_name' => 'Maria', 'last_name' => 'Santos'], ['name' => 'Maria Santos']);
        [$this->id['pedro'], $this->id['pedro_user']] = $this->makeAgent(['first_name' => 'Pedro', 'last_name' => 'Reyes'], ['name' => 'Pedro Reyes']);
        $this->id['boss'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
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

    /** @param  array<string, mixed>  $body */
    private function edit(array $body, ?int $listing = null)
    {
        return $this->putJson('/api/listings/'.($listing ?? $this->id['listing']), $body);
    }

    private function listing(?int $id = null): object
    {
        return DB::table('listings')->where('id', $id ?? $this->id['listing'])->first();
    }

    private function enforce(): void
    {
        ListingFeedSwitch::set(ListingFeedSwitch::VALIDATION, 'enforce');
        ListingFeedSwitch::flush();
    }

    // ── What it saves, and what the audit says ──────────────────────────────

    public function test_the_owner_changes_the_price_and_the_listing_comes_back_as_the_resource(): void
    {
        $this->as($this->id['maria_user']);

        $this->edit(['price' => 4_800_000])->assertOk()->assertJsonPath('data.id', $this->id['listing'])->assertJsonPath('data.price', '4800000.00');

        $this->assertEquals(4_800_000, $this->listing()->price);
        $this->assertSame($this->id['maria_user'], (int) $this->listing()->updated_by);
    }

    public function test_the_audit_is_on_the_listing_with_the_quick_edit_source_and_says_who_edited_it(): void
    {
        $this->as($this->id['maria_user']);

        $this->edit(['price' => 4_800_000])->assertOk();

        $rows = $this->auditRows(Listing::class, $this->id['listing']);

        $this->assertCount(1, $rows);
        $this->assertSame('updated', $rows[0]->event);
        $this->assertSame('quick_edit', $rows[0]->source);
        $this->assertSame('listings', $rows[0]->category);
        $this->assertSame('Maria Santos edited Lahug Townhouse', $rows[0]->description);
        $this->assertSame('Maria Santos', $rows[0]->user_name);
        $this->assertSame('agent', $rows[0]->user_role);
        $this->assertNull($rows[0]->tags, 'a change made on the website itself is not tagged as an AI action');
        $this->assertEquals(5_000_000, json_decode($rows[0]->old_values, true)['price']);
        $this->assertEquals(4_800_000, json_decode($rows[0]->new_values, true)['price']);
    }

    public function test_the_price_alone_moves_and_the_status_and_visibility_stay(): void
    {
        DB::table('listings')->where('id', $this->id['listing'])->update(['visibility' => 'private']);
        $property = (array) $this->propertyOf($this->id['listing']);
        $this->as($this->id['maria_user']);

        $this->edit(['price' => 4_800_000])->assertOk();

        $this->assertSame('private', $this->listing()->visibility);
        $this->assertSame($property, (array) $this->propertyOf($this->id['listing']));
    }

    // ── What it does to the review of a Verified listing ────────────────────

    public function test_the_owner_changing_the_price_of_a_verified_listing_sends_it_back_to_review_in_the_same_save(): void
    {
        foreach (['verified', 'fully_verified'] as $status) {
            $listing = $this->makeListing($this->id['maria'], ['name' => 'Verified '.$status, 'price' => 3_000_000]);
            DB::table('listings')->where('id', $listing)->update(['verification_status' => $status]);
            $this->as($this->id['maria_user']);

            $this->edit(['price' => 3_100_000], $listing)->assertOk();

            $row = $this->listing($listing);
            $this->assertSame('pending_review', $row->verification_status, $status);
            $this->assertNotNull($row->re_submitted_at, $status);
            $this->assertSame([['label' => 'Price', 'original' => '3000000.00', 'current' => '3100000.00']], json_decode($row->agent_edited_fields, true), $status);

            // One audit row, and it records the new review state beside the price.
            $rows = $this->auditRows(Listing::class, $listing);
            $this->assertCount(1, $rows, $status);
            $this->assertSame('pending_review', json_decode($rows[0]->new_values, true)['verification_status'], $status);
        }
    }

    public function test_an_admins_price_edit_and_a_price_that_does_not_move_keep_the_review(): void
    {
        $listing = $this->makeListing($this->id['maria'], ['price' => 3_000_000]);
        DB::table('listings')->where('id', $listing)->update(['verification_status' => 'verified']);

        $this->as($this->id['boss']);
        $this->edit(['price' => 3_200_000], $listing)->assertOk();
        $this->assertSame('verified', $this->listing($listing)->verification_status);

        $this->as($this->id['maria_user']);
        $this->edit(['price' => '3200000.00'], $listing)->assertOk();
        $this->assertSame('verified', $this->listing($listing)->verification_status);
        $this->assertNull($this->listing($listing)->re_submitted_at);
    }

    public function test_a_listing_that_is_not_verified_stays_as_it_is(): void
    {
        foreach ([null, 'flagged', 'pending_review', 'unverified'] as $status) {
            $listing = $this->makeListing($this->id['maria'], ['price' => 3_000_000]);
            DB::table('listings')->where('id', $listing)->update(['verification_status' => $status]);
            $this->as($this->id['maria_user']);

            $this->edit(['price' => 3_100_000], $listing)->assertOk();

            $this->assertSame($status, $this->listing($listing)->verification_status);
        }
    }

    // ── The rule a price must pass ──────────────────────────────────────────

    public function test_while_the_rule_only_logs_an_implausible_price_is_saved(): void
    {
        $listing = $this->makeListing($this->id['maria'], ['category' => 2, 'price' => 25_000]);
        $this->as($this->id['maria_user']);

        $this->edit(['price' => 25], $listing)->assertOk();

        $this->assertEquals(25, $this->listing($listing)->price);
    }

    public function test_when_the_rule_is_enforced_a_price_that_can_never_be_right_is_refused_with_the_likely_figure(): void
    {
        $listing = $this->makeListing($this->id['maria'], ['category' => 2, 'price' => 25_000]);
        $this->enforce();
        $this->as($this->id['maria_user']);

        $response = $this->edit(['price' => 25], $listing)->assertStatus(422)->assertJsonValidationErrors('price');

        $this->assertSame('₱25 a month looks like ₱25,000. Enter the full monthly rent (for example 25000).', $response->json('errors.price.0'));
        $this->assertEquals(25_000, $this->listing($listing)->price);
        $this->assertSame([], $this->auditRows(Listing::class, $listing));

        $this->edit(['price' => 30_000], $listing)->assertOk();
    }

    public function test_when_the_rule_is_enforced_an_unusual_price_needs_the_owner_to_confirm_it(): void
    {
        // A ₱85,000 lot is unusual, not impossible: the form asks, and the confirmation rides along as price_confirmed.
        $lot = $this->makeListing($this->id['maria'], ['category' => 1, 'subtype' => 31, 'lot' => 500, 'price' => 1_500_000]);
        $this->enforce();
        $this->as($this->id['maria_user']);

        $this->edit(['price' => 85_000], $lot)->assertStatus(422)->assertJsonValidationErrors('price');
        $this->assertEquals(1_500_000, $this->listing($lot)->price);

        $this->edit(['price' => 85_000, 'price_confirmed' => true], $lot)->assertOk();
        $this->assertEquals(85_000, $this->listing($lot)->price);
    }

    public function test_the_rule_only_speaks_when_the_price_changes(): void
    {
        $listing = $this->makeListing($this->id['maria'], ['category' => 2, 'price' => 25]);
        $this->enforce();
        $this->as($this->id['maria_user']);

        $this->edit(['price' => 25], $listing)->assertOk();
        $this->edit(['price' => 26], $listing)->assertStatus(422);
    }

    public function test_a_price_that_is_not_a_number_or_below_zero_is_refused_whatever_the_rule_says(): void
    {
        $this->as($this->id['maria_user']);

        foreach (['cheap', -1, '12abc', [1]] as $price) {
            $this->edit(['price' => $price])->assertStatus(422)->assertJsonValidationErrors('price');
        }

        $this->assertEquals(5_000_000, $this->listing()->price);
        $this->assertSame([], $this->auditRows(Listing::class));
    }

    // ── Who is let in ───────────────────────────────────────────────────────

    public function test_another_agent_is_refused_and_nothing_changes(): void
    {
        $this->as($this->id['pedro_user']);

        $this->edit(['price' => 4_800_000])->assertForbidden();

        $this->assertEquals(5_000_000, $this->listing()->price);
        $this->assertSame([], $this->auditRows(Listing::class));
    }

    public function test_a_visitor_who_is_not_signed_in_is_refused(): void
    {
        $this->edit(['price' => 4_800_000])->assertUnauthorized();

        $this->assertEquals(5_000_000, $this->listing()->price);
    }

    public function test_an_admin_may_change_anyones_price_and_the_audit_names_them(): void
    {
        $this->as($this->id['boss']);

        $this->edit(['price' => 4_800_000])->assertOk();

        $this->assertEquals(4_800_000, $this->listing()->price);
        $this->assertSame('The Boss edited Lahug Townhouse', $this->auditRows(Listing::class)[0]->description);
    }
}
