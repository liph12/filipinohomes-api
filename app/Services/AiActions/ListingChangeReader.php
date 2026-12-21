<?php

namespace App\Services\AiActions;

use App\Mcp\Support\McpRole;
use App\Models\Agent;
use App\Models\User;
use App\Services\Listing\ListingPriceChanger;
use App\Services\Listing\ListingStatusChanger;
use App\Services\Listing\ListingVisibilityChanger;
use Illuminate\Support\Facades\DB;

/**
 * What a prepared change to one listing (its status, its visibility or its price) is read from: the listing as it is
 * now, whether this agent still owns it, whether the website lists it, and the one list of reasons the change cannot be
 * made (told on the confirm page and by the tool alike).
 *
 * Reads only, and only through the query builder with the columns named: no Listing or Property model is loaded for
 * reading (loading them writes: an expired Featured flag or Authority to Sell is flipped and saved on the way in).
 */
final class ListingChangeReader
{
    public const STATUS = 'status';

    public const VISIBILITY = 'visibility';

    public const PRICE = 'price';

    public const CHANGES = [self::STATUS, self::VISIBILITY, self::PRICE];

    public function __construct(private readonly ListingPriceChanger $prices) {}

    /** The record type a kind of change is kept under, so that a newer one for the same listing replaces the older and the others stay. */
    public static function recordType(string $change): string
    {
        return 'listing_'.$change;
    }

    /** A price as a person reads it: ₱4,800,000 (with centavos only when there are some). */
    public static function peso(mixed $price): string
    {
        $price = (float) $price;

        return '₱'.number_format($price, floor($price) === $price ? 0 : 2);
    }

    /** A day as the database keeps it ("2026-12-01 00:00:00" or "2026-12-01"), as the plain day; null when there is none. */
    public static function day(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : substr($text, 0, 10);
    }

    /**
     * The listing as a change needs to know it, or null when there is none: not deleted, and not a listing whose property was
     * deleted or marked deleted (the same listings My Listings does not show). With `$lock` the rows are held for the rest of
     * the transaction, so two confirms cannot change one listing at once.
     */
    public function facts(int $listingId, bool $lock = false): ?object
    {
        if ($lock) {
            // Held for the rest of the transaction: the listing and its property only. A locking read across a join holds the
            // rows of every table in it (on MySQL), so confirms for listings of one category or one agent would queue on a row of
            // categories or agents; what else is read below is read unlocked.
            DB::table('listings')->join('properties', 'properties.id', '=', 'listings.property_id')->where('listings.id', $listingId)->lockForUpdate()->value('listings.id');
        }

        $query = DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->leftJoin('categories', 'categories.id', '=', 'listings.category_id')
            ->leftJoin('property_attributes as pa', 'pa.id', '=', 'properties.property_attribute_id')
            ->leftJoin('property_subtypes as pst', 'pst.id', '=', 'pa.property_subtype_id')
            ->leftJoin('agents as a', 'a.id', '=', 'listings.agent_id')
            ->where('listings.id', $listingId)
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            ->where('properties.status', '!=', 'deleted');

        return $query->first([
            'listings.id', 'listings.name', 'listings.slug', 'listings.code', 'listings.price', 'listings.visibility',
            'listings.verification_status', 'listings.agent_id', 'listings.category_id',
            'properties.status', 'properties.status_change_date', 'properties.status_remark',
            'pa.lot_area', 'pa.floor_area', 'pst.property_type_id', 'categories.name as category',
            'a.user_id as agent_user_id', 'a.status as agent_status', 'a.deleted_at as agent_deleted_at',
        ]);
    }

    /**
     * Whether this person is the listing's agent, as ListingPolicy::update holds it (an agent whose agent row is theirs; an
     * admin is let in there too, but not here: this is an agent's change). That policy is a join of two columns, so it is
     * replicated from the same two without loading the listing, which is what reading it as a model would need.
     */
    public function owns(object $facts, User $person): bool
    {
        $role = McpRole::of($person);

        return ($role === McpRole::Agent || $role === McpRole::TeamLeader)
            && $facts->agent_deleted_at === null
            && $facts->agent_user_id !== null
            && (int) $facts->agent_user_id === (int) $person->id;
    }

    /** Whether the website lists it: public, and its agent's status keeps listings up (a private listing's page still opens for anyone with the link). */
    public function listed(object $facts): bool
    {
        return $facts->visibility === 'public' && in_array($facts->agent_status, Agent::LISTING_STATUSES, true) && $facts->agent_deleted_at === null;
    }

    /** Whether it is marked sold, rented or leased. */
    public function closed(object $facts): bool
    {
        return in_array($facts->status, ListingStatusChanger::CLOSED, true);
    }

    /**
     * Whether the change would leave the listing exactly as it is. A status counts as the same only with the same day (and the
     * same remark, when one is given): marking it sold again with another day is a change the website allows.
     *
     * @param  array<string, mixed>  $payload
     */
    public function nothingChanges(object $facts, array $payload): bool
    {
        return match ($payload['change'] ?? null) {
            self::STATUS => $facts->status === ($payload['status'] ?? null)
                && self::day($facts->status_change_date) === self::day($payload['status_change_date'] ?? null)
                && (! isset($payload['status_remark']) || (string) $facts->status_remark === (string) $payload['status_remark']),
            self::VISIBILITY => $facts->visibility === ($payload['visibility'] ?? null),
            self::PRICE => abs((float) $facts->price - (float) ($payload['price'] ?? 0)) < 0.005,
            default => false,
        };
    }

    /**
     * Why this change cannot be made now, in the words the person is told, or null when it can: the listing is gone, it is not
     * this person's (any more), it would change nothing, or (for a price) the quick edit's own rule says no.
     *
     * @param  array<string, mixed>  $payload
     */
    public function refusal(?object $facts, array $payload, User $person): ?string
    {
        if ($facts === null) {
            return 'This listing no longer exists, so it cannot be changed.';
        }

        if (! $this->owns($facts, $person)) {
            return 'This listing is no longer yours to change.';
        }

        $change = $payload['change'] ?? null;

        if ($change === self::STATUS && ! in_array($payload['status'] ?? null, ListingStatusChanger::STATUSES, true)) {
            return 'That is not a status a listing can have.';
        }

        if ($change === self::VISIBILITY && ! in_array($payload['visibility'] ?? null, ListingVisibilityChanger::VISIBILITIES, true)) {
            return 'A listing is either public or private.';
        }

        if (! in_array($change, self::CHANGES, true)) {
            return 'That is not a change the website makes to a listing.';
        }

        if ($this->nothingChanges($facts, $payload)) {
            return match ($change) {
                self::STATUS => 'Nothing would change: the listing is already marked '.$payload['status'].' on that day.',
                self::VISIBILITY => 'Nothing would change: the listing is already '.$payload['visibility'].'.',
                default => 'Nothing would change: the listing already has this price.',
            };
        }

        if ($change === self::PRICE) {
            return $this->prices->refusalFor($facts, $payload['price'] ?? null);
        }

        return null;
    }
}
