<?php

namespace App\Mcp\Prompts\Admin;

use App\Mcp\Prompts\McpPrompt;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\Admin\FhAgents;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompts\Argument;

/** Who has gone quiet and who is asking to be reactivated, without changing anyone's status. Offered with Leads and inquiries. */
#[Name('quiet_agents_review')]
#[Title('Quiet agents review')]
#[Description('Agents who have gone quiet, who is near deactivation, and who is waiting to be reactivated.')]
final class QuietAgentsReview extends McpPrompt
{
    protected function requires(): array
    {
        return [FhAgents::class];
    }

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [new Argument('days', 'Quiet for at least this many days, 1 to 365 (default 30).', false)];
    }

    protected function compose(Request $request, User $user, McpRole $role): string
    {
        $days = $this->days($request, 30, 365);
        $line = User::DORMANT_DAYS;

        return <<<TEXT
            Review the agents who have gone quiet.

            Call fh_agents for the agents who have not been online for at least {$days} days, the quietest first, and again for the agents with a reactivation request waiting. Group them by status. Name anyone who is close to the {$line}-day line at which an agent is deactivated, and list who is waiting to be reactivated and for how long. Give each agent's link.

            Suggest who to contact and in what order, but do not change anyone's status or prepare any change unless I ask you to.
            TEXT;
    }
}
