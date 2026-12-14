<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Models\User;
use App\Services\AiActions\ReplyDrafts;
use App\Services\AiActions\ReplyPress;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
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
#[Description('Used by the reply box only: sends the reply shown there, drops it, or says who it is to (their name and picture) for the box to draw.')]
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
            'decision' => $schema->string()->enum(['send', 'drop', 'people'])->required()->description('send: send the reply. drop: do not send it. people: who the reply is to (their name and picture), for the box to draw.'),
            'text' => $schema->string()->max(ReplyDrafts::MAX_CHARS)->description('The reply as the person left it in the box (send only).'),
            'version' => $schema->string()->max(64)->description('The version of the thread the box showed (send only).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'draft' => ['required', 'string', 'size:32', 'regex:/^[A-Za-z0-9]{32}$/'],
            'decision' => ['required', 'in:send,drop,people'],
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
        $press = app(ReplyPress::class);
        $action = $press->draftOf($actor->user, (string) $input['draft']);

        if ($input['decision'] === 'drop') {
            return $press->drop($actor->user, $action);
        }

        // Who it is to, for the box to draw (their name and picture): this answer goes to the box, not to the AI.
        if ($input['decision'] === 'people') {
            return $press->people($actor->user, $action);
        }

        // A mistake in what the person changed (a link elsewhere, too long) is told to them in the box and the reply keeps waiting: it is
        // not a reason to lose it, which a refusal inside the sending would be.
        if (isset($input['text']) && trim((string) $input['text']) !== '') {
            app(ReplyDrafts::class)->clean((string) $input['text']);
        }

        return $press->send($actor->user, $action, (string) ($input['version'] ?? ''), $input['text'] ?? null, 'Read the latest messages, then press Send again.');
    }

    /**
     * Listed as a tool only the box calls (visibility "app"), with no box of its own: the box is my_reply_prepare's alone, one tool per
     * box like every other box Claude shows for this server. A box linked to a second, app-only tool was not drawn in the chat.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $tool = parent::toArray();
        $tool['_meta'] = array_merge((array) ($tool['_meta'] ?? []), ['ui' => ['visibility' => [Visibility::App->value]]]);

        return $tool;
    }
}
