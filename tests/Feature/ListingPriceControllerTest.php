<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Agent\AgentCachePurger;
use App\Services\Listing\ListingFeedSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesListingFeedTables;
use Tests\TestCase;

/**
 * The agent's "your price looks wrong" prompt: list my listings that show "Price on request", confirm an unusual price,
 * correct a wrong one. Nothing changes a number on its own.
 */
class ListingPriceControllerTest extends TestCase
{
    use CreatesAuthTables;
    use CreatesListingFeedTables;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.indexnow.enabled' => false, 'audit.enabled' => false]);
        $this->mock(AgentCachePurger::class)->shouldReceive('purgeAgent')->andReturnNull();

        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent']]);
        $this->createListingFeedTables();
    }

    /** @return array{0: int, 1: User} an agent and their user, signed in */
    private function signedInAgent(): array
    {
        [$agent, $userId] = $this->feedAgent();
        $user = User::findOrFail($userId);
        Sanctum::actingAs($user);

        return [$agent, $user];
    }

    public function test_an_agent_sees_only_their_own_listings_that_show_price_on_request_and_why(): void
    {
        [$agent] = $this->signedInAgent();
        [$other] = $this->feedAgent();
        $junk = $this->feedListing(['agent' => $agent, 'price' => 25, 'category' => 2, 'type' => 'Condominium']);
        $lot = $this->feedListing(['agent' => $agent, 'price' => 700, 'category' => 1, 'type' => 'Land', 'lot' => 300]);
        $unusual = $this->feedListing(['agent' => $agent, 'price' => 85_000, 'category' => 1, 'type' => 'Land', 'lot' => 500]);
        $this->feedListing(['agent' => $agent, 'price' => 1_500_000]);                                         // fine
        $this->feedListing(['agent' => $agent, 'price' => 25, 'category' => 2, 'visibility' => 'private']);     // not public
        $this->feedListing(['agent' => $other, 'price' => 25, 'category' => 2, 'type' => 'Condominium']);       // someone else's

        $rows = collect($this->getJson('/api/my-listings/price-issues')->assertOk()->assertJsonPath('meta.count', 3)->json('data'))->keyBy('id');

        $this->assertSame('thousands_shorthand', $rows[$junk]['price_reason']);
        $this->assertEquals(25_000, $rows[$junk]['price_suggested']);
        $this->assertFalse($rows[$junk]['price_confirmable']);
        $this->assertSame('per_sqm', $rows[$lot]['price_reason']);
        $this->assertEquals(210_000, $rows[$lot]['price_suggested']);
        $this->assertTrue($rows[$unusual]['price_confirmable']);
    }

    public function test_confirming_an_unusual_price_makes_it_show_as_a_price_and_only_for_that_figure(): void
    {
        [$agent] = $this->signedInAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 85_000, 'category' => 1, 'type' => 'Land', 'lot' => 500]);

        $this->postJson("/api/listings/{$id}/price/confirm", ['price' => 85_000])->assertOk()->assertJsonPath('price_status', 'ok');
        $this->getJson('/api/my-listings/price-issues')->assertJsonPath('meta.count', 0);
        $this->assertSame([$id => 85_000.0], ListingFeedSwitch::approvedPrices());

        // The confirmation was for ₱85,000: change the price and it no longer counts.
        DB::table('listings')->where('id', $id)->update(['price' => 60_000]);
        $this->getJson('/api/my-listings/price-issues')->assertJsonPath('meta.count', 1);
    }

    public function test_a_price_that_can_never_be_right_cannot_be_confirmed_and_a_stale_figure_is_refused(): void
    {
        [$agent] = $this->signedInAgent();
        $junk = $this->feedListing(['agent' => $agent, 'price' => 25, 'category' => 2, 'type' => 'Condominium']);
        $unusual = $this->feedListing(['agent' => $agent, 'price' => 85_000, 'category' => 1, 'type' => 'Land', 'lot' => 500]);

        $this->postJson("/api/listings/{$junk}/price/confirm", ['price' => 25])
            ->assertStatus(422)->assertJsonPath('price_reason', 'thousands_shorthand')->assertJsonPath('price_suggested', 25000);
        $this->postJson("/api/listings/{$unusual}/price/confirm", ['price' => 90_000])->assertStatus(422); // not the figure on the listing
        $this->assertSame([], ListingFeedSwitch::approvedPrices());
    }

    public function test_correcting_a_price_updates_it_and_keeps_a_verified_listing_verified(): void
    {
        [$agent] = $this->signedInAgent();
        $junk = $this->feedListing(['agent' => $agent, 'price' => 25, 'category' => 2, 'type' => 'Condominium', 'verification' => 'verified']);
        $other = $this->feedListing(['agent' => $agent, 'price' => 1_500_000, 'verification' => 'verified']);

        $this->postJson("/api/listings/{$junk}/price/correct", ['price' => 25_000])->assertOk()->assertJsonPath('price_status', 'ok');

        $row = DB::table('listings')->where('id', $junk)->first();
        $this->assertEquals(25_000, $row->price);
        // A repair, not a re-pricing: the audit's verdict stands.
        $this->assertSame('verified', $row->verification_status);
        $this->getJson('/api/my-listings/price-issues')->assertJsonPath('meta.count', 0);

        // The ordinary price edit still sends a Verified listing back to review, as it always did.
        $this->putJson("/api/listings/{$other}", ['price' => 1_600_000])->assertOk();
        $this->assertSame('pending_review', DB::table('listings')->where('id', $other)->value('verification_status'));
    }

    public function test_a_price_that_is_not_flagged_cannot_be_changed_through_the_repair_and_skip_the_review(): void
    {
        [$agent] = $this->signedInAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 1_500_000, 'verification' => 'verified']);

        // The repair is for a flagged price. A fine price changed here would skip the review the edit form triggers.
        $this->postJson("/api/listings/{$id}/price/correct", ['price' => 2_000_000])
            ->assertStatus(422)->assertJsonPath('price_status', 'ok');

        $row = DB::table('listings')->where('id', $id)->first();
        $this->assertEquals(1_500_000, $row->price);
        $this->assertSame('verified', $row->verification_status);

        // The ordinary edit is the way, and it does reopen the review.
        $this->putJson("/api/listings/{$id}", ['price' => 2_000_000])->assertOk();
        $this->assertSame('pending_review', DB::table('listings')->where('id', $id)->value('verification_status'));
    }

    public function test_confirming_says_so_when_the_list_of_confirmed_prices_is_full(): void
    {
        config(['listings.max_approved' => 1]);
        [$agent] = $this->signedInAgent();
        $first = $this->feedListing(['agent' => $agent, 'price' => 85_000, 'category' => 1, 'type' => 'Land', 'lot' => 500]);
        $second = $this->feedListing(['agent' => $agent, 'price' => 90_000, 'category' => 1, 'type' => 'Land', 'lot' => 500]);

        $this->postJson("/api/listings/{$first}/price/confirm", ['price' => 85_000])->assertOk();
        $this->postJson("/api/listings/{$second}/price/confirm", ['price' => 90_000])->assertStatus(422);

        $this->assertSame([$first => 85_000.0], ListingFeedSwitch::approvedPrices());
    }

    public function test_a_correction_that_still_looks_wrong_is_refused_with_a_hint(): void
    {
        [$agent] = $this->signedInAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 25, 'category' => 2, 'type' => 'Condominium']);

        $this->postJson("/api/listings/{$id}/price/correct", ['price' => 30])
            ->assertStatus(422)->assertJsonPath('price_reason', 'thousands_shorthand')->assertJsonPath('price_suggested', 30000);
        $this->postJson("/api/listings/{$id}/price/correct", ['price' => 0])->assertStatus(422);
        $this->assertEquals(25, DB::table('listings')->where('id', $id)->value('price'));
    }

    public function test_an_agent_cannot_touch_someone_elses_listing_but_an_admin_can(): void
    {
        $this->signedInAgent();
        [$other] = $this->feedAgent();
        $id = $this->feedListing(['agent' => $other, 'price' => 25, 'category' => 2, 'type' => 'Condominium']);

        $this->postJson("/api/listings/{$id}/price/correct", ['price' => 25_000])->assertForbidden();
        $this->postJson("/api/listings/{$id}/price/confirm", ['price' => 25])->assertForbidden();

        $admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'x', 'role_id' => 1]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/listings/{$id}/price/correct", ['price' => 25_000])->assertOk();
        // An admin can also read an agent's list.
        $this->feedListing(['agent' => $other, 'price' => 25, 'category' => 2, 'type' => 'Condominium']);
        $this->getJson("/api/my-listings/price-issues?agent_id={$other}")->assertOk()->assertJsonPath('meta.count', 1);
    }

    public function test_the_quick_edit_follows_the_validation_switch(): void
    {
        [$agent] = $this->signedInAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 1_500_000, 'category' => 2, 'type' => 'Condominium']);

        // log (the default): the implausible price goes through, as it always did.
        $this->putJson("/api/listings/{$id}", ['price' => 25])->assertOk();
        $this->assertEquals(25, DB::table('listings')->where('id', $id)->value('price'));

        // enforce: refused, with the likely figure.
        DB::table('listings')->where('id', $id)->update(['price' => 1_500_000]);
        ListingFeedSwitch::set(ListingFeedSwitch::VALIDATION, 'enforce');
        $this->putJson("/api/listings/{$id}", ['price' => 25])->assertStatus(422)->assertJsonValidationErrors('price');
        $this->putJson("/api/listings/{$id}", ['price' => 25_000])->assertOk();
    }

    // ── POST /listings/price/check: "does this price look right?", asked by the listing form ─────────────────────
    // Type ids of the fixture: 1 House, 2 Condominium, 3 Land, 4 Commercial.

    private function priceCheck(array $body): TestResponse
    {
        return $this->postJson('/api/listings/price/check', $body);
    }

    public function test_the_price_check_needs_a_signed_in_user(): void
    {
        $this->priceCheck(['price' => 4_500_000_000, 'category_id' => 1, 'property_type_id' => 2])->assertUnauthorized();
    }

    public function test_the_price_check_answers_ok_unusual_or_impossible_with_a_sentence_and_a_likely_figure(): void
    {
        $this->signedInAgent();

        $this->priceCheck(['price' => 3_500_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 35])
            ->assertOk()
            ->assertExactJson(['verdict' => 'ok', 'reason' => null, 'message' => null, 'suggested_price' => null, 'mode' => 'log', 'enforced' => false, 'unchanged' => false]);

        $this->priceCheck(['price' => 4_500_000_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 50])
            ->assertOk()
            ->assertJsonPath('verdict', 'unusual')
            ->assertJsonPath('reason', 'above_type_ceiling')
            ->assertJsonPath('message', '₱4,500,000,000 is unusually high for a condominium. Check the number of zeros.')
            ->assertJsonPath('suggested_price', null);

        $this->priceCheck(['price' => 25, 'category_id' => 2, 'property_type_id' => 2])
            ->assertOk()
            ->assertJsonPath('verdict', 'impossible')
            ->assertJsonPath('reason', 'thousands_shorthand')
            ->assertJsonPath('suggested_price', 25000);

        // The areas are read: ₱1.1M a sqm for a condo, and a lot priced per sqm.
        $this->priceCheck(['price' => 55_000_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 50])->assertJsonPath('reason', 'price_per_sqm_high');
        $this->priceCheck(['price' => 700, 'category_id' => 1, 'property_type_id' => 3, 'lot_area' => 300])
            ->assertJsonPath('verdict', 'impossible')->assertJsonPath('suggested_price', 210000);
        // The real ₱900M lot is fine.
        $this->priceCheck(['price' => 900_000_000, 'category_id' => 1, 'property_type_id' => 3, 'lot_area' => 27_521])->assertJsonPath('verdict', 'ok');
    }

    public function test_the_price_check_takes_the_type_from_the_subtype_and_judges_an_unknown_type_by_the_band_alone(): void
    {
        $this->signedInAgent();

        // Subtype 2 is a Studio, a condominium.
        $this->priceCheck(['price' => 4_500_000_000, 'category_id' => 1, 'property_subtype_id' => 2])->assertJsonPath('verdict', 'unusual');
        // No type at all: only the band every listing is held to.
        $this->priceCheck(['price' => 4_500_000_000, 'category_id' => 1])->assertJsonPath('verdict', 'ok');
        $this->priceCheck(['price' => 4_500_000_000, 'category_id' => 1, 'property_type_id' => 999])->assertJsonPath('verdict', 'ok');
    }

    public function test_the_price_check_answers_in_every_mode_and_says_which(): void
    {
        $this->signedInAgent();
        $condo = ['price' => 4_500_000_000, 'category_id' => 1, 'property_type_id' => 2];

        ListingFeedSwitch::set(ListingFeedSwitch::VALIDATION, 'enforce');
        $this->priceCheck($condo)->assertJsonPath('verdict', 'unusual')->assertJsonPath('mode', 'enforce')->assertJsonPath('enforced', true);

        // Switched off, the advice is still given and the form is told the check is off, so it can stay silent.
        ListingFeedSwitch::set(ListingFeedSwitch::VALIDATION, 'off');
        $this->priceCheck($condo)->assertJsonPath('verdict', 'unusual')->assertJsonPath('mode', 'off')->assertJsonPath('enforced', false);
    }

    public function test_on_an_edit_the_price_check_does_not_question_a_price_the_listing_already_has(): void
    {
        [$agent] = $this->signedInAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 4_500_000_000, 'category' => 1, 'type' => 'Condominium']);
        $same = ['price' => 4_500_000_000, 'category_id' => 1, 'property_type_id' => 2, 'listing_id' => $id];

        // The agent is fixing something else: the save would not speak about this price, so neither does the check.
        $this->priceCheck($same)->assertOk()->assertJsonPath('verdict', 'ok')->assertJsonPath('unchanged', true);
        // A new figure, or the same figure under another category, is judged.
        $this->priceCheck(['price' => 4_600_000_000] + $same)->assertJsonPath('verdict', 'unusual')->assertJsonPath('unchanged', false);
        $this->priceCheck(['category_id' => 3] + $same)->assertJsonPath('verdict', 'unusual');
        // A listing that does not exist changes nothing about the answer.
        $this->priceCheck(['listing_id' => 999_999] + $same)->assertJsonPath('verdict', 'unusual');
    }

    public function test_the_price_check_validates_what_it_is_sent_and_writes_nothing(): void
    {
        [$agent] = $this->signedInAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 1_500_000]);
        $before = [DB::table('listings')->where('id', $id)->value('price'), DB::table('settings')->count()];

        $this->priceCheck(['category_id' => 1])->assertStatus(422)->assertJsonValidationErrors('price');
        $this->priceCheck(['price' => 'a lot', 'category_id' => 1])->assertStatus(422)->assertJsonValidationErrors('price');
        $this->priceCheck(['price' => -5, 'category_id' => 1])->assertStatus(422)->assertJsonValidationErrors('price');
        $this->priceCheck(['price' => 1_000_000])->assertStatus(422)->assertJsonValidationErrors('category_id');
        $this->priceCheck(['price' => 1_000_000, 'category_id' => 1, 'floor_area' => -1])->assertStatus(422)->assertJsonValidationErrors('floor_area');

        $this->priceCheck(['price' => 85_000, 'category_id' => 1, 'property_type_id' => 3, 'lot_area' => 500, 'listing_id' => $id])->assertOk();

        $this->assertSame($before, [DB::table('listings')->where('id', $id)->value('price'), DB::table('settings')->count()]);
        $this->assertSame([], ListingFeedSwitch::approvedPrices());
    }

    // ── A save that carries the agent's "yes, it is correct" ────────────────────────────────────────────────────

    public function test_a_save_with_a_confirmed_unusual_price_shows_that_price_and_is_not_asked_about_again(): void
    {
        [$agent] = $this->signedInAgent();
        ListingFeedSwitch::set(ListingFeedSwitch::VALIDATION, 'enforce');
        $id = $this->feedListing(['agent' => $agent, 'price' => 1_500_000, 'category' => 1, 'type' => 'Land', 'lot' => 500]);

        // Without the confirmation the save is refused and nothing is remembered.
        $this->putJson("/api/listings/{$id}", ['price' => 85_000])->assertStatus(422)->assertJsonValidationErrors('price');
        $this->assertSame([], ListingFeedSwitch::approvedPrices());

        $this->putJson("/api/listings/{$id}", ['price' => 85_000, 'price_confirmed' => true])->assertOk();

        $this->assertEquals(85_000, DB::table('listings')->where('id', $id)->value('price'));
        $this->assertSame([$id => 85_000.0], ListingFeedSwitch::approvedPrices());
        // So the "your price looks wrong" prompt has nothing to ask.
        $this->getJson('/api/my-listings/price-issues')->assertJsonPath('meta.count', 0);
        // The confirmation is a word on the request, never a column.
        $this->assertFalse(Schema::hasColumn('listings', 'price_confirmed'));
    }
}
