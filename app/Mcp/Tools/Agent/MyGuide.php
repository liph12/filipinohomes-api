<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\Kinds\GuideTool;
use App\Models\User;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_guide')]
#[Title('My numbers: what can I ask?')]
#[Description('Everything an agent can ask about their own work on Filipino Homes, by topic, with what each covers and example questions. Call it whenever someone asks what they can ask, what data there is, or what you can do with Filipino Homes, and show all of it. With a topic, it answers how the agent side of the website works instead, as reference text: the menu and where each page is, creating and managing listings (status, visibility, audit, Authority to Sell), inquiries, leads and how a buyer is graded, the agent\'s own Buyers & Sellers Link, events, the tools of the menu, the numbers, Claude, and the tools of this connection, each with its pages and their links. Fixed text written from the website\'s own code, not live data (the links topic says whether the agent has a link yet and gives its addresses). Read-only.')]
final class MyGuide extends GuideTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }

    /** A team leader is an agent too, but has team_guide, which already covers their own numbers: one guide each. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && $role !== McpRole::TeamLeader;
    }
}
