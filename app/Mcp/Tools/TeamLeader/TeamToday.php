<?php

namespace App\Mcp\Tools\TeamLeader;

use App\Mcp\Policies\McpPolicy;
use App\Mcp\Policies\TeamLeaderPolicy;
use App\Mcp\Tools\Kinds\TodayTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('team_today')]
#[Title('My team\'s day')]
#[Description('YOUR TEAM\'s morning brief: what is waiting across the team you lead, each with a count, a line on what it means and a link to the page that handles it. New buyer and seller leads of the last 3 days (with how many buyers are hot or warm), listing inquiries nobody has replied to yet, the team\'s listings flagged, sent back for re-review or not audited yet, their Authority to Sell ending, expired or past its date, company events the members made in the next 14 days, and how many members have not opened Filipino Homes in 30 days. Leads and replies are split by member (the most first). It counts the team you lead; name one with team_id only if you lead more than one. The numbers are the AI Report\'s and the pages\'; how_counted says what each is and how old it can be. Counts only: no client names or contact details. Read-only.')]
final class TeamToday extends TodayTool
{
    protected function policy(): McpPolicy
    {
        return new TeamLeaderPolicy;
    }
}
