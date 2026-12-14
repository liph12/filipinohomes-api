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
 *   GET  /inquiries/stale?filter=&region=&q=&age=&team=&sort=&sort_by=&dir=&agent=&page=&per_page=
 *   GET  /inquiries/stale/agents                        the same, grouped by the agent who holds them
 *   GET  /inquiries/stale/{conversation}               the whole chat, read-only, with the client's contact details
 *   GET  /inquiries/stale/{conversation}/candidates    the agents it can go to
 *   POST /inquiries/stale/{conversation}/reassign
 *   POST /inquiries/stale/reassign-bulk                 up to 25 at once, one new agent
 */
class StaleInquiryController extends Controller
{
    public function __construct(
        private readonly StaleInquiryService $stale,
        private readonly InquiryReassignmentService $reassignments,
    ) {}

    /** @return array<string, mixed> the filters every list and facet call shares */
    private function options(Request $request): array
    {
        $v = $request->validate([
            'filter' => ['sometimes', Rule::in(StaleInquiryService::FILTERS)],
            'region' => 'sometimes|nullable|string|max:32',
            'q' => 'sometimes|nullable|string|max:100',
            'age' => ['sometimes', 'nullable', Rule::in(StaleInquiryService::AGES)],
            'team' => ['sometimes', 'nullable', 'regex:/^(none|\d{1,10})$/'],
            'sort' => ['sometimes', 'nullable', Rule::in(StaleInquiryService::SORTS)],
            'sort_by' => ['sometimes', 'nullable', Rule::in(StaleInquiryService::SORT_COLUMNS)],
            'dir' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
            'agent' => 'sometimes|nullable|integer',
        ]);

        return [
            'filter' => $v['filter'] ?? 'stale',
            'region' => $v['region'] ?? null,
            'q' => $v['q'] ?? null,
            'age' => $v['age'] ?? 'all',
            'team' => $v['team'] ?? null,
            'sort' => $v['sort'] ?? 'newest',
            'sort_by' => $v['sort_by'] ?? null,
            'dir' => $v['dir'] ?? null,
            'agent' => isset($v['agent']) ? (int) $v['agent'] : null,
        ];
    }

    /**
     * @param  list<string>|null  $regions
     * @param  array<string, mixed>  $o
     * @return array<string, mixed>
     */
    private function around(?array $regions, array $o): array
    {
        return $this->stale->facets($regions, $o) + [
            'thresholds' => $this->stale->thresholds(),
            // The regions the person may narrow to (an admin: all of them, so the list is [] and the page uses its own).
            'regions' => $regions ?? [],
        ];
    }

    /** How many wait to be reassigned (GET /inquiries/stale/count): the badge on the menu item. */
    public function count(Request $request): JsonResponse
    {
        return response()->json(['count' => $this->stale->toReassignCount($this->stale->regionsFor($request->user()))]);
    }

    /** The inquiries one by one (GET /inquiries/stale). */
    public function index(Request $request): JsonResponse
    {
        $regions = $this->stale->regionsFor($request->user());
        $o = $this->options($request);
        $request->validate(['per_page' => 'sometimes|integer|min:5|max:100']);

        $page = $this->stale->paginate($regions, $o, (int) $request->query('per_page', 25));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ] + $this->around($regions, $o));
    }

    /** The same inquiries grouped by the agent who holds them (GET /inquiries/stale/agents). */
    public function agents(Request $request): JsonResponse
    {
        $regions = $this->stale->regionsFor($request->user());
        $o = $this->options($request);
        $request->validate(['per_page' => 'sometimes|integer|min:5|max:50']);

        $page = $this->stale->paginateGroups($regions, $o, (int) $request->query('per_page', 10));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ] + $this->around($regions, $o));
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

    public function reassignMany(Request $request): JsonResponse
    {
        $regions = $this->stale->regionsFor($request->user());

        $v = $request->validate([
            'agent_user_id' => 'required|integer',
            'items' => 'required|array|min:1|max:'.InquiryReassignmentService::MAX_BATCH,
            'items.*.conversation_id' => 'required|integer',
            'items.*.from_agent_user_id' => 'required|integer',
        ]);

        try {
            $result = $this->reassignments->reassignMany($request->user(), $v['items'], (int) $v['agent_user_id']);
        } catch (InquiryReassignmentException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        $moved = count($result['moved']);
        $skipped = count($result['skipped']);

        return response()->json($result + [
            'message' => $moved === 0
                ? 'Nothing was moved.'
                : "{$moved} moved".($skipped > 0 ? ", {$skipped} skipped." : '.'),
        ]);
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
