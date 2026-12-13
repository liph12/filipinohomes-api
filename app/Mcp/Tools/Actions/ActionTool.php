<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\McpTool;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\PendingActions;
use App\Services\McpCapabilities\CapabilitySwitch;

/**
 * The base of the tools that PREPARE a change (docs/mcp.md, "Changes"): the one kind of tool, besides a prepared
 * listing, that is not read-only, and the reason it is allowed to be: it does not change anything. It saves what Claude
 * asks for as a waiting change (a row in mcp_pending_actions) and answers with the link to the page of the website where
 * the person reads what will happen, from the record as it is then, and presses one button. Only that button changes
 * anything, and it runs the website's own service as the person.
 *
 * What a tool built on this may do is held by tests/Feature/FhMcpTest and the manifest test: it names its kind, hands the
 * rest to PendingActions, and never writes. It is open only while the "Changes" switch lets the person have it, and
 * never to a person who signed in through another AI than Claude.
 */
abstract class ActionTool extends McpTool
{
    /** The role the tool is made for: an admin's tool is for admins; an agent's is for agents and team leaders. */
    abstract protected function audience(): McpRole;

    protected function open(User $user, McpRole $role): bool
    {
        return $role->covers($this->audience()) && CapabilitySwitch::allows(Capability::Actions, $role);
    }

    /** Not before sign-in: whether this is offered at all depends on who is asking. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /**
     * Not read-only (it saves a waiting change), not destructive (nothing existing is changed or removed by it), not
     * idempotent (each call prepares another) and not open-world (nothing leaves FH).
     *
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
    }

    /**
     * Which arguments were given, never what they said: what is written in a change (a name, a reply) does not belong in
     * the record of who asked what.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function kept(array $arguments): array
    {
        $fields = array_keys(array_filter($arguments, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []));
        sort($fields);

        return ['fields' => implode(',', $fields)];
    }

    /** A refusal can repeat what was sent: it is told to the caller and not kept. */
    protected function keptError(string $message): string
    {
        return 'refused, nothing prepared';
    }

    protected function mishap(): string
    {
        return 'Something went wrong on our side, and nothing was prepared. Try again; if it keeps happening, tell the FH team.';
    }

    /**
     * Saves a change for the person to confirm. Nothing is changed.
     *
     * @param  array<string, mixed>  $payload  what was asked for, validated
     */
    protected function prepare(McpActor $actor, string $kind, array $payload, ?string $recordType = null, ?int $recordId = null): McpPendingAction
    {
        return app(PendingActions::class)->propose($actor->user, $actor->role, $kind, $payload, $recordType, $recordId, $actor->key, $actor->connection);
    }

    /**
     * What a tool answers once a change is saved: where to send the person, and that nothing has happened yet.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function waiting(McpPendingAction $action, string $title, array $extra = []): array
    {
        return [
            'status' => 'waiting_for_the_person_to_confirm',
            'title' => $title,
            'open_this_link_to_confirm' => McpLinks::confirmAction($action->public_id),
            'expires_at' => $action->expires_at?->toIso8601String(),
            'note' => 'Nothing has changed yet. The person opens the link, reads what will happen as the website shows it, and presses the button there.',
        ] + $extra;
    }

    /** What a change says (a reply, a name) or hands out (an upload link) is not kept: only the size of the answer is. */
    protected function keepsAnswer(): bool
    {
        return false;
    }
}
