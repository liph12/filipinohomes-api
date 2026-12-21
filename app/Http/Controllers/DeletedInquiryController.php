<?php

namespace App\Http\Controllers;

use App\Services\Inquiry\DeletedInquiryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin sidebar → System → Deleted Inquiries. See App\Services\Inquiry\DeletedInquiryService.
 *
 *   GET  /admin/inquiries/deleted?q=&page=&per_page=
 *   POST /admin/inquiries/deleted/{chat}/restore
 */
class DeletedInquiryController extends Controller
{
    public function index(Request $request, DeletedInquiryService $service): JsonResponse
    {
        $v = $request->validate([
            'q' => 'sometimes|nullable|string|max:100',
            'per_page' => 'sometimes|integer|min:5|max:100',
        ]);
        $page = $service->paginate($v['q'] ?? null, (int) ($v['per_page'] ?? 25));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** Brings one back. 404 when it is not on the list anymore (someone restored it, or its client wrote again). */
    public function restore(Request $request, int $chat, DeletedInquiryService $service): JsonResponse
    {
        $done = $service->restore($chat, $request->user());

        if ($done === null) {
            return response()->json(['message' => 'This inquiry is not deleted anymore.'], 404);
        }

        return response()->json(['message' => 'Inquiry restored.', ...$done]);
    }
}
