<?php

namespace App\Services\Inquiry;

use App\Models\Chat;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When an inquiry stops being the agent's: the 24-hour rule behind "this inquiry is not available anymore".
 *
 * An approved listing inquiry nobody on our side has answered goes to Stale Inquiries once it has waited `reply_hours`
 * (StaleInquiryService, the "no_reply" reason: the same wait, from the same moment, with the same idea of "answered"). From
 * then on the agent it was assigned to can no longer open it or reply: a secretary hands it to an active agent, and the
 * agent who let it sit is told it is no longer available (the same words after a hand-over) instead of being shown a thread
 * they cannot use. Only the assigned agent is ever locked
 * out: an admin, a secretary, the agent's team leader and the client keep their access, and one reply from anyone on our
 * side (a team leader's included) answers it for good.
 *
 * Read when a conversation or a chat is opened (ConversationPolicy, ChatPolicy), never stored: it follows the clock, and
 * the Stale Inquiries list is computed the same way, so the two cannot disagree for long.
 */
class InquiryExpiry
{
    /** What the agent is told, whether it expired or was handed on: one plain message, nothing about where it went. */
    public const MESSAGE = 'This inquiry is no longer available. It has been more than 24 hours since it was received.';

    /** The hours an inquiry may wait for a reply: the same setting as the Stale Inquiries list. */
    public static function replyHours(): int
    {
        return max(1, (int) config('inquiries.stale.reply_hours', 24));
    }

    /** Whether the moment an inquiry has waited since is old enough: since it was approved, or last handed over. */
    private function waitedLongEnough(Conversation $conversation): bool
    {
        $since = $conversation->reassigned_at ?? $conversation->reviewed_at ?? $conversation->created_at;

        return $since !== null && $since->lte(Carbon::now()->subHours(self::replyHours()));
    }

    /**
     * Has this conversation expired for $user: they are the agent it is assigned to, it is approved and has waited
     * `reply_hours` with no answer from our side. An admin is never locked out (the policies let them through first).
     */
    public function expired(Conversation $conversation, User $user): bool
    {
        if ($conversation->agent_user_id === null || (int) $conversation->agent_user_id !== (int) $user->id) {
            return false;
        }

        // The cheap tests first: this runs every time the assigned agent opens or polls a conversation.
        if ($conversation->status !== 'accepted' || ! $this->waitedLongEnough($conversation)) {
            return false;
        }

        $chat = $conversation->chat;

        if ($chat === null || $chat->type !== 'listing' || (int) $chat->user_id === (int) $user->id) {
            return false;
        }

        return ! DB::table('messages')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $chat->user_id)
            ->tap(fn ($m) => AgentSideReply::scope($m, ''))
            ->exists();
    }

    /**
     * Of these conversations, the ones that have expired for $user (the same test as expired(), for a whole page of an
     * inbox at once).
     *
     * @param  iterable<int>  $conversationIds
     * @return list<int>
     */
    public function expiredAmong(User $user, iterable $conversationIds): array
    {
        return $this->among($user->role?->name === 'admin', (int) $user->id, $conversationIds);
    }

    /** expiredAmong() for a person given by id (a reader that holds no model: the AI inbox). */
    public function expiredAmongId(int $userId, iterable $conversationIds): array
    {
        return $this->among($this->isAdmin($userId), $userId, $conversationIds);
    }

    /**
     * The conversations that have expired for $user, as a query on `conversations as c` selecting nothing yet (the caller chooses
     * its columns, or filters with it): what expiredAmong() asks of a page, and what an inbox keeps out of the lists of what is waiting
     * for a reply. Null for an admin, who is never locked out.
     */
    public function expiredQuery(User $user): ?Builder
    {
        return $user->role?->name === 'admin' ? null : $this->build((int) $user->id);
    }

    /** expiredQuery() for a person given by id. */
    public function expiredQueryForId(int $userId): ?Builder
    {
        return $this->isAdmin($userId) ? null : $this->build($userId);
    }

    /** @return list<int> */
    private function among(bool $admin, int $userId, iterable $conversationIds): array
    {
        $ids = collect($conversationIds)->map(fn ($id) => (int) $id)->unique()->values()->all();

        if ($ids === [] || $admin) {
            return [];
        }

        return $this->build($userId)->whereIn('c.id', $ids)->pluck('c.id')->map(fn ($id) => (int) $id)->all();
    }

    private function isAdmin(int $userId): bool
    {
        return DB::table('users as u')->join('roles as r', 'r.id', '=', 'u.role_id')->where('u.id', $userId)->value('r.name') === 'admin';
    }

    private function build(int $userId): Builder
    {
        $since = Schema::hasColumn('conversations', 'reassigned_at')
            ? 'COALESCE(c.reassigned_at, c.reviewed_at, c.created_at)'
            : 'COALESCE(c.reviewed_at, c.created_at)';

        return DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->where('c.agent_user_id', $userId)
            ->where('c.status', 'accepted')
            ->where('ch.type', 'listing')
            ->whereColumn('ch.user_id', '!=', 'c.agent_user_id')
            ->whereRaw("{$since} <= ?", [Carbon::now()->subHours(self::replyHours())->toDateTimeString()])
            ->whereNotExists(fn ($m) => $m->select(DB::raw(1))
                ->from('messages as m')
                ->whereColumn('m.conversation_id', 'c.id')
                ->whereColumn('m.user_id', '!=', 'ch.user_id')
                ->tap(fn ($m) => AgentSideReply::scope($m, 'm')));
    }

    /** Was this conversation handed from $user to another agent (and is no longer theirs)? */
    public function movedFrom(Conversation $conversation, User $user): bool
    {
        if ((int) $conversation->agent_user_id === (int) $user->id || ! Schema::hasTable('inquiry_reassignments')) {
            return false;
        }

        return DB::table('inquiry_reassignments')
            ->where('conversation_id', $conversation->id)
            ->where('from_agent_user_id', $user->id)
            ->exists();
    }

    /** Was any inquiry of this chat handed from $user to another agent? */
    public function chatMovedFrom(Chat $chat, User $user): bool
    {
        if (! Schema::hasTable('inquiry_reassignments')) {
            return false;
        }

        return DB::table('inquiry_reassignments as ir')
            ->join('conversations as c', 'c.id', '=', 'ir.conversation_id')
            ->where('c.chat_id', $chat->id)
            ->where('ir.from_agent_user_id', $user->id)
            ->where('c.agent_user_id', '!=', $user->id)
            ->exists();
    }
}
