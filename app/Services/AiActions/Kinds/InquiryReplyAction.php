<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpRole;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\FinishedInChat;
use App\Services\AiActions\Preview;
use App\Services\AiActions\ProvidesDraft;
use App\Services\AiActions\ReplyDrafts;
use App\Services\McpCapabilities\CapabilitySwitch;
use LogicException;

/**
 * A reply Claude wrote for an inquiry (docs/mcp.md, "Changes"), kept for the agent to read, edit and send. Two ways, and
 * only the agent's own press sends:
 *
 *  - On the website: the agent opens the draft's link, the inquiry opens with the words in the message box, and they press
 *    the website's own Send; then the page tells the API it was used, which only marks the row done.
 *  - From the box in the chat (FinishedInChat, behind its own switch): the box shows the last messages and the words, the agent
 *    may edit them and presses Send in the box, which calls this kind's finishInChat() through PendingActions.
 *
 * The payload is the chat and the words, and the row is about that chat, so a newer draft for the same inquiry replaces the one
 * before it. Claude itself can send nothing: the call that sends is the box's alone.
 *
 * Its title is the listing's, never the client's name or any way to reach them.
 */
final class InquiryReplyAction implements ActionKind, FinishedInChat, ProvidesDraft
{
    public function __construct(private readonly ReplyDrafts $drafts) {}

    public static function key(): string
    {
        return 'inquiry_reply';
    }

    /** No confirm page: the agent sends it from the inquiry's own message box. */
    public function confirmable(): bool
    {
        return false;
    }

    public function title(McpPendingAction $action): string
    {
        return 'Reply draft for '.($this->drafts->listingTitle($this->chatId($action)) ?? 'an inquiry');
    }

    /** The page that opens the inquiry with the draft in the message box. */
    public function openPath(McpPendingAction $action): string
    {
        return '/connect/reply?draft='.$action->public_id;
    }

    /** Not shown by any page (a draft has no confirm page): the least a Preview holds. */
    public function preview(McpPendingAction $action, User $person): Preview
    {
        $title = $this->title($action);

        return new Preview($title, ['type' => 'chat', 'label' => $title, 'link' => null], [], [], 'Open the inquiry');
    }

    public function fingerprint(McpPendingAction $action): string
    {
        return hash('sha256', 'inquiry_reply|'.$this->chatId($action).'|'.hash('sha256', (string) ($action->payload['text'] ?? '')));
    }

    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return false;
    }

    /**
     * What the page that opens the inquiry needs: the words, the inquiry, and where in the portal to open it (the
     * agent's, which a team leader uses too). Null when it cannot be opened now: the person can no longer see that
     * inquiry as the listing's agent, no longer has the role or the "Changes" switch, so the words are not handed out.
     */
    public function draft(McpPendingAction $action, User $person): ?array
    {
        $role = McpRole::of($person);

        if ($role === null || ! $role->covers(McpRole::Agent) || ! CapabilitySwitch::allows(Capability::Actions, $role)) {
            return null;
        }

        $chat = $this->chatId($action);
        $inquiry = $this->drafts->inquiryOf($person, $chat);

        // Not theirs, or taken away by the 24-hour lock: nothing is handed out.
        if ($inquiry === null || $inquiry->expired) {
            return null;
        }

        return [
            'chat_id' => $chat,
            'text' => (string) ($action->payload['text'] ?? ''),
            'open_path' => '/agent/listing-inquiries?chat='.$chat.'&reply='.$action->public_id,
            'listing' => $inquiry->listing,
        ];
    }

    public function mayFinishInChat(McpPendingAction $action, User $person): bool
    {
        $role = McpRole::of($person);

        if ($role === null || ! $role->covers(McpRole::Agent)
            || ! CapabilitySwitch::allows(Capability::Actions, $role)
            || ! CapabilitySwitch::allows(Capability::Records, $role)
            || ! CapabilitySwitch::allows(Capability::Replies, $role)) {
            return false;
        }

        $inquiry = $this->drafts->inquiryOf($person, $this->chatId($action));

        return $inquiry !== null && ! $inquiry->expired && $inquiry->status === 'accepted';
    }

    public function chatVersion(McpPendingAction $action, User $person): ?string
    {
        $inquiry = $this->drafts->inquiryOf($person, $this->chatId($action));

        return $inquiry === null || $inquiry->expired || $inquiry->status !== 'accepted' ? null : $this->drafts->threadVersion($inquiry->conversation_id);
    }

    /**
     * Sends the words the box showed (as the agent left them) into the inquiry, as the agent. What is kept of it is which message it
     * is and whether the agent changed Claude's words: never the words themselves (the message is in the thread).
     */
    public function finishInChat(McpPendingAction $action, User $person, array $with): array
    {
        $prepared = (string) ($action->payload['text'] ?? '');
        $words = isset($with['text']) && is_string($with['text']) && trim($with['text']) !== '' ? $with['text'] : $prepared;
        $sent = $this->drafts->sendReply($person, $this->chatId($action), $words);

        return [
            'message' => 'The reply was sent to the client.',
            'message_id' => $sent['message_id'],
            'edited' => $sent['text'] !== $prepared,
            'characters' => mb_strlen($sent['text']),
        ];
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        throw new LogicException('A reply draft is sent by the agent from the inquiry, never confirmed here.');
    }

    private function chatId(McpPendingAction $action): int
    {
        return (int) ($action->payload['chat_id'] ?? 0);
    }
}
