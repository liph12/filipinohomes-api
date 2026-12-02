<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpRole;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('fh_actions')]
#[Title('Filipino Homes: what became of the changes I prepared')]
#[Description('Lists the changes prepared for this admin to confirm on the Filipino Homes website (an agent\'s status, an event), each with whether it is still waiting, was made, was cancelled, ran out or could not be made, and for a waiting one the link to confirm it. With action_id, one change. Read-only: it never confirms anything, and a change is made only when its status is done.')]
final class FhActions extends ActionsTool
{
    protected function audience(): McpRole
    {
        return McpRole::Admin;
    }
}
