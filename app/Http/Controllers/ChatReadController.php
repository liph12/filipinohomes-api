<?php

namespace App\Http\Controllers;

use App\Services\Chat\InboxReadMarker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The inbox's Select mode → Mark as read. See App\Services\Chat\InboxReadMarker.
 *
 *   POST /chats/mark-read  { type: listing|agent, chat_ids: [1, 2, …] }   the chosen chats
 *   POST /chats/mark-read  { type: listing|agent, all: true }             every chat of that kind
 *
 * Any signed-in person may call it: it only ever writes the caller's own read state.
 */
class ChatReadController extends Controller
{
    public function store(Request $request, InboxReadMarker $marker): JsonResponse
    {
        $v = $request->validate([
            'type' => ['required', Rule::in(['listing', 'agent'])],
            'all' => 'sometimes|boolean',
            'chat_ids' => 'required_without:all|array|max:'.InboxReadMarker::MAX_IDS,
            'chat_ids.*' => 'integer|min:1',
        ]);

        $all = (bool) ($v['all'] ?? false);
        $ids = $all ? null : array_values(array_unique(array_map('intval', $v['chat_ids'] ?? [])));

        return response()->json($marker->mark($request->user(), $v['type'], $ids));
    }
}
