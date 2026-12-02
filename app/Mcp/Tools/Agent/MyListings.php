<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\ListingsTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_listings')]
#[Title('My listings: what needs attention')]
#[Description('YOUR listings, those that need attention first: flagged by an auditor, waiting to be audited again, an Authority to Sell ending within 30 days or expired, or an inquiry nobody has answered (needs: attention, flagged, sent_back, not_audited, ats_expiring, unanswered_inquiries or all), narrowed by status, visibility, category or a part of the title or code, a page at a time. Each row has the code, name, price, category, type, status, visibility, whether the website lists it, audit status, Authority to Sell state with its days left, inquiries in the last 30 days and how many wait for a reply, why it needs attention, and links to its page, its edit form and your My Listings page. With listing_id, one listing in full: the audit notes (boxed as written by an auditor), which checklist items are not confirmed, and the Authority to Sell. Only your own listings; no contact details, photos or files. Read-only.')]
final class MyListings extends ListingsTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
