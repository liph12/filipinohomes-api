<?php

namespace App\Services\McpListingSearch;

use App\Models\Agent;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which listings are LIVE on the website, as one query to build on: the base of both agent tools
 * (my_find_listings and my_market_prices).
 *
 * It is the website's own rule, written as a plain query on named tables instead of the Listing model.
 * The listing and property models cannot be used for this: reading a listing saves `is_featured` and reading a
 * property flips an expired Authority to Sell and saves it, and a read has to be a read.
 *
 * What "publicly listed" is, as the listing model's publiclyListed scope has it:
 *   - the listing is public (`listings.visibility = 'public'`) and not soft-deleted;
 *   - its agent's status keeps listings up (Agent::LISTING_STATUSES: active, and deactivated, whose buyers the
 *     Designated Agent attends to), the agent not soft-deleted. The scope's whereHas('agent') gets the soft-delete half
 *     from the agent model's global scope; here it is written out. An inactive, resigned, terminated or deleted
 *     agent's listings are off every public list, so they are off this one.
 * Every verification status shows on the website, flagged included, so it shows here.
 *
 * What is added to that, because these tools are for forwarding a listing to a client: the property is
 * `active` (not sold, rented or leased, which still have a page but are no longer for the taking) and neither the
 * property nor its attributes are deleted. This is the website's own "active only" filter, the one its
 * recommendation rails use ("public + active + not-rented inventory").
 *
 * Nothing here selects a column: a caller names its own, so no contact detail, photo or address can ride along.
 */
final class PublicListings
{
    /** The categories a listing has (Category names). */
    public const CATEGORIES = ['For Sale', 'For Rent', 'Foreclosed', 'Assume Balance'];

    public const ASSUME = 'Assume Balance';

    /** The property types (PropertyType names). */
    public const TYPES = ['House', 'Condominium', 'Land', 'Commercial'];

    /** The types a bedroom count means something for. */
    public const BUILDINGS = ['House', 'Condominium'];

    /** What the price of an Assume Balance listing is. */
    public const ASSUME_PRICE_NOTE = 'Only the cash-out the buyer pays up front.';

    /**
     * The longest a statement may run, in milliseconds, before MySQL stops it (the hint is a comment to every other
     * database). A search that cost the production database dearly once should end, not pile up, if it ever does again.
     */
    private const STATEMENT_MS = 4000;

    /**
     * The live listings with their property, its attributes, their category and their agent, and nothing selected.
     * Add the columns, the narrowing and the limit to what comes back.
     */
    public static function query(): Builder
    {
        return DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->join('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            // The agent gate of publiclyListed(): an inner join on the primary key, so a listing with no
            // active agent is no row at all (and cannot fan the rows out).
            ->join('agents as a', function ($join): void {
                $join->on('a.id', '=', 'listings.agent_id')->whereIn('a.status', Agent::LISTING_STATUSES)->whereNull('a.deleted_at');
            })
            ->where('listings.visibility', 'public')
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            ->whereNull('pa.deleted_at')
            ->where('properties.status', 'active');
    }

    /**
     * A select list that opens with the optimizer hints: the statement time limit and, when asked, the order of the
     * join. $columns are named ones: never `*`. The hints are comments to every database but MySQL.
     *
     * $newestFirst reads the listings in the order they are asked for (the newest first) and stops at the first rows that
     * fit. It is for a search that is held to nothing the database could look up first (only a category, a type, or
     * nothing at all): left to itself MySQL starts such a search from the property attributes, reads and joins every
     * one of them and sorts the result (about fifty milliseconds for fifteen thousand listings, growing with them) to
     * return six rows, where the newest listings end it in a fraction of a millisecond. A search held to a place, a
     * development, a price or the bedrooms is not given the order: there an index finds the few rows to start from.
     *
     * @param  list<mixed>  $columns  the first one a string
     * @return list<mixed>
     */
    public static function select(array $columns, bool $newestFirst = false): array
    {
        $first = array_shift($columns);

        return [DB::raw('/*+ MAX_EXECUTION_TIME('.self::STATEMENT_MS.')'.($newestFirst ? ' JOIN_FIXED_ORDER()' : '').' */ '.$first), ...$columns];
    }

    /** A price as a number, without the cents when there are none. */
    public static function money(mixed $price): int|float|null
    {
        if ($price === null || ! is_numeric($price)) {
            return null;
        }

        $price = (float) $price;

        return $price === floor($price) ? (int) $price : round($price, 2);
    }

    /** An area in square metres; nothing when there is none (a lot has no floor area). */
    public static function area(mixed $value): int|float|null
    {
        if ($value === null || ! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return self::money($value);
    }
}
