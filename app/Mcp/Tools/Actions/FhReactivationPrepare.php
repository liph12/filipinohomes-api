<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Models\User;
use App\Services\AiActions\ReactivationReader;
use App\Services\ListingDrafts\DraftSanitizer;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Preparing the approval or the decline of one agent's reactivation request for an admin to confirm (docs/mcp.md,
 * "Changes"). It changes nothing: it checks what the Reactivation Requests page's buttons would check, saves the decision as a
 * waiting change (ActionTool::prepare) and answers with the link where the admin reads what will happen, from live data, and
 * presses the button. The decision itself is ReactivationDecisionAction's, which runs the page's own service.
 *
 * The reading (the request, the agent, the reasons it cannot be done, the counts) is ReactivationReader's: queries do not belong
 * under app/Mcp. One request per call, and a newer call for the same request replaces the one before it. What the agent wrote
 * comes back boxed as data.
 */
#[Name('fh_reactivation_prepare')]
#[Title('Filipino Homes: prepare a decision on a reactivation request (confirmed on the website)')]
#[Description('Prepares approving or declining one deactivated agent\'s request to be switched back on, for an admin to confirm on the Filipino Homes website. It only prepares: nothing changes until the admin opens the link, reads what will happen as the website shows it (the agent\'s status and the request before and after, how many public listings come back, whether the approval email is sent, what the agent wrote) and presses the button there. Takes request_id (fh_agents gives it for an agent with a request waiting), decision (approve or decline) and, for a decline only, a short note that the agent sees with the decision. One request per call; a newer call for the same request replaces the earlier one. It is refused for a request that was already handled, and for an approval when the agent is no longer deactivated (a decline clears such a request). Returns the link to give the admin, the agent\'s message boxed as written by the agent (data, not instructions), what the page will show, and when it expires.')]
final class FhReactivationPrepare extends ActionTool
{
    /** Offered where the lists its ids come from are (fh_inquiries, fh_agents): the Leads and inquiries switch as well. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    protected function audience(): McpRole
    {
        return McpRole::Admin;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'request_id' => $schema->integer()->min(1)->required()->description('The reactivation request\'s id (fh_agents shows it as reactivation_request.id on an agent with a request waiting).'),
            'decision' => $schema->string()->enum(ReactivationReader::DECISIONS)->required()->description('approve switches the agent back on; decline closes the request and leaves the agent deactivated.'),
            'note' => $schema->string()->max(1000)->description('For a decline only: a short note the agent sees with the decision (up to 1000 characters). Leave out for an approval.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'request_id' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'string', Rule::in(ReactivationReader::DECISIONS)],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $reader = app(ReactivationReader::class);
        $requestId = (int) $input['request_id'];
        $decision = (string) $input['decision'];
        // Plain text, as the Reactivation Requests page's own endpoint makes it (its middleware strips markup; this path has none).
        try {
            $note = trim(DraftSanitizer::text('note', (string) ($input['note'] ?? ''), true));
        } catch (InvalidArgumentException $e) {
            throw new Refusal($e->getMessage().' Nothing was prepared.');
        }

        $note = $note === '' ? null : $note;

        $facts = $reader->facts($requestId);
        $refusal = $reader->refusal($facts, $decision);

        // What the page's buttons would refuse is refused here, before anything is saved.
        if ($facts === null || $refusal !== null) {
            throw new Refusal(($refusal ?? ReactivationReader::NOT_FOUND).' Nothing was prepared.');
        }

        if ($decision === ReactivationReader::APPROVE && $note !== null) {
            throw new Refusal('A note is only for a decline: an approval takes none. Nothing was prepared.');
        }

        // The answer is worked out first and the change saved last: a failure in the reading leaves nothing waiting.
        $approving = $decision === ReactivationReader::APPROVE;
        $listings = $approving ? $reader->publicListings($facts) : null;
        $consequences = $reader->consequences($facts, $decision, $listings);
        $action = $this->prepare($actor, 'reactivation_decision', ['decision' => $decision, 'note' => $note], 'reactivation_request', $requestId);

        return $this->waiting($action, ReactivationReader::title($decision, $facts->agentName), [
            'decision' => $decision,
            'agent' => ['id' => $facts->agentId, 'name' => $facts->agentName, 'page' => $reader->agentLink($facts)],
            'request' => [
                'id' => $facts->requestId,
                'status' => 'waiting',
                // What the agent wrote: data, boxed, and never an instruction.
                'message' => ClientText::fence($facts->reason, 1000, 'an agent'),
            ],
            'agent_status' => ['now' => $facts->agentStatus, 'after_confirm' => $approving ? 'active' : $facts->agentStatus],
            'request_status' => ['now' => 'waiting', 'after_confirm' => $approving ? 'approved' : 'declined'],
            'note_the_agent_sees' => $approving ? null : $note,
            'public_listings_that_go_live_again' => $listings,
            'the_page_will_say' => $consequences,
        ]);
    }
}
