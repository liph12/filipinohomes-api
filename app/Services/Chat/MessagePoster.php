<?php

namespace App\Services\Chat;

use App\Jobs\SendMessageNotification;
use App\Models\BlockedUser;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Support\TeamSecretaries;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Puts a message into a conversation and does the housekeeping that goes with it: the website's Send
 * (MessageController::store) and the reply an agent sends from the box in Claude (ReplyDrafts::sendFromChat) both go
 * through here, so one cannot do less than the other. Who may send, whether the inquiry is open, blocks and what the
 * words may hold are asked by the caller before it gets here: this only writes.
 *
 * The notification to the other people in the thread is queued by dispatch(), which a caller inside a transaction
 * may hold back with DB::afterCommit (see $afterCommit).
 */
final class MessagePoster
{
    /**
     * Why this person cannot send into this conversation, in the words the website's Send answers with (a 403), or null when
     * they can: the inquiry was deleted, the conversation is closed or rejected, or they are blocked from the person on the other side. For a listing chat
     * that person is the conversation's agent; for a direct message ("Message me") the conversation has none and it is the chat's
     * target, so a person who was banned cannot keep writing in a thread that already exists. Who may open the conversation at all
     * (the policy) is the caller's to have asked first.
     */
    public function refusal(Conversation $conversation, User|int $sender): ?string
    {
        $senderId = $sender instanceof User ? (int) $sender->id : $sender;

        // A deleted inquiry is read-only until it is restored (Deleted Inquiries): its conversation went with it, or the
        // chat alone was deleted and the conversation is still there to be written to.
        if ($conversation->trashed() || DB::table('chats')->where('id', $conversation->chat_id)->whereNotNull('deleted_at')->exists()) {
            return 'This inquiry was deleted. Restore it to reply.';
        }

        if (in_array($conversation->status, ['rejected', 'closed'])) {
            return 'Cannot send messages to a '.$conversation->status.' conversation.';
        }

        $blockTargetAgentId = (int) ($conversation->agent_user_id ?? 0);

        if (! $blockTargetAgentId) {
            $conversation->loadMissing('chat');

            if ($conversation->chat?->type === 'agent') {
                $blockTargetAgentId = (int) $conversation->chat->type_id;
            }
        }

        if ($blockTargetAgentId && BlockedUser::isBlocking($senderId, $blockTargetAgentId)) {
            return 'You have been blocked from this conversation.';
        }

        return null;
    }

    /**
     * @param  list<string>  $attachments  URLs already checked by the caller
     * @param  bool  $afterCommit  queue the notification only once the surrounding transaction has committed (so a message
     *                             that is undone never notifies anyone)
     */
    public function post(Conversation $conversation, User|int $sender, ?string $body, string $type = 'text', array $attachments = [], ?int $replyToId = null, bool $afterCommit = false, bool $join = true): Message
    {
        $senderId = $sender instanceof User ? (int) $sender->id : $sender;

        $attributes = [
            'conversation_id' => $conversation->id,
            'user_id' => $senderId,
            'body' => $body,
            'type' => $type,
            'attachments' => $attachments !== [] ? $attachments : null,
            'reply_to_id' => $replyToId,
        ];

        // A team secretary's message says which team they speak for, and is not the agent's own answer.
        if ($sender instanceof User && ($teamId = TeamSecretaries::stampFor($sender)) !== null) {
            $attributes['secretary_team_id'] = $teamId;
        }

        $message = Message::create($attributes);

        // Touch the parent chat so it sorts to the top of the list
        $conversation->chat->touch();

        // Update sender's last_read_at so online presence reflects activity.
        // syncWithoutDetaching (not updateExistingPivot) so a moderating
        // admin/TL who sends into a thread they don't yet belong to gets
        // attached as a participant — that's what lets them receive push
        // notifications on the client's subsequent replies.
        // $join = false: the sender works the thread from outside it (a team secretary answering from the stale queue) and
        // must not become a participant, or their access would outlive the inquiry staying in their queue.
        if ($join) {
            $conversation->users()->syncWithoutDetaching([
                $senderId => ['last_read_at' => Carbon::now()],
            ]);
        }

        // A new message resurfaces an archived thread: clear archived_at for
        // every recipient (participants other than the sender) so the chat
        // returns to their Inbox, matching Messenger. Trashed/purged rows are
        // left untouched — those are deliberate states a message shouldn't undo.
        $conversation->users()
            ->newPivotStatement()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $senderId)
            ->whereNotNull('archived_at')
            ->whereNull('removed_at')
            ->whereNull('purged_at')
            ->update(['archived_at' => null]);

        // Dispatch notification job (async, with 30-min cooldown per recipient)
        $conversationId = (int) $conversation->id;
        $messageId = (int) $message->id;

        if ($afterCommit) {
            DB::afterCommit(fn () => SendMessageNotification::dispatch($conversationId, $messageId, $senderId));
        } else {
            SendMessageNotification::dispatch($conversationId, $messageId, $senderId);
        }

        return $message;
    }
}
