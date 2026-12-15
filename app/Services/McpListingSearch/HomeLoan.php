<?php

namespace App\Services\McpListingSearch;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\RecordLinks;
use App\Services\Listing\ListingPriceRules;
use App\Services\OpenAI\AffordCommandService;
use App\Services\OpenAI\CostCommandService;
use InvalidArgumentException;

/**
 * A home loan worked out for loan_calculator, both ways: a price (or one of our live listings' price) to its monthly
 * payment, the fees and taxes and the cash up front; or a monthly budget (or income) to the price it reaches.
 *
 * The arithmetic is ASA-GPT's own, so that Claude and ASA give the same figures: CostCommandService::insight() (its
 * "what will it really cost to buy?") and AffordCommandService::insight() (its "what can I afford?"), with their
 * defaults (20% down, and the bank's rate and term from the site's loan rates, AssumeFinanceSettings) and their table
 * across terms at Pag-IBIG's and the banks' rates from the same settings. They
 * only calculate here: no model is called and nothing is read but the listing's price.
 *
 * A listing is one that is live (PublicListings' rule) and for sale or foreclosed: one for rent has no loan, and an
 * Assume Balance one's price is only the cash-out. Its title is boxed as an agent's words.
 */
final class HomeLoan
{
    public const MIN_PRICE = ListingPriceRules::SALE_PRICE_FLOOR;

    public const MAX_PRICE = ListingPriceRules::SALE_PRICE_CEILING;

    public const MAX_DOWN_PCT = 90;

    public const MAX_YEARS = 30;

    public const MAX_RATE_PCT = 20;

    public function __construct(private readonly CostCommandService $cost, private readonly AffordCommandService $afford) {}

    /**
     * @param  array<string, mixed>  $arguments  the tool's validated arguments
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException not one way to work it out, or a listing that cannot be
     */
    public function work(array $arguments): array
    {
        $number = fn (string $key): ?float => isset($arguments[$key]) && is_numeric($arguments[$key]) ? (float) $arguments[$key] : null;
        [$price, $listingId, $budget, $income] = [$number('price'), $number('listing_id'), $number('monthly_budget'), $number('monthly_income')];
        $terms = ['down' => $number('down_payment_pct'), 'years' => $number('years'), 'rate' => $number('rate_pct')];

        $buying = $price !== null || $listingId !== null;
        $budgeting = $budget !== null || $income !== null;

        if ($price !== null && $listingId !== null) {
            throw new InvalidArgumentException('Give a price or a listing, not both.');
        }
        if ($budget !== null && $income !== null) {
            throw new InvalidArgumentException('Give a monthly budget or a monthly income, not both.');
        }
        if ($buying && $budgeting) {
            throw new InvalidArgumentException('Give a price (or a listing) for its monthly payment, or a monthly budget or income for the price it reaches, not both.');
        }
        if (! $buying && ! $budgeting) {
            throw new InvalidArgumentException('Give a price (or a listing id) for its monthly payment, or a monthly budget or income for the price it reaches.');
        }

        return $buying
            ? $this->payment($listingId !== null ? $this->listing((int) $listingId) : null, $price, $terms)
            : $this->reach($budget, $income, $terms);
    }

    /**
     * A price to its monthly payment, fees and cash up front.
     *
     * @param  array<string, mixed>|null  $listing
     * @param  array{down: ?float, years: ?float, rate: ?float}  $terms
     * @return array<string, mixed>
     */
    private function payment(?array $listing, ?float $price, array $terms): array
    {
        $price = $listing !== null ? (float) $listing['price'] : (float) $price;
        $i = $this->cost->insight($price, [
            'listing_id' => 0, 'price' => $price, 'cash' => false,
            'down_pct' => $terms['down'] ?? 0.0, 'term_years' => (int) ($terms['years'] ?? 0), 'rate_pct' => $terms['rate'] ?? 0.0,
        ], null, null);

        return [
            'works_out' => 'monthly_payment',
            'listing' => $listing === null ? null : array_diff_key($listing, ['price' => true]),
            'price' => $i['price'],
            'down_payment' => ['pct' => $i['down_pct'], 'amount' => $i['down_payment']],
            'loan' => $i['loan'],
            'rate_pct' => $i['rate_pct'],
            'term_years' => $i['term_years'],
            'monthly_payment' => $i['monthly'],
            'total_interest' => $i['total_interest'],
            'income_needed' => $i['income_needed'],
            'monthly_by_term_and_rate' => $this->table($i['rates'], $i['table'], 'monthly'),
            'fees' => array_map(fn (array $f): array => ['label' => $f['label'], 'pct' => $f['pct'], 'amount' => $f['amount'], 'note' => $f['note']], $i['fees']),
            'fees_total' => $i['fees_total'],
            'cash_upfront' => $i['cash_upfront'],
            'total_paid' => $i['total_paid'],
            'seller_side' => $i['seller_side'],
            'notes' => [
                ...$this->assumed($terms, $i['down_pct'], $i['term_years'], $i['rate_pct']),
                'cash_upfront is the down payment plus the fees and taxes; total_paid adds every monthly payment to it.',
                'income_needed: banks usually want the monthly payment to be at most '.$this->share().'% of the monthly income.',
                ...$i['notes'],
                ...$this->estimate(),
            ],
        ];
    }

    /**
     * A monthly budget, or the share of an income a bank allows, to the price it reaches.
     *
     * @param  array{down: ?float, years: ?float, rate: ?float}  $terms
     * @return array<string, mixed>
     */
    private function reach(?float $budget, ?float $income, array $terms): array
    {
        $monthly = $budget ?? round((float) $income * AffordCommandService::INCOME_SHARE);
        $i = $this->afford->insight($monthly, [
            'monthly_budget' => $budget ?? 0.0, 'monthly_income' => $income ?? 0.0, 'city' => '', 'property_type' => '',
            'down_payment_pct' => $terms['down'] ?? 0.0, 'term_years' => (int) ($terms['years'] ?? 0), 'rate_pct' => $terms['rate'] ?? 0.0,
        ]);

        return [
            'works_out' => 'price_it_reaches',
            'monthly_payment' => $i['monthly'],
            'from_income' => $i['from_income'],
            'max_price' => $i['max_price'],
            'down_payment' => ['pct' => $i['down_pct'], 'amount' => $i['down_payment']],
            'loan' => $i['loan'],
            'rate_pct' => $i['rate_pct'],
            'term_years' => $i['term_years'],
            'max_price_by_term_and_rate' => $this->table($i['rates'], $i['table'], 'max_price'),
            'notes' => [
                ...$this->assumed($terms, $i['down_pct'], $i['term_years'], $i['rate_pct']),
                ...($i['from_income'] !== null ? ['The monthly payment is '.$this->share().'% of the income, the most banks usually allow.'] : []),
                'The down payment is cash on top of the loan, and fees and taxes of about 4% of the price come on top of both.',
                'To see our listings within it, call find_listings with max_price '.$i['max_price'].' (and a place).',
                ...$this->estimate(),
            ],
        ];
    }

    /**
     * One of our live listings for sale or foreclosed, with its price.
     *
     * @return array{id: int, name: array<string, mixed>, category: string, link: string|null, price: float}
     */
    private function listing(int $id): array
    {
        $row = PublicListings::query()
            ->where('listings.id', $id)
            ->first(PublicListings::select(['listings.id', 'listings.name', 'listings.slug', 'listings.price', 'categories.name as category']));

        if ($row === null) {
            throw new InvalidArgumentException('No live listing has the id '.$id.': it may be private, sold or taken down. Give its price instead.');
        }
        if ($row->category === 'For Rent') {
            throw new InvalidArgumentException('Listing '.$id.' is for rent: there is no loan to work out.');
        }
        if ($row->category === PublicListings::ASSUME) {
            throw new InvalidArgumentException('Listing '.$id.' is an Assume Balance (pasalo): its price is only the cash-out and the buyer takes over the seller\'s loan, so there is no new loan to work out.');
        }
        if (! is_numeric($row->price) || (float) $row->price < self::MIN_PRICE || (float) $row->price > self::MAX_PRICE) {
            throw new InvalidArgumentException('Listing '.$id.' has no price to work from. Give a price instead.');
        }

        return [
            'id' => (int) $row->id,
            'name' => ClientText::fence((string) $row->name, 160, 'an agent') ?? ['note' => ClientText::note('an agent'), 'text' => ''],
            'category' => (string) $row->category,
            'link' => RecordLinks::listingPublicPage($row->slug, true),
            'price' => (float) $row->price,
        ];
    }

    /**
     * ASA's table (terms down, rates across) as rows a reader can take in: [years => 20, "Pag-IBIG 5.75%" => …, …].
     *
     * @param  list<array{label: string, rate: float}>  $rates
     * @param  list<array{years: int, cells: list<array<string, mixed>>}>  $table
     * @return list<array<string, int|float>>
     */
    private function table(array $rates, array $table, string $value): array
    {
        return array_map(function (array $row) use ($rates, $value): array {
            $out = ['years' => $row['years']];
            foreach ($row['cells'] as $n => $cell) {
                $out[$rates[$n]['label']] = $cell[$value];
            }

            return $out;
        }, $table);
    }

    /**
     * What was not given, and so is ASA's usual.
     *
     * @param  array{down: ?float, years: ?float, rate: ?float}  $terms
     * @return list<string>
     */
    private function assumed(array $terms, float $down, int $years, float $rate): array
    {
        $used = array_filter([
            $terms['down'] === null ? $this->pct($down).'% down' : null,
            $terms['years'] === null ? $years.' years' : null,
            $terms['rate'] === null ? $this->pct($rate).'% a year' : null,
        ]);

        return $used === [] ? [] : ['Not given, so the usual is used: '.implode(', ', $used).'.'];
    }

    /** @return list<string> */
    private function estimate(): array
    {
        return ['An estimate by the standard amortization formula, not a quote: a bank or Pag-IBIG sets its own rate, term, fees and approval. The rates in the table are typical ones to compare, not offers.'];
    }

    private function share(): string
    {
        return (string) (int) round(AffordCommandService::INCOME_SHARE * 100);
    }

    private function pct(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
