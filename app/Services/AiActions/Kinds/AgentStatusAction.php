<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\McpRole;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\Agent\AgentStatusChanger;
use App\Services\Agent\AgentStatusRefused;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionRefused;
use App\Services\AiActions\AgentStatusReader;
use App\Services\AiActions\Preview;

/**
 * Setting one agent's status (active, inactive, resigned, deactivated, terminated): the change an admin confirms on the
 * website after Claude prepared it (fh_agent_status_prepare). What is done is the Agents page's own dropdown, through
 * AgentStatusChanger (the same dormancy rule, the same audit source, the same effects); the confirm page shows what
 * follows from it, counted from live data.
 *
 * The record is the agent (record_type "agent"), and the payload is only `status`. Who may confirm it: an admin, for an
 * agent who is not an admin and not their own profile.
 */
final class AgentStatusAction implements ActionKind
{
    public function __construct(
        private readonly AgentStatusReader $reader,
        private readonly AgentStatusChanger $changer,
    ) {}

    public static function key(): string
    {
        return 'agent_status';
    }

    public function confirmable(): bool
    {
        return true;
    }

    public function title(McpPendingAction $action): string
    {
        $status = $this->statusOf($action);
        $name = $this->reader->name((int) $action->record_id) ?? 'agent #'.$action->record_id;

        return 'Set '.$name.' to '.AgentStatusReader::label($status);
    }

    public function openPath(McpPendingAction $action): string
    {
        return '/connect/action?id='.$action->public_id;
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        $status = $this->statusOf($action);
        $label = AgentStatusReader::label($status);
        $facts = $this->reader->facts((int) $action->record_id);
        $blocked = $this->reader->refusal($facts, $status, $person);

        if ($facts === null) {
            return new Preview('Set agent #'.$action->record_id.' to '.$label, ['type' => 'agent', 'label' => 'Agent #'.$action->record_id, 'link' => null], [], [], 'Set to '.$label, $blocked);
        }

        return new Preview(
            'Set '.$facts->name.' to '.$label,
            ['type' => 'agent', 'label' => $facts->name, 'link' => $this->reader->link($facts)],
            [['label' => 'Status', 'before' => AgentStatusReader::label($facts->status), 'after' => $label]],
            $blocked === null ? $this->reader->consequences($facts, $status, $this->reader->impact($facts)) : [],
            'Set to '.$label,
            $blocked,
        );
    }

    /**
     * What decides the outcome: the agent, the status they have, whether they are in the deleted view, and (for
     * "deactivated") whether the dormancy rule lets it be set now. Not the counts the page shows (listings, inquiries):
     * they move all day, and a page that says "changed" for nothing is a page nobody reads.
     */
    public function fingerprint(McpPendingAction $action): string
    {
        $facts = $this->reader->facts((int) $action->record_id);
        $status = $this->statusOf($action);

        return hash('sha256', implode('|', [
            'agent_status',
            (int) $action->record_id,
            $facts?->status ?? 'missing',
            $facts?->removed ? 'removed' : 'listed',
            $status === 'deactivated' ? ($facts?->deactivationBlock === null ? 'dormant' : 'recent') : '-',
        ]));
    }

    /** An admin may; and not for an admin's agent row, nor their own. A missing agent is the page's to say, not a right the person lacks. */
    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        if (McpRole::of($person) !== McpRole::Admin) {
            return false;
        }

        $facts = $this->reader->facts((int) $action->record_id);

        return $facts === null || (! $facts->isAdmin && $facts->userId() !== (int) $person->id);
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        if (McpRole::of($person) !== McpRole::Admin) {
            throw new ActionRefused('Only an admin can set an agent\'s status.');
        }

        $status = $this->statusOf($action);

        // Read again under a lock: everything the page showed as blocked is checked once more, on the record as it is now.
        $facts = $this->reader->facts((int) $action->record_id, lock: true);
        $refusal = $this->reader->refusal($facts, $status, $person);

        if ($facts === null || $refusal !== null) {
            throw new ActionRefused($refusal ?? 'That agent could not be found.');
        }

        try {
            $this->changer->change($facts->agent, $status);
        } catch (AgentStatusRefused $e) {
            throw new ActionRefused($e->getMessage());
        }

        return [
            'message' => $facts->name.' is now '.AgentStatusReader::label($status).'.',
            'link' => $this->reader->link($facts),
            'link_label' => 'Open the agent',
        ];
    }

    private function statusOf(McpPendingAction $action): string
    {
        return (string) (($action->payload ?? [])['status'] ?? '');
    }
}
