<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Listing;
use App\Models\PromotionWish;
use App\Services\Listing\ListingFeaturing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Boosting a listing, and the agents' Promotion Wishlist.
 *
 * A boost is the listing's "featured" flag with an end date: while it lasts the listing is in the Featured section
 * of the homepage and leads the public result pages it belongs on (ListingFeed). Only an admin boosts, for 7, 14 or
 * 30 days, and only a listing that may be featured (ListingFeaturing: fully verified, public, available, with a valid
 * Authority to Sell). It ends by itself on its date (the listing model and `listings:expire-featured`), or when an
 * admin removes it. This replaces the feature tokens agents used to spend.
 *
 * The wishlist is the agent's side: up to WISH_LIMIT of their own boostable listings, so an admin who boosts
 * something of that agent's knows which they would choose. It asks for nothing and promises nothing.
 */
class PromotionController extends Controller
{
    /** How many of their listings an agent can have on the wishlist. */
    public const WISH_LIMIT = 5;

    /** The lengths a boost can be given, in days. */
    public const BOOST_DAYS = [7, 14, 30];

    public const ADMIN_ONLY = 'Only an admin can boost a listing.';

    public const NOT_YOURS = 'You can only put your own listings on your Promotion Wishlist.';

    /** Admin: boost this listing for 7, 14 or 30 days from now. Boosting one that is boosted already sets the new end date. */
    public function boost(Request $request, Listing $listing): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403, self::ADMIN_ONLY);

        $data = $request->validate([
            'days' => ['required', 'integer', Rule::in(self::BOOST_DAYS)],
        ]);

        if (($refusal = ListingFeaturing::refusal($listing)) !== null) {
            return response()->json(['message' => $refusal], 422);
        }

        $days = (int) $data['days'];
        $until = now()->addDays($days);

        $listing->auditSource = 'boost';
        $listing->auditDescription = sprintf('%s boosted %s for %d days', $request->user()->name ?? 'An admin', $listing->name, $days);
        $listing->update(['is_featured' => true, 'featured_until' => $until]);

        return response()->json([
            'message' => "Boosted for {$days} days.",
            'is_featured' => true,
            'featured_until' => $listing->fresh()->featured_until,
        ]);
    }

    /** Admin: end this listing's boost now. Never refused. */
    public function unboost(Request $request, Listing $listing): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403, self::ADMIN_ONLY);

        $listing->auditSource = 'boost';
        $listing->auditDescription = sprintf('%s removed the boost of %s', $request->user()->name ?? 'An admin', $listing->name);
        $listing->update(['is_featured' => false, 'featured_until' => null]);

        return response()->json(['message' => 'Boost removed.', 'is_featured' => false, 'featured_until' => null]);
    }

    /** Agent: how full their wishlist is, and which listings are on it. */
    public function wishlist(Request $request): JsonResponse
    {
        $agent = $this->agentOf($request);

        return response()->json([
            'limit' => self::WISH_LIMIT,
            'listing_ids' => $this->countedWishes($agent->id)->pluck('listing_id')->map(fn ($id) => (int) $id)->values(),
        ]);
    }

    /** Agent: put one of their own boostable listings on the wishlist. Asked twice, it is on the list once. */
    public function wish(Request $request, Listing $listing): JsonResponse
    {
        $agent = $this->agentOf($request);
        abort_unless((int) $listing->agent_id === (int) $agent->id, 403, self::NOT_YOURS);

        // Only a listing an admin could boost: what is on the list must be something that can be chosen.
        if (($refusal = ListingFeaturing::refusal($listing)) !== null) {
            return response()->json(['message' => $refusal], 422);
        }

        // One agent at a time, so two taps at once cannot both take the last place.
        $full = DB::transaction(function () use ($agent, $listing) {
            Agent::query()->whereKey($agent->id)->lockForUpdate()->value('id');

            if (PromotionWish::where('listing_id', $listing->id)->exists()) {
                return false;
            }
            if ($this->countedWishes($agent->id)->count() >= self::WISH_LIMIT) {
                return true;
            }
            PromotionWish::create(['listing_id' => $listing->id, 'agent_id' => $agent->id]);

            return false;
        });

        if ($full) {
            return response()->json([
                'message' => 'Your Promotion Wishlist is full ('.self::WISH_LIMIT.' listings). Take one off to add another.',
            ], 422);
        }

        return response()->json(['wished' => true, 'count' => $this->countedWishes($agent->id)->count(), 'limit' => self::WISH_LIMIT]);
    }

    /** Agent: take one of their listings off the wishlist. Never refused for a listing of theirs. */
    public function unwish(Request $request, Listing $listing): JsonResponse
    {
        $agent = $this->agentOf($request);
        abort_unless((int) $listing->agent_id === (int) $agent->id, 403, self::NOT_YOURS);

        PromotionWish::where('listing_id', $listing->id)->delete();

        return response()->json(['wished' => false, 'count' => $this->countedWishes($agent->id)->count(), 'limit' => self::WISH_LIMIT]);
    }

    /** The agent profile of whoever is asking (an admin has one too, for their own listings). */
    private function agentOf(Request $request): Agent
    {
        $agent = $request->user()?->agent;
        abort_unless($agent !== null, 403, 'Only an agent has a Promotion Wishlist.');

        return $agent;
    }

    /**
     * The wishes that count toward the limit: those whose listing is still one a buyer can see and act on (public,
     * its property available). A wished listing that was sold or made private stops counting and stops showing, with
     * nothing to clean up; it counts again if it comes back.
     */
    private function countedWishes(int $agentId)
    {
        return PromotionWish::query()
            ->where('agent_id', $agentId)
            ->whereHas('listing', fn ($l) => $l->where('visibility', 'public')
                ->whereHas('property', fn ($p) => $p->where('status', 'active')));
    }
}
