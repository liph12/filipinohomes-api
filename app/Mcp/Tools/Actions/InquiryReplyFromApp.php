<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Apps\InquiryReplyApp;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\Kinds\InquiryReplyAction;
use App\Services\AiActions\Kinds\MessageReplyAction;
use App\Services\AiActions\MessageReplies;
use App\Services\AiActions\PendingActions;
use App\Services\AiActions\ReplyDrafts;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Ui\Enums\Visibility;

/**
 * What the Send and Don't send buttons of the reply box (InquiryReplyApp) call, for a reply to an inquiry or to a direct message. Visibility "app": the model is not offered it,
 * so Claude cannot send a reply; only the agent's press on the box's button makes the call. It is not the whole of the safety, and
 * does not need to be: the server holds the line itself. PendingActions::finishInChat() checks the person, their role and the
 * switches again, sends nothing into a thread that moved since the box was drawn (the box is shown the new messages and the
 * agent presses again), and does it once however often the button is pressed.
 */
#[Name('inquiry_reply_from_app')]
#[Title('Filipino Homes: send or drop the reply shown in the box')]
#[Description('Used by the reply box only: sends the reply shown there into the inquiry, or drops it.')]
#[RendersApp(InquiryReplyApp::class, visibility: [Visibility::App])]
final class InquiryReplyFromApp extends ActionTool
{
    protected function audience(): McpRole
    {
        return McpRole::Agent;
    }

    /** Every role has messages of its own to reply to; it is open while the same three switches as the tool that shows the box are. */
    protected function open(User $user, McpRole $role): bool
    {
        return CapabilitySwitch::allows(Capability::Actions, $role)
            && CapabilitySwitch::allows(Capability::Records, $role)
            && CapabilitySwitch::allows(Capability::Replies, $role);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'draft' => $schema->string()->min(32)->max(32)->required()->description('The reply, as the box was given it.'),
            'decision' => $schema->string()->enum(['send', 'drop'])->required()->description('send: send the reply. drop: do not send it.'),
            'text' => $schema->string()->max(ReplyDrafts::MAX_CHARS)->description('The reply as the person left it in the box (send only).'),
            'version' => $schema->string()->max(64)->description('The version of the thread the box showed (send only).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'draft' => ['required', 'string', 'size:32', 'regex:/^[A-Za-z0-9]{32}$/'],
            'decision' => ['required', 'in:send,drop'],
            'text' => ['nullable', 'string', 'max:'.ReplyDrafts::MAX_CHARS],
            'version' => ['nullable', 'string', 'max:64', 'required_if:decision,send'],
        ];
    }

    /** The words and the version are not kept with the call: the record says which draft and what was decided. */
    protected function kept(array $arguments): array
    {
        return ['draft' => $arguments['draft'] ?? null, 'decision' => $arguments['decision'] ?? null, 'fields' => implode(',', array_keys($arguments))];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $actions = app(PendingActions::class);
        $action = $actions->find($actor->user, (string) $input['draft']);

        if ($action === null || ! in_array($action->kind, [InquiryReplyAction::key(), MessageReplyAction::key()], true)) {
            throw new Refusal('This reply is not there any more.');
        }

        if ($input['decision'] === 'drop') {
            return $actions->decline($actor->user, $action) ? ['state' => 'dropped'] : $this->over($action->fresh() ?? $action);
        }

        // A mistake in what the agent changed (a link elsewhere, too long) is told to them in the box and the reply keeps waiting: it is
        // not a reason to lose it, which a refusal inside the sending would be.
        if (isset($input['text']) && trim((string) $input['text']) !== '') {
            app(ReplyDrafts::class)->clean((string) $input['text']);
        }

        $out = $actions->finishInChat($actor->user, (string) $input['draft'], (string) ($input['version'] ?? ''), ['text' => $input['text'] ?? null]);

        return match ($out['state']) {
            PendingActions::DONE => ['state' => 'sent', 'sent_at' => Carbon::now('Asia/Manila')->format('g:i A')],
            PendingActions::CHANGED => $this->changed($actor, $action),
            PendingActions::OVER => $this->over($out['action'] ?? $action),
            PendingActions::BUSY => ['state' => 'busy', 'message' => 'It is being sent. Wait a moment.'],
            default => throw new Refusal($out['message'] ?? 'This reply could not be sent.'),
        };
    }

    /** The thread moved since the box was drawn: the box is shown it as it is now, and the agent presses Send again. */
    private function changed(McpActor $actor, McpPendingAction $action): array
    {
        $chat = (int) ($action->payload['chat_id'] ?? 0);
        $words = (string) ($action->payload['text'] ?? '');
        $box = $action->kind === MessageReplyAction::key()
            ? app(MessageReplies::class)->box($actor->user, $chat, $words)
            : app(ReplyDrafts::class)->box($actor->user, $chat, $words);

        return [
            'state' => 'changed',
            'message' => 'The conversation has changed since the reply was written. Read the latest messages, then press Send again.',
            'messages' => $box['messages'],
            'version' => $box['version'],
        ];
    }

    /** It is not waiting any more: said as what happened to it. */
    private function over(McpPendingAction $action): array
    {
        return ['state' => 'over', 'message' => match ($action->status) {
            McpPendingAction::DONE => 'This reply was already sent.',
            McpPendingAction::SUPERSEDED => 'A newer reply was prepared for this inquiry, so this one was dropped.',
            McpPendingAction::DECLINED => 'This reply was dropped.',
            McpPendingAction::EXPIRED => 'This reply expired. Ask Claude to prepare it again.',
            default => 'This reply cannot be sent any more.',
        }];
    }
}
