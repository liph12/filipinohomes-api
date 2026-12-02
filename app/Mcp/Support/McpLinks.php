<?php

namespace App\Mcp\Support;

use InvalidArgumentException;

/**
 * The only place a link to the website is built for the MCP server. Every answer that is about a record says where
 * to see it, so a person can open it from Claude instead of hunting for it, and so Claude never has to guess an
 * address. A link is only an address: opening it asks the person to sign in, and shows them what their own role
 * may see.
 *
 * What is NOT a link here: a contact detail, or anything that would sign someone in.
 */
final class McpLinks
{
    /** An address on the website. The path is as the website has it; each segment must already be safe. */
    public static function site(string $path = ''): string
    {
        return McpUrl::site().($path === '' ? '' : '/'.ltrim($path, '/'));
    }

    /** A listing's public page. */
    public static function listing(string $slug): string
    {
        return self::site(rawurlencode($slug));
    }

    /** An agent's public profile (the website reads the id at the end of the slug). */
    public static function agent(string $slug): string
    {
        return self::site('agents/'.rawurlencode($slug));
    }

    /** A development's public page. */
    public static function project(string $slug): string
    {
        return self::site('projects/'.rawurlencode($slug));
    }

    /** An inquiry's thread, which opens the inbox for whoever follows it (an admin's, a team leader's, the agent's own). */
    public static function thread(?string $listingSlug, int $chatId): string
    {
        $base = $listingSlug !== null && $listingSlug !== '' ? rawurlencode($listingSlug) : 'chat';

        return self::site('inbox/'.$base.'-'.$chatId);
    }

    /** A page of the signed-in website for a role: the admin's, or the agent's and team leader's. */
    public static function portal(McpRole $role, string $path): string
    {
        return self::site(($role === McpRole::Admin ? 'admin' : 'agent').'/'.ltrim($path, '/'));
    }

    /** The create-listing form with a listing open in it, for its owner or an admin. */
    public static function listingEdit(McpRole $role, int $listingId): string
    {
        return self::portal($role, 'create-listing?edit='.$listingId);
    }

    /** An agent's page on the admin's website (a team leader has it for the members of their team). */
    public static function agentPage(McpRole $role, int $agentId): string
    {
        return self::portal($role, 'agents/'.$agentId);
    }

    // ── Added with the site guide (Phase 2) ──────────────────────────────

    /** The options a page reads from its address that a link made by adminPage() may carry: a tab, a view. */
    private const PAGE_OPTIONS = ['tab', 'view'];

    /**
     * A page of the admin website, by its route as the website has it ("/admin/agents-teams/agents"), with the few
     * plain options a page reads from its address (a tab, a view). The site guide is the one caller: it names pages
     * of the admin side, and a page that is not one (a typo, a route of someone else's) must not become a link.
     *
     * So the route has to be an admin one (or the NATCON admin, which the admin menu opens), made of plain lower-case
     * words, and the only options are PAGE_OPTIONS, each a short plain word: nothing that looks like a credential, an
     * id of a person or a piece of free text can end up in a link made here. Throws InvalidArgumentException
     * otherwise, which the guide's tests turn into a failure rather than a bad link in an answer.
     *
     * @param  array<string, string>  $options
     */
    public static function adminPage(string $path, array $options = []): string
    {
        if (preg_match('#^/(?:admin|natcon/admin)(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*$#D', $path) !== 1) {
            throw new InvalidArgumentException('That is not the route of an admin page.');
        }

        foreach ($options as $name => $value) {
            if (! in_array($name, self::PAGE_OPTIONS, true) || preg_match('/^[a-z]{2,16}$/D', (string) $value) !== 1) {
                throw new InvalidArgumentException('That is not an option a page link may carry.');
            }
        }

        return self::site($path).($options === [] ? '' : '?'.http_build_query($options));
    }

    // ── Phase 2, fh_find and fh_today: the admin's pages those answers point to ─────────────────────────
    //
    // One method for each page, so that where it is on the website is written down once. Every path was
    // checked against the website's route folders (src/app/(user)/admin, src/app/(landing)). None of them
    // takes an id: the page opens on the list, and the person finds the record there.

    /** A company event's public page, with its registration form (the website reads the slug). */
    public static function companyEvent(string $slug): string
    {
        return self::site('events/'.rawurlencode($slug));
    }

    /**
     * The events page of the person's own dashboard (an admin's, or an agent's and team leader's) with one event open
     * at its photo: where its cover photo (an event has one) is added or replaced. The page opens the event from `edit` and
     * scrolls to the photos for `photos`; an id that is not theirs opens nothing.
     */
    public static function eventPhotos(McpRole $role, int $eventId): string
    {
        return self::portal($role, 'events?edit='.$eventId.'&photos=1');
    }

    /** The admin's page for teams (Agents & Teams > Teams). */
    public static function adminTeams(): string
    {
        return self::portal(McpRole::Admin, 'agents-teams/teams');
    }

    /** One company event's editor on the events page (the page reads ?edit=<id>), for an admin, or the agent's own events page. */
    public static function eventEditor(McpRole $role, int $eventId): string
    {
        return self::portal($role, 'events?edit='.$eventId);
    }

    /** The admin's events page: create, change and see the registrations of a company event. */
    public static function adminEvents(): string
    {
        return self::portal(McpRole::Admin, 'events');
    }

    /** Listing Inquiries, on the tab of inquiries (where one waits for an admin to approve it). */
    public static function adminInquiries(): string
    {
        return self::portal(McpRole::Admin, 'listing-inquiries?tab=inquiries');
    }

    /** Unanswered Inquiries: approved inquiries nobody on our side has replied to. */
    public static function adminUnansweredInquiries(): string
    {
        return self::portal(McpRole::Admin, 'unanswered-inquiries');
    }

    /** The Contact Inbox: what people sent through the website's contact forms. */
    public static function adminContactInbox(): string
    {
        return self::portal(McpRole::Admin, 'contact-inbox');
    }

    /** Buyer & Seller Leads: the briefs sent through the Buyer & Seller Links. */
    public static function adminBuyerSellerLeads(): string
    {
        return self::portal(McpRole::Admin, 'buyers-link');
    }

    /** Reactivation Requests: deactivated agents asking for their account back. */
    public static function adminReactivationRequests(): string
    {
        return self::portal(McpRole::Admin, 'agents-teams/reactivation-requests');
    }

    /** The audit page for listings with no audit result yet (Listings & Projects > Not Audited). */
    public static function adminListingsNotAudited(): string
    {
        return self::portal(McpRole::Admin, 'listings-projects/unaudited');
    }

    /** The audit page for flagged listings. */
    public static function adminListingsFlagged(): string
    {
        return self::portal(McpRole::Admin, 'listings-projects/flagged');
    }

    /** The audit page for listings sent back for another review (Pending Re-audit). */
    public static function adminListingsForReAudit(): string
    {
        return self::portal(McpRole::Admin, 'listings-projects/pending-reaudit');
    }

    /** Authority to Sell: the listings' ATS files, their review and their expiry dates. */
    public static function adminAuthorityToSell(): string
    {
        return self::portal(McpRole::Admin, 'authority-to-sell');
    }

    // ── Phase 3, fh_leads ───────────────────────────────────────────────────────────────────────────

    /**
     * Buyer & Seller Leads on one view of its two (buyers or sellers), with no lead open. The page reads `view` from
     * its address (`sellers` opens the sellers' list; anything else is the buyers').
     *
     * @param  string  $kind  'buyer' or 'seller', as a lead's kind is written
     */
    public static function adminLeadsView(string $kind): string
    {
        return self::portal(McpRole::Admin, 'buyers-link?view='.self::leadsView($kind));
    }

    /**
     * Buyer & Seller Leads with one lead open. The page reads two things from its address, `view` and `brief` (the
     * lead's id), and opens that lead in its own view (the link in the agent's email is the same). The id has to be a
     * plain number, so nothing but a lead's number can end up in the address.
     *
     * @param  string  $kind  'buyer' or 'seller', as a lead's kind is written
     */
    public static function adminLead(int $briefId, string $kind): string
    {
        if ($briefId < 1) {
            throw new InvalidArgumentException('That is not the number of a lead.');
        }

        return self::portal(McpRole::Admin, 'buyers-link?view='.self::leadsView($kind).'&brief='.$briefId);
    }

    /** The word the Buyer & Seller Leads page uses for the view of a kind of lead. */
    private static function leadsView(string $kind): string
    {
        return $kind === 'seller' ? 'sellers' : 'buyers';
    }

    // ── Phase 3, fh_listings ──────────────────────────────────────────────

    /** Listing Insights: listings by type, city and transaction status, and the demand for them (views, inquiries, saves). */
    public static function adminListingInsights(): string
    {
        return self::portal(McpRole::Admin, 'insights-analytics/listing-insights');
    }

    // ── Phase 3, fh_agents ──────────────────────────────────────────────────────────────────────────────

    /** The admin's Agents page (Agents & Teams > Agents): every agent with their status, which an admin changes there. */
    public static function adminAgents(): string
    {
        return self::portal(McpRole::Admin, 'agents-teams/agents');
    }
}
