<?php

namespace App\Http\Controllers;

use App\Models\ListingDraft;
use App\Services\ListingDrafts\DraftPresenter;
use App\Services\ListingDrafts\DraftReader;
use App\Services\ListingDrafts\DraftWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the website needs to let an agent finish a listing Claude prepared (docs/mcp.md, "Prepared listings"):
 * the ones waiting, one to open in the create form, and to drop one. Everything here is the signed-in
 * person's own, and only theirs: someone else's looks exactly like one that is not there.
 *
 * The website signs a person out when the API answers 401, so nothing here ever does for a prepared
 * listing that is missing or over: that is 404 or 410.
 */
class ListingDraftController extends Controller
{
    /** GET /api/listing-drafts: the ones that can still be finished, the one saved last first. */
    public function index(Request $request): JsonResponse
    {
        $drafts = DraftReader::mine($request->user());

        return response()->json(['data' => $drafts->map(fn (ListingDraft $draft): array => DraftPresenter::row($draft))->values()]);
    }

    /**
     * GET /api/listing-drafts/{id}: one, in the shape GET /api/full-listing/{id} gives a listing (so the create
     * form opens it as it opens one to edit), with what is known about the draft itself under "draft".
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $draft = DraftReader::find($request->user(), $id);

        if ($draft === null) {
            return response()->json(['message' => 'There is no such prepared listing.'], 404);
        }

        if (! $draft->isOpen()) {
            return $this->over($draft);
        }

        return response()->json(DraftPresenter::form($draft), 200, ['Cache-Control' => 'no-store']);
    }

    /** DELETE /api/listing-drafts/{id}: the agent drops it. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $draft = DraftReader::find($request->user(), $id);

        if ($draft === null) {
            return response()->json(['message' => 'There is no such prepared listing.'], 404);
        }

        if (! $draft->isOpen() || ! DraftWriter::discard($draft)) {
            return $this->over($draft->fresh() ?? $draft);
        }

        return response()->json(['data' => ['id' => $draft->public_id, 'status' => ListingDraft::DISCARDED]]);
    }

    /** One that cannot be worked on any more: finished, dropped, expired, or being made into a listing right now. */
    private function over(ListingDraft $draft): JsonResponse
    {
        $status = $draft->status === ListingDraft::OPEN ? ListingDraft::EXPIRED : $draft->status;

        return response()->json([
            'message' => match ($status) {
                ListingDraft::PUBLISHED => 'This prepared listing was already made into a listing.',
                ListingDraft::DISCARDED => 'This prepared listing was dropped.',
                ListingDraft::PUBLISHING => 'This prepared listing is being made into a listing right now.',
                default => 'This prepared listing has expired.',
            },
            'status' => $status,
            'listing_id' => $status === ListingDraft::PUBLISHED ? $draft->listing_id : null,
        ], 410);
    }
}
