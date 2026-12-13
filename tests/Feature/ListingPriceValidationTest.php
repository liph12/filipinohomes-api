<?php

namespace Tests\Feature;

use App\Models\Listing;
use App\Rules\PlausibleListingPrice;
use App\Services\Listing\ListingFeedSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\CreatesAuthTables;
use Tests\Concerns\CreatesListingFeedTables;
use Tests\TestCase;

/**
 * The price rule on the three write paths: a rent typed as 25, a sale typed as 3, a lot's price per sqm entered as its
 * price. In 'log' mode (the default) it only records them; in 'enforce' it refuses what can never be right and asks
 * for a confirmation on what is merely unusual. On an edit it speaks only when the price actually changed.
 */
class ListingPriceValidationTest extends TestCase
{
    use CreatesAuthTables;
    use CreatesListingFeedTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent']]);
        $this->createListingFeedTables();
    }

    /** @return string|null the first message the rule gives for these inputs (null = accepted) */
    private function check(array $data, ?Listing $existing = null): ?string
    {
        $v = Validator::make($data, ['price' => ['required', 'numeric', new PlausibleListingPrice($existing)]]);

        return $v->fails() ? $v->errors()->first('price') : null;
    }

    private function mode(string $mode): void
    {
        ListingFeedSwitch::set(ListingFeedSwitch::VALIDATION, $mode);
    }

    public function test_it_defaults_to_log_which_records_and_lets_everything_through(): void
    {
        Log::spy();

        $this->assertNull($this->check(['price' => 25, 'category_id' => 2, 'property_type_id' => 2]));

        Log::shouldHaveReceived('info')->once()->withArgs(fn ($message, $context) => $message === 'listing.price.implausible'
            && $context['mode'] === 'log' && $context['reason'] === 'thousands_shorthand' && $context['suggested'] === 25_000.0);
    }

    public function test_off_does_nothing(): void
    {
        $this->mode('off');
        Log::spy();

        $this->assertNull($this->check(['price' => 25, 'category_id' => 2, 'property_type_id' => 2]));
        Log::shouldNotHaveReceived('info');
    }

    public function test_a_log_that_cannot_be_written_never_stops_a_save_and_never_changes_a_verdict(): void
    {
        Log::shouldReceive('info')->andThrow(new \RuntimeException('The stream or file could not be opened'));

        // log mode: the save goes through even though recording it failed.
        $this->assertNull($this->check(['price' => 25, 'category_id' => 2, 'property_type_id' => 2]));

        // enforce mode: the verdict is the same as with a working log.
        $this->mode('enforce');
        $this->assertStringContainsString('₱25,000', $this->check(['price' => 25, 'category_id' => 2, 'property_type_id' => 2]));
    }

    public function test_enforce_refuses_what_can_never_be_right_and_says_what_was_probably_meant(): void
    {
        $this->mode('enforce');

        $this->assertStringContainsString('₱25,000', $this->check(['price' => 25, 'category_id' => 2, 'property_type_id' => 2]));
        $this->assertStringContainsString('₱3,000,000', $this->check(['price' => 3, 'category_id' => 1, 'property_type_id' => 1]));
        $this->assertStringContainsString('₱210,000', $this->check(['price' => 700, 'category_id' => 1, 'property_type_id' => 3, 'lot_area' => 300]));
        $this->assertStringContainsString('cannot be right', $this->check(['price' => 110, 'category_id' => 2, 'property_type_id' => 2]));
        // A confirmation does not rescue a price that can never be right.
        $this->assertNotNull($this->check(['price' => 25, 'category_id' => 2, 'property_type_id' => 2, 'price_confirmed' => true]));
    }

    public function test_enforce_asks_for_a_confirmation_on_an_unusual_price_and_accepts_it(): void
    {
        $this->mode('enforce');
        $lot = ['price' => 85_000, 'category_id' => 1, 'property_type_id' => 3, 'lot_area' => 500];

        $this->assertStringContainsString('confirm', (string) $this->check($lot));
        $this->assertNull($this->check($lot + ['price_confirmed' => true]));
        $this->assertNull($this->check($lot + ['price_confirmed' => '1']));

        $this->assertNotNull($this->check(['price' => 68_000_000, 'category_id' => 2, 'property_type_id' => 1]));
        $this->assertNull($this->check(['price' => 68_000_000, 'category_id' => 2, 'property_type_id' => 1, 'price_confirmed' => true]));
    }

    public function test_enforce_accepts_an_ordinary_price_without_a_word(): void
    {
        $this->mode('enforce');
        Log::spy();

        $this->assertNull($this->check(['price' => 25_000, 'category_id' => 2, 'property_type_id' => 2]));
        $this->assertNull($this->check(['price' => 1_350_000, 'category_id' => 1, 'property_type_id' => 1]));
        Log::shouldNotHaveReceived('info');
    }

    public function test_an_edit_speaks_only_when_the_price_or_the_category_changed(): void
    {
        $this->mode('enforce');
        [$agent] = $this->feedAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 25, 'category' => 2, 'type' => 'Condominium']);
        $listing = Listing::findOrFail($id);

        // The agent fixes a typo in the title and sends the unchanged price along: not held up by it.
        $this->assertNull($this->check(['price' => 25, 'name' => 'New title'], $listing));
        // The same price on an edit that changes the price elsewhere is still spoken about.
        $this->assertNotNull($this->check(['price' => 30, 'category_id' => 2], $listing));
        // Changing the category re-judges the price against the new category.
        $this->assertNotNull($this->check(['price' => 25, 'category_id' => 1], $listing));
        // An agent who changes it to a good price is fine.
        $this->assertNull($this->check(['price' => 25_000], $listing));
    }

    public function test_an_edit_takes_the_category_and_type_from_the_listing_when_the_request_omits_them(): void
    {
        $this->mode('enforce');
        [$agent] = $this->feedAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 1_500_000, 'category' => 2, 'type' => 'Condominium']);
        $listing = Listing::findOrFail($id);

        // It is a rent of a condo, so 99 reads as ₱99,000 a month.
        $this->assertStringContainsString('₱99,000', $this->check(['price' => 99], $listing));
    }

    // ── The type's own limits (ListingPriceRules::entryVerdict) ──────────────────────────────────────────────────
    // Type ids of the fixture: 1 House, 2 Condominium, 3 Land, 4 Commercial.

    public function test_log_mode_records_a_price_that_is_unusual_for_its_type_and_lets_it_through(): void
    {
        Log::spy();

        // A ₱4.5B condo is inside the band the result pages show; it is still worth a question at entry.
        $this->assertNull($this->check(['price' => 4_500_000_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 50]));

        Log::shouldHaveReceived('info')->once()->withArgs(fn ($message, $context) => $message === 'listing.price.implausible'
            && $context['mode'] === 'log' && $context['verdict'] === 'unusual' && $context['reason'] === 'above_type_ceiling'
            && $context['confirmable'] === true && $context['confirmed'] === false && $context['suggested'] === null);
    }

    public function test_enforce_asks_about_a_price_above_its_types_ceiling_and_accepts_the_confirmation(): void
    {
        $this->mode('enforce');
        $condo = ['price' => 4_500_000_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 50];

        $message = (string) $this->check($condo);
        $this->assertStringContainsString('₱4,500,000,000 is unusually high for a condominium', $message);
        $this->assertStringContainsString('confirm', $message);
        $this->assertNull($this->check($condo + ['price_confirmed' => true]));

        // The same figure is nothing out of the ordinary for a lot of that size.
        $this->assertNull($this->check(['price' => 900_000_000, 'category_id' => 1, 'property_type_id' => 3, 'lot_area' => 27_521]));
        // A rent has its own ceiling per type.
        $this->assertNotNull($this->check(['price' => 1_500_000, 'category_id' => 2, 'property_type_id' => 1]));
        $this->assertNull($this->check(['price' => 1_500_000, 'category_id' => 2, 'property_type_id' => 1, 'price_confirmed' => '1']));
    }

    public function test_enforce_asks_about_a_price_per_sqm_far_outside_its_types_and_never_refuses_it_outright(): void
    {
        $this->mode('enforce');
        $dear = ['price' => 55_000_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 50];   // ₱1.1M a sqm
        $cheap = ['price' => 1_200_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 200];  // ₱6,000 a sqm

        $this->assertStringContainsString('per sqm', (string) $this->check($dear));
        $this->assertNull($this->check($dear + ['price_confirmed' => true]));
        $this->assertStringContainsString('far less', (string) $this->check($cheap));
        $this->assertNull($this->check($cheap + ['price_confirmed' => true]));

        // No area worth pricing on (the form sends 0 for an empty one): nothing is asked.
        $this->assertNull($this->check(['price' => 55_000_000, 'category_id' => 1, 'property_type_id' => 2, 'floor_area' => 0]));
        $this->assertNull($this->check(['price' => 55_000_000, 'category_id' => 1, 'property_type_id' => 2]));
        // Land is priced on its lot: a floor area sent along does not count.
        $this->assertNull($this->check(['price' => 150_000_000, 'category_id' => 1, 'property_type_id' => 3, 'floor_area' => 100, 'lot_area' => 5_000]));
    }

    public function test_enforce_refuses_a_home_above_five_billion_whatever_is_confirmed(): void
    {
        $this->mode('enforce');

        $message = (string) $this->check(['price' => 84_000_000_000, 'category_id' => 1, 'property_type_id' => 1, 'price_confirmed' => true]);
        $this->assertStringContainsString('cannot be right for a house', $message);
        $this->assertStringNotContainsString('confirm', $message);

        // A lot that dear is only unusual, as before.
        $this->assertNull($this->check(['price' => 6_000_000_000, 'category_id' => 1, 'property_type_id' => 3, 'price_confirmed' => true]));
    }

    public function test_the_type_follows_from_the_subtype_when_the_request_names_only_that(): void
    {
        $this->mode('enforce');

        // Subtype 2 is a Studio, a condominium.
        $this->assertNotNull($this->check(['price' => 4_500_000_000, 'category_id' => 1, 'property_subtype_id' => 2]));
        // Subtype 3 is a Residential Lot.
        $this->assertNull($this->check(['price' => 900_000_000, 'category_id' => 1, 'property_subtype_id' => 3]));
    }

    public function test_an_edit_reads_the_type_and_areas_from_the_listing_without_loading_its_property(): void
    {
        $this->mode('enforce');
        [$agent] = $this->feedAgent();
        $id = $this->feedListing(['agent' => $agent, 'price' => 5_000_000, 'category' => 1, 'type' => 'Condominium', 'floor' => 50]);
        $listing = Listing::findOrFail($id);

        // A quick edit sends the price alone: ₱55M over the listing's own 50 sqm is ₱1.1M a sqm.
        $this->assertStringContainsString('per sqm', (string) $this->check(['price' => 55_000_000], $listing));
        // Reading a Property flips and saves an Authority to Sell that ran out; a price check must not do that.
        $this->assertFalse($listing->relationLoaded('property'));

        // The request's own area wins over the listing's.
        $this->assertNull($this->check(['price' => 55_000_000, 'floor_area' => 80], $listing));
        // An ordinary new price is fine.
        $this->assertNull($this->check(['price' => 6_000_000], $listing));
    }

    // ── A confirmed price the result pages would still not show ──────────────────────────────────────────────────

    public function test_a_confirmed_price_outside_the_band_the_pages_show_is_remembered_for_that_figure(): void
    {
        [$agent] = $this->feedAgent();
        $lot = Listing::findOrFail($this->feedListing(['agent' => $agent, 'price' => 85_000, 'category' => 1, 'type' => 'Land', 'lot' => 500]));

        // Saved without the agent's word: nothing is remembered.
        PlausibleListingPrice::rememberConfirmed($lot, ['price' => 85_000]);
        $this->assertSame([], ListingFeedSwitch::approvedPrices());

        // "Yes, it is correct" (the form's dialog), which also works as the string the form posts.
        PlausibleListingPrice::rememberConfirmed($lot, ['price' => 85_000, 'price_confirmed' => '1']);
        $this->assertSame([$lot->id => 85_000.0], ListingFeedSwitch::approvedPrices());
        // It did not load anything onto the listing the controller is about to send back.
        $this->assertFalse($lot->relationLoaded('property'));
        $this->assertFalse($lot->relationLoaded('category'));
    }

    public function test_a_confirmed_price_the_pages_show_anyway_or_nobody_can_confirm_is_not_put_on_the_list(): void
    {
        [$agent] = $this->feedAgent();
        // A ₱400M condo is asked about at entry, but the result pages show it as it is: nothing to remember.
        $condo = Listing::findOrFail($this->feedListing(['agent' => $agent, 'price' => 400_000_000, 'category' => 1, 'type' => 'Condominium']));
        // A rent of 25 can never be confirmed.
        $junk = Listing::findOrFail($this->feedListing(['agent' => $agent, 'price' => 25, 'category' => 2, 'type' => 'Condominium']));

        PlausibleListingPrice::rememberConfirmed($condo, ['price_confirmed' => true]);
        PlausibleListingPrice::rememberConfirmed($junk, ['price_confirmed' => true]);
        PlausibleListingPrice::rememberConfirmed(null, ['price_confirmed' => true]);
        PlausibleListingPrice::rememberConfirmed(new Listing, ['price_confirmed' => true]);

        $this->assertSame([], ListingFeedSwitch::approvedPrices());
    }
}
