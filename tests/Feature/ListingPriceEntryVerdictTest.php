<?php

namespace Tests\Feature;

use App\Services\Listing\ListingPriceRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The check a price gets where it is entered: is this a likely typo for this TYPE of property? ok, unusual (the agent
 * is asked and may confirm) or impossible (it has to be changed). It sits on top of the "can this price be shown"
 * classifier and never changes that one's answers: a ₱4.5B condo is inside the band the result pages show, and is
 * still questioned here.
 */
class ListingPriceEntryVerdictTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: string, 2: string|null, 3: mixed, 4: mixed, 5: string, 6: string|null}> */
    public static function cases(): array
    {
        return [
            // price, category, type, floor area, lot area, verdict, reason

            // ── Condominium: for sale up to ₱300M, ₱10k to ₱1M a sqm of floor; rent to ₱1M, ₱5,000 a sqm ──
            'the 4.5B condo' => [4_500_000_000, 'For Sale', 'Condominium', 50, null, 'unusual', 'above_type_ceiling'],
            'a condo at its ceiling' => [300_000_000, 'For Sale', 'Condominium', 400, null, 'ok', null],
            'a condo a peso above it' => [300_000_001, 'For Sale', 'Condominium', 400, null, 'unusual', 'above_type_ceiling'],
            'an ordinary condo' => [3_500_000, 'For Sale', 'Condominium', 35, null, 'ok', null],
            'a condo at 1M a sqm' => [50_000_000, 'For Sale', 'Condominium', 50, null, 'ok', null],
            'a condo above 1M a sqm' => [55_000_000, 'For Sale', 'Condominium', 50, null, 'unusual', 'price_per_sqm_high'],
            'a condo at 10k a sqm' => [2_000_000, 'For Sale', 'Condominium', 200, null, 'ok', null],
            'a condo under 10k a sqm' => [1_200_000, 'For Sale', 'Condominium', 200, null, 'unusual', 'price_per_sqm_low'],
            'a foreclosed condo is a sale' => [400_000_000, 'Foreclosed', 'Condominium', 500, null, 'unusual', 'above_type_ceiling'],
            'a condo rent at its ceiling' => [1_000_000, 'For Rent', 'Condominium', 400, null, 'ok', null],
            'a condo rent above it' => [1_500_000, 'For Rent', 'Condominium', 400, null, 'unusual', 'above_type_ceiling'],
            'a condo rent at 5,000 a sqm' => [150_000, 'For Rent', 'Condominium', 30, null, 'ok', null],
            'a condo rent above 5,000 a sqm' => [250_000, 'For Rent', 'Condominium', 30, null, 'unusual', 'price_per_sqm_high'],
            'a cheap rent has no least per sqm' => [5_000, 'For Rent', 'Condominium', 200, null, 'ok', null],

            // ── House: for sale up to ₱500M, ₱3k to ₱1M a sqm of FLOOR; rent to ₱1M, ₱5,000 a sqm ──
            'a house at its ceiling' => [500_000_000, 'For Sale', 'House', 600, 900, 'ok', null],
            'a house above it' => [967_000_000, 'For Sale', 'House', 1_200, 900, 'unusual', 'above_type_ceiling'],
            'a house above 1M a sqm' => [200_000_000, 'For Sale', 'House', 47, 900, 'unusual', 'price_per_sqm_high'],
            'a house under 3k a sqm' => [500_000, 'For Sale', 'House', 200, 100, 'unusual', 'price_per_sqm_low'],
            'a house at 3k a sqm' => [600_000, 'For Sale', 'House', 200, 100, 'ok', null],
            'a house rent above its ceiling' => [2_000_000, 'For Rent', 'House', 500, 500, 'unusual', 'above_type_ceiling'],
            'a house rent above 5,000 a sqm' => [600_000, 'For Rent', 'House', 100, 100, 'unusual', 'price_per_sqm_high'],

            // ── Land: for sale up to ₱1B, at most ₱1M a sqm of LOT and no least; rent to ₱3M, ₱2,000 a sqm ──
            'the real 900M lot' => [900_000_000, 'For Sale', 'Land', null, 27_521, 'ok', null],
            'land at its ceiling' => [1_000_000_000, 'For Sale', 'Land', null, 50_000, 'ok', null],
            'land above it' => [1_200_000_000, 'For Sale', 'Land', null, 50_000, 'unusual', 'above_type_ceiling'],
            'land above 1M a sqm of lot' => [150_000_000, 'For Sale', 'Land', null, 100, 'unusual', 'price_per_sqm_high'],
            'farm land at 5 a sqm is fine' => [500_000, 'For Sale', 'Land', null, 100_000, 'ok', null],
            'land is priced on its lot, not a floor area' => [150_000_000, 'For Sale', 'Land', 100, 5_000, 'ok', null],
            'a lot rent above its ceiling' => [3_500_000, 'For Rent', 'Land', null, 10_000, 'unusual', 'above_type_ceiling'],
            'a lot rent above 2,000 a sqm' => [500_000, 'For Rent', 'Land', null, 200, 'unusual', 'price_per_sqm_high'],

            // ── Commercial: for sale up to ₱1B, ₱1k to ₱1.5M a sqm of floor; rent to ₱5M, ₱10,000 a sqm ──
            'the real 924M warehouse' => [924_000_000, 'For Sale', 'Commercial', 12_000, 15_000, 'ok', null],
            'commercial above its ceiling' => [1_100_000_000, 'For Sale', 'Commercial', 12_000, 15_000, 'unusual', 'above_type_ceiling'],
            'commercial above 1.5M a sqm' => [80_000_000, 'For Sale', 'Commercial', 50, null, 'unusual', 'price_per_sqm_high'],
            'commercial at 1.5M a sqm' => [75_000_000, 'For Sale', 'Commercial', 50, null, 'ok', null],
            'commercial under 1k a sqm' => [400_000, 'For Sale', 'Commercial', 500, null, 'unusual', 'price_per_sqm_low'],
            'a commercial rent above its ceiling' => [6_000_000, 'For Rent', 'Commercial', 2_000, null, 'unusual', 'above_type_ceiling'],
            'a commercial rent above 10,000 a sqm' => [600_000, 'For Rent', 'Commercial', 50, null, 'unusual', 'price_per_sqm_high'],

            // ── The price per sqm is not asked without an area worth pricing on (under 10 sqm) ──
            'a beach house typed with 1.3 sqm' => [450_000_000, 'For Sale', 'House', 1.3, 800, 'ok', null],
            'no floor area at all' => [250_000_000, 'For Sale', 'Condominium', null, null, 'ok', null],
            'an area of 9.99 sqm' => [250_000_000, 'For Sale', 'Condominium', 9.99, null, 'ok', null],
            'an area of exactly 10 sqm' => [250_000_000, 'For Sale', 'Condominium', 10, null, 'unusual', 'price_per_sqm_high'],
            'an area that is not a number' => [250_000_000, 'For Sale', 'Condominium', 'n/a', null, 'ok', null],

            // ── A home above the ₱5B ceiling cannot be right; anything else that high may be confirmed ──
            'a condo above five billion' => [6_000_000_000, 'For Sale', 'Condominium', 100, null, 'impossible', 'too_high'],
            'a house above five billion' => [84_000_000_000, 'Foreclosed', 'House', 300, 300, 'impossible', 'too_high'],
            'land above five billion' => [6_000_000_000, 'For Sale', 'Land', null, 1_000_000, 'unusual', 'too_high'],
            'a rent above ten million' => [68_000_000, 'For Rent', 'House', 300, 300, 'unusual', 'too_high'],

            // ── What the classifier already refuses stays refused, with its reason ──
            'a rent typed as 25' => [25, 'For Rent', 'Condominium', 30, null, 'impossible', 'thousands_shorthand'],
            'a sale typed as 3' => [3, 'For Sale', 'House', 100, 100, 'impossible', 'millions_shorthand'],
            'a lot priced per sqm' => [700, 'For Sale', 'Land', null, 300, 'impossible', 'per_sqm'],
            'a sale under the hard floor' => [9_000, 'For Sale', 'House', 100, 100, 'impossible', 'too_low'],
            'no price' => [0, 'For Sale', 'House', 100, 100, 'impossible', 'no_price'],
            'a small lot may be confirmed' => [85_000, 'For Sale', 'Land', null, 500, 'unusual', 'too_low'],

            // ── An Assume listing's price is the cash-out: the type's sale ceiling, and nothing per sqm ──
            'an assume cash-out' => [550_000, 'Assume Balance', 'Condominium', 200, null, 'ok', null],
            'a small assume cash-out is not a low price per sqm' => [5_000, 'Assume Balance', 'House', 300, 300, 'ok', null],
            'an assume cash-out above the condo ceiling' => [400_000_000, 'Assume Balance', 'Condominium', 50, null, 'unusual', 'above_type_ceiling'],

            // ── A type the table does not know is held to the classifier alone ──
            'an unknown type in band' => [4_500_000_000, 'For Sale', 'Townhouse', 50, null, 'ok', null],
            'no type in band' => [4_500_000_000, 'For Sale', null, 50, null, 'ok', null],
            'an unknown type out of band' => [6_000_000_000, 'For Sale', 'Townhouse', 50, null, 'unusual', 'too_high'],
            'the type is matched whatever its case' => [4_500_000_000, 'For Sale', ' CONDOMINIUM ', 50, null, 'unusual', 'above_type_ceiling'],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_entry_verdict(mixed $price, string $category, ?string $type, mixed $floor, mixed $lot, string $verdict, ?string $reason): void
    {
        $got = ListingPriceRules::entryVerdict($price, $category, $type, $floor, $lot);

        $this->assertSame($verdict, $got['verdict']);
        $this->assertSame($reason, $got['reason']);
        // A verdict that is not ok always comes with a sentence for the agent; an ok one with none.
        $verdict === 'ok' ? $this->assertNull($got['message']) : $this->assertNotSame('', (string) $got['message']);
    }

    public function test_a_suggested_figure_is_given_only_where_the_classifier_has_one(): void
    {
        $this->assertSame(25_000.0, ListingPriceRules::entryVerdict(25, 'For Rent', 'Condominium', 30)['suggested_price']);
        $this->assertSame(3_000_000.0, ListingPriceRules::entryVerdict(3, 'For Sale', 'House', 100, 100)['suggested_price']);
        $this->assertSame(210_000.0, ListingPriceRules::entryVerdict(700, 'For Sale', 'Land', null, 300)['suggested_price']);

        // Too high: which zero to drop is a guess, so none is offered.
        $this->assertNull(ListingPriceRules::entryVerdict(4_500_000_000, 'For Sale', 'Condominium', 50)['suggested_price']);
        $this->assertNull(ListingPriceRules::entryVerdict(6_000_000_000, 'For Sale', 'House', 300)['suggested_price']);
        $this->assertNull(ListingPriceRules::entryVerdict(55_000_000, 'For Sale', 'Condominium', 50)['suggested_price']);
    }

    public function test_the_sentence_names_the_figure_the_type_and_what_to_check(): void
    {
        $this->assertSame(
            '₱4,500,000,000 is unusually high for a condominium. Check the number of zeros.',
            ListingPriceRules::entryVerdict(4_500_000_000, 'For Sale', 'Condominium', 50)['message'],
        );
        $this->assertSame(
            '₱1,500,000 a month is unusually high for a house. Check the number of zeros.',
            ListingPriceRules::entryVerdict(1_500_000, 'For Rent', 'House', 500)['message'],
        );
        $this->assertSame(
            '₱1,200,000 for 200 sqm is ₱6,000 per sqm, far less than a condominium usually lists for. Check the price and the floor area.',
            ListingPriceRules::entryVerdict(1_200_000, 'For Sale', 'Condominium', 200)['message'],
        );
        $this->assertSame(
            '₱150,000,000 for 100 sqm is ₱1,500,000 per sqm, far more than land usually lists for. Check the price and the lot area.',
            ListingPriceRules::entryVerdict(150_000_000, 'For Sale', 'Land', null, 100)['message'],
        );
        $this->assertSame(
            '₱6,000,000,000 cannot be right for a condominium. Check the number of zeros.',
            ListingPriceRules::entryVerdict(6_000_000_000, 'For Sale', 'Condominium', 100)['message'],
        );
        $this->assertStringContainsString('₱25,000', (string) ListingPriceRules::entryVerdict(25, 'For Rent', 'Condominium', 30)['message']);
    }

    public function test_it_never_changes_what_the_result_pages_show(): void
    {
        // The price the form questions is still a price the pages show: the two answer different questions.
        $this->assertSame('ok', ListingPriceRules::classify(4_500_000_000, 'For Sale', 'Condominium')['status']);
        $this->assertSame('unusual', ListingPriceRules::entryVerdict(4_500_000_000, 'For Sale', 'Condominium')['verdict']);
        $this->assertSame(5_000_000_000, ListingPriceRules::SALE_PRICE_CEILING);
    }
}
