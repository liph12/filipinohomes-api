<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\TodayTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_today')]
#[Title('My day')]
#[Description('YOUR morning brief: what is waiting for you today, each with a count, a line on what it means and a link to the page that handles it. New buyer and seller leads of the last 3 days (with how many buyers are hot or warm), listing inquiries assigned to you that nobody has replied to yet, your listings flagged, sent back for re-review or not audited yet, your Authority to Sell ending, expired or past its date, and the company events you made in the next 14 days. The numbers are the AI Report\'s and your own pages\'; how_counted says what each is and how old it can be. Counts only: no client names or contact details. Takes no arguments. Read-only.')]
final class MyToday extends TodayTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
