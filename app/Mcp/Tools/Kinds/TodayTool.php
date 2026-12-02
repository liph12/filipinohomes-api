<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Asks;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpMyToday\DailyBrief;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use LogicException;

/**
 * The morning brief of the person who asks, in one call: what is waiting for them today, each thing with how many, what
 * it means and a link to the page where it is handled. An agent has their own (my_today); a team leader has their own
 * as an agent, and their team's (team_today): the same things for the people in a team they lead.
 *
 * The queries are DailyBrief's, and the numbers are the ones the agent's own pages and the AI Report show. This is the
 * tool around it: for its role, and only while the "Leads and inquiries" switch lets the role in. Whose brief it is is
 * the server's and not an argument's: an agent's is forced to their own agent id, and a team's is held to the teams the
 * person leads (TeamLeaderPolicy), the same way my_metric and team_metric are, so another team is refused and nothing in
 * the arguments can name another person.
 *
 * It names no client and gives no contact detail: leads, inquiries and the rest are counts, and a team's split names
 * members and their counts.
 */
abstract class TodayTool extends ReportTool
{
    /** Listed only while the switch allows it for the person's role. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    /** What a person may use depends on who they are, so a client that has not signed in is shown none of it. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** Whether the brief is a team's (a team leader's team_today) and not the caller's own. */
    private function forTeam(): bool
    {
        return $this->policy()->role() === McpRole::TeamLeader;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return $this->forTeam()
            ? ['team_id' => $schema->integer()->min(0)->description('The team, when you lead more than one (team_roster lists them). Leave it out for your only team. It has to be a team you lead.')]
            : [];
    }

    protected function rules(): array
    {
        return $this->forTeam() ? ['team_id' => ['nullable', 'integer', 'min:0']] : [];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // The policy decides whose: an agent's own agent id is forced, and a team leader's team is held to the ones they lead.
        $filters = Asks::filters(array_filter($input, fn (mixed $value): bool => $value !== null && $value !== ''), $this->policy(), $actor);
        $brief = app(DailyBrief::class);

        if ($this->forTeam()) {
            return $brief->forTeam((int) $filters['team_id']);
        }

        if (! isset($filters['agent_id'])) {
            // McpRole::of() only gives an agent the role with an agent row; this is the second lock.
            throw new LogicException('An agent without an agent row has no brief.');
        }

        return $brief->forAgent((int) $actor->user->id, (int) $filters['agent_id']);
    }
}
