<?php

namespace App\Services\DraftLeads;

use Illuminate\Support\Facades\DB;

/**
 * Marks a seller's lead as listed: the listing the agent made from it, so the Buyers & Sellers Link page says "Listed"
 * and opens it. It is the same field the website's own "Create listing from this brief" fills in once the listing is
 * saved (BriefLinkController@attachListing: client_briefs.listing_id).
 *
 * Called by DraftWriter::published, inside the transaction that makes the listing, so a listing that is not made marks
 * nothing, and one that is made always does. A prepared listing that did not start from a lead never gets here.
 */
final class LeadListed
{
    /**
     * A lead that already has a listing keeps it, unless that listing has been deleted since: nothing a listing was made
     * for is taken over by a second one.
     */
    public static function mark(int $briefId, int $listingId, ?int $ownerUserId = null): void
    {
        // The draft lasts days: the lead may have been given to someone else since it was started. Whoever creates the
        // listing from it keeps the listing; a lead that is no longer theirs is not marked.
        if ($ownerUserId !== null && ! self::mayStillUse($briefId, $ownerUserId)) {
            return;
        }

        DB::table('client_briefs')->where('id', $briefId)
            ->where(fn ($free) => $free->whereNull('listing_id')->orWhereIn('listing_id', fn ($gone) => $gone->select('listings.id')->from('listings')
                ->leftJoin('properties', 'properties.id', '=', 'listings.property_id')
                ->where(fn ($deleted) => $deleted->whereNotNull('listings.deleted_at')->orWhere('properties.status', 'deleted'))))
            ->update(['listing_id' => $listingId, 'updated_at' => now()]);
    }

    /** An admin, or the lead's own agent by account or by agent row: the rule LeadAccess starts a prepared listing by. */
    private static function mayStillUse(int $briefId, int $userId): bool
    {
        $lead = DB::table('client_briefs')->where('id', $briefId)->first(['user_id', 'agent_id']);

        if ($lead === null) {
            return false;
        }

        if (DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')->where('users.id', $userId)->where('roles.name', 'admin')->exists()) {
            return true;
        }

        $agentId = DB::table('agents')->where('user_id', $userId)->whereNull('deleted_at')->value('id');

        return (int) $lead->user_id === $userId || ($agentId !== null && $lead->agent_id !== null && (int) $lead->agent_id === (int) $agentId);
    }
}
