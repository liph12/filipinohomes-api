<?php

namespace App\Mcp\Tools\TeamLeader;

use App\Mcp\Policies\McpPolicy;
use App\Mcp\Policies\TeamLeaderPolicy;
use App\Mcp\Tools\Kinds\ListingsTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('team_listings')]
#[Title('My team: listings that need attention')]
#[Description('The listings of the agents in a team you lead (team_id when you lead more than one, agent_id for one member), those that need attention first: flagged by an auditor, waiting to be audited again, an Authority to Sell ending within 30 days or expired, or an inquiry nobody has answered (needs: attention, flagged, sent_back, not_audited, ats_expiring, unanswered_inquiries or all), narrowed by status, visibility, category or a part of the title or code, a page at a time. Each row names its agent and has the code, name, price, category, type, status, visibility, whether the website lists it, audit status, Authority to Sell state with its days left, inquiries in the last 30 days and how many wait for a reply, why it needs attention, and links. The first page also counts, for each member, what needs attention. With listing_id, one listing in full: the audit notes (boxed as written by an auditor) and the Authority to Sell. Only your team\'s listings; no contact details, photos or files. Read-only.')]
final class TeamListings extends ListingsTool
{
    protected function policy(): McpPolicy
    {
        return new TeamLeaderPolicy;
    }
}
