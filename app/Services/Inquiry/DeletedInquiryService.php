<?php

namespace App\Services\Inquiry;

use App\Models\Audit;
use App\Models\Chat;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Admin "Deleted Inquiries" (System, in the sidebar): every listing inquiry that was soft deleted, newest deletion first.
 *
 * Two things put an inquiry here: the clean-up of old unanswered ones (`inquiries:prune-unanswered`, which marks the chat's
 * conversations with the same `deleted_at`) and a chat someone deleted by hand (the chat alone). That difference is how a
 * row says which it was. Nothing here is erased, and a client who writes about the listing again gets the chat back
 * (ChatController::store), which takes it off this list.
 *
 * The thread itself cannot be opened while it is deleted, so each row carries the client's first message. An admin can
 * bring one back (restore()): it returns to its client's and its agent's inbox exactly as it was.
 */
class DeletedInquiryService
{
    private function base(): Builder
    {
        return DB::table('chats as ch')
            ->where('ch.type', 'listing')
            ->whereNotNull('ch.deleted_at')
            // Where it stood: its newest conversation, deleted with it or not.
            ->leftJoin('conversations as c', 'c.id', '=', DB::raw('(SELECT MAX(lc.id) FROM conversations lc WHERE lc.chat_id = ch.id)'))
            ->leftJoin('users as cu', 'cu.id', '=', 'ch.user_id')
            ->leftJoin('users as au', 'au.id', '=', 'c.agent_user_id')
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id');
    }

    /** The same search as Unanswered Inquiries: "#1350" is that inquiry, a short number an inquiry or a property code. */
    private function applySearch(Builder $q, ?string $search): Builder
    {
        $search = trim((string) $search);
        if ($search === '') {
            return $q;
        }
        $like = '%'.$search.'%';

        if (preg_match('/^#\s*(\d{1,10})$/', $search, $m)) {
            return $q->where('ch.id', (int) $m[1]);
        }
        if (preg_match('/^\d{1,7}$/', $search)) {
            return $q->where(fn ($w) => $w->where('ch.id', (int) $search)->orWhere('l.code', 'like', $like));
        }

        return $q->where(fn ($w) => $w
            ->where('cu.name', 'like', $like)
            ->orWhere('cu.email', 'like', $like)
            ->orWhere('cu.mobile_no', 'like', $like)
            ->orWhere('l.name', 'like', $like)
            ->orWhere('l.code', 'like', $like)
            ->orWhere('au.name', 'like', $like));
    }

    public function paginate(?string $search, int $perPage = 25): LengthAwarePaginator
    {
        $page = $this->applySearch($this->base(), $search)
            ->select([
                'ch.id as chat_id', 'ch.created_at', 'ch.deleted_at', 'c.status',
                'cu.name as client_name', 'cu.email as client_email', 'cu.mobile_no as client_mobile',
                'au.name as agent_name', 'l.name as listing_name', 'l.code as listing_code',
                // Marked together with its conversations: the clean-up. The chat alone: deleted by hand.
                DB::raw('EXISTS (SELECT 1 FROM conversations dc WHERE dc.chat_id = ch.id AND dc.deleted_at = ch.deleted_at) as cleaned_up'),
                // A person on our side wrote in it (the assistant's automatic messages are not an answer).
                DB::raw('EXISTS (SELECT 1 FROM conversations rc JOIN messages rm ON rm.conversation_id = rc.id WHERE rc.chat_id = ch.id AND rm.user_id <> ch.user_id AND rm.automated = 0) as answered'),
                DB::raw('(SELECT fm.body FROM conversations fc JOIN messages fm ON fm.conversation_id = fc.id WHERE fc.chat_id = ch.id AND fm.user_id = ch.user_id AND fm.automated = 0 ORDER BY fm.id ASC LIMIT 1) as first_message'),
            ])
            ->orderByDesc('ch.deleted_at')
            ->orderByDesc('ch.id')
            ->paginate($perPage);

        $page->getCollection()->transform(fn ($r) => $this->row($r));

        return $page;
    }

    /**
     * The same list as the inbox reads it (ChatController@index, scope=deleted): Chat models with what ChatResource needs
     * loaded, newest deletion first. `activeConversation` is filled with the newest conversation deleted or not, so a
     * chat whose conversations went with it still shows its status, its people and its last message.
     */
    public function chats(?string $search, int $perPage = 10): LengthAwarePaginator
    {
        $page = $this->applySearch($this->base(), $search)
            ->select('ch.id')
            ->orderByDesc('ch.deleted_at')
            ->orderByDesc('ch.id')
            ->paginate($perPage);

        $ids = collect($page->items())->pluck('id')->all();
        $chats = Chat::onlyTrashed()
            ->whereIn('id', $ids)
            ->with([
                'user.role',
                'user.agent:id,user_id,mobile_no,whats_app_no',
                // A listing removed since then still names the inquiry.
                'listing' => fn ($q) => $q->withTrashed(),
                'listing.property:id,status',
                'latestConversationWithTrashed',
                'latestConversationWithTrashed.users.role',
                'latestConversationWithTrashed.users.agent:id,user_id,mobile_no,whats_app_no',
                'latestConversationWithTrashed.agentUser.role',
                'latestConversationWithTrashed.agentUser.agent:id,user_id,mobile_no,whats_app_no',
                'latestConversationWithTrashed.latestMessage.user.role',
                'latestConversationWithTrashed.latestMessage.user.agent:id,user_id,mobile_no,whats_app_no',
            ])
            ->get()
            ->keyBy('id');

        $ordered = collect($ids)->map(fn ($id) => $chats->get($id))->filter()->each(function (Chat $chat) {
            $conversation = $chat->latestConversationWithTrashed;
            // Its chat is this one (the relation would not find a deleted chat), and nothing in it is unread.
            $conversation?->setRelation('chat', $chat);
            $conversation?->setAttribute('computed_unread_count', 0);
            $chat->setRelation('activeConversation', $conversation);
        })->values();

        return $page->setCollection($ordered);
    }

    /**
     * Brings one back: the chat, and the conversations that were deleted in the same stroke (the clean-up gives them the
     * chat's own `deleted_at`). A conversation deleted at some other moment was deleted for its own reason and stays so.
     * `updated_at` is left alone, so the inquiry returns to its old place in an inbox and does not pose as new activity.
     *
     * One line in System Logs for the action. Null when it is not on the list: already back, or never a listing inquiry.
     *
     * @return array{chat_id:int, conversations:int}|null
     */
    public function restore(int $chatId, User $actor): ?array
    {
        $done = DB::transaction(function () use ($chatId) {
            $chat = DB::table('chats')->where('id', $chatId)->where('type', 'listing')->whereNotNull('deleted_at')->lockForUpdate()->first();
            if ($chat === null) {
                return null;
            }

            $conversations = DB::table('conversations')->where('chat_id', $chatId)->where('deleted_at', $chat->deleted_at)->update(['deleted_at' => null]);
            DB::table('chats')->where('id', $chatId)->update(['deleted_at' => null]);

            return ['chat' => $chat, 'conversations' => $conversations];
        });

        if ($done === null) {
            return null;
        }

        $listing = DB::table('listings')->where('id', $done['chat']->type_id)->value('name');
        $this->audit($actor, $chatId, $listing, (string) $done['chat']->deleted_at, $done['conversations']);

        return ['chat_id' => $chatId, 'conversations' => $done['conversations']];
    }

    /** Never in the way of the restore itself: a log line that cannot be written is reported, not thrown. */
    private function audit(User $actor, int $chatId, ?string $listing, string $deletedAt, int $conversations): void
    {
        try {
            $request = request();

            Audit::create([
                'user_id' => $actor->id,
                'user_type' => User::class,
                'user_role' => $actor->role?->name,
                'user_name' => $actor->name,
                'event' => 'restored',
                'category' => 'inquiries',
                'source' => 'deleted_inquiries',
                'auditable_type' => Chat::class,
                'auditable_id' => $chatId,
                'subject_label' => $listing,
                'description' => sprintf('%s restored deleted inquiry #%d%s', $actor->name, $chatId, $listing ? " on {$listing}" : ''),
                'ip_address' => $request?->ip(),
                'user_agent' => $request?->userAgent(),
                'url' => $request?->fullUrl(),
                'old_values' => ['deleted_at' => $deletedAt],
                'new_values' => ['deleted_at' => null, 'chat_id' => $chatId, 'conversations_restored' => $conversations],
            ]);
        } catch (Throwable $e) {
            Log::warning('Audit (inquiry restored) write failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function row(object $r): array
    {
        return [
            'chat_id' => (int) $r->chat_id,
            'sent_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null,
            'deleted_at' => Carbon::parse($r->deleted_at)->toIso8601String(),
            // pending / accepted / rejected / closed when it was deleted.
            'status' => $r->status,
            'reason' => (int) $r->cleaned_up === 1 ? 'cleanup' : 'manual',
            'answered' => (int) $r->answered === 1,
            'client' => [
                'name' => $r->client_name,
                'email' => $r->client_email,
                'mobile' => $r->client_mobile,
            ],
            'agent' => ['name' => $r->agent_name],
            'listing' => ['name' => $r->listing_name, 'code' => $r->listing_code],
            'message' => $r->first_message !== null && trim((string) $r->first_message) !== ''
                ? Str::limit(trim((string) $r->first_message), 400)
                : null,
        ];
    }
}
