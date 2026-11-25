<?php

namespace Tests\Feature;

use App\Services\ListingDrafts\DraftRequirements;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesListingDraftTables;
use Tests\TestCase;

/**
 * What a prepared listing is still asked for, held against the create form's own rules (validateStep in the
 * website's src/utils/Form.ts and StoreListingRequest::withValidator here). DraftRequirements repeats them in
 * PHP so Claude can ask for the right things in the chat; if the form's rules change, these change with them.
 *
 * Ids are the fixture's and the seed's: type 1 Condominium, 2 House, 3 Land, 4 Commercial; subtype 11 Studio,
 * 12 Loft, 13 Penthouse, 14 "2 Bedrooms", 21 Single Detached, 31 Residential Lot, 41 Office; category 1 For
 * Sale, 4 Assume Balance.
 */
class DraftRequirementsTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesListingDraftTables;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->createExecutiveReportTables();
        $this->createListingDraftTables();
        $this->seedExecutiveScenario();
        $this->seedListingWords();
    }

    /** What is asked of the agent, for a payload. */
    private function asked(array $payload): array
    {
        return DraftRequirements::missing($payload)['ask_the_agent'];
    }

    /** A payload with everything every type needs, to take things away from. */
    private function complete(array $over = []): array
    {
        return $over + [
            'category_id' => 1, 'property_type_id' => 2, 'property_subtype_id' => 21, 'name' => 'For Sale: a house in Lahug', 'description' => 'A house.',
            'price' => 5000000, 'bedroom_count' => 3, 'bathroom_count' => 2, 'garage_count' => 1, 'lot_area' => 100, 'floor_area' => 90,
            'furnishing_id' => 2, 'barangay_id' => 5001, 'city_id' => 10, 'province_id' => 1, 'ats_expiration_date' => '2027-03-01',
        ];
    }

    public function test_a_complete_house_is_asked_for_nothing_and_always_has_the_website_part_to_do(): void
    {
        $missing = DraftRequirements::missing($this->complete());

        $this->assertSame([], $missing['ask_the_agent']);
        $this->assertCount(3, $missing['on_the_website']);
        $this->assertStringContainsString('At least 5 photos', $missing['on_the_website'][0]);
        $this->assertStringContainsString('ATS', $missing['on_the_website'][1]);
        $this->assertStringContainsString('pin', $missing['on_the_website'][2]);
    }

    public function test_nothing_known_asks_for_what_every_listing_needs_and_no_type_specific_attribute(): void
    {
        $this->assertSame([
            'Property type (condominium, house, land or commercial)',
            'Property subtype',
            'Category (for sale, for rent, foreclosed or assume balance)',
            'ATS expiration date',
            'Price',
            'Barangay, city and province',
            'Listing title',
            'Description',
        ], $this->asked([]));
    }

    public function test_each_type_of_property_is_asked_its_own_attributes_as_the_form_asks_them(): void
    {
        $house = $this->complete();
        foreach (['bedroom_count' => 'Bedrooms', 'bathroom_count' => 'Bathrooms', 'garage_count' => 'Garage', 'lot_area' => 'Lot area', 'floor_area' => 'Floor area', 'furnishing_id' => 'Furnishing'] as $key => $label) {
            $this->assertSame([$label], $this->asked(array_diff_key($house, [$key => 1])), "a house without {$key}");
        }

        // A condominium: no lot, and bedrooms only for a loft or a penthouse.
        $condo = $this->complete(['property_type_id' => 1, 'property_subtype_id' => 11, 'project_id' => 501]);
        $this->assertSame([], $this->asked($condo));
        $this->assertSame(['Floor area'], $this->asked(array_diff_key($condo, ['floor_area' => 1])));
        $this->assertSame(['Project (the condominium\'s name)'], $this->asked(array_diff_key($condo, ['project_id' => 1])));

        $noBedrooms = array_diff_key($condo, ['bedroom_count' => 1]);
        $this->assertSame([], $this->asked($noBedrooms), 'a studio is not asked its bedrooms');
        $this->assertSame([], $this->asked([...$noBedrooms, 'property_subtype_id' => 14]));
        $this->assertSame(['Bedrooms'], $this->asked([...$noBedrooms, 'property_subtype_id' => 12]));
        $this->assertSame(['Bedrooms'], $this->asked([...$noBedrooms, 'property_subtype_id' => 13]));

        // Commercial: both areas. Land: the lot.
        $office = $this->complete(['property_type_id' => 4, 'property_subtype_id' => 41]);
        $this->assertSame(['Lot area', 'Floor area'], $this->asked(array_diff_key($office, ['lot_area' => 1, 'floor_area' => 1])));
        $this->assertSame([], $this->asked(array_diff_key($office, ['bedroom_count' => 1, 'bathroom_count' => 1, 'garage_count' => 1, 'furnishing_id' => 1])));

        $land = $this->complete(['property_type_id' => 3, 'property_subtype_id' => 31]);
        $this->assertSame(['Lot area'], $this->asked(array_diff_key($land, ['lot_area' => 1])));
        $this->assertSame([], $this->asked(array_diff_key($land, ['floor_area' => 1, 'bedroom_count' => 1, 'furnishing_id' => 1])));
    }

    public function test_a_zero_is_an_answer_and_an_empty_value_is_not(): void
    {
        $this->assertSame([], $this->asked($this->complete(['garage_count' => 0, 'bedroom_count' => 0])), 'no garage is an answer');
        $this->assertSame(['Garage'], $this->asked($this->complete(['garage_count' => null])));
        $this->assertSame(['Description'], $this->asked($this->complete(['description' => ''])));
    }

    public function test_a_price_under_the_forms_floor_is_still_asked_for(): void
    {
        // The floors are the listing form's own, by category: ListingPriceRules::SALE_HARD_FLOOR and so on.
        $this->assertSame(['Price'], $this->asked($this->complete(['price' => 9999])));
        $this->assertSame([], $this->asked($this->complete(['price' => 10000])));
        $this->assertSame(['Price'], $this->asked($this->complete(['price' => 'cheap'])));

        // Foreclosed is held to the sale floor, a rent to its own.
        $this->assertSame(['Price'], $this->asked($this->complete(['category_id' => 3, 'price' => 9999])));
        $this->assertSame(['Price'], $this->asked($this->complete(['category_id' => 2, 'price' => 999])));
        $this->assertSame([], $this->asked($this->complete(['category_id' => 2, 'price' => 1000])));

        // With no category yet, the smallest floor stands: the category is what is asked, not the price again.
        $this->assertSame(['Category (for sale, for rent, foreclosed or assume balance)'], $this->asked($this->complete(['category_id' => null, 'price' => 1500])));
    }

    public function test_where_it_is_is_asked_a_level_at_a_time(): void
    {
        $house = $this->complete();

        $this->assertSame(['Barangay'], $this->asked(array_diff_key($house, ['barangay_id' => 1])));
        $this->assertSame(['Barangay, city and province'], $this->asked(array_diff_key($house, ['barangay_id' => 1, 'city_id' => 1])));
    }

    public function test_a_project_the_flyer_named_that_fh_does_not_have_is_said_so(): void
    {
        $condo = $this->complete(['property_type_id' => 1, 'property_subtype_id' => 11, 'bedroom_count' => null]);
        $asked = $this->asked([...$condo, 'project_name' => 'Nowhere Towers']);

        $this->assertSame(['Project: "Nowhere Towers" could not be matched to one of FH\'s projects, so the agent picks it, or adds it, on the website'], $asked);
    }

    public function test_a_pasalo_is_asked_its_stage_then_the_balance_or_the_equity_and_that_the_paid_amount_fits(): void
    {
        $pasalo = $this->complete(['category_id' => 4, 'property_type_id' => 1, 'property_subtype_id' => 11, 'project_id' => 501, 'price' => 350000]);

        $this->assertSame(['Stage of the pasalo (still paying equity, or already on a loan)'], $this->asked($pasalo));
        $this->assertSame(['Loan balance the buyer will take over'], $this->asked([...$pasalo, 'assume' => ['stage' => 'loan']]));
        $this->assertSame(['Remaining equity: the monthly payment and how many months are left'], $this->asked([...$pasalo, 'assume' => ['stage' => 'equity', 'remaining_equity_monthly' => 15000]]));
        $this->assertSame([], $this->asked([...$pasalo, 'assume' => ['stage' => 'equity', 'remaining_equity_monthly' => 15000, 'remaining_equity_months' => 24]]));
        $this->assertSame([], $this->asked([...$pasalo, 'assume' => ['stage' => 'loan', 'loan_balance' => 2400000]]));
        $this->assertSame(['Loan balance the buyer will take over'], $this->asked([...$pasalo, 'assume' => ['stage' => 'loan', 'loan_balance' => 0]]));

        // The price is the cash-out, and it is asked as that.
        $this->assertSame(['Cash-out (the price the buyer pays up front)'], $this->asked([...$pasalo, 'price' => null, 'assume' => ['stage' => 'loan', 'loan_balance' => 1]]));

        // A seller cannot have paid in more than the unit costs.
        $this->assertSame(['Amount paid so far (it cannot be more than the total contract price)'], $this->asked([...$pasalo, 'assume' => ['stage' => 'loan', 'loan_balance' => 1, 'total_contract_price' => 3000000, 'amount_paid_to_date' => 3000001]]));
        $this->assertSame([], $this->asked([...$pasalo, 'assume' => ['stage' => 'loan', 'loan_balance' => 1, 'total_contract_price' => 3000000, 'amount_paid_to_date' => 3000000]]));
    }

    public function test_the_terms_of_a_pasalo_are_not_asked_of_a_listing_that_is_not_one(): void
    {
        $this->assertSame([], $this->asked($this->complete(['category_id' => 1])));
    }
}
