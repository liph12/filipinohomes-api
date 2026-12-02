<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\McpRole;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_actions')]
#[Title('Filipino Homes: what became of the changes I prepared')]
#[Description('Lists the changes and reply drafts prepared for this person on the Filipino Homes website (an event, a reply to an inquiry), each with whether it is still waiting, was made or sent, was cancelled, ran out or could not be made, and for a waiting one the link to open. With action_id, one change. Read-only: it never confirms anything, and a change is made only when its status is done.')]
final class MyActions extends ActionsTool
{
    protected function audience(): McpRole
    {
        return McpRole::Agent;
    }
}
