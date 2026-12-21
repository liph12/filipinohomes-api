<?php

namespace Tests\Feature;

use App\Mcp\Support\AgentKnowledge;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpOutput;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Mcp\Support\SiteKnowledge;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Which page opens which record, for whom (RecordLinks): the one place that chooses the `link` a record carries. The
 * tools' own tests say that each of them asks it; this says what it answers, for every kind of record, every role and
 * every state that changes the answer, that an address the last lock on the door would break is never given, and that
 * the pages it points to are pages of the website and the ones the guides' `open` topic names.
 */
class RecordLinksTest extends TestCase
{
    private const SITE = 'https://example.test';

    /** A page address made from a title that holds a mobile number: the output lock blanks the number, and the link with it. */
    private const PHONE_SLUG = 'house-for-sale-call-0917-123-4567';

    protected function setUp(): void
    {
        parent::setUp();
        config(['fhmcp.consent_url' => self::SITE.'/connect/claude']);
    }

    // ── Is it on the website ────────────────────────────────────────────────

    public function test_a_listing_is_on_the_website_only_while_it_is_public_and_its_agent_keeps_listings_up_and_is_not_deleted(): void
    {
        $this->assertTrue(RecordLinks::onWebsite('public', 'active', null));
        // A deactivated agent (away too long) keeps their public listings up: the Designated Agent attends to them.
        $this->assertTrue(RecordLinks::onWebsite('public', 'deactivated', null));

        $this->assertFalse(RecordLinks::onWebsite('private', 'active', null), 'a private listing');
        $this->assertFalse(RecordLinks::onWebsite('private', 'deactivated', null), 'a private listing of a deactivated agent');
        $this->assertFalse(RecordLinks::onWebsite(null, 'active', null));

        foreach (['inactive', 'resigned', 'terminated', null, ''] as $status) {
            $this->assertFalse(RecordLinks::onWebsite('public', $status, null), 'an agent who is '.var_export($status, true));
        }

        $this->assertFalse(RecordLinks::onWebsite('public', 'active', '2026-11-01 08:00:00'), 'a deleted agent');
        $this->assertFalse(RecordLinks::onWebsite('public', 'deactivated', '2026-11-01 08:00:00'), 'a deleted agent');

        // The agent's own profile is stricter: only an active agent's is there.
        $this->assertTrue(RecordLinks::agentIsPublic('active'));
        $this->assertFalse(RecordLinks::agentIsPublic('deactivated'));
        $this->assertFalse(RecordLinks::agentIsPublic('inactive'));
        $this->assertFalse(RecordLinks::agentIsPublic('active', '2026-11-01 08:00:00'));
        $this->assertFalse(RecordLinks::agentIsPublic(null));
    }

    // ── A listing ───────────────────────────────────────────────────────────

    public function test_a_listing_on_the_website_opens_on_its_public_page_for_everyone(): void
    {
        foreach (McpRole::cases() as $role) {
            foreach ([[false, false], [true, false], [false, true]] as [$own, $led]) {
                $this->assertSame(self::SITE.'/condo-in-cebu', RecordLinks::listing($role, 7, 'condo-in-cebu', true, $own, $led), $role->value);
            }
        }
    }

    public function test_a_listing_that_is_not_on_the_website_opens_on_the_askers_own_dashboard_or_nowhere(): void
    {
        // Private, an inactive agent's, a deleted agent's: one answer, because one rule says it is not on the website.
        foreach ([['private', 'active', null], ['public', 'inactive', null], ['public', 'active', '2026-11-01 08:00:00']] as [$visibility, $status, $deleted]) {
            $on = RecordLinks::onWebsite($visibility, $status, $deleted);

            $this->assertFalse($on);

            // An admin reads any listing in the audit view.
            $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing=7', RecordLinks::listing(McpRole::Admin, 7, 'condo-in-cebu', $on));
            $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing=7', RecordLinks::listing(McpRole::Admin, 7, 'condo-in-cebu', $on, own: true));

            // Its owner has the edit form, as an agent or as a team leader asking about their own work.
            $this->assertSame(self::SITE.'/agent/create-listing?edit=7', RecordLinks::listing(McpRole::Agent, 7, 'condo-in-cebu', $on, own: true));
            $this->assertSame(self::SITE.'/agent/create-listing?edit=7', RecordLinks::listing(McpRole::TeamLeader, 7, 'condo-in-cebu', $on, own: true));
            $this->assertSame(self::SITE.'/agent/create-listing?edit=7', RecordLinks::listing(McpRole::TeamLeader, 7, 'condo-in-cebu', $on, own: true, led: true));

            // A team leader reads a member's listing in the team's audit view.
            $this->assertSame(self::SITE.'/agent/listing-audit-queue?listing=7', RecordLinks::listing(McpRole::TeamLeader, 7, 'condo-in-cebu', $on, led: true));

            // Somebody else's: no page of theirs shows it, so there is no link. Being called "led" does not make an agent a leader.
            $this->assertNull(RecordLinks::listing(McpRole::Agent, 7, 'condo-in-cebu', $on));
            $this->assertNull(RecordLinks::listing(McpRole::Agent, 7, 'condo-in-cebu', $on, led: true));
            $this->assertNull(RecordLinks::listing(McpRole::TeamLeader, 7, 'condo-in-cebu', $on));
        }

        // On the website with no page address on record: the dashboard, as if it were not.
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing=7', RecordLinks::listing(McpRole::Admin, 7, '', true));
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing=7', RecordLinks::listing(McpRole::Admin, 7, null, true));
        $this->assertNull(RecordLinks::listing(McpRole::Agent, 7, null, true));

        // No id, no dashboard page.
        $this->assertNull(RecordLinks::listing(McpRole::Admin, 0, null, false));
    }

    // ── An agent ────────────────────────────────────────────────────────────

    public function test_an_agent_opens_on_the_admins_page_a_leaders_member_page_or_the_public_profile_while_active(): void
    {
        // An admin's page for the agent, whatever the agent's status.
        $this->assertSame(self::SITE.'/admin/agents/12', RecordLinks::agent(McpRole::Admin, 12, 'maria-santos-12', true));
        $this->assertSame(self::SITE.'/admin/agents/12', RecordLinks::agent(McpRole::Admin, 12, 'maria-santos-12', false));
        $this->assertSame(self::SITE.'/admin/agents/12', RecordLinks::agent(McpRole::Admin, 12, null, false));

        // A team leader's page for a member, whatever the member's status.
        $this->assertSame(self::SITE.'/agent/agents/12', RecordLinks::agent(McpRole::TeamLeader, 12, 'maria-santos-12', true, led: true));
        $this->assertSame(self::SITE.'/agent/agents/12', RecordLinks::agent(McpRole::TeamLeader, 12, null, false, led: true));

        // Anyone else: the public profile, which is only there for an active agent.
        $this->assertSame(self::SITE.'/agents/maria-santos-12', RecordLinks::agent(McpRole::Agent, 12, 'maria-santos-12', true));
        $this->assertSame(self::SITE.'/agents/maria-santos-12', RecordLinks::agent(McpRole::TeamLeader, 12, 'maria-santos-12', true));
        $this->assertSame(self::SITE.'/agents/maria-santos-12', RecordLinks::agent(McpRole::Agent, 12, 'maria-santos-12', true, led: true), 'an agent leads nobody');
        $this->assertNull(RecordLinks::agent(McpRole::Agent, 12, 'maria-santos-12', false));
        $this->assertNull(RecordLinks::agent(McpRole::TeamLeader, 12, 'maria-santos-12', false));

        // The website reads the id at the end of the address, so the id alone opens the profile.
        $this->assertSame(self::SITE.'/agents/12', RecordLinks::agent(McpRole::Agent, 12, null, true));

        $this->assertNull(RecordLinks::agent(McpRole::Admin, 0, null, true));
    }

    // ── An inquiry, a lead, an event, a team ────────────────────────────────

    public function test_an_inquiry_opens_on_its_thread_and_a_lead_on_the_askers_own_leads_page(): void
    {
        $this->assertSame(self::SITE.'/inbox/condo-in-cebu-77', RecordLinks::thread('condo-in-cebu', 77));
        $this->assertSame(self::SITE.'/inbox/chat-77', RecordLinks::thread(null, 77));
        $this->assertSame(self::SITE.'/inbox/chat-77', RecordLinks::thread('', 77));
        $this->assertNull(RecordLinks::thread('condo-in-cebu', 0));

        $this->assertSame(self::SITE.'/admin/buyers-link?view=buyers&brief=5', RecordLinks::lead(McpRole::Admin, 5, 'buyer'));
        $this->assertSame(self::SITE.'/admin/buyers-link?view=sellers&brief=5', RecordLinks::lead(McpRole::Admin, 5, 'seller'));
        $this->assertSame(self::SITE.'/agent/buyers-link?view=buyers&brief=5', RecordLinks::lead(McpRole::Agent, 5, 'buyer'));
        $this->assertSame(self::SITE.'/agent/buyers-link?view=sellers&brief=5', RecordLinks::lead(McpRole::TeamLeader, 5, 'seller'));
        $this->assertNull(RecordLinks::lead(McpRole::Admin, 0, 'buyer'));
    }

    public function test_an_event_opens_in_its_editor_for_an_admin_and_its_maker_and_a_hidden_one_has_no_page_for_anyone_else(): void
    {
        foreach ([true, false] as $published) {
            $this->assertSame(self::SITE.'/admin/events?edit=4', RecordLinks::companyEvent(McpRole::Admin, 4, 'open-house', $published));
            $this->assertSame(self::SITE.'/agent/events?edit=4', RecordLinks::companyEvent(McpRole::Agent, 4, 'open-house', $published, own: true));
            $this->assertSame(self::SITE.'/agent/events?edit=4', RecordLinks::companyEvent(McpRole::TeamLeader, 4, 'open-house', $published, own: true));
        }

        // Somebody else's event: its public page once it is published, nothing while it is hidden.
        $this->assertSame(self::SITE.'/events/open-house', RecordLinks::companyEvent(McpRole::TeamLeader, 4, 'open-house', true));
        $this->assertSame(self::SITE.'/events/open-house', RecordLinks::companyEvent(McpRole::Agent, 4, 'open-house', true));
        $this->assertNull(RecordLinks::companyEvent(McpRole::TeamLeader, 4, 'open-house', false));
        $this->assertNull(RecordLinks::companyEvent(McpRole::Agent, 4, 'open-house', false));
        $this->assertNull(RecordLinks::companyEvent(McpRole::Agent, 4, null, true));

        $this->assertSame(self::SITE.'/events/open-house', RecordLinks::eventPublicPage('open-house', true));
        $this->assertNull(RecordLinks::eventPublicPage('open-house', false), 'a hidden event answers "not found" at its address');
        $this->assertNull(RecordLinks::eventPublicPage('', true));
        $this->assertNull(RecordLinks::companyEvent(McpRole::Admin, 0, 'open-house', true));

        // The address a hidden event will have once it is published: whoever gives it says that it is not a page yet.
        $this->assertSame(self::SITE.'/events/open-house', RecordLinks::eventAddress('open-house'));
        $this->assertNull(RecordLinks::eventAddress(null));
        $this->assertNull(RecordLinks::eventAddress(''));
        $this->assertNull(RecordLinks::eventAddress('open-house-call-0917-123-4567'), 'not an address the output lock would break');
    }

    public function test_an_agents_event_has_the_address_where_it_is_shown_and_a_second_one_when_it_is_on_both(): void
    {
        $both = ['on_main' => true, 'on_agent_page' => true, 'page_slug' => 'juan-agent'];
        $page = ['on_main' => false, 'on_agent_page' => true, 'page_slug' => 'juan-agent'];
        $main = ['on_main' => true, 'on_agent_page' => false, 'page_slug' => 'juan-agent'];
        $nowhere = ['on_main' => false, 'on_agent_page' => false, 'page_slug' => null];

        // The events page's address wins when the event is there; the agent's own page's is the other, and the only one when it is only there.
        $this->assertSame(self::SITE.'/events/open-house', RecordLinks::eventAddress('open-house', $both));
        $this->assertSame(self::SITE.'/website/juan-agent/events/open-house', RecordLinks::eventAlsoAt('open-house', $both));
        $this->assertSame(self::SITE.'/events/open-house', RecordLinks::eventAddress('open-house', $main));
        $this->assertNull(RecordLinks::eventAlsoAt('open-house', $main));
        $this->assertSame(self::SITE.'/website/juan-agent/events/open-house', RecordLinks::eventAddress('open-house', $page));
        $this->assertNull(RecordLinks::eventAlsoAt('open-house', $page));
        $this->assertNull(RecordLinks::eventAddress('open-house', $nowhere), 'no page shows it');
        $this->assertNull(RecordLinks::eventAlsoAt('open-house', null), 'a company event has one address');

        // Everyone else's link to it is its public page, only once it is public, at that address.
        $this->assertSame(self::SITE.'/website/juan-agent/events/open-house', RecordLinks::eventPublicPage('open-house', true, $page));
        $this->assertNull(RecordLinks::eventPublicPage('open-house', false, $page));
        $this->assertSame(self::SITE.'/website/juan-agent/events/open-house', RecordLinks::companyEvent(McpRole::TeamLeader, 4, 'open-house', true, false, $page));
        $this->assertNull(RecordLinks::companyEvent(McpRole::TeamLeader, 4, 'open-house', true, false, $nowhere));
        $this->assertSame(self::SITE.'/agent/events?edit=4', RecordLinks::companyEvent(McpRole::Agent, 4, 'open-house', true, true, $page), 'the maker still opens the editor');

        // A page address the output lock would break is not given.
        $this->assertNull(RecordLinks::eventAddress('open-house', ['on_main' => false, 'on_agent_page' => true, 'page_slug' => 'juan-0917-123-4567']));

        // The pages the website serves for it.
        $this->assertSame(self::SITE.'/website/juan-agent', McpLinks::agentWebsite('juan-agent'));
        $this->assertSame(self::SITE.'/website/juan-agent/events/open-house', McpLinks::agentWebsiteEvent('juan-agent', 'open-house'));
        $this->assertSame(self::SITE.'/website/a%2Fb/events/c%3Fd', McpLinks::agentWebsiteEvent('a/b', 'c?d'), 'each is one path segment');
        $this->assertSame(self::SITE.'/agent/page-builder', McpLinks::websiteBuilder());
    }

    public function test_a_team_opens_the_agents_list_narrowed_to_it_or_the_leaders_team_members_page(): void
    {
        $this->assertSame(self::SITE.'/admin/agents-teams/agents?team_id=3&team_name=Alpha%20Cebu', RecordLinks::team(McpRole::Admin, 3, 'Alpha Cebu'));
        $this->assertSame(self::SITE.'/admin/agents-teams/agents?team_id=3', RecordLinks::team(McpRole::Admin, 3));
        $this->assertSame(self::SITE.'/agent/team-activity/team-members', RecordLinks::team(McpRole::TeamLeader, 3, 'Alpha Cebu', led: true));

        // A team that is not theirs, and an agent who leads none: there is no page for a team.
        $this->assertNull(RecordLinks::team(McpRole::TeamLeader, 3, 'Alpha Cebu'));
        $this->assertNull(RecordLinks::team(McpRole::Agent, 3, 'Alpha Cebu'));
        $this->assertNull(RecordLinks::team(McpRole::Agent, 3, 'Alpha Cebu', led: true));
        $this->assertNull(RecordLinks::team(McpRole::Admin, 0, 'Alpha Cebu'));
    }

    public function test_the_two_page_builders_it_adds_take_only_a_plain_number(): void
    {
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing=9', McpLinks::listingView(McpRole::Admin, 9));
        $this->assertSame(self::SITE.'/agent/listing-audit-queue?listing=9', McpLinks::listingView(McpRole::TeamLeader, 9));
        $this->assertSame(self::SITE.'/admin/agents-teams/agents?team_id=3&team_name=A%20%26%20B', McpLinks::adminTeamAgents(3, "  A &\n B "));
        $this->assertSame(self::SITE.'/admin/agents-teams/agents?team_id=3', McpLinks::adminTeamAgents(3, '   '));

        foreach ([
            fn () => McpLinks::listingView(McpRole::Admin, 0),
            fn () => McpLinks::listingView(McpRole::Agent, 9),
            fn () => McpLinks::adminTeamAgents(0, 'Alpha'),
        ] as $make) {
            try {
                $make();
                $this->fail('A link was made from something that is not a record a page opens.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ── A link that survives the last lock ──────────────────────────────────

    public function test_an_address_the_output_lock_would_break_is_never_given(): void
    {
        $broken = McpLinks::listing(self::PHONE_SLUG);

        // The premise: the lock blanks the number inside the address, so the address as built would arrive broken.
        $this->assertNotSame($broken, McpOutput::text($broken));
        $this->assertStringContainsString('[number removed]', McpOutput::text($broken));

        $this->assertSame('https://example.test/condo-in-cebu', RecordLinks::safe('https://example.test/condo-in-cebu'));
        $this->assertNull(RecordLinks::safe($broken));
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing=7', RecordLinks::safe($broken, McpLinks::listingView(McpRole::Admin, 7)));
        $this->assertNull(RecordLinks::safe($broken, $broken), 'a fallback that would break is not given either');
        $this->assertNull(RecordLinks::safe(null));
        $this->assertNull(RecordLinks::safe(''));
        $this->assertSame(self::SITE.'/x', RecordLinks::safe(null, self::SITE.'/x'));

        // A listing on the website whose page address holds a number: the dashboard page by its id, or nothing.
        $this->assertSame(self::SITE.'/admin/listing-audit-queue?listing=7', RecordLinks::listing(McpRole::Admin, 7, self::PHONE_SLUG, true));
        $this->assertSame(self::SITE.'/agent/create-listing?edit=7', RecordLinks::listing(McpRole::Agent, 7, self::PHONE_SLUG, true, own: true));
        $this->assertSame(self::SITE.'/agent/listing-audit-queue?listing=7', RecordLinks::listing(McpRole::TeamLeader, 7, self::PHONE_SLUG, true, led: true));
        $this->assertNull(RecordLinks::listing(McpRole::Agent, 7, self::PHONE_SLUG, true));

        // Its inquiry: the thread by the chat's id alone, which the website opens the same.
        $this->assertSame(self::SITE.'/inbox/chat-77', RecordLinks::thread(self::PHONE_SLUG, 77));
        // A page address that ends in digits which, with the chat's id after them, read like a number.
        $this->assertSame(self::SITE.'/inbox/chat-4567', RecordLinks::thread('lot-for-sale-0917-123', 4567));

        // An agent whose name holds a number: the profile by the id alone.
        $this->assertSame(self::SITE.'/agents/12', RecordLinks::agent(McpRole::Agent, 12, 'maria-0917-123-4567-12', true));

        // An event's public page has no address by id: none is given.
        $this->assertNull(RecordLinks::eventPublicPage('open-house-call-0917-123-4567', true));
        $this->assertNull(RecordLinks::companyEvent(McpRole::Agent, 4, 'open-house-call-0917-123-4567', true));

        // A team's name is only the chip's label: without it the page shows the same team.
        $this->assertSame(self::SITE.'/admin/agents-teams/agents?team_id=3', RecordLinks::team(McpRole::Admin, 3, 'Alpha-09171234567'));
    }

    public function test_every_link_it_gives_is_on_the_websites_own_address_and_passes_the_output_lock_unchanged(): void
    {
        $links = 0;

        foreach (McpRole::cases() as $role) {
            foreach ($this->everyLink($role) as $what => $link) {
                $links++;
                $this->assertStringStartsWith(self::SITE.'/', $link, "{$role->value}: {$what}");
                $this->assertSame($link, McpOutput::text($link), "{$role->value}: {$what}");
                $this->assertSame(['link' => $link], McpOutput::clean(['link' => $link]), 'the key itself is one the lock keeps');

                $parts = parse_url($link);
                $this->assertArrayNotHasKey('fragment', $parts, $link);
                $this->assertArrayNotHasKey('user', $parts, $link);
                $this->assertDoesNotMatchRegularExpression('/(key|token|secret|code|password|otp|auth|session)/i', (string) ($parts['query'] ?? ''), $link);
            }
        }

        $this->assertGreaterThan(25, $links);

        // A local setup that points the consent page at its own website points every link too.
        config(['fhmcp.consent_url' => 'http://localhost:3131/connect/claude']);

        foreach ($this->everyLink(McpRole::TeamLeader) as $link) {
            $this->assertStringStartsWith('http://localhost:3131/', $link);
        }
    }

    // ── The pages are the website's, and the ones the guides name ───────────

    public function test_every_page_it_points_to_is_a_page_of_the_website(): void
    {
        $admin = $this->routes('admin-routes.json');
        $agent = $this->routes('agent-routes.json');

        foreach (McpRole::cases() as $role) {
            foreach ($this->everyLink($role) as $what => $link) {
                $path = (string) parse_url($link, PHP_URL_PATH);

                // A listing's public page is the one address at the root of the website: a single segment, its slug.
                if (str_starts_with($what, 'listing on the website')) {
                    $this->assertMatchesRegularExpression('#^/[a-z0-9-]+$#', $path, $what);

                    continue;
                }

                $routes = str_starts_with($path, '/admin') ? $admin : $agent;

                $this->assertTrue($this->served($path, $routes), "{$role->value}: {$what} points to {$path}, which is not a page of the website");
            }
        }

        // The matching itself.
        $this->assertTrue($this->served('/admin/agents/12', $admin));
        $this->assertFalse($this->served('/admin/listing-audit', $admin));
        $this->assertFalse($this->served('/agent/listing-audit-queue', $admin));
        $this->assertTrue($this->served('/inbox/chat-77', $agent));
    }

    public function test_the_open_topic_of_each_guide_names_the_dashboard_pages_it_points_to_and_no_other(): void
    {
        foreach (McpRole::cases() as $role) {
            $topic = $role === McpRole::Admin ? SiteKnowledge::topic('open') : AgentKnowledge::topic('open', $role);
            $named = array_values(array_unique(array_column($topic['pages'], 'path')));
            sort($named);

            // The pages of the person's own dashboard that a record's link opens: the public pages (a listing's, a profile,
            // an event's, the thread's address before the website sends it on) and a page for one agent are said in words.
            $pointed = [];

            foreach ($this->everyLink($role) as $link) {
                $path = (string) parse_url($link, PHP_URL_PATH);

                if (preg_match('#^/(?:admin|agent)/#', $path) === 1 && preg_match('#/\d+$#', $path) !== 1) {
                    $pointed[$path] = true;
                }
            }

            // The thread's address is sent on to the person's own inbox, which is the page the guide names for it.
            $pointed[$role === McpRole::Admin ? '/admin/listing-inquiries' : '/agent/listing-inquiries'] = true;

            $pointed = array_keys($pointed);
            sort($pointed);

            $this->assertSame($pointed, $named, "the open topic for {$role->value} and RecordLinks have drifted apart");

            // And it says, in words, where each kind of record opens.
            $said = mb_strtolower(implode(' ', $topic['how']));

            foreach (['listing', 'agent', 'inquiry', 'lead', 'event', 'team'] as $kind) {
                $this->assertStringContainsString($kind, $said, "the open topic for {$role->value} does not say where a {$kind} opens");
            }

            // Words, not address templates: nobody is taught to build an address.
            $this->assertDoesNotMatchRegularExpression('/[?=]|\{[a-z_]+\}|team_id/', implode(' ', $topic['how']), $role->value);
        }
    }

    /**
     * Every link RecordLinks gives a role, by what it is for: each kind of record in each state that changes the answer.
     * Nulls (a record with no page for this person) are left out.
     *
     * @return array<string, string>
     */
    private function everyLink(McpRole $role): array
    {
        $links = [];

        foreach ([[false, false], [true, false], [false, true]] as [$own, $led]) {
            $who = $own ? 'own' : ($led ? 'led' : 'other');

            $links["listing on the website ({$who})"] = RecordLinks::listing($role, 7, 'condo-in-cebu', true, $own, $led);
            $links["listing not on the website ({$who})"] = RecordLinks::listing($role, 7, 'condo-in-cebu', false, $own, $led);
            $links["listing with a broken address ({$who})"] = RecordLinks::listing($role, 7, self::PHONE_SLUG, true, $own, $led);
            $links["event published ({$who})"] = RecordLinks::companyEvent($role, 4, 'open-house', true, $own);
            $links["event hidden ({$who})"] = RecordLinks::companyEvent($role, 4, 'open-house', false, $own);
        }

        foreach ([true, false] as $led) {
            foreach ([true, false] as $public) {
                $links['agent '.($public ? 'active' : 'inactive').($led ? ' (led)' : '')] = RecordLinks::agent($role, 12, 'maria-santos-12', $public, $led);
            }

            $links['agent with a broken address'.($led ? ' (led)' : '')] = RecordLinks::agent($role, 12, 'maria-0917-123-4567-12', true, $led);
            $links['team'.($led ? ' (led)' : '')] = RecordLinks::team($role, 3, 'Alpha Cebu', $led);
        }

        $links['thread'] = RecordLinks::thread('condo-in-cebu', 77);
        $links['thread with no listing'] = RecordLinks::thread(null, 77);
        $links['thread with a broken address'] = RecordLinks::thread(self::PHONE_SLUG, 77);
        $links['buyer lead'] = RecordLinks::lead($role, 5, 'buyer');
        $links['seller lead'] = RecordLinks::lead($role, 5, 'seller');

        return array_filter($links, fn (?string $link): bool => $link !== null);
    }

    /** @return list<string> the page routes of one side of the website, as its `npm run routes:*` lists them */
    private function routes(string $file): array
    {
        $json = json_decode((string) file_get_contents(base_path('tests/Fixtures/'.$file)), true);

        $this->assertIsArray($json);
        $this->assertIsArray($json['paths']);

        return $json['paths'];
    }

    /**
     * Whether the website serves this address: a route as it is written, or a dynamic one ("/admin/agents/[id]") with any
     * value in its place. The guides' own tests hold a hub's tiles tighter; no link made here is a tile.
     *
     * @param  list<string>  $routes
     */
    private function served(string $path, array $routes): bool
    {
        if (in_array($path, $routes, true)) {
            return true;
        }

        $wanted = explode('/', $path);

        foreach ($routes as $route) {
            $segments = explode('/', $route);

            if (count($segments) !== count($wanted) || ! str_contains($route, '[') || str_contains($route, '[[')) {
                continue;
            }

            // A hub's [tile] page lists its ids as pages of their own, so it is not a wildcard.
            $parent = implode('/', array_slice($segments, 0, -1)).'/';
            $expanded = array_filter($routes, fn (string $other): bool => str_starts_with($other, $parent) && ! str_contains($other, '[') && substr_count($other, '/') === count($segments) - 1);

            if ($expanded !== []) {
                continue;
            }

            foreach ($segments as $i => $segment) {
                if (preg_match('/^\[[A-Za-z0-9_]+\]$/', $segment) !== 1 && $segment !== $wanted[$i]) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }
}
