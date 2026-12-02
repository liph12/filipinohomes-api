<?php

namespace App\Services\McpListingSearch;

use App\Mcp\Support\Refusal;
use App\Services\Listing\ListingPriceRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What the agent tool my_market_prices answers with: what listings for a place and a type are asking, as the
 * Listing Insights page's Price Insights quotes it (how many, the average and the median, the lowest and the
 * highest, the middle half, and the same per square metre). Kept here, outside app/Mcp, because a query does not
 * belong in a tool (the fence test reads app/Mcp for them).
 *
 * What is shared with Price Insights (ListingPriceInsightsService, the numbers on the public listing page's "Prices
 * by Type"), so that an agent quoting these and a client reading the website do not hear two prices:
 *   - the price rules, by the same code: ListingPriceRules::apply() (public, not flagged, a believable price for the
 *     category: For Sale and Foreclosed from ₱100,000 to ₱5,000,000,000, For Rent from ₱1,000 to ₱10,000,000 a month)
 *     and ListingPriceRules::median() and ::percentile();
 *   - price per square metre: the floor area, or the lot area for land, and only where it is at least 10 sqm.
 *
 * What differs, and why it is not ListingPriceInsightsService::byType() itself:
 *   - byType() reads every matching row into memory with its furnishing, room and area cuts (it builds the whole
 *     Prices-by-Type card) and has no limit, and it counts a listing of an agent who is no longer active and a sold or
 *     rented one. The Price Insights page is the admin's history; these are today's asking prices of what a client
 *     can actually be shown, so a listing counts here only when it is LIVE (PublicListings: public, an active agent,
 *     the property active). Assume Balance never counts: its price is only the cash-out.
 *   - Nothing is cached. (PriceGuideService, the public price guide, keeps its numbers in the cache for six hours,
 *     which writes; this does not use it.)
 *
 * What it costs: one statement, selecting two numbers a row, over the listings of one category (and type and place)
 * with the same primary-key joins as the finder, with a time limit and a ceiling of MAX_LISTINGS rows: a question that
 * would read more is refused and asks for a narrower place or type, rather than being cut short and answered wrongly.
 * The place is looked up in the registry by name and the listings held to its ids, like the finder; nothing is
 * matched against listing text.
 *
 * It does not read a contact detail, a photo or an address, and it does not write.
 */
final class MarketPrices
{
    /** The categories there are prices for: an Assume Balance listing's price is only the cash-out. */
    public const CATEGORIES = ['For Sale', 'For Rent', 'Foreclosed'];

    /** The most rows one answer reads. The whole country's sales are well under it today, and it stops a growing table from making this a heavy read. */
    public const MAX_LISTINGS = 50000;

    /** Fewer priced listings than this is a thin sample (the public listing page falls back a place when a city has fewer). */
    public const THIN_SAMPLE = 10;

    /** Price per square metre is only worked out for an area of at least this (Price Insights' rule). */
    private const MIN_AREA_SQM = 10;

    /** @param  int  $ceiling  the most listings one answer reads (a test lowers it) */
    public function __construct(private readonly Places $places, private readonly int $ceiling = self::MAX_LISTINGS) {}

    /**
     * @param  array<string, mixed>  $arguments  the tool's validated arguments
     * @return array<string, mixed>
     *
     * @throws Refusal for Assume Balance, and for an ask that would read more than MAX_LISTINGS listings
     * @throws InvalidArgumentException a place that is not there
     */
    public function prices(array $arguments): array
    {
        $category = (string) ($arguments['category'] ?? 'For Sale');
        $type = isset($arguments['type']) ? (string) $arguments['type'] : null;

        if ($category === PublicListings::ASSUME) {
            throw new Refusal('Assume Balance has no price statistics: its price is only the cash-out the buyer pays up front, not what the property costs. Ask for For Sale, For Rent or Foreclosed.');
        }

        $place = $this->places->resolve($arguments['province'] ?? null, $arguments['city'] ?? null, $arguments['barangay'] ?? null);

        // Every call reads the listings it counts, and nothing is cached: the whole country with every type together is too much to read for each ask.
        if ($place === null && $type === null) {
            throw new Refusal('Give a place (a province or a city) or a property type: the whole country with every type together is too much to count on each ask.');
        }

        $stats = $this->stats($category, $type, $place);

        $answer = [
            'category' => $category,
            'type' => $type ?? 'all types together',
            'place' => $place?->label ?? 'the whole country',
            'listings' => $stats['listings'],
            'price' => $stats['price'],
            'per_sqm' => $stats['per_sqm'],
        ];

        $notes = [];

        if ($stats['listings'] === 0) {
            $notes[] = 'No live listing of that kind has a price that counts there.';
        } elseif ($stats['listings'] < self::THIN_SAMPLE) {
            $notes[] = 'Only '.$stats['listings'].' listing'.($stats['listings'] === 1 ? '' : 's').': too few for a typical price. Treat these as a rough guide.';
        }

        $wider = $stats['listings'] < self::THIN_SAMPLE && $place !== null ? $this->places->wider($place) : null;

        if ($wider !== null) {
            $more = $this->stats($category, $type, $wider);
            $answer['wider'] = ['place' => $wider->label, 'listings' => $more['listings'], 'price' => $more['price'], 'per_sqm' => $more['per_sqm']];
            $notes[] = 'The same for '.$wider->label.' is under "wider".';
        }

        $answer['notes'] = [
            ...$notes,
            'These are asking prices of live listings, not what anything sold for.'.($category === 'For Rent' ? ' Rents are per month.' : ''),
            'Counted: public listings of an active agent, not sold or rented, not flagged, with a believable price ('.$this->band($category).'). Left out: Assume Balance (its price is only the cash-out), private listings, listings of an agent who is not active, sold or rented ones, flagged ones and prices outside that band.',
            'per_sqm is the price over the floor area (the lot area for land), only for listings of at least '.self::MIN_AREA_SQM.' sqm, so its sample can be smaller than "listings".',
            'Read from the live listings when asked, nothing is cached: as_of is the moment.',
        ];
        $answer['as_of'] = Carbon::now('Asia/Manila')->toIso8601String();

        return $answer;
    }

    /**
     * The numbers for one category, type and place.
     *
     * @return array{listings: int, price: array<string, mixed>|null, per_sqm: array<string, mixed>|null}
     */
    private function stats(string $category, ?string $type, ?Place $place): array
    {
        $query = PublicListings::query()
            ->join('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->join('property_types as pt', 'pt.id', '=', 'pst.property_type_id')
            ->where('categories.name', $category)
            ->when($type !== null, fn ($q) => $q->where('pt.name', $type));

        // The same price rules Price Insights holds to: public, not flagged, a believable price for the category.
        ListingPriceRules::apply($query);
        $this->places->apply($query, $place === null ? [] : [$place]);

        $rows = $query
            ->select(PublicListings::select(['listings.price as price', DB::raw("CASE WHEN pt.name = 'Land' THEN pa.lot_area ELSE pa.floor_area END as area")]))
            ->limit($this->ceiling + 1)
            ->cursor();

        $prices = [];
        $perSqm = [];

        foreach ($rows as $row) {
            if (count($prices) >= $this->ceiling) {
                throw new Refusal('That is more than '.number_format($this->ceiling).' listings, too many to read at once. Name a province or a city, or a property type.');
            }

            $price = (float) $row->price;
            $area = (float) ($row->area ?? 0);
            $prices[] = $price;

            if ($area >= self::MIN_AREA_SQM) {
                $perSqm[] = $price / $area;
            }
        }

        return ['listings' => count($prices), 'price' => $this->summary($prices, 'price'), 'per_sqm' => $this->summary($perSqm, 'per_sqm')];
    }

    /**
     * The figures of a list of prices as Price Insights gives them: average and median to the peso, the lowest and the
     * highest, and the middle half (the 25th to the 75th percentile).
     *
     * @param  list<float>  $values
     * @return array<string, mixed>|null null when there are none
     */
    private function summary(array $values, string $what): ?array
    {
        if ($values === []) {
            return null;
        }

        $round = fn (?float $number): ?int => $number === null ? null : (int) round($number);
        $summary = [
            'median' => $round(ListingPriceRules::median($values)),
            'average' => $round(array_sum($values) / count($values)),
            'lowest' => $round(min($values)),
            'highest' => $round(max($values)),
            'middle_half' => ['from' => $round(ListingPriceRules::percentile($values, 0.25)), 'to' => $round(ListingPriceRules::percentile($values, 0.75))],
        ];

        return $what === 'per_sqm' ? ['listings' => count($values)] + $summary : $summary;
    }

    /** The believable band of a category, as it is worded for a reader. */
    private function band(string $category): string
    {
        return $category === 'For Rent'
            ? '₱'.number_format(ListingPriceRules::RENT_PRICE_FLOOR).' to ₱'.number_format(ListingPriceRules::RENT_PRICE_CEILING).' a month'
            : '₱'.number_format(ListingPriceRules::SALE_PRICE_FLOOR).' to ₱'.number_format(ListingPriceRules::SALE_PRICE_CEILING);
    }
}
