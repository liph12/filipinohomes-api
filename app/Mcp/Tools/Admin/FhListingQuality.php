<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\ListingQualityTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Listing quality and SEO for an admin: how many live listings fail each check, for the company, an office region, a
 * team or one agent, with the agents who have the most to fix; the listings that fail one check; and one listing in full.
 * The tool is the kind's (ListingQualityTool) and the reading is ListingQualityReader's; this is only whose it is.
 */
#[Name('fh_listing_quality')]
#[Title('Filipino Homes: listing quality')]
#[Description('Listing quality and SEO checks over the live listings (public, active property, active agent): fewer than 5 photos, no main photo, a description under 120 characters, a missing or misplaced map pin, no city or barangay, no usable area for its type, a price outside what the website accepts, no amenities, an Authority to Sell missing, expired or ending within 30 days, not audited, flagged or sent back, a title outside 5 to 18 words, in capitals, with an exclamation mark, that does not name the place or start with its category phrase, that the agent uses on another listing or that is over the 44 characters of a search result, a description another listing also has, not indexable by search engines (and why), no video, a placeholder project name. The checks the website\'s Needs Improvement page also makes are counted as that page counts them (a flagged listing is left out), and the answer links to it: that is where an AI-suggested title or description is asked for. With no check or listing_id: how many listings fail each check, for the company, one office region (office_region), a team (team_id) or one agent (agent_id), and the 10 agents with the most failed checks. With check: a page of the listings that fail it, the worst first or the newest (sort). With listing_id: that listing in full, every check passed or failed with what to do and which step of the listing form fixes it. Counts, ids, names and lengths only: no contact details, photos or addresses, and a description only as a length. Read-only.')]
final class FhListingQuality extends ListingQualityTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }
}
