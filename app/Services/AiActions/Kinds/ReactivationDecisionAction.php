<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\Agent\ReactivationDecider;
use App\Services\Agent\ReactivationRefused;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionRefused;
use App\Services\AiActions\Preview;
use App\Services\AiActions\ReactivationReader;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Approving or declining one deactivated agent's request to be switched back on: the change an admin confirms on the website
 * after Claude prepared it (fh_reactivation_prepare). What is done is the Reactivation Requests page's own accept or decline,
 * through ReactivationDecider (the same checks, the same audit source, the same clock restart, the same email after the
 * commit); the confirm page shows what follows from it, read from live data.
 *
 * The record is the request (record_type "reactivation_request"), and the payload is the `decision` (approve or decline) and,
 * for a decline, the admin's `note` (what the agent sees with it). Who may confirm it: an admin, as the page's own routes.
 */
final class ReactivationDecisionAction implements ActionKind
{
    public function __construct(
        private readonly ReactivationReader $reader,
        private readonly ReactivationDecider $decider,
    ) {}

    public static function key(): string
    {
        return 'reactivation_decision';
    }

    public function confirmable(): bool
    {
        return true;
    }

    public function title(McpPendingAction $action): string
    {
        $facts = $this->reader->facts((int) $action->record_id);

        if ($facts === null) {
            return ($this->decisionOf($action) === ReactivationReader::APPROVE ? 'Approve' : 'Decline').' reactivation request #'.$action->record_id;
        }

        return ReactivationReader::title($this->decisionOf($action), $facts->agentName);
    }

    public function openPath(McpPendingAction $action): string
    {
        return '/connect/action?id='.$action->public_id;
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        $decision = $this->decisionOf($action);
        $note = $this->noteOf($action);
        $facts = $this->reader->facts((int) $action->record_id);
        $blocked = $this->reader->refusal($facts, $decision);
        $label = ReactivationReader::confirmLabel($decision);

        if ($facts === null) {
            $title = ($decision === ReactivationReader::APPROVE ? 'Approve' : 'Decline').' reactivation request #'.$action->record_id;

            return new Preview($title, ['type' => 'reactivation request', 'label' => 'Request #'.$action->record_id, 'link' => null], [], [], $label, $blocked);
        }

        // What the agent wrote, in full: this is the admin's own page, and the reason is what the decision is made on.
        $reason = trim((string) preg_replace('/\s+/u', ' ', $facts->reason));
        $summary = ReactivationReader::title($decision, $facts->agentName).($reason === '' ? '' : '. They wrote: "'.$reason.'"');

        return new Preview(
            $summary,
            ['type' => 'reactivation request', 'label' => $facts->agentName, 'link' => $this->reader->agentLink($facts)],
            $this->reader->changes($facts, $decision, $note),
            $blocked === null ? $this->reader->consequences($facts, $decision) : [],
            $label,
            $blocked,
        );
    }

    /**
     * What decides the outcome: the request's status, the agent's status and whether they are in the deleted view. Not the
     * listing count the page shows: it moves all day, and a page that says "changed" for nothing is a page nobody reads.
     */
    public function fingerprint(McpPendingAction $action): string
    {
        $facts = $this->reader->facts((int) $action->record_id);

        return hash('sha256', implode('|', [
            'reactivation_decision',
            (int) $action->record_id,
            $facts?->requestStatus ?? 'missing',
            $facts?->agentStatus ?? 'no-agent',
            $facts?->removed ? 'removed' : 'listed',
        ]));
    }

    /** An admin may, as the page's own routes (the admin role). A request that is gone is the page's to say, not a right the person lacks. */
    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return McpRole::of($person) === McpRole::Admin;
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        if (McpRole::of($person) !== McpRole::Admin) {
            throw new ActionRefused('Only an admin can decide a reactivation request.');
        }

        $decision = $this->decisionOf($action);

        if (! in_array($decision, ReactivationReader::DECISIONS, true)) {
            throw new ActionRefused('That change is not valid any more.');
        }

        $requestId = (int) $action->record_id;
        $name = $this->reader->facts($requestId)?->agentName ?? 'The agent';

        // The service checks it all again under a lock, and refuses in the words the page's own buttons use.
        try {
            $approved = $decision === ReactivationReader::APPROVE ? $this->decider->approve($requestId, $person) : null;

            if ($approved === null) {
                $this->decider->decline($requestId, $person, $this->noteOf($action));
            }
        } catch (ReactivationRefused $e) {
            throw new ActionRefused($e->getMessage());
        } catch (ModelNotFoundException) {
            throw new ActionRefused(ReactivationReader::NOT_FOUND);
        }

        if ($approved !== null) {
            return [
                'message' => $name.' is active again, and the request is approved.',
                'link' => McpLinks::agentPage(McpRole::Admin, (int) $approved['agent']->id),
                'link_label' => 'Open the agent',
            ];
        }

        return [
            'message' => 'The request from '.$name.' is declined.',
            'link' => McpLinks::adminReactivationRequests(),
            'link_label' => 'Open the requests',
        ];
    }

    private function decisionOf(McpPendingAction $action): string
    {
        return (string) (($action->payload ?? [])['decision'] ?? '');
    }

    private function noteOf(McpPendingAction $action): ?string
    {
        $note = ($action->payload ?? [])['note'] ?? null;

        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }
}
