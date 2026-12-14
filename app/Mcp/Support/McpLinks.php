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

    /** A magazine's reader on the website, opened at a page of its PDF when one is given. */
    public static function magazine(string $slug, ?int $page = null): string
    {
        return self::site('magazine/'.rawurlencode($slug)).($page !== null && $page > 1 ? '?page='.$page : '');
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

    /** An office's public page (About > Offices). */
    public static function office(string $slug): string
    {
        return self::site('about/offices/'.rawurlencode($slug));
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

    /**
     * The Needs Improvement page: the listings that fall short on quality or SEO, with an AI-suggested title and description. An admin has it
     * as a tile of the Listings hub; an agent, and a team leader for the team, in the agent portal.
     */
    public static function needsImprovement(McpRole $role, bool $team = false): string
    {
        return $role === McpRole::Admin
            ? self::portal($role, 'listings-projects/needs-improvement')
            : self::portal($role, 'listing-improvements?scope='.($team ? 'team' : 'mine'));
    }

    /**
     * One listing opened to read on the person's own dashboard, whatever its visibility or status: the audit view, which
     * reads the listing's id from its address (`listing`). An admin has it for every listing, a team leader for the
     * listings of the people they lead; an agent has no such page, so none is made for one.
     */
    public static function listingView(McpRole $role, int $listingId): string
    {
        if ($listingId < 1) {
            throw new InvalidArgumentException('That is not the number of a listing.');
        }

        if ($role === McpRole::Agent) {
            throw new InvalidArgumentException('An agent has no audit view: only an admin and a team leader do.');
        }

        return self::portal($role, 'listing-audit-queue?listing='.$listingId);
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
    // checked against the website's route folders (src/app/(user)/admin, src/app/(landing)). A page that reads
    // an id from its address (an event's editor, a lead, an inquiry's thread, a team's agents) opens that record;
    // the others open on the list, and the person finds the record there.

    /** A company event's public page, with its registration form (the website reads the slug). */
    public static function companyEvent(string $slug): string
    {
        return self::site('events/'.rawurlencode($slug));
    }

    /** An agent's own page (the one the Website Builder makes; the website reads the page's slug). */
    public static function agentWebsite(string $pageSlug): string
    {
        return self::site('website/'.rawurlencode($pageSlug));
    }

    /**
     * An agent's event at its address under the agent's own page, with the same registration form. The website only
     * serves it for the page's own agent, and forwards it to the events page when the event is not on the agent's page.
     */
    public static function agentWebsiteEvent(string $pageSlug, string $eventSlug): string
    {
        return self::site('website/'.rawurlencode($pageSlug).'/events/'.rawurlencode($eventSlug));
    }

    /** The Website Builder, where an agent makes their own page (they need one before they can add an event). */
    public static function websiteBuilder(): string
    {
        return self::agentPortalPage('/agent/page-builder');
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

    /** The page where the person confirms a change Claude prepared: it shows what will happen, from live data, and one button. */
    public static function confirmAction(string $publicId): string
    {
        return self::site('connect/action?id='.rawurlencode($publicId));
    }

    /** The page that opens the inquiry a reply draft is for, with the draft already in the composer (the agent presses Send). */
    public static function replyDraft(string $publicId): string
    {
        return self::site('connect/reply?draft='.rawurlencode($publicId));
    }

    /** The admin's page for teams (Agents & Teams > Teams). */
    public static function adminTeams(): string
    {
        return self::portal(McpRole::Admin, 'agents-teams/teams');
    }

    /** The longest team name a page link may carry. */
    private const TEAM_NAME_MAX = 80;

    /**
     * The admin's Agents page narrowed to one team: a team has no page of its own, so this is where its people are.
     * The page reads `team_id` from its address, and `team_name` for the chip that says which team is shown (it is
     * only a label: the id decides the list). The id has to be a plain number.
     */
    public static function adminTeamAgents(int $teamId, ?string $name = null): string
    {
        if ($teamId < 1) {
            throw new InvalidArgumentException('That is not the number of a team.');
        }

        $name = $name === null ? '' : trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $name));
        $query = ['team_id' => $teamId] + ($name === '' ? [] : ['team_name' => mb_substr($name, 0, self::TEAM_NAME_MAX)]);

        return self::portal(McpRole::Admin, 'agents-teams/agents?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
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

    /**
     * One inquiry's conversation opened on the admin's own Listing Inquiries page (the page reads the chat's id from the end of
     * the address: `{listing slug}-{chat id}`, or `chat-{chat id}` when there is no listing). The same inquiry as thread(), but
     * straight to the admin side instead of through the inbox redirect, for the admin who has just decided it.
     */
    public static function adminInquiryThread(?string $listingSlug, int $chatId): string
    {
        if ($chatId < 1) {
            throw new InvalidArgumentException('That is not the number of an inquiry.');
        }

        $base = $listingSlug !== null && $listingSlug !== '' ? rawurlencode($listingSlug) : 'chat';

        return self::portal(McpRole::Admin, 'listing-inquiries/'.$base.'-'.$chatId);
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

    // ── Phase 4, my_inbox and team_inbox ────────────────────────────────────────────────────────────────

    /**
     * The inbox of an agent or a team leader, on the tab of listing inquiries (agents' and team leaders' own pages are
     * under /agent). An inquiry itself opens with McpLinks::thread(), which the website sends to the person's own inbox.
     */
    public static function agentInquiries(): string
    {
        return self::portal(McpRole::Agent, 'listing-inquiries?tab=inquiries');
    }

    /**
     * The team leader's "Team Inquiries": the inquiries of the people they lead, on the same page (the website reads
     * `scope=moderating` from its address, for a team leader; anyone else gets their own inbox).
     */
    public static function teamInquiries(): string
    {
        return self::portal(McpRole::TeamLeader, 'listing-inquiries?tab=inquiries&scope=moderating');
    }

    /** The person's own Messages page (direct messages and the other chats of their inbox): the admin's, or the agent's and team leader's. */
    public static function messages(McpRole $role): string
    {
        return self::portal($role, 'listing-inquiries?tab=messages');
    }

    /** One of the person's own messages, open on their Messages page (the website honours `chat` for every chat of the person's inbox). */
    public static function messageThread(McpRole $role, int $chatId): string
    {
        return self::portal($role, 'listing-inquiries?tab=messages&chat='.$chatId);
    }

    // ── Phase 4, my_listings and team_listings ──────────────────────────────────────────────────────────

    /**
     * What the listing pages of the agent's dashboard read from their address, and the values each takes. Both
     * pages (My Listings and Team Listings) read the same words: `search` (a title, a place or a code), `status`,
     * `visibility`, `category` (as the website writes it), `ats` and `verification`. Anything else is not an option.
     */
    private const LISTING_PAGE_VALUES = [
        'status' => ['active', 'rented', 'sold', 'leased'],
        'visibility' => ['public', 'private'],
        'category' => ['For Sale', 'For Rent', 'Foreclosed', 'Assume Balance'],
        'ats' => ['pending', 'approved', 'expired', 'rejected'],
        'verification' => ['unverified', 'verified', 'fully_verified', 'flagged', 'pending_review'],
    ];

    /** The longest search a page link may carry. */
    private const LISTING_PAGE_SEARCH_MAX = 80;

    /**
     * The agent's My Listings page (also a team leader's own), opened on a filter: the page reads `search`, `status`,
     * `visibility`, `category`, `ats` and `verification` from its address (`verification=flagged` lists the flagged
     * ones) and shows only the caller's own listings, whatever the address says.
     *
     * @param  array<string, string>  $options
     */
    public static function myListings(array $options = []): string
    {
        return self::listingsPage('my-listings', $options);
    }

    /**
     * A team leader's Team Listings page, opened on the same filters (it reads the same words from its address, and
     * lists the listings of the agents the leader leads).
     *
     * @param  array<string, string>  $options
     */
    public static function teamListings(array $options = []): string
    {
        return self::listingsPage('team-listings', $options);
    }

    /** @param  array<string, string>  $options */
    private static function listingsPage(string $page, array $options): string
    {
        $query = [];

        foreach ($options as $name => $value) {
            $value = (string) $value;

            if ($name === 'search') {
                $value = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $value));

                if ($value === '' || mb_strlen($value) > self::LISTING_PAGE_SEARCH_MAX) {
                    throw new InvalidArgumentException('That is not a search a listings page link may carry.');
                }
            } elseif (! in_array($value, self::LISTING_PAGE_VALUES[$name] ?? [], true)) {
                throw new InvalidArgumentException('That is not an option a listings page link may carry.');
            }

            $query[$name] = $value;
        }

        return self::portal(McpRole::Agent, $page).($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    // ── Phase 4, my_find_listings ───────────────────────────────────────────────────────────────────

    /**
     * The agent's Buyers & Sellers Link page with one buyer lead open (the page reads `brief`, the lead's id, from its
     * address and opens it in its own view). The id has to be a plain number, so nothing but a lead's number can end up
     * in the address. For the agent's own leads, which is the only kind a tool of theirs links to.
     */
    public static function agentBuyerLead(int $briefId): string
    {
        if ($briefId < 1) {
            throw new InvalidArgumentException('That is not the number of a lead.');
        }

        return self::portal(McpRole::Agent, 'buyers-link?brief='.$briefId);
    }

    // ── Phase 4, the guides for agents and team leaders (AgentKnowledge) ────────────────────────────────

    /**
     * The options a link made by agentPortalPage() may carry: the tab and the scope of the inbox, the view of
     * Buyers & Sellers Link, the verification filter of My Listings. Plain words, joined by an underscore when the
     * website writes them so ("pending_review").
     */
    private const AGENT_PAGE_OPTIONS = ['tab', 'view', 'scope', 'verification'];

    /** The public pages of the website the agent portal sends a person to, which have no id in them. */
    private const PUBLIC_PAGES = ['/events', '/pasalo', '/agents'];

    /**
     * A page of the agent portal (an agent's, and a team leader's, which is the same folder), by its route as the
     * website has it ("/agent/my-listings"), with the few plain options a page reads from its address. The guide for
     * agents is the one caller, like adminPage() is for the admin's: a route that is not an agent page (a typo, an
     * admin's page, an address with a query or a fragment) must not become a link, and nothing that looks like a
     * credential, an id of a person or free text can end up in one made here. Throws InvalidArgumentException
     * otherwise, which the guide's tests turn into a failure rather than a bad link in an answer.
     *
     * @param  array<string, string>  $options
     */
    public static function agentPortalPage(string $path, array $options = []): string
    {
        if (preg_match('#^/agent(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*$#D', $path) !== 1) {
            throw new InvalidArgumentException('That is not the route of an agent page.');
        }

        foreach ($options as $name => $value) {
            if (! in_array($name, self::AGENT_PAGE_OPTIONS, true) || preg_match('/^[a-z]{2,16}(?:_[a-z]{2,16})?$/D', (string) $value) !== 1) {
                throw new InvalidArgumentException('That is not an option a page link may carry.');
            }
        }

        return self::site($path).($options === [] ? '' : '?'.http_build_query($options));
    }

    /** A public page of the website with no id in it: the events, the pasalo hub, the agents. Nothing else is made into a link here. */
    public static function publicPage(string $path): string
    {
        if (! in_array($path, self::PUBLIC_PAGES, true)) {
            throw new InvalidArgumentException('That is not one of the public pages a guide names.');
        }

        return self::site($path);
    }

    /** The public page of a Buyers & Sellers Link where a buyer answers the brief. The slug is the link's own (a plain word or words with dashes). */
    public static function buyWith(string $slug): string
    {
        return self::site('buy-with/'.self::linkSlug($slug));
    }

    /** The public page of a Buyers & Sellers Link where an owner who wants to sell answers the brief. */
    public static function sellWith(string $slug): string
    {
        return self::site('sell-with/'.self::linkSlug($slug));
    }

    /** A link's slug as the website makes it (lower-case words, digits and dashes): anything else is not a link's. */
    private static function linkSlug(string $slug): string
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*-?$/D', $slug) !== 1 || strlen($slug) > 80) {
            throw new InvalidArgumentException('That is not the slug of a Buyers & Sellers Link.');
        }

        return $slug;
    }

    // ── Phase 4, my_leads, my_today and team_today: the agent's own pages ─────────────────────────────

    /** The audit states the agent's My Listings and Team Listings pages take as `verification`. */
    private const AUDIT_STATES = ['unverified', 'flagged', 'pending_review'];

    /**
     * The agent's Buyers & Sellers Links page on one view (buyers or sellers), with no lead open. The page reads `view`
     * from its address: `sellers` opens the sellers' list, anything else the buyers'.
     *
     * @param  string  $kind  'buyer' or 'seller', as a lead's kind is written
     */
    public static function agentLeadsView(string $kind): string
    {
        return self::portal(McpRole::Agent, 'buyers-link?view='.self::leadsView($kind));
    }

    /**
     * The agent's Buyers & Sellers Links page with one of their own leads open. The page reads `view` and `brief` (the
     * lead's id) from its address and opens that lead in its own view, on the page of the list that holds it; a number
     * that is not one of the agent's leads opens nothing. The id has to be a plain number.
     *
     * @param  string  $kind  'buyer' or 'seller', as a lead's kind is written
     */
    public static function agentLead(int $briefId, string $kind): string
    {
        if ($briefId < 1) {
            throw new InvalidArgumentException('That is not the number of a lead.');
        }

        return self::portal(McpRole::Agent, 'buyers-link?view='.self::leadsView($kind).'&brief='.$briefId);
    }

    /** The agent's own listing inquiries, on the tab of inquiries (the page reads `tab`: inquiries or messages). */
    public static function agentTodayInquiries(): string
    {
        return self::portal(McpRole::Agent, 'listing-inquiries?tab=inquiries');
    }

    /**
     * The agent's My Listings page narrowed to one audit state. The page reads `verification` from its address (unverified
     * is a listing with no audit result yet).
     */
    public static function agentTodayListings(string $verification): string
    {
        if (! in_array($verification, self::AUDIT_STATES, true)) {
            throw new InvalidArgumentException('That is not an audit state a listings page takes.');
        }

        return self::portal(McpRole::Agent, 'my-listings?verification='.$verification);
    }

    /** The agent's Authority to Sell page: each listing's ATS status and expiry date. */
    public static function agentTodayAuthorityToSell(): string
    {
        return self::portal(McpRole::Agent, 'authority-to-sell');
    }

    /** The agent's own events page: the events they made (the page lists no one else's). */
    public static function agentTodayEvents(): string
    {
        return self::portal(McpRole::Agent, 'events');
    }

    /** A team leader's Team Inquiries page: the listing inquiries across their team (it reads nothing from its address, and shows the first team they lead). */
    public static function teamTodayInquiries(): string
    {
        return self::portal(McpRole::TeamLeader, 'team-activity/team-inquiries');
    }

    /** A team leader's Team Listings page narrowed to one audit state (it reads `verification`, like My Listings). */
    public static function teamTodayListings(string $verification): string
    {
        if (! in_array($verification, self::AUDIT_STATES, true)) {
            throw new InvalidArgumentException('That is not an audit state a listings page takes.');
        }

        return self::portal(McpRole::TeamLeader, 'team-listings?verification='.$verification);
    }

    /** A team leader's Listings Audit page: the team's listings through the audit lens, Authority to Sell included. */
    public static function teamTodayAudit(): string
    {
        return self::portal(McpRole::TeamLeader, 'team-activity/listings-audit');
    }

    /** A team leader's Team Members page: every member, with when each was last online (it reads nothing from its address, and shows the first team they lead). */
    public static function teamTodayMembers(): string
    {
        return self::portal(McpRole::TeamLeader, 'team-activity/team-members');
    }
}
