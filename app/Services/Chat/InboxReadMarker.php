<?php

namespace App\Services\Chat;

use App\Models\User;
use App\Support\Impersonation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Mark as read" for many chats at once, from the inbox's Select mode: the chosen ones, or every one of a kind.
 *
 * Read and unread belong to each person (conversation_users.last_read_at), so this only ever clears the caller's own
 * count: nobody else's unread changes. And nothing is shown to the other side: `messages.read_at`, the "Seen" a client
 * or an agent gets, is written only when a thread is actually opened (ConversationController::markRead), never here.
 *
 * Like the single mark-read: only a row that already exists is stamped (nobody is added to a conversation), a deleted
 * chat is left alone, and a session that is an admin signed in as someone else changes nothing.
 */
class InboxReadMarker
{
    /** Chats named in one call, at most. More than a screen ever holds; "all" has no such limit. */
    public const MAX_IDS = 1000;

    /**
     * @param  'listing'|'agent'  $type  inquiries, or direct messages
     * @param  list<int>|null  $chatIds  null = every chat of that kind
     * @return array{marked:int} how many chats had something unread and are now read
     */
    public function mark(User $user, string $type, ?array $chatIds = null): array
    {
        if (Impersonation::isImpersonated($user) || ($chatIds !== null && $chatIds === [])) {
            return ['marked' => 0];
        }

        $userId = (int) $user->id;

        // The person's rows in live conversations of live chats of this kind that hold something unread for them: the
        // same idea of "unread" as the inbox count (ChatController@index, unread_only).
        $rows = DB::table('conversation_users as cu')
            ->join('conversations as c', 'c.id', '=', 'cu.conversation_id')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->where('cu.user_id', $userId)
            ->where('ch.type', $type)
            ->whereNull('c.deleted_at')
            ->whereNull('ch.deleted_at')
            ->when($chatIds !== null, fn ($q) => $q->whereIn('ch.id', $chatIds))
            ->whereExists(fn ($m) => $m->select(DB::raw(1))
                ->from('messages as m')
                ->whereColumn('m.conversation_id', 'c.id')
                ->where('m.user_id', '!=', $userId)
                ->whereIn('m.status', ['active', 'updated'])
                ->where(fn ($w) => $w->whereNull('cu.last_read_at')->orWhereColumn('m.created_at', '>', 'cu.last_read_at')))
            ->get(['cu.id', 'ch.id as chat_id']);

        $now = Carbon::now();
        foreach ($rows->pluck('id')->chunk(1000) as $ids) {
            DB::table('conversation_users')->whereIn('id', $ids->all())->update(['last_read_at' => $now, 'updated_at' => $now]);
        }

        return ['marked' => $rows->pluck('chat_id')->unique()->count()];
    }
}
