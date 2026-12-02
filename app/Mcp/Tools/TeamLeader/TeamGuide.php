<?php

namespace App\Mcp\Tools\TeamLeader;

use App\Mcp\Policies\McpPolicy;
use App\Mcp\Policies\TeamLeaderPolicy;
use App\Mcp\Tools\Kinds\GuideTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('team_guide')]
#[Title('My team: what can I ask?')]
#[Description('Everything a team leader can ask about their team and its members (and their own numbers), by topic, with what each covers and example questions. Call it whenever someone asks what they can ask, what data there is, or what you can do with Filipino Homes, and show all of it. With a topic, it answers how the agent side of the website works instead, as reference text: the menu and where each page is, listings (status, visibility, audit, Authority to Sell), inquiries, leads and how a buyer is graded, the Buyers & Sellers Link, events, the tools of the menu, the numbers, Claude, the tools of this connection, and the Team pages (approving a member\'s inquiry, auditing, the team\'s numbers), each with its pages and their links. Fixed text written from the website\'s own code, not live data (the links topic says whether the team leader has a link yet and gives its addresses). Read-only.')]
final class TeamGuide extends GuideTool
{
    protected function policy(): McpPolicy
    {
        return new TeamLeaderPolicy;
    }
}
