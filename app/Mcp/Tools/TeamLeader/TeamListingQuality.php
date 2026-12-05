<?php

namespace App\Mcp\Tools\TeamLeader;

use App\Mcp\Policies\McpPolicy;
use App\Mcp\Policies\TeamLeaderPolicy;
use App\Mcp\Tools\Kinds\ListingQualityTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** Listing quality and SEO for the listings of a team a leader leads, by member. */
#[Name('team_listing_quality')]
#[Title('My team: listing quality')]
#[Description('What to fix on the live listings (public, active property, active agent) of the agents in a team you lead (team_id when you lead more than one, agent_id for one member): fewer than 5 photos, no main photo, a description under 120 characters, a missing or misplaced map pin, no city or barangay, no usable area for its type, a price outside what the website accepts, no amenities, an Authority to Sell missing, expired or ending within 30 days, not audited, flagged or sent back, a title outside 5 to 18 words, in capitals, with an exclamation mark, that does not name the place or start with its category phrase, that the agent uses on another listing or that is over the 44 characters of a search result, a description another listing also has, not indexable by search engines (and why), no video, a placeholder project name. The checks the website\'s Needs Improvement page also makes are counted as that page counts them (a flagged listing is left out), and the answer links to it: that is where an AI-suggested title or description is asked for. With no check or listing_id: how many of the team\'s listings fail each check, and for each member how many failed checks. With check: a page of the listings that fail it, each naming its agent, the worst first or the newest (sort). With listing_id: one listing in full, every check passed or failed with what to do. Only your team\'s listings; counts, ids, names and lengths only: no contact details, photos or addresses, and a description only as a length. Read-only.')]
final class TeamListingQuality extends ListingQualityTool
{
    protected function policy(): McpPolicy
    {
        return new TeamLeaderPolicy;
    }
}
