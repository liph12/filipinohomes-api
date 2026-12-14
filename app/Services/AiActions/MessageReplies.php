<?php

namespace App\Services\AiActions;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpOutput;
use App\Mcp\Support\Refusal;
use App\Models\Conversation;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\Kinds\MessageReplyAction;
use App\Services\Chat\MessagePoster;
use App\Services\McpInquiries\InquiryFacts;
use Illuminate\Support\Facades\DB;

/**
 * The rules of a reply to one of the person's own DIRECT MESSAGES (docs/mcp.md, "Changes"), the twin of ReplyDrafts for the
 * chats of the kind `agent`: what Claude may write for them, and what the reply box shows and sends. It reads, and sends only
 * through the shared MessagePoster inside the transaction PendingActions holds; it never marks a thread read or reaches a
 * contact detail.
 *
 *  - The chat has to be the person's own: they started it, or it was sent to them (the chat's type_id is the recipient's USER),
 *    and not one they trashed or deleted. One answer for every chat that is not: it is not there, it is someone else's, it is
 *    not a direct message. An admin is no exception: the admins are not in other people's direct messages.
 *  - It has to be open for a reply: the website's own Send turns a closed or rejected conversation away (MessagePoster::refusal),
 *    and so does this, and a person blocked from the other side cannot send either.
 *  - The words are the same as for an inquiry reply (ReplyDrafts::clean): plain text of 1 to 1,000 characters, a link only to
 *    filipinohomes.com over https. The day's limit counts both kinds of reply together.
 */
final class MessageReplies
{
    /** What is said for every chat that is not the person's to reply to: it is not there, or it is not theirs. */
    public const NOT_THERE = 'There is no message with that chat_id.';

    public function __construct(private readonly ReplyDrafts $drafts) {}

    /** Whether the chat is a direct message (of anyone's): which of the two kinds of reply a chat_id belongs to. */
    public function isDirect(int $chatId): bool
    {
        return DB::table('chats')->where('id', $chatId)->where('type', 'agent')->whereNull('deleted_at')->exists();
    }

    /**
     * The words as they will be kept, once the chat and the words have passed.
     *
     * @return array{chat_id: int, text: string, with: string|null}
     *
     * @throws Refusal when it cannot be saved
     */
    public function ready(User $person, int $chatId, string $text): array
    {
        $chat = $this->chatOf($person, $chatId) ?? throw new Refusal(self::NOT_THERE);
        $this->mustBeOpen($chat);

        return ['chat_id' => $chatId, 'text' => $this->drafts->clean($text), 'with' => $chat->with];
    }

    /**
     * Saves the draft: the rules above, then the day's limit counted again under a lock on the person's row, and the draft kept by
     * PendingActions.
     *
     * @return array{action: McpPendingAction, with: string|null, characters: int, text: string}
     *
     * @throws Refusal when it cannot be saved
     */
    public function keep(McpActor $actor, int $chatId, string $text): array
    {
        $reply = $this->ready($actor->user, $chatId, $text);

        $action = DB::transaction(function () use ($actor, $reply): McpPendingAction {
            User::query()->whereKey($actor->user->id)->lockForUpdate()->first(['id']);
            $this->drafts->withinLimit($actor->user);

            return app(PendingActions::class)->propose($actor->user, $actor->role, MessageReplyAction::key(), ['chat_id' => $reply['chat_id'], 'text' => $reply['text']], 'chat', $reply['chat_id'], $actor->key, $actor->connection);
        });

        return ['action' => $action, 'with' => $reply['with'], 'characters' => mb_strlen($reply['text']), 'text' => $reply['text']];
    }

    /**
     * The chat as this person's inbox has it, or null: a direct message they started or were sent, its newest conversation that
     * is not deleted, and not deleted from their own inbox. A plain select with its columns named: it takes no message, no contact
     * detail and writes nothing, so asking does not mark a thread read.
     *
     * @return object{status: string, conversation_id: int, other_user_id: int, with: string|null}|null
     */
    public function chatOf(User $person, int $chatId): ?object
    {
        $found = DB::table('chats as ch')
            ->join('conversations as c', 'c.chat_id', '=', 'ch.id')
            ->where('ch.id', $chatId)->where('ch.type', 'agent')
            ->whereNull('ch.deleted_at')->whereNull('c.deleted_at')
            ->where(fn ($mine) => $mine->where('ch.user_id', $person->id)->orWhere('ch.type_id', $person->id))
            ->whereColumn('ch.user_id', '!=', 'ch.type_id')
            ->orderByDesc('c.id')
            ->first(['c.id as conversation_id', 'c.status', 'ch.user_id as starter_user_id', 'ch.type_id as recipient_user_id']);

        if ($found === null
            || DB::table('conversation_users')->where('conversation_id', $found->conversation_id)->where('user_id', $person->id)
                ->where(fn ($deleted) => $deleted->whereNotNull('removed_at')->orWhereNotNull('purged_at'))->exists()) {
            return null;
        }

        $other = (int) $found->starter_user_id === (int) $person->id ? (int) $found->recipient_user_id : (int) $found->starter_user_id;

        return (object) [
            'status' => (string) $found->status,
            'conversation_id' => (int) $found->conversation_id,
            'other_user_id' => $other,
            'with' => $this->firstName($other),
        ];
    }

    /**
     * What the box in the chat shows for a reply to a direct message: the last messages of the thread (who wrote, when, the words
     * as plain text), the other person's first name, and the version a press of Send has to carry. The same shape as
     * ReplyDrafts::box(): "client" is the other person and "agent" is the person themselves, and `listing` is null. Reading marks
     * nothing read and writes nothing. `fits` is false when the words hold something a phone number or an email address would look
     * like (see ReplyDrafts::box()).
     *
     * @return array{listing: null, kind: string, client: string|null, messages: list<array{from: string, at: string|null, text: string|null}>, version: string, fits: bool}
     *
     * @throws Refusal when the chat is not the person's
     */
    public function box(User $person, int $chatId, string $words): array
    {
        $chat = $this->chatOf($person, $chatId) ?? throw new Refusal(self::NOT_THERE);

        $latest = DB::table('messages')->where('conversation_id', $chat->conversation_id)->whereIn('status', ['active', 'updated'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(ReplyDrafts::BOX_MESSAGES)->get(['user_id', 'body', 'created_at'])->all();

        $messages = array_map(fn (object $message): array => [
            'from' => (int) $message->user_id === (int) $person->id ? 'agent' : 'client',
            'at' => InquiryFacts::manila((string) $message->created_at),
            'text' => ClientText::fence($message->body === null ? null : (string) $message->body, 1000)['text'] ?? null,
        ], array_reverse($latest));

        return [
            'listing' => null,
            'kind' => 'message',
            'client' => $chat->with,
            'messages' => $messages,
            'version' => $this->drafts->threadVersion($chat->conversation_id),
            'fits' => McpOutput::clean($words) === $words,
        ];
    }

    /**
     * Sends the reply into the chat as the person, through the same code as the website's Send (MessagePoster), and says what was
     * sent. The words are the ones the box showed, checked again like any reply. It is inside the transaction PendingActions holds,
     * so a message that is undone notifies nobody.
     *
     * @return array{message_id: int, text: string}
     *
     * @throws Refusal when the chat is not the person's or is not open, the words are not allowed, or the person is blocked here
     */
    public function sendReply(User $person, int $chatId, string $words): array
    {
        $chat = $this->chatOf($person, $chatId) ?? throw new Refusal(self::NOT_THERE);
        $clean = $this->drafts->clean($words);

        $conversation = Conversation::query()->with('chat')->findOrFail($chat->conversation_id);
        $poster = app(MessagePoster::class);

        if (($refusal = $poster->refusal($conversation, $person)) !== null) {
            throw new Refusal($refusal);
        }

        $message = $poster->post($conversation, $person, $clean, 'text', [], null, afterCommit: true);

        return ['message_id' => (int) $message->id, 'text' => $clean];
    }

    /** @throws Refusal when no reply can be sent in the chat: it is closed or rejected (the website's own Send says the same) */
    public function mustBeOpen(object $chat): void
    {
        if (in_array($chat->status, ['rejected', 'closed'], true)) {
            throw new Refusal('That conversation is '.$chat->status.', so a reply cannot be sent in it.');
        }
    }

    /** The other person's first name, as the reply box greets them (a client's boxed like the rest of what they wrote); null when there is none. */
    private function firstName(int $userId): ?string
    {
        $row = DB::table('users as u')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->leftJoin('agents as a', fn ($join) => $join->on('a.user_id', '=', 'u.id')->whereNull('a.deleted_at'))
            ->where('u.id', $userId)
            ->first(['u.name as account_name', 'r.name as role', 'a.first_name', 'a.last_name']);

        if ($row === null) {
            return null;
        }

        $name = $row->role === 'client'
            ? (ClientText::fence(InquiryFacts::name(null, null, $row->account_name), 80)['text'] ?? null)
            : InquiryFacts::name($row->first_name, $row->last_name, $row->account_name);

        return $name === null || $name === '' ? null : (string) (preg_split('/\s+/u', trim($name))[0] ?? null);
    }
}
