<?php

namespace App\Mcp\Support;

use App\Models\Agent;

/**
 * Which page opens which record, for whoever is asking: the one place that chooses the `link` a record carries in an
 * answer. McpLinks knows where the website keeps a page; this class knows which of those pages is the right one for
 * this person and this record, so that a listing, an agent, an inquiry, a lead, an event or a team is linked the same
 * way by every tool, and a rule changed here is changed for all of them.
 *
 * The rules, in words (the `open` topic of the guides says the same to the person, and a test holds the two together):
 *
 *  - A listing opens on its public page while it is on the website. Otherwise it opens on the asker's own dashboard:
 *    an admin's read view of it, its owner's edit form, a team leader's audit view for a member's listing. Another
 *    agent's listing that is not on the website has no page for them, so it has no link.
 *  - An agent opens on the admin's page for them, on a team leader's page for a member, and for anyone else on the
 *    public profile, which the website only shows for an active agent.
 *  - An inquiry opens on its thread, which the website sends to the person's own inbox.
 *  - A lead opens on the Buyers & Sellers page of the asker's own dashboard, with that lead open.
 *  - An event opens in its editor for an admin and for the person who made it; for anyone else on its public page,
 *    once it is published. The public address follows where the event is shown: an agent's event that is only on its
 *    agent's own page has its address under that page, and one that is on the events page too has /events/{slug} (with
 *    the page's address as the second one).
 *  - A team has no page of its own: it opens the agents list narrowed to it (an admin), or the Team Members page (the
 *    leader of it).
 *
 * `$role` is the side of the website the answer is for, not a judgement about the person: a team leader asking about
 * their own work is answered as an agent, and the caller says so with `$own` and `$led`.
 *
 * It is pure: no query, no model, nothing written. The caller hands in the few facts a rule needs (an id, a slug,
 * whether it is on the website), read with the rest of the row.
 */
final class RecordLinks
{
    // ── Is it on the website ────────────────────────────────────────────────

    /**
     * Whether the website lists a listing: it is public, and its agent's status keeps listings up (active, or
     * deactivated: Agent::LISTING_STATUSES) and they were not deleted. It is the website's own rule
     * (Listing::scopePubliclyListed), said once here so every tool gives a public page for the same listings. A sold or
     * rented listing that is still public is on the website: its page opens. (The agent's own profile is another
     * matter, agentIsPublic: a deactivated agent's listings are up while their profile is closed.)
     */
    public static function onWebsite(?string $visibility, ?string $agentStatus, mixed $agentDeletedAt = null): bool
    {
        return $visibility === 'public' && $agentDeletedAt === null && in_array($agentStatus, Agent::LISTING_STATUSES, true);
    }

    /** Whether an agent's public profile is there: only for an active agent that was not deleted (the website shows a notice for anyone else). */
    public static function agentIsPublic(?string $status, mixed $deletedAt = null): bool
    {
        return $status === 'active' && $deletedAt === null;
    }

    // ── One record, one link ────────────────────────────────────────────────

    /**
     * A listing's page for this person.
     *
     * @param  bool  $onWebsite  onWebsite()'s answer for it
     * @param  bool  $own  the asker's own listing
     * @param  bool  $led  a listing of somebody the asker leads (a team leader's answer about their team)
     */
    public static function listing(McpRole $role, int $listingId, ?string $slug, bool $onWebsite, bool $own = false, bool $led = false): ?string
    {
        return self::listingPublicPage($slug, $onWebsite) ?? self::listingOnDashboard($role, $listingId, $own, $led);
    }

    /**
     * A listing's public page, only while it is on the website: a listing that is not (private, or its agent is not
     * active) has no page to share, on purpose.
     */
    public static function listingPublicPage(?string $slug, bool $onWebsite): ?string
    {
        return $onWebsite && $slug !== null && $slug !== '' ? self::safe(McpLinks::listing($slug)) : null;
    }

    /**
     * An agent's page for this person.
     *
     * @param  string|null  $slug  the public profile's slug; without one the profile is opened by the agent's id, which the website reads as well
     * @param  bool  $public  agentIsPublic()'s answer for them
     * @param  bool  $led  somebody the asker leads (a team leader's answer about their team)
     */
    public static function agent(McpRole $role, int $agentId, ?string $slug, bool $public, bool $led = false): ?string
    {
        if ($agentId < 1) {
            return null;
        }

        if ($role === McpRole::Admin) {
            return McpLinks::agentPage(McpRole::Admin, $agentId);
        }

        if ($role === McpRole::TeamLeader && $led) {
            return McpLinks::agentPage(McpRole::TeamLeader, $agentId);
        }

        return self::agentProfile($agentId, $slug, $public);
    }

    /**
     * An agent's public profile, only while it is there (agentIsPublic()). Without a slug, or with one the last lock
     * would break, the profile is opened by the agent's id, which the website reads just the same.
     */
    public static function agentProfile(int $agentId, ?string $slug, bool $public): ?string
    {
        if ($agentId < 1 || ! $public) {
            return null;
        }

        $byId = McpLinks::agent((string) $agentId);

        return $slug !== null && $slug !== '' ? self::safe(McpLinks::agent($slug), $byId) : $byId;
    }

    /** An inquiry's thread: the same address for everyone, which the website sends to the person's own inbox. */
    public static function thread(?string $listingSlug, int $chatId): ?string
    {
        if ($chatId < 1) {
            return null;
        }

        return self::safe(McpLinks::thread($listingSlug, $chatId), McpLinks::thread(null, $chatId));
    }

    /**
     * A buyer's or a seller's lead, open on the asker's own Buyers & Sellers page.
     *
     * @param  string  $kind  'buyer' or 'seller', as a lead's kind is written
     */
    public static function lead(McpRole $role, int $briefId, string $kind): ?string
    {
        if ($briefId < 1) {
            return null;
        }

        return $role === McpRole::Admin ? McpLinks::adminLead($briefId, $kind) : McpLinks::agentLead($briefId, $kind);
    }

    /**
     * A company event's page for this person: its editor for an admin and for whoever made it, and for anyone else
     * its public page, which is only there once the event is published.
     *
     * @param  bool  $published  whether the public site shows it
     * @param  bool  $own  the asker made it
     * @param  array{on_main: bool, on_agent_page: bool, page_slug: ?string}|null  $where  where an agent's event is shown now (AgentEventPlacement::effective()); null for a company event
     */
    public static function companyEvent(McpRole $role, int $eventId, ?string $slug, bool $published, bool $own = false, ?array $where = null): ?string
    {
        if ($eventId < 1) {
            return null;
        }

        if ($role === McpRole::Admin) {
            return McpLinks::eventEditor(McpRole::Admin, $eventId);
        }

        if ($own) {
            return McpLinks::eventEditor(McpRole::Agent, $eventId);
        }

        return self::eventPublicPage($slug, $published, $where);
    }

    /** An event's public page, only while it is published: an event that is not public yet has no page to open. */
    public static function eventPublicPage(?string $slug, bool $published, ?array $where = null): ?string
    {
        return $published ? self::eventAddress($slug, $where) : null;
    }

    /**
     * The address an event's public page has, or will have once it is published. It is a page only while the event is
     * published, so whoever gives it says which of the two it is (eventPublicPage() answers for a published one alone).
     *
     * A company event, and an agent's that is on the events page, has /events/{slug}: the address to share when it is there.
     * An agent's event that is only on its agent's page has its address under that page. One that no page shows has none.
     *
     * @param  array{on_main: bool, on_agent_page: bool, page_slug: ?string}|null  $where  AgentEventPlacement::effective(); null for a company event
     */
    public static function eventAddress(?string $slug, ?array $where = null): ?string
    {
        if ($slug === null || $slug === '') {
            return null;
        }

        if ($where === null || $where['on_main']) {
            return self::safe(McpLinks::companyEvent($slug));
        }

        return self::agentPageAddress($slug, $where);
    }

    /**
     * The second address of an agent's event that is on both pages: its address under the agent's own page, beside the events
     * page's. Null for any other event.
     *
     * @param  array{on_main: bool, on_agent_page: bool, page_slug: ?string}|null  $where
     */
    public static function eventAlsoAt(?string $slug, ?array $where): ?string
    {
        if ($slug === null || $slug === '' || $where === null || ! $where['on_main']) {
            return null;
        }

        return self::agentPageAddress($slug, $where);
    }

    /** @param  array{on_main: bool, on_agent_page: bool, page_slug: ?string}  $where */
    private static function agentPageAddress(string $slug, array $where): ?string
    {
        $pageSlug = $where['page_slug'] ?? null;

        return $where['on_agent_page'] && $pageSlug !== null && $pageSlug !== '' ? self::safe(McpLinks::agentWebsiteEvent($pageSlug, $slug)) : null;
    }

    /**
     * Where a team's people are, for this person: the admin's Agents page narrowed to the team, or the Team Members
     * page of the leader of it. Nobody else has a page for a team.
     *
     * @param  bool  $led  a team the asker leads
     */
    public static function team(McpRole $role, int $teamId, ?string $name = null, bool $led = false): ?string
    {
        if ($teamId < 1) {
            return null;
        }

        if ($role === McpRole::Admin) {
            return self::safe(McpLinks::adminTeamAgents($teamId, $name), McpLinks::adminTeamAgents($teamId));
        }

        return $role === McpRole::TeamLeader && $led ? McpLinks::teamTodayMembers() : null;
    }

    // ── A link that survives the last lock ──────────────────────────────────

    /**
     * An address as it will reach the reader. The last check before an answer leaves (McpOutput) blanks anything that
     * reads like a phone number or an email address, wherever it is written, and a page address made from a title can
     * hold one ("house-for-sale-0917-123-4567"): the address would arrive broken. So an address that check would alter
     * is not given; the fallback is (one built from an id, which has nothing in it to blank), or nothing.
     */
    public static function safe(?string $url, ?string $fallback = null): ?string
    {
        if ($url !== null && $url !== '' && McpOutput::text($url) === $url) {
            return $url;
        }

        return $fallback !== null && $fallback !== '' && McpOutput::text($fallback) === $fallback ? $fallback : null;
    }

    /** A listing on the asker's own dashboard, by its id: the page that opens whatever the listing's visibility or status. */
    private static function listingOnDashboard(McpRole $role, int $listingId, bool $own, bool $led): ?string
    {
        if ($listingId < 1) {
            return null;
        }

        if ($role === McpRole::Admin) {
            return McpLinks::listingView(McpRole::Admin, $listingId);
        }

        if ($own) {
            return McpLinks::listingEdit(McpRole::Agent, $listingId);
        }

        return $role === McpRole::TeamLeader && $led ? McpLinks::listingView(McpRole::TeamLeader, $listingId) : null;
    }
}
