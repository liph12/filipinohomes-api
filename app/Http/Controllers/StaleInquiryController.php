<?php

namespace App\Http\Controllers;

use App\Exceptions\InquiryReassignmentException;
use App\Services\Inquiry\InquiryReassignmentService;
use App\Services\Inquiry\StaleInquiryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Stale inquiries: the approved listing inquiries nobody has answered, with the agent not seen for 14 days or no reply in
 * 24 hours. For an admin (every region) and a secretary (their regions). See App\Services\Inquiry\StaleInquiryService.
 *
 *   GET  /inquiries/stale?filter=&region=&q=&page=
 *   GET  /inquiries/stale/{conversation}               the whole chat, read-only, with the client's contact details
 *   GET  /inquiries/stale/{conversation}/candidates    the agents it can go to
 *   POST /inquiries/stale/{conversation}/reassign
 */
class StaleInquiryController extends Controller
{
    public function __construct(
        private readonly StaleInquiryService $stale,
        private readonly InquiryReassignmentService $reassignments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $regions = $this->stale->regionsFor($request->user());

        $v = $request->validate([
            'filter' => ['sometimes', Rule::in(StaleInquiryService::FILTERS)],
            'region' => 'sometimes|nullable|string|max:32',
            'q' => 'sometimes|nullable|string|max:100',
            'per_page' => 'sometimes|integer|min:5|max:100',
        ]);

        $region = $v['region'] ?? null;
        $page = $this->stale->paginate($regions, $v['filter'] ?? 'stale', $region, $v['q'] ?? null, (int) ($v['per_page'] ?? 25));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'counts' => $this->stale->counts($regions, $region, $v['q'] ?? null),
            'thresholds' => $this->stale->thresholds(),
            // The regions the person may narrow to (an admin: all of them, so the list is [] and the page uses its own).
            'regions' => $regions ?? [],
        ]);
    }

    public function show(Request $request, int $conversation): JsonResponse
    {
        $regions = $this->stale->regionsFor($request->user());
        $detail = $this->stale->detail($regions, $conversation);

        abort_if($detail === null, 404);

        return response()->json(['data' => $detail]);
    }

    public function candidates(Request $request, int $conversation): JsonResponse
    {
        $regions = $this->stale->regionsFor($request->user());
        $row = $this->stale->find($regions, $conversation);

        abort_if($row === null, 404);

        $request->validate(['q' => 'sometimes|nullable|string|max:100']);

        return response()->json(['data' => $this->stale->candidates($regions, $row, $request->query('q'))]);
    }

    public function reassign(Request $request, int $conversation): JsonResponse
    {
        $this->stale->regionsFor($request->user());

        $v = $request->validate([
            'agent_user_id' => 'required|integer',
            'from_agent_user_id' => 'required|integer',
        ]);

        try {
            $this->reassignments->reassign($request->user(), $conversation, (int) $v['from_agent_user_id'], (int) $v['agent_user_id']);
        } catch (InquiryReassignmentException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json(['message' => 'Inquiry reassigned.', 'data' => $this->stale->detail($this->stale->regionsFor($request->user()), $conversation)]);
    }
}
