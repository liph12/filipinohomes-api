<?php

namespace App\Http\Controllers;

use App\Services\Dashboard\AgentViewDays;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /listings/{id}/view — the public listing page says it was opened.
 *
 * The page itself is rendered and cached on the server, so the fetch behind it (GET /listings/{slug})
 * is not a visitor: it adds at most one view a day however many people look. This is each visitor's
 * own view — once per visitor per listing per day, never a crawler — added to the listing's total and
 * its day (listing_view_days), with where the visitor came from for the agent's "Traffic Source".
 */
class ListingViewController extends Controller
{
    public function __invoke(Request $request, int $id, AgentViewDays $views): JsonResponse
    {
        $listing = DB::table('listings')->where('id', $id)->whereNull('deleted_at')->first(['id', 'agent_id']);
        if (! $listing) {
            return response()->json(['message' => 'Listing not found'], 404);
        }

        if ($views->firstToday($request, "listing_{$listing->id}")) {
            $views->recordListing($request, (int) $listing->id, $listing->agent_id ? (int) $listing->agent_id : null);
        }

        return response()->json(['success' => true]);
    }
}
