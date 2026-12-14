<?php

namespace App\Mcp\Support;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\TeamLeaderPolicy;
use App\Mcp\Servers\FilipinoHomesServer;
use App\Models\Agent;
use App\Services\FhOne\BreakdownService;
use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\Reports\Executive\MetricRegistry;
use App\Services\Reports\Executive\ReportRange;
use App\Support\Briefs;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use ReflectionClass;

/**
 * What the AI is told about how the Filipino Homes website works for an agent and a team leader: the knowledge behind
 * the "topic" of my_guide and team_guide, the way SiteKnowledge is the knowledge behind the admin's fh_site_guide.
 *
 * It is plain data, written once and read by the tool, and it touches no database. A guide that is only words has no
 * reason to run a query, and a guide that cannot run one cannot leak a record. The one place it says something about
 * the person is the "links" topic, and there the caller hands in what a reader found (OwnBriefLink: the slug and
 * whether it works, or nothing); this class never looks, and nothing here can make a link.
 *
 * The rules it is written under are SiteKnowledge's, for the agent's side of the website (the portal at /agent, which
 * a team leader uses too, with a Team group added):
 *
 *  - Only what the code shows. Every statement was read in the website's pages and menu (src/app/(user)/agent,
 *    Sidebar.tsx) or in the API's models, jobs and config, and where the code holds the fact in a constant (the
 *    agent statuses, the dormancy days, the brief steps, the lead grades, the day a number's data starts) the text
 *    reads it from there. What could not be checked in code is left out.
 *  - Short plain sentences, in the words the website uses for its pages, so what the AI says matches what the person
 *    sees on screen. Wording for agents stays minimal and professional.
 *  - No contact detail of anyone, and no key or address that would sign someone in. A page is named by its route and
 *    linked through McpLinks, which refuses anything that is not an agent page or one of the few public ones.
 *  - Every page it names is checked against the website's own list of routes (tests/Fixtures/agent-routes.json, made
 *    by `npm run routes:agent` in the website repo), so a page that is renamed there fails a test here instead of
 *    becoming a dead link in an answer.
 *  - It never promises a tool the server does not have. The tools of this side are listed here once, by what each
 *    answers (TOOLS), and a name that FilipinoHomesServer does not carry is left out of every line and every example,
 *    so a tool built later appears in the guide the day it is added to the server, and not before.
 *
 * A topic is: a title and a one-line summary (the index), the steps and facts (how), the pages with their links
 * (pages) and example questions the other tools can then answer (ask). The "team" topic is a team leader's alone.
 */
final class AgentKnowledge
{
    /** @var array<string, array{0: string, 1: string}> topic => [title, one-line summary], in the order the index shows them */
    private const META = [
        'overview' => ['The agent portal: layout', 'The menu, what the Dashboard shows and where each page is.'],
        'listings' => ['Your listings', 'Create and edit a listing, status and visibility, marking one sold, audit and Authority to Sell.'],
        'inquiries' => ['Inquiries and messages', 'Your inbox, approval, replying, and what "unanswered" means.'],
        'leads' => ['Leads and the buyer grade', 'What counts as a lead, where yours are and how a buyer is graded.'],
        'links' => ['Your Buyers & Sellers Link', 'Your own buyer and seller links, how the brief works and where briefs land.'],
        'events' => ['Your events', 'Events you create, their public page, sign-ups and photos.'],
        'resources' => ['Tools in your menu', 'Website Builder, Business Card, ATS Form, Buyer Form, feedback, training and NATCON.'],
        'numbers' => ['How your numbers are counted', 'Days, "as of now" numbers, where data starts and how a number is split.'],
        'ai' => ['Claude and your account', 'Connecting Claude, and what it can do for you.'],
        'tools' => ['The tools of this connection', 'Each tool that is yours, and which are open to you right now.'],
        'open' => ['Opening a record', 'Which page opens a listing, an agent, an inquiry, a lead, an event or a team.'],
    ];

    /** A team leader's one more topic, shown after the others. */
    private const TEAM = ['team' => ['Your team', 'The Team pages, approving a member\'s inquiry, auditing and the team\'s numbers.']];

    /** The words the website uses for the three positions of an AI switch (System Settings > AI access), by the mode that holds them. */
    private const EVERYONE = 'Everyone';

    /** The name of the switch that lets Claude prepare listings, as the website's AI access card says it. */
    private const PREPARES = 'Claude prepares listings';

    /**
     * The tools of this side of the connection, by what each answers: name => [who is offered it, what it answers].
     * "agent" is for an agent and a team leader, "agent_only" for an agent alone (a team leader has team_guide in its
     * place) and "team" for a team leader alone. Several are built beside this one and are not on every server yet:
     * a name the server does not carry is left out (onServer()), and one it carries but has not opened to this person
     * is listed as closed with its reason (isOpen(), reasonClosed()).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const TOOLS = [
        'my_guide' => ['agent_only', 'what you can ask, and how the website works'],
        'team_guide' => ['team', 'what you can ask of your team, and how the website works'],
        'my_metrics_catalog' => ['agent', 'the numbers that can be asked, each with its id'],
        'my_metric' => ['agent', 'one of your numbers for some days'],
        'my_metric_breakdown' => ['agent', 'a number split by place, project, property type or category'],
        'my_metric_records' => ['agent', 'the records behind a number, a page at a time'],
        'my_lookup' => ['agent', 'the id of a place, project or property type from part of its name'],
        'my_events' => ['agent', 'the events you created'],
        'my_event_prepare' => ['agent', 'save a new event (not public yet), or prepare a change to one of yours that you confirm on the website'],
        'my_save_reply_draft' => ['agent', 'a reply to one of your inquiries, saved as a draft you read, edit and send on the website'],
        'my_reply_prepare' => ['agent', 'a reply to one of your inquiries or direct messages, shown in a box in the chat with the last messages: you read it, edit it and press Send there'],
        'my_reply_confirm' => ['agent', 'sends the reply you prepared, after you say yes in the chat and press Allow on Claude\'s own dialog'],
        'my_listing_change_prepare' => ['agent', 'prepare marking one of your listings sold, rented or leased, making it public or private, or changing its price, which you confirm on the website'],
        'my_actions' => ['agent', 'what became of the changes and reply drafts prepared for you: waiting, made, cancelled or run out'],
        'save_listing_draft' => ['agent', 'prepare a listing from a flyer, a description or one of your seller leads, to finish on the website'],
        'my_listing_drafts' => ['agent', 'your prepared listings and what each still needs'],
        'my_inbox' => ['agent', 'what needs a reply, what is unread, and one thread'],
        'my_messages' => ['agent', 'your own direct messages: the ones people sent you and the ones you started, what is unread or waiting for your reply, and one thread'],
        'my_leads' => ['agent', 'your leads, the hottest first, and one lead in full'],
        'my_listings' => ['agent', 'your listings that need attention, audit notes and Authority to Sell days left'],
        'my_listing_quality' => ['agent', 'what to fix on your listings (photos, description, map pin, price, Authority to Sell, title), and one listing in full'],
        'my_find_listings' => ['agent', 'live listings that fit a client, to forward'],
        'my_market_prices' => ['agent', 'the price and the price per square meter for a place and type'],
        'my_today' => ['agent', 'your day in one answer'],
        'team_roster' => ['team', 'the teams you lead and who is in each'],
        'team_metrics_catalog' => ['team', 'the numbers that can be asked of your team'],
        'team_metric' => ['team', 'one of your team\'s numbers for some days'],
        'team_metric_breakdown' => ['team', 'your team\'s number split by member, place, project, type or category'],
        'team_metric_records' => ['team', 'the records behind your team\'s number'],
        'team_inbox' => ['team', 'your team\'s inquiries waiting for approval or for a reply'],
        'team_listings' => ['team', 'your team\'s listings that need attention'],
        'team_listing_quality' => ['team', 'what to fix on your team\'s listings, by member'],
        'team_today' => ['team', 'your team\'s day in one answer'],
    ];

    /**
     * The switch each tool is expected to sit behind, for the tools another branch builds: used only to say why a tool is
     * closed to this person, and only when Capability::tools() does not name the tool itself. Whether a tool is open is
     * always the tool's own answer (isOpen()), never this.
     *
     * @var array<string, Capability>
     */

    /** The capability whose switch opens a tool, when one does (Capability::tools() is the list). */
    private static function switchOf(string $name): ?Capability
    {
        foreach (Capability::cases() as $capability) {
            if (in_array($name, $capability->tools(), true)) {
                return $capability;
            }
        }

        return null;
    }

    /** @var array<string, class-string>|null */
    private static ?array $serverTools = null;

    /** @return list<string> the topics for this role, in the order the index shows them */
    public static function keys(McpRole $role): array
    {
        return array_keys(self::meta($role));
    }

    public static function has(string $topic, McpRole $role): bool
    {
        return isset(self::meta($role)[$topic]);
    }

    /**
     * Every topic with its title and one-line summary: what the guide adds to its answer without a topic.
     *
     * @return list<array{topic: string, title: string, summary: string}>
     */
    public static function index(McpRole $role): array
    {
        $index = [];

        foreach (self::meta($role) as $key => [$title, $summary]) {
            $index[] = ['topic' => $key, 'title' => $title, 'summary' => $summary];
        }

        return $index;
    }

    /**
     * One topic in full: its steps and facts, its pages with their links, and example questions.
     *
     * @param  array{slug: string, active: bool}|null  $ownLink  what a reader found of this person's own Buyers & Sellers Link, for the "links" topic (null: they have none yet)
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when there is no such topic for this role
     */
    public static function topic(string $topic, McpRole $role, ?array $ownLink = null): array
    {
        if (! self::has($topic, $role)) {
            throw new InvalidArgumentException('There is no such topic.');
        }

        $body = self::body($topic, $role);

        $answer = [
            'topic' => $topic,
            'title' => self::meta($role)[$topic][0],
            'summary' => self::meta($role)[$topic][1],
            'how' => array_values(array_filter($body['how'], static fn (?string $line): bool => $line !== null)),
            'pages' => array_map(self::page(...), $body['pages']),
            'ask' => array_values(array_filter(array_map(fn (array $ask): ?array => self::ask($ask, $role), $body['ask']))),
            'see_also' => $body['see_also'],
        ];

        if ($topic === 'links') {
            $answer = self::withOwnLink($answer, $ownLink);
        }

        return $answer;
    }

    /**
     * Every page route the guide names for this role, once each and sorted, as the website has them (no address, no
     * options): what the tests hold against the website's own list of routes. The two public pages of a Buyers &
     * Sellers Link are here as the website writes them ("/buy-with/[slug]").
     *
     * @return list<string>
     */
    public static function paths(McpRole $role): array
    {
        $paths = ['/buy-with/[slug]' => true, '/sell-with/[slug]' => true];

        foreach (self::keys($role) as $topic) {
            foreach (self::body($topic, $role)['pages'] as $page) {
                $paths[$page[1]] = true;
            }
        }

        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * The tools this guide can name for a role, by what each answers: the ones the server carries, whoever may be shown
     * them. A tool that is only a plan elsewhere is not in it.
     *
     * @return array<string, string> name => what it answers
     */
    public static function toolsOnServer(McpRole $role): array
    {
        $tools = [];

        foreach (self::TOOLS as $name => [$audience, $about]) {
            if (self::onServer($name) && self::offeredTo($audience, $role)) {
                $tools[$name] = $about;
            }
        }

        return $tools;
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function meta(McpRole $role): array
    {
        return $role === McpRole::TeamLeader ? self::META + self::TEAM : self::META;
    }

    /**
     * @return array{how: list<string|null>, pages: list<array<int, mixed>>, ask: list<array<int, string>>, see_also: list<string>}
     */
    private static function body(string $topic, McpRole $role): array
    {
        $leader = $role === McpRole::TeamLeader;

        return match ($topic) {
            'overview' => self::overviewTopic($leader),
            'listings' => self::listingsTopic($leader),
            'inquiries' => self::inquiriesTopic($leader),
            'leads' => self::leadsTopic($leader),
            'links' => self::linksTopic(),
            'events' => self::eventsTopic(),
            'resources' => self::resourcesTopic(),
            'numbers' => self::numbersTopic($leader),
            'ai' => self::aiTopic($leader),
            'tools' => self::toolsTopic($role),
            'open' => self::openTopic($leader),
            'team' => self::teamTopic(),
        };
    }

    /**
     * A page as the answer gives it: where it is, what it is for, and the link that opens it.
     *
     * @param  array<int, mixed>  $page  [label, route, what it is for, options the page reads from its address]
     * @return array{label: string, path: string, link: string, about: string}
     */
    private static function page(array $page): array
    {
        return [
            'label' => $page[0],
            'path' => $page[1],
            'link' => str_starts_with($page[1], '/agent') ? McpLinks::agentPortalPage($page[1], $page[3] ?? []) : McpLinks::publicPage($page[1]),
            'about' => $page[2],
        ];
    }

    /**
     * An example question: the tool that answers it, and for a number the metric id and the split. One that names a tool
     * this person is not offered right now (the server does not have it, or it is closed to them) is left out, so the
     * guide never offers a question their tools would refuse.
     *
     * @param  array<int, string>  $ask  [question, tool, metric, split]
     * @return array<string, string>|null
     */
    private static function ask(array $ask, McpRole $role): ?array
    {
        if (! self::offered($ask[1], $role)) {
            return null;
        }

        return array_filter(['question' => $ask[0], 'tool' => $ask[1], 'metric' => $ask[2] ?? null, 'by' => $ask[3] ?? null]);
    }

    /** @param  array<string, mixed>  $answer */
    private static function withOwnLink(array $answer, ?array $ownLink): array
    {
        $buyers = null;
        $sellers = null;

        if ($ownLink !== null) {
            try {
                $buyers = McpLinks::buyWith($ownLink['slug']);
                $sellers = McpLinks::sellWith($ownLink['slug']);
            } catch (InvalidArgumentException) {
                // A slug the website would not have made: it is not shown as an address.
            }
        }

        $answer['your_links'] = $ownLink === null
            ? ['made' => false, 'note' => 'You have no Buyers & Sellers Link yet. It is made the first time you open the Buyers & Sellers Link page of your portal; nothing here makes one.']
            : ['made' => true, 'works' => $ownLink['active'], 'for_buyers' => $buyers, 'for_sellers' => $sellers];

        return $answer;
    }

    // ── The topics ───────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function overviewTopic(bool $leader): array
    {
        $blocked = implode(', ', array_diff(Agent::STATUSES, ['active']));

        return [
            'how' => [
                'The agent portal lives under /agent. It is for an active agent: a link asks the person to sign in, and an account that is switched off ('.$blocked.') gets a notice in place of the portal, with a way to ask for it back when it was deactivated.',
                'The left menu has a Create Listing button, then Dashboard, My Inquiries, My Messages and My Listings; then'.($leader ? ' the Team group (see team); then' : '').' Website Builder, Business Card, ATS Form, Buyer Form, Buyers & Sellers Link, Events, NATCON 2026, My Feedback, the AI page (while an AI is open to you) and Training Videos. The profile menu at the top has Profile, My Page (your published page), Edit Profile and Logout.',
                'The Dashboard shows your listings by status, visibility, category and Authority to Sell, your total views, your inquiries (pending, active, closed; today and this month against last) and your listings by type.',
                'The inbox and the Website Builder hide the left menu to give the page room'.($leader ? ', and so does the audit workspace' : '').'; the Dashboard link in the top bar goes back.',
                'The search box in the top bar finds your dashboard pages by name.',
                'Business Card and ATS Form open as windows from the menu; they have no page of their own.',
                $leader ? 'Your portal is the agent portal with the Team group added, and every Team page is a page of it.' : null,
            ],
            'pages' => array_merge([
                ['Dashboard', '/agent', 'your listings, views and inquiries at a glance'],
                ['Create Listing', '/agent/create-listing', 'the form for a new listing'],
                ['My Listings', '/agent/my-listings', 'your listings, with filters and counts'],
                ['My Inquiries', '/agent/listing-inquiries', 'clients\' inquiries on your listings', ['tab' => 'inquiries', 'scope' => 'mine']],
                ['My Messages', '/agent/listing-inquiries', 'clients\' direct messages to you', ['tab' => 'messages', 'scope' => 'mine']],
                ['Buyers & Sellers Link', '/agent/buyers-link', 'your two links, and the briefs sent through them'],
                ['Events', '/agent/events', 'your company events'],
                ['Profile', '/agent/profile', 'your profile'],
            ], $leader ? [['Team Activity', '/agent/team-activity', 'the team leader\'s hub']] : []),
            'ask' => [
                ['What can I ask you about my work?', $leader ? 'team_guide' : 'my_guide'],
                ['What does my day look like?', $leader ? 'team_today' : 'my_today'],
                ['How many listings do I have live right now?', 'my_metric', 'listings.live'],
            ],
            'see_also' => $leader ? ['resources', 'team'] : ['resources', 'listings'],
        ];
    }

    /** @return array<string, mixed> */
    private static function listingsTopic(bool $leader): array
    {
        return [
            'how' => [
                'Create Listing opens the form, and the same form edits a listing (Edit Listing in the Manage window). Its steps are Details (with the ATS expiry date and files), Attributes, Location, Images and SEO; a listing in the Assume Balance category has an Assume Terms step after Attributes. A listing\'s web address is made once and does not change when the title is edited.',
                'The categories are For Sale, For Rent, Foreclosed and Assume Balance (pasalo). The price of an Assume Balance listing is the cash-out: what the buyer pays the current owner up front.',
                'On a listing card the ••• button opens Manage Listing: Flyers, Just Listed / Sold and Reels, Edit Listing, Page Visibility, the listing\'s status and ATS, and Delete Listing at the bottom.',
                'Status is Active, Sold, Rented or Leased. To mark one, pick the status, give the date (required) and an optional remark, then Update Status.',
                'Visibility is Public or Private. A private listing shows only in your dashboard. A public listing shows on the website only while your account is active.',
                'My Listings filters by status, category, type, ATS, visibility and verification, searches by title, location or code, and sorts by most inquiries, most views or newest.',
                'Audit: an auditor gives a listing Verified, Fully Verified (every checklist item confirmed), Flagged (issues found) or Pending Re-audit; one never audited is Not Audited. You see the status on the card and can filter by it. On a flagged listing the form shows the auditor\'s notes and checklist at the bottom of every step.',
                'A listing goes to Pending Re-audit when you edit it while it is flagged, when you change the price of a Verified or Fully Verified one, or when its ATS expires. Verified and Flagged email you; Fully Verified sends a push only.',
                'ATS (Authority to Sell) is Pending, Approved, Expired or Rejected. A new listing starts Pending, and any change to its ATS files, expiry date or your ATS note puts it back to Pending. Past its expiry date it becomes Expired. Only an admin sets the status: the card shows it, with the expiry date, the admin\'s remarks and your note.',
                'A prepared listing from Claude is not a listing. It waits on My Listings and on the AI page; open it, add the photos, the ATS file and the map pin, and press Create.',
                $leader ? 'The listings of your team are on Team Listings and Audit Team Listings (see team).' : null,
                self::line('my_listings', 'my_listings lists your listings that need attention: flagged, awaiting re-audit, or with the ATS about to expire.'),
                self::line('my_listing_quality', 'my_listing_quality says what to fix on your live listings: fewer than 5 photos, no main photo, a short description, a map pin that is missing or wrong, no city, no area, a price the website does not accept, no amenities, an ATS that is missing, expired or ending, and a title outside 5 to 18 words, in capitals, with an exclamation mark, that does not name the place or start with its category phrase, or that is the same as another of your listings (a description another listing has fails too). It lists the listings that fail one check, or opens one with every check and the step of the listing form that fixes it, and links to the Improve My Listings page, where an AI-suggested title or description is asked for.'),
            ],
            'pages' => [
                ['Create Listing', '/agent/create-listing', 'make or edit a listing'],
                ['My Listings', '/agent/my-listings', 'your listings, with filters and counts'],
                ['My Listings: flagged', '/agent/my-listings', 'only your flagged listings', ['verification' => 'flagged']],
                ['My Listings: pending re-audit', '/agent/my-listings', 'only the listings waiting to be audited again', ['verification' => 'pending_review']],
                ['ATS Form', '/agent/authority-to-sell', 'the Authority to Sell form'],
            ],
            'ask' => [
                ['Which of my listings are flagged?', 'my_metric_records', 'audit.flagged'],
                ['Which of my listings wait to be audited again?', 'my_metric_records', 'audit.pending_review'],
                ['Which of my Authorities to Sell expire in the next 30 days?', 'my_metric_records', 'ats.expiring_30d'],
                ['Which of my listings did I say were sold but never marked?', 'my_metric_records', 'claims.sold_unmarked'],
                ['Which of my listings need attention?', 'my_listings'],
                ['What should I fix on my listings: photos, description, title?', 'my_listing_quality'],
                ['Show my prepared listings.', 'my_listing_drafts'],
            ],
            'see_also' => ['inquiries', 'resources'],
        ];
    }

    /** @return array<string, mixed> */
    private static function inquiriesTopic(bool $leader): array
    {
        $assistant = InquiryAiReplyService::DEFAULTS['escalation_after_minutes'];

        return [
            'how' => [
                'A listing inquiry is a conversation a client starts on one of your listings; its status is pending, accepted, rejected or closed. A message is a client writing straight to you from your profile or page, and is accepted at once.',
                'A new inquiry waits as pending until an admin, or the team leader of the agent it is for, accepts or rejects it; only an accepted one reaches you. One sent by an admin or a team leader is accepted at once.',
                'My Inquiries and My Messages are the two tabs of your inbox. The menu shows how many are unread. You reply in the chat there; a client\'s phone number and email address are on the website for you, and are never given to Claude.',
                'From the conversation\'s header you can close an accepted inquiry and reopen a closed one, and block a client from messaging you (they can still contact other agents).',
                'Unanswered means an accepted inquiry that nobody on your side has answered: you, your team leader or an admin. The assistant\'s automatic messages do not count. Answered means a person replied in the FH chat: calls, texts and WhatsApp count only when marked as contacted.',
                'A hanging inquiry is one over 24 hours old that is waiting for approval, was never answered, or has a client waiting for a reply. One that reached you less than 24 hours ago with no reply yet is not hanging: it is counted apart, as waiting under a day.',
                'When the Inquiry FH Assistant is on, it posts a first reply right after approval. If you have not answered after '.$assistant.' minutes (the default), it gives the client the office number, in office hours only.',
                $leader ? 'As a team leader you also approve your members\' pending inquiries, in Team Inquiries (see team).' : null,
                self::line('my_inbox', 'my_inbox lists what needs a reply and what is unread, and opens one thread without marking it read.'),
                self::line('my_messages', 'my_messages is your own Messages page: the direct messages people sent you and the ones you started, what is unread or waiting for your reply, and one thread, without marking it read. It is not your listing inquiries (my_inbox).'),
                self::line('my_save_reply_draft', 'my_save_reply_draft saves a reply Claude wrote for one of your inquiries as a draft. It is not sent: you open the link, the reply is in the message box of that inquiry, and you read it, edit it and press Send on the website.'),
                self::line('my_reply_prepare', 'my_reply_prepare writes a reply to one of your inquiries or direct messages and shows it in a box in the chat, with the last messages. You read it, edit it if you want and press Send in the box. Nothing is sent before that, and Claude cannot send it for you.'),
            ],
            'pages' => [
                ['My Inquiries', '/agent/listing-inquiries', 'clients\' inquiries on your listings', ['tab' => 'inquiries', 'scope' => 'mine']],
                ['My Messages', '/agent/listing-inquiries', 'clients\' direct messages to you', ['tab' => 'messages', 'scope' => 'mine']],
                ['Dashboard', '/agent', 'your inquiries, today and this month'],
            ],
            'ask' => [
                ['What needs a reply right now?', 'my_inbox'],
                ['Which of my inquiries have no reply yet?', 'my_metric_records', 'inquiries.hanging.no_reply'],
                ['What is my median time to a first reply?', 'my_metric', 'inquiries.first_reply_minutes'],
                ['How many inquiries did I get this month?', 'my_metric', 'inquiries.received'],
            ],
            'see_also' => ['leads', 'numbers'],
        ];
    }

    /** @return array<string, mixed> */
    private static function leadsTopic(bool $leader): array
    {
        $grades = implode('; ', array_map(
            static fn (array $grade): string => $grade['label'].' ('.lcfirst($grade['why']).')',
            array_values((array) config('briefs.grade.labels')),
        ));

        return [
            'how' => [
                'A lead is a client who asked about one of your listings, messaged you directly, sent a brief through your Buyers & Sellers Link or registered through one of your Buyer Forms.',
                'Where to see them: My Inquiries and My Messages (chat leads), the Buyers & Sellers Link page (briefs: My buyers and My sellers) and Buyer Form (registrations).',
                'A buyer\'s brief is graded so you know who to call first: '.$grades.'. The grade is worked out from the budget the client chose, when they plan to buy, how they will pay and how ready they are.',
                'Only a buyer\'s brief is graded. A brief shows New for 3 days. The Buyers view filters by budget, timeline and grade; the Sellers view by property and timeline.',
                'A seller\'s brief has the property\'s details and at least '.Briefs::MIN_PHOTOS.' photos. "Create listing from this brief" opens the Create Listing form with the owner\'s answers and photos filled in, and once it is saved the brief says Listed.',
                'A new brief also arrives by email. The page can download the list; a client\'s contact details are on the website for you, and are never given to Claude.',
                self::line('my_leads', 'my_leads lists your leads, the hottest first, and opens one in full; each has a link to its page.'),
            ],
            'pages' => [
                ['Buyers & Sellers Link: buyers', '/agent/buyers-link', 'your buyer briefs, with their grade'],
                ['Buyers & Sellers Link: sellers', '/agent/buyers-link', 'your seller briefs', ['view' => 'sellers']],
                ['Buyer Form', '/agent/buyer-form', 'registration forms with a QR code'],
                ['My Inquiries', '/agent/listing-inquiries', 'clients\' inquiries on your listings', ['tab' => 'inquiries', 'scope' => 'mine']],
            ],
            'ask' => [
                ['Which new buyer leads should I call first?', 'my_leads'],
                ['How many briefs came in through my link this month?', 'my_metric', 'briefs.received'],
                ['How many leads did I get this month, from every source?', 'my_metric', 'leads.all'],
                ['Show the leads nobody answered.', 'my_metric_records', 'leads.waiting'],
            ],
            'see_also' => ['links', 'inquiries'],
        ];
    }

    /** @return array<string, mixed> */
    private static function linksTopic(): array
    {
        $required = static fn (string $kind): string => implode(', ', array_map(
            static fn (string $key): string => (string) config("briefs.{$kind}.questions.{$key}.short"),
            (array) config("briefs.{$kind}.required"),
        ));
        $steps = static fn (string $kind): string => implode(', ', array_column((array) config("briefs.{$kind}.steps"), 'title'));

        return [
            'how' => [
                'Every agent has one permanent Buyers & Sellers Link, made the first time its owner opens the Buyers & Sellers Link page. It has two public pages: /buy-with/{your-name} for buyers and /sell-with/{your-name} for owners who want to sell. Send them on Viber, WhatsApp or Messenger, or show the QR; the page has Copy and Download QR. Your own are in your_links.',
                'A client answers a four-step brief. A buyer\'s steps: '.$steps('buyer').'. A seller\'s steps: '.$steps('seller').'.',
                'Required for a buyer: '.$required('buyer').', and a budget. Required for a seller: '.$required('seller').', where the property is, and at least '.Briefs::MIN_PHOTOS.' photos.',
                'The answers land in My buyers or My sellers on the Buyers & Sellers Link page, and in an email to you. A buyer\'s brief gets a grade (see leads).',
                'A link stops working when its agent\'s account is switched off (any status but active).',
            ],
            'pages' => [
                ['Buyers & Sellers Link', '/agent/buyers-link', 'your two links, the QR and your briefs'],
                ['Buyers & Sellers Link: sellers', '/agent/buyers-link', 'your seller briefs', ['view' => 'sellers']],
            ],
            'ask' => [
                ['How many briefs came in through my link this month?', 'my_metric', 'briefs.received'],
                ['Which new buyer leads should I call first?', 'my_leads'],
            ],
            'see_also' => ['leads', 'resources'],
        ];
    }

    /** @return array<string, mixed> */
    private static function eventsTopic(): array
    {
        return [
            'how' => [
                'Events (in the menu) is the manager for the company events you created: title, description, start and end time, place, a video link and a cover photo. An event can run up to 7 consecutive days, each with its own time and seats. Times are in the event\'s own time zone, Asia/Manila unless changed.',
                'An event you make belongs to you and is added to your own page (My Page), so you need to have made it first, in the Website Builder. An admin sets where agents\' events appear: on your own page only, or wherever each agent chooses: your own page, the Filipino Homes events page, or both. You can still change the events you already made when you have no page.',
                'Each event has a public page with a registration form, on the Filipino Homes events page, on your own page, or on both, depending on where it appears. Its address is made once from the title and never changes, so shared links keep working, and either address opens the event while it is shown somewhere.',
                'An event can be taken off the public site without deleting it (not public), and registration can be closed. An optional capacity limits sign-ups; registration also closes by itself a day after the last day of the event starts (or when it ends, if that is later), and a person can register once per mobile number. The sign-up form asks name, email and mobile number, then the event\'s own questions (up to 20) and who invited the person.',
                'An event card has: who signed up (a list, a CSV and a printable attendance sheet), a QR code for the public page, a raffle drawn from the people who signed up, and edit. An admin deletes an event; you do not.',
                'The raffle is not saved: its winners are gone when the window closes. A cover photo can be a JPEG, PNG or WebP of up to 15 MB.',
                self::line('my_events', 'my_events lists your events with when and where, where each appears, how many days, whether they are public, seats and how many signed up (not who), and says whether you can add an event yet and whether you choose where events appear; with an event_id it opens one in full.'),
                self::line('my_event_prepare', 'my_event_prepare saves a new event to your own page and prepares a change to one of your events: a new event is saved at once, but it is not visible to the public yet and not taking sign-ups yet, so you add its photo and make it public on the Events page, and a change waits for you to open the link and press the button on the website, where you see each field before and after. For a new event Claude first asks for what is missing (the date, the venue, the days, the seats, a video link, extra sign-up questions) and repeats it back; a change to an event changes nothing until you confirm it on the website.'),
            ],
            'pages' => [
                ['Events', '/agent/events', 'create and edit your events; sign-ups, QR code, raffle'],
                ['Website Builder', '/agent/page-builder', 'make your own page, which your events are added to'],
                ['Public events', '/events', 'what visitors see'],
            ],
            'ask' => [
                ['What events do I have coming up?', 'my_events'],
                ['Create an event: Open House at Mandaue, Dec 13 2026, 9am.', 'my_event_prepare'],
            ],
            'see_also' => ['resources', 'overview'],
        ];
    }

    /** @return array<string, mixed> */
    private static function resourcesTopic(): array
    {
        return [
            'how' => [
                'Website Builder designs and publishes your own landing page. My Page, in the profile menu at the top, opens it (or the Website Builder if you have not published one).',
                'Business Card (a shareable digital business card) and ATS Form (an Authority to Sell form to give an owner) open as windows from the menu. The ATS Form page also lists exclusive and non-exclusive forms.',
                'Buyer Form makes registration forms with a QR code to share (at an open house, for one); the registrations are leads (see leads).',
                'My Feedback shows the ratings and reviews clients left for you.',
                'Training Videos are tutorial videos, by category.',
                'NATCON 2026 is the convention\'s poster, story frames, reel maker and gallery for every agent. Awardees and VVIPs also get a frames page.',
                'Profile shows your profile, and Edit Profile changes it. The website asks once a day, optionally, to review it.',
            ],
            'pages' => [
                ['Website Builder', '/agent/page-builder', 'design and publish your landing page'],
                ['ATS Form', '/agent/authority-to-sell', 'the Authority to Sell forms'],
                ['Buyer Form', '/agent/buyer-form', 'registration forms with a QR code'],
                ['My Feedback', '/agent/agent-feedback', 'ratings and reviews from clients'],
                ['Training Videos', '/agent/training-videos', 'tutorials for the dashboard'],
                ['NATCON 2026', '/agent/natcon', 'poster, frames, reel and gallery'],
                ['Edit Profile', '/agent/profile-edit', 'change your profile'],
            ],
            'ask' => [
                ['What can I ask you about my work?', 'my_guide'],
                ['What can I ask you about my team?', 'team_guide'],
            ],
            'see_also' => ['overview', 'links'],
        ];
    }

    /** @return array<string, mixed> */
    private static function numbersTopic(bool $leader): array
    {
        $since = [];

        foreach (MetricRegistry::DATA_SINCE as $source => $day) {
            $since[] = MetricRegistry::DATA_SINCE_LABELS[$source].' from '.$day;
        }

        $mine = self::splits((new AgentPolicy)->dimensions());
        $team = self::splits((new TeamLeaderPolicy)->dimensions());

        return [
            'how' => [
                'Your numbers come from my_metrics_catalog, my_metric, my_metric_breakdown, my_metric_records and my_lookup'.($leader ? ', and your team\'s from the team_ ones' : '').'. Every number is cut to you'.($leader ? ' (my_) or to the teams you lead (team_)' : '').': nobody else\'s are available.',
                'Days are '.ReportRange::TZ.' calendar days, both ends included. With no dates a number covers the last 30 days, and a range can be at most '.ReportRange::MAX_DAYS.' days.',
                'Some numbers are measured over the days asked. Others are "as of now", such as live listings, hanging inquiries and the audit and ATS counts, and do not change with the days. Only the first kind can be compared with the span just before: asking an "as of now" number to compare answers compare_status "not_applicable" with a note, and to see how it moved you ask for it again with the earlier dates.',
                'Data starts on different days: '.implode('; ', $since).'. A range that starts earlier is marked partial.',
                '"Answered" means a person replied in the FH chat (the assistant\'s automatic messages do not count). Calls, texts and WhatsApp count only when marked as contacted, so replies can be undercounted.',
                'A deal is a listing marked sold, rented or leased with a date. FH records no bookings.',
                'Every number has an id such as inquiries.hanging.total. The catalog lists them with what each one counts. Your numbers can be split by '.$mine.($leader ? '; your team\'s also by '.$team : '').', where the number allows it.',
                'No number shows anyone\'s contact details. The records behind a number are listed a page at a time, each with a link.',
            ],
            'pages' => [
                ['Dashboard', '/agent', 'your listings, views and inquiries at a glance'],
                ['My Listings', '/agent/my-listings', 'your listings with counts by status, visibility, audit and ATS'],
            ],
            'ask' => [
                ['What numbers can you report on my work?', 'my_metrics_catalog'],
                ['How many listings did I add this month, compared with last?', 'my_metric', 'listings.added'],
                ['Which of my cities have the most live listings?', 'my_metric_breakdown', 'listings.live', 'city'],
                ['How many of my listings were marked sold this month?', 'my_metric', 'deals.sold'],
                ['Which id is the city of Cebu?', 'my_lookup'],
            ],
            'see_also' => ['tools', 'inquiries'],
        ];
    }

    /** @return array<string, mixed> */
    private static function aiTopic(bool $leader): array
    {
        $records = Capability::Records;

        return [
            'how' => [
                'The AI page in the menu is "Connect to Claude" while Claude is the only AI open to you, and "AI Connections" once there is more than one. It is where you connect your own Claude with your Filipino Homes login, and see or remove your connections. It shows only while the AI switches let you connect one.',
                'What Claude can do for you is in your tools (see tools): '.($leader ? 'the my_ ones are your own work, the team_ ones your team\'s' : 'the my_ ones are your own work').'. It can read your numbers, and your records: your inbox, your leads and your listings.',
                'The records open with the "'.$records->title().'" switch, which an admin sets in System Settings > AI access; for an agent or a team leader it has to be set to '.self::EVERYONE.'. They are Claude\'s alone: another AI is not offered them. A record comes with a link to its page on the website, and never with a phone number or an email address.',
                'Claude can prepare a listing from a flyer or a description. It is not a listing: only you see it, and you finish it on the website (photos, ATS file, map pin) and press Create. That is the "'.self::PREPARES.'" switch.',
                'With the "'.Capability::Actions->title().'" switch on (an admin sets it, and for an agent or a team leader it has to be set to '.self::EVERYONE.'), Claude can save a new event for you that is not visible to the public yet and not taking sign-ups yet (you add the photo and make it public on the website; it is added to your own page, which you need to have), and prepare a change to one of your events, which waits for you to open the link and press the button on the website. It can also write a reply to one of your inquiries as a draft: you open the link, read it in the inquiry\'s message box, edit it and press Send yourself. my_actions tells Claude what became of them.',
                'Everything else Claude only reads. It cannot publish a listing, change or delete one, send a reply to a client by itself, or show anyone\'s phone number or email address.',
            ],
            'pages' => [
                ['AI page', '/agent/ai-connections', 'connect Claude, and your prepared listings'],
                ['My Listings', '/agent/my-listings', 'a prepared listing waits here too'],
            ],
            'ask' => [
                ['What can I ask you about my work?', $leader ? 'team_guide' : 'my_guide'],
                ['Show my prepared listings.', 'my_listing_drafts'],
            ],
            'see_also' => ['tools', 'listings'],
        ];
    }

    /** @return array<string, mixed> */
    private static function toolsTopic(McpRole $role): array
    {
        $open = [];
        $closed = [];

        foreach (self::toolsOnServer($role) as $name => $about) {
            if (self::isOpen($name)) {
                $open[] = $name.' ('.$about.')';
            } else {
                $closed[self::reasonClosed($name)][] = $name;
            }
        }

        $not = [];

        foreach ($closed as $reason => $names) {
            $not[] = implode(', ', $names).' need '.$reason;
        }

        return [
            'how' => [
                $open === [] ? 'No tool is open to you right now.' : 'Open to you right now: '.implode('; ', $open).'.',
                $not === [] ? null : 'Not open to you right now: '.implode('; ', $not).'.',
                'They only read, except the prepared listing (it saves a listing only you can see), my_event_prepare, which saves a new event (not public yet) and prepares a change to one of your events for you to confirm on the website, and my_save_reply_draft or my_reply_prepare, which keep a reply for you to read, edit and send yourself (on the website, or in a box in the chat). my_actions reads what became of them. None shows a phone number or an email address: a record has a link to its page on the website.',
            ],
            'pages' => [
                ['AI page', '/agent/ai-connections', 'connect Claude, and your prepared listings'],
            ],
            'ask' => [
                ['What can I ask you about my work?', $role === McpRole::TeamLeader ? 'team_guide' : 'my_guide'],
                ['Which numbers exist about my inquiries?', 'my_metrics_catalog'],
            ],
            'see_also' => ['ai', 'numbers'],
        ];
    }

    /**
     * Which page opens which kind of record for an agent, and for a team leader: what RecordLinks chooses, in words. It is
     * a reference for explaining a link, never a recipe for making one (an address template would invite exactly that), so
     * the pages are named and the addresses are not spelled out. A test holds this topic and RecordLinks together: a page
     * the code starts linking to has to be named here, and a page named here has to be one the code links to.
     *
     * @return array<string, mixed>
     */
    private static function openTopic(bool $leader): array
    {
        return [
            'how' => [
                'Every record in an answer comes with a link: the page that opens that record for you. The lines below say which page that is, so a link can be explained. An address is not put together from them.',
                'A listing opens on its public page while it is on the website: public, and its agent active. Your own listing that is not on the website (a private one) opens in its edit form: the Create Listing form with the listing in it.',
                $leader ? 'A member\'s listing that is not on the website opens in Audit Team Listings, which shows any listing of your team.' : null,
                'Another agent\'s listing that is not on the website has no page for you: its link is empty.',
                $leader
                    ? 'An agent of your team opens on your page for that member. Any other agent opens on their public profile, which is only there while they are active.'
                    : 'An agent opens on their public profile, which is only there while they are active.',
                $leader
                    ? 'An inquiry opens on its thread in your inbox: your own on the Mine scope, a member\'s on the Moderating scope.'
                    : 'An inquiry opens on its thread in your inbox.',
                'A lead (a buyer\'s or a seller\'s brief) opens on your Buyers & Sellers Link page, on its own view, with that lead open.',
                'An event you made opens in its editor on your Events page. Someone else\'s event opens on its public page, once it is public, at the address where it appears.',
                $leader ? 'A team has no page of its own: a team you lead opens Team Members.' : 'A team has no page of its own.',
                'A record with no page says so: its link is empty.',
            ],
            'pages' => array_merge([
                ['Create Listing', '/agent/create-listing', 'your own listing, open in its edit form'],
                ['My Inquiries', '/agent/listing-inquiries', 'an inquiry\'s thread', ['tab' => 'inquiries', 'scope' => 'mine']],
                ['Buyers & Sellers Link', '/agent/buyers-link', 'a lead, open on its view'],
                ['Events', '/agent/events', 'an event you made, open in its editor'],
            ], $leader ? [
                ['Audit Team Listings', '/agent/listing-audit-queue', 'a member\'s listing, open to read'],
                ['Team Members', '/agent/team-activity/team-members', 'the people of the team you lead'],
            ] : []),
            'ask' => [
                ['List my listings in one town, each with its link.', 'my_metric_records', 'listings.total'],
                ['What needs a reply right now?', 'my_inbox'],
                ['Which of my listings need attention?', 'my_listings'],
            ],
            'see_also' => ['listings', 'inquiries'],
        ];
    }

    /** @return array<string, mixed> */
    private static function teamTopic(): array
    {
        return [
            'how' => [
                'FH has no team-leader role. A team leader is an agent whose membership of an active team is marked as leader, so the Team group shows in the menu while you lead one. A Team page says "You don\'t lead any active team" otherwise.',
                'The Team group has Team Activity, Team Inquiries, Team Messages, Audit Team Listings, Team Listings, Team Agents and Listings Insights.',
                'Team Activity is a hub of three tiles, each its own page: Team Inquiries (active listing inquiries across the team, with replies and silent clients), Listings Audit (the team\'s listings through the audit lens: ATS, audit status, submissions) and Team Members (every member, including those with no activity yet).',
                'Team Inquiries and Team Messages are your inbox on the Moderating scope: the threads of your team\'s agents. My Inquiries and My Messages, on the Mine scope, are the ones you drive yourself.',
                'You accept or reject a member\'s pending inquiry there, several at a time too; only an accepted one reaches the member. An admin can do the same.',
                'Audit Team Listings is the audit queue for your members\' listings, a wide workspace that hides the left menu.',
                'Team Listings is the All Listings page limited to your team\'s listings, opened with the full counts. Team Agents is the Agents page limited to your team, and a row does not open a page of its own.',
                'Listings Insights shows your team\'s listings by type, city and transaction status.',
                'An agent can be on more than one team. The reports count that agent only for the team with the lowest id. If you lead more than one team, say which team a number is for.',
                self::line('team_roster', 'team_roster lists the teams you lead and who is in each, with the ids the team numbers take.'),
                self::line('team_inbox', 'team_inbox lists your team\'s inquiries waiting for approval and for a reply.'),
                self::line('team_listing_quality', 'team_listing_quality says what to fix on your team\'s live listings (photos, description, map pin, price, Authority to Sell, title), how many failed checks each member has, and which listings fail one check. Every answer links to the Team Improvements page.'),
            ],
            'pages' => [
                ['Team Activity', '/agent/team-activity', 'the hub: team inquiries, listings audit, members'],
                ['Team Inquiries', '/agent/listing-inquiries', 'your team\'s inquiries, to accept or reject', ['tab' => 'inquiries', 'scope' => 'moderating']],
                ['Team Messages', '/agent/listing-inquiries', 'direct messages to your team', ['tab' => 'messages', 'scope' => 'moderating']],
                ['Audit Team Listings', '/agent/listing-audit-queue', 'the audit queue for your team\'s listings'],
                ['Team Listings', '/agent/team-listings', 'every listing of your team'],
                ['Team Agents', '/agent/agents', 'the agents of your team'],
                ['Listings Insights', '/agent/listing-insights', 'your team\'s listings by type, city and status'],
            ],
            'ask' => [
                ['Who is in my team?', 'team_roster'],
                ['Which inquiries of my team have no reply after a day?', 'team_metric_records', 'inquiries.hanging.no_reply'],
                ['Which of my members went quiet this month?', 'team_metric_records', 'agents.gone_quiet'],
                ['Which of my team\'s listings are flagged, by member?', 'team_metric_breakdown', 'audit.flagged', 'agent'],
                ['What does my team\'s day look like?', 'team_today'],
                ['Which of my team\'s listings need better photos or titles, by member?', 'team_listing_quality'],
            ],
            'see_also' => ['inquiries', 'numbers'],
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────

    /** A line that names a tool, only when this person is offered the tool right now. */
    private static function line(string $tool, string $line): ?string
    {
        return self::isOpen($tool) ? $line : null;
    }

    /**
     * The server's tools, by name: the classes it carries, whoever may be shown them.
     *
     * @return array<string, class-string>
     */
    private static function serverTools(): array
    {
        if (self::$serverTools === null) {
            self::$serverTools = [];

            foreach ((new ReflectionClass(FilipinoHomesServer::class))->getDefaultProperties()['tools'] as $class) {
                self::$serverTools[app($class)->name()] = $class;
            }
        }

        return self::$serverTools;
    }

    /** Whether the server carries a tool of this name, whoever may be shown it. */
    private static function onServer(string $name): bool
    {
        return isset(self::serverTools()[$name]);
    }

    /** Whether a tool is on the server, is for this role, and is open to the person asking right now. */
    private static function offered(string $name, McpRole $role): bool
    {
        return self::onServer($name) && self::offeredTo(self::TOOLS[$name][0] ?? 'agent', $role) && self::isOpen($name);
    }

    /** Whether a tool is for this role: an agent's for an agent and a team leader, a team's for a team leader alone. */
    private static function offeredTo(string $audience, McpRole $role): bool
    {
        return match ($audience) {
            'team' => $role === McpRole::TeamLeader,
            'agent_only' => $role === McpRole::Agent,
            default => in_array($role, [McpRole::Agent, McpRole::TeamLeader], true),
        };
    }

    /**
     * Whether the tool is listed for the person asking right now: the tool's own answer (its role, its switch, its
     * configuration), which is exactly what tools/list uses, so a tool another branch builds is judged by its own rule.
     */
    private static function isOpen(string $name): bool
    {
        return self::onServer($name) && app(self::serverTools()[$name])->shouldRegister(new Request);
    }

    /** What a closed tool needs, in the words of the website's AI access card. */
    private static function reasonClosed(string $name): string
    {
        $switch = null;

        foreach (Capability::shippedOnes() as $capability) {
            if (in_array($name, $capability->tools(), true)) {
                $switch = $capability;
            }
        }

        $switch ??= self::switchOf($name);

        if ($switch !== null) {
            return 'the "'.$switch->title().'" switch set to '.self::EVERYONE.($switch->claudeOnly() ? ' (Claude only)' : '');
        }

        return match ($name) {
            'save_listing_draft', 'my_listing_drafts' => 'the "'.self::PREPARES.'" switch set to '.self::EVERYONE.' (Claude only)',
            default => 'a switch an admin has not turned on for you',
        };
    }

    /**
     * What a number can be split by, as a person says it ("place, project or property type").
     *
     * @param  list<string>  $dimensions
     */
    private static function splits(array $dimensions): string
    {
        $labels = array_map(static fn (string $dimension): string => strtolower(BreakdownService::DIMENSIONS[$dimension]['label']), $dimensions);
        $last = array_pop($labels);

        return $labels === [] ? (string) $last : implode(', ', $labels).' or '.$last;
    }
}
