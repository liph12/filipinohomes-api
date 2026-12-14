<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpRole;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\FinishedInChat;
use App\Services\AiActions\MessageReplies;
use App\Services\AiActions\Preview;
use App\Services\AiActions\ProvidesDraft;
use App\Services\AiActions\ReplyDrafts;
use App\Services\McpCapabilities\CapabilitySwitch;
use LogicException;

/**
 * A reply Claude wrote for one of the person's own direct messages (docs/mcp.md, "Changes"), kept for the person to read, edit and
 * send: the twin of InquiryReplyAction for the chats of the kind `agent`, for an admin, a team leader or an agent alike. Two ways,
 * and only the person's own press sends:
 *
 *  - On the website: they open the draft's link, the message opens on their Messages page with the words in the composer, and they
 *    press the website's own Send; then the page tells the API it was used, which only marks the row done.
 *  - From the box in the chat (FinishedInChat, behind its own switch): they press Send in the box, which calls finishInChat()
 *    through PendingActions.
 *
 * The payload is the chat and the words, and the row is about that chat, so a newer draft for the same message replaces the one
 * before it. Its title says nothing of who it is with: never the other person's name or any way to reach them.
 */
final class MessageReplyAction implements ActionKind, FinishedInChat, ProvidesDraft
{
    public function __construct(private readonly MessageReplies $replies, private readonly ReplyDrafts $drafts) {}

    public static function key(): string
    {
        return 'message_reply';
    }

    /** No confirm page: the person sends it from their own Messages page, or from the box in the chat. */
    public function confirmable(): bool
    {
        return false;
    }

    public function title(McpPendingAction $action): string
    {
        return 'Reply to a direct message';
    }

    /** The page that opens the message with the draft in the composer. */
    public function openPath(McpPendingAction $action): string
    {
        return '/connect/reply?draft='.$action->public_id;
    }

    /** Not shown by any page (a draft has no confirm page): the least a Preview holds. */
    public function preview(McpPendingAction $action, User $person): Preview
    {
        $title = $this->title($action);

        return new Preview($title, ['type' => 'chat', 'label' => $title, 'link' => null], [], [], 'Open the message');
    }

    public function fingerprint(McpPendingAction $action): string
    {
        return hash('sha256', 'message_reply|'.$this->chatId($action).'|'.hash('sha256', (string) ($action->payload['text'] ?? '')));
    }

    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return false;
    }

    /**
     * What the page that opens the message needs: the words, the chat, and where in the portal to open it (the person's own: the
     * admin's, or the agent's, which a team leader uses too). Null when it cannot be opened now: it is no longer the person's, or they
     * no longer have the role or the "Changes" switch, so the words are not handed out.
     */
    public function draft(McpPendingAction $action, User $person): ?array
    {
        $role = McpRole::of($person);

        if ($role === null || ! CapabilitySwitch::allows(Capability::Actions, $role)) {
            return null;
        }

        $chat = $this->chatId($action);

        if ($this->replies->chatOf($person, $chat) === null) {
            return null;
        }

        return [
            'chat_id' => $chat,
            'text' => (string) ($action->payload['text'] ?? ''),
            'open_path' => ($role === McpRole::Admin ? '/admin' : '/agent').'/listing-inquiries?tab=messages&chat='.$chat.'&reply='.$action->public_id,
            'listing' => null,
        ];
    }

    public function mayFinishInChat(McpPendingAction $action, User $person): bool
    {
        $role = McpRole::of($person);

        if ($role === null
            || ! CapabilitySwitch::allows(Capability::Actions, $role)
            || ! CapabilitySwitch::allows(Capability::Records, $role)
            || ! CapabilitySwitch::allows(Capability::Replies, $role)) {
            return false;
        }

        $chat = $this->replies->chatOf($person, $this->chatId($action));

        return $chat !== null && ! in_array($chat->status, ['rejected', 'closed'], true);
    }

    public function chatVersion(McpPendingAction $action, User $person): ?string
    {
        $chat = $this->replies->chatOf($person, $this->chatId($action));

        return $chat === null || in_array($chat->status, ['rejected', 'closed'], true) ? null : $this->drafts->threadVersion($chat->conversation_id);
    }

    /**
     * Sends the words the box showed (as the person left them) into the chat, as the person. What is kept of it is which message it
     * is and whether the person changed Claude's words: never the words themselves (the message is in the thread).
     */
    public function finishInChat(McpPendingAction $action, User $person, array $with): array
    {
        $prepared = (string) ($action->payload['text'] ?? '');
        $words = isset($with['text']) && is_string($with['text']) && trim($with['text']) !== '' ? $with['text'] : $prepared;
        $sent = $this->replies->sendReply($person, $this->chatId($action), $words);

        return [
            'message' => 'The reply was sent.',
            'message_id' => $sent['message_id'],
            'edited' => $sent['text'] !== $prepared,
            'characters' => mb_strlen($sent['text']),
        ];
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        throw new LogicException('A reply to a direct message is sent by the person from their Messages page or the box, never confirmed here.');
    }

    private function chatId(McpPendingAction $action): int
    {
        return (int) ($action->payload['chat_id'] ?? 0);
    }
}
