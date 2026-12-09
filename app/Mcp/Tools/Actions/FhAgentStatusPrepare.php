<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Models\Agent;
use App\Services\AiActions\AgentStatusReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Preparing one agent's status change for an admin to confirm (docs/mcp.md, "Changes"). It changes nothing: it checks
 * what the Agents page's dropdown would check, saves the change as a waiting one (ActionTool::prepare) and answers with
 * the link where the admin reads what will happen, from live data, and presses the button. The change itself is
 * AgentStatusAction's, which runs the dropdown's own service.
 *
 * The reading (the agent, the reasons it cannot be done, the counts) is AgentStatusReader's: queries do not belong under
 * app/Mcp. One agent per call, and a newer call for the same agent replaces the one before it.
 */
#[Name('fh_agent_status_prepare')]
#[Title('Filipino Homes: prepare an agent\'s status change (confirmed on the website)')]
#[Description('Prepares setting one agent\'s status (active, inactive, resigned, deactivated or terminated) for an admin to confirm on the Filipino Homes website. It only prepares: nothing changes until the admin opens the link, reads what will happen as the website shows it (the status before and after, how many public listings leave or come back, the inquiries still waiting for a reply) and presses the button there. Give agent_id (fh_agents or fh_find gives it) and the status. One agent per call; a newer call for the same agent replaces the earlier one. It is refused for an admin, for the admin\'s own profile, for a status the agent already has, and for deactivated when the agent was online within the last 45 days (the website says to use inactive then). Someone who has left Filipino Homes (resigned, terminated or removed) is not found here: bringing them back is done on the website. Returns the link to give the admin, what the page will show, and when it expires.')]
final class FhAgentStatusPrepare extends ActionTool
{
    protected function audience(): McpRole
    {
        return McpRole::Admin;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'agent_id' => $schema->integer()->min(1)->required()->description('The agent\'s id (fh_agents lists them; fh_find finds one by name).'),
            'status' => $schema->string()->enum(Agent::STATUSES)->required()->description('The status to set: '.implode(', ', Agent::STATUSES).'.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'agent_id' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', Rule::in(Agent::STATUSES)],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $reader = app(AgentStatusReader::class);
        $agentId = (int) $input['agent_id'];
        $status = (string) $input['status'];

        $facts = $reader->facts($agentId);
        // Someone who has left Filipino Homes is not found here, like an id that is not there.
        $refusal = $facts !== null && $reader->hasLeft($facts) ? 'That agent could not be found.' : $reader->refusal($facts, $status, $actor->user);

        // What the dropdown would refuse is refused here, before anything is saved.
        if ($facts === null || $refusal !== null) {
            throw new Refusal(($refusal ?? 'That agent could not be found.').' Nothing was prepared.');
        }

        // The answer is worked out first and the change saved last: a failure in the reading leaves nothing waiting.
        $impact = $reader->impact($facts);
        $action = $this->prepare($actor, 'agent_status', ['status' => $status], 'agent', $agentId);

        return $this->waiting($action, 'Set '.$facts->name.' to '.AgentStatusReader::label($status), [
            'agent' => ['id' => $facts->id(), 'name' => $facts->name, 'page' => $reader->link($facts)],
            'agent_status' => ['now' => $facts->status, 'after_confirm' => $status],
            'the_page_will_say' => $reader->consequences($facts, $status, $impact),
            'public_listings_now' => $impact['public_listings'],
            'inquiries_without_a_reply' => $impact['unanswered_inquiries'],
        ]);
    }
}
