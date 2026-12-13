<?php

namespace App\Http\Controllers;

use App\Models\Listing;
use App\Services\Listing\SoldClaimPrompts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * My Listings' question to an agent: "You replied 'sold na' on this listing. Is it sold?". See SoldClaimPrompts.
 *
 *   GET  /my-listings/sold-claims                     the listings to ask the signed-in person about (at most 5)
 *   POST /listings/{listing}/sold-claims/dismiss      "Still available": stop asking about this listing
 *
 * "Mark sold" is not here: it is the ordinary PATCH /listings/{listing}/status.
 */
class ListingSoldClaimController extends Controller
{
    public function __construct(private readonly SoldClaimPrompts $prompts) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->prompts->forUser($request->user())]);
    }

    public function dismiss(Request $request, Listing $listing): JsonResponse
    {
        // The listing's own agent, or an admin: whoever may change the listing may answer for it.
        $this->authorize('update', $listing);

        if (! SoldClaimPrompts::canDismiss()) {
            return response()->json(['message' => 'This is not ready yet. Please try again in a little while.'], 503);
        }

        return response()->json(['dismissed' => $this->prompts->dismiss($listing, $request->user())]);
    }
}
