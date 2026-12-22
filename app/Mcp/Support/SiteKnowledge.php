<?php

namespace App\Mcp\Support;

use App\Models\Agent;
use App\Models\ReactivationRequest;
use App\Models\User;
use App\Services\ChatRateLimitService;
use App\Services\FhOne\BreakdownService;
use App\Services\FhOne\LookupService;
use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\Inquiry\InquiryAutoApprovalService;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\Reports\Executive\MetricRegistry;
use App\Services\Reports\Executive\ReportRange;
use App\Support\Briefs;
use InvalidArgumentException;

/**
 * What the AI is told about how the Filipino Homes admin website works: the knowledge behind fh_site_guide.
 *
 * It is plain data, written once and read by the tool, and it touches no database. That is deliberate. A guide that
 * is only words has no reason to run a query, and a guide that cannot run one cannot leak a record: the whole of it
 * is what an admin could read on the website's own pages, so it is safe to hand to any admin's AI.
 *
 * The rules it is written under:
 *
 *  - Only what the code shows. Every statement here was read in the website's pages or the API's models, jobs and
 *    config, and where the code holds the fact in a constant (the dormancy days, the agent statuses, the brief steps,
 *    the lead grades, the day a number's data starts) the text reads it from there, so the guide moves with the code
 *    instead of drifting from it. What could not be checked in code is left out.
 *  - Short plain sentences, in the words the website uses for its pages, so what the AI says matches what the person
 *    sees on screen.
 *  - No contact detail of anyone, and no key or address that would sign someone in. A page is named by its route and
 *    linked through McpLinks, which refuses anything that is not an admin page.
 *  - Every page it names is checked against the website's own list of routes (tests/Fixtures/admin-routes.json, made
 *    by `npm run routes:admin` in the website repo), so a page that is renamed there fails a test here instead of
 *    becoming a dead link in an answer.
 *
 * A topic is: a title and a one-line summary (the index), the steps and facts (how), the pages with their links
 * (pages) and example questions the other tools can then answer (ask). An example names the tool, and the metric
 * and the split when it is a number; the tests run them against the catalog so none promises what a tool cannot do.
 */
final class SiteKnowledge
{
    /** @var array<string, array{0: string, 1: string}> topic => [title, one-line summary], in the order the index shows them */
    private const META = [
        'overview' => ['The admin website: layout', 'What the admin side is, who opens it and how the menu is laid out.'],
        'where' => ['Where to find things', 'Which page to open for what you want to do, each with its link.'],
        'links' => ['Buyers & Sellers Link', 'The link every agent has, its two public pages, the brief and where briefs land.'],
        'leads' => ['Leads and the lead grade', 'What counts as a lead, where leads show up and how a buyer is graded.'],
        'agents' => ['Agents', 'Agent statuses, the dormancy rule and reactivation requests.'],
        'teams' => ['Teams and team leaders', 'How teams work, and what a team leader can do.'],
        'inquiries' => ['Inquiries and messages', 'Approval, the Unanswered list, the assistant and what "hanging" means.'],
        'listings' => ['Listings', 'Categories, status, visibility and where listings are managed.'],
        'audit' => ['Audit and Authority to Sell', 'Audit statuses, ATS statuses and what sends a listing back to review.'],
        'events' => ['Company events', 'Events with a public page, sign-ups, QR code and attendance sheet.'],
        'inbox' => ['Contact Inbox and Mailbox', 'The inbox pages in the menu and what each one holds.'],
        'insights' => ['Insights & Analytics', 'The insight pages and what each one shows.'],
        'numbers' => ['How numbers are counted', 'Days, "as of now" numbers, where data starts, and what is not seen.'],
        'system' => ['System pages', 'System Users and roles, System Logs and System Settings.'],
        'ai' => ['The AI Report and AI access', 'The AI Report, AI Connections and the switches for what an AI may do.'],
        'tools' => ['The tools of this connection', 'Each tool of this connection and what it answers.'],
        'open' => ['Opening a record', 'Which page opens a listing, an agent, an inquiry, a lead, an event or a team.'],
    ];

    /** The words the website uses for the three positions of an AI switch (System Settings > AI access), by the mode that holds them. */
    private const MODE_NAMES = [
        CapabilitySwitch::OFF => 'Off',
        CapabilitySwitch::ADMINS => 'Admins only',
        CapabilitySwitch::ON => 'Everyone',
    ];

    /** What each kind of name fh_lookup takes is called in a sentence. */
    private const LOOKUP_NAMES = [
        'teams' => 'team',
        'projects' => 'project',
        'regions' => 'office region',
        'provinces' => 'province',
        'cities' => 'city',
        'types' => 'property type',
    ];

    /** @return list<string> the topics, in the order the index shows them */
    public static function keys(): array
    {
        return array_keys(self::META);
    }

    public static function has(string $topic): bool
    {
        return isset(self::META[$topic]);
    }

    /**
     * Every topic with its title and one-line summary: what the guide answers without a topic.
     *
     * @return list<array{topic: string, title: string, summary: string}>
     */
    public static function index(): array
    {
        $index = [];

        foreach (self::META as $key => [$title, $summary]) {
            $index[] = ['topic' => $key, 'title' => $title, 'summary' => $summary];
        }

        return $index;
    }

    /**
     * One topic in full: its steps and facts, its pages with their links, and example questions.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when there is no such topic
     */
    public static function topic(string $topic): array
    {
        if (! self::has($topic)) {
            throw new InvalidArgumentException('There is no such topic.');
        }

        $body = self::body($topic);

        return [
            'topic' => $topic,
            'title' => self::META[$topic][0],
            'summary' => self::META[$topic][1],
            'how' => $body['how'],
            'pages' => array_map(self::page(...), $body['pages']),
            'ask' => array_map(self::ask(...), $body['ask']),
            'see_also' => $body['see_also'],
        ];
    }

    /**
     * Every page route the guide names, once each and sorted, as the website has them (no address, no options): what
     * the tests hold against the website's own list of routes.
     *
     * @return list<string>
     */
    public static function paths(): array
    {
        $paths = [];

        foreach (self::keys() as $topic) {
            foreach (self::body($topic)['pages'] as $page) {
                $paths[$page[1]] = true;
            }
        }

        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * @return array{how: list<string>, pages: list<array<int, mixed>>, ask: list<array<int, string>>, see_also: list<string>}
     */
    private static function body(string $topic): array
    {
        return match ($topic) {
            'overview' => self::overviewTopic(),
            'where' => self::whereTopic(),
            'links' => self::linksTopic(),
            'leads' => self::leadsTopic(),
            'agents' => self::agentsTopic(),
            'teams' => self::teamsTopic(),
            'inquiries' => self::inquiriesTopic(),
            'listings' => self::listingsTopic(),
            'audit' => self::auditTopic(),
            'events' => self::eventsTopic(),
            'inbox' => self::inboxTopic(),
            'insights' => self::insightsTopic(),
            'numbers' => self::numbersTopic(),
            'system' => self::systemTopic(),
            'ai' => self::aiTopic(),
            'tools' => self::toolsTopic(),
            'open' => self::openTopic(),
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
            'link' => McpLinks::adminPage($page[1], $page[3] ?? []),
            'about' => $page[2],
        ];
    }

    /**
     * An example question: the tool that answers it, and for a number the metric id and the split.
     *
     * @param  array<int, string>  $ask  [question, tool, metric, split]
     * @return array<string, string>
     */
    private static function ask(array $ask): array
    {
        return array_filter(['question' => $ask[0], 'tool' => $ask[1], 'metric' => $ask[2] ?? null, 'by' => $ask[3] ?? null]);
    }

    // ── The topics ───────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function overviewTopic(): array
    {
        return [
            'how' => [
                'The admin side lives under /admin. Only an account with the admin role stays on it: a link asks the person to sign in, and anyone who is not an admin is sent to their own portal.',
                'The left menu has a Create Listing button; Main Dashboard, Insights & Analytics, Listings & Projects, Company Ecosystem and AI Connections; the inbox pages (Listing Inquiries, Unanswered Inquiries, Messages, Contact Inbox, Mailbox); Agents & Teams, Agent Resource, Buyer & Seller Leads, Photo Albums, Events and NATCON; then System Users, System Logs, System Settings and Deleted Inquiries (listing inquiries that were soft deleted).',
                'The Main Dashboard opens with the business pulse (today against yesterday, this month against last, how leads are handled, the agents, the live listings, recent deals, this month\'s top agents), then who is online now (clicking a person opens a chat) and the listings by type. It can be downloaded as an image or a PDF.',
                'A hub page shows tiles, and each tile opens a page under the hub. Listings & Projects, then Audit Listings, is /admin/listings-projects/audit.',
                'SEO Manage has no menu entry. It opens from System Settings, or from the search box in the top bar, which finds dashboard pages by name.',
                'Some full-width pages hide the left menu: the inbox, auditing one listing, the page builder and the Listings Heatmap. The Mailbox swaps it for its own folders. The Dashboard link in the top bar goes back.',
                'Agents (team leaders too), clients, editors and secretaries have their own, smaller portals: /agent, /client, /editor and /secretary. A secretary reads and verifies the agents and listings of their office regions only (the one Leuterio Realty gives them, plus any an admin adds).',
                'Change Role, in the profile menu at the top, previews another role\'s dashboard while the admin stays signed in as themselves. Nothing about the account changes.',
                'AI Connections shows in the menu only while the AI switches in System Settings allow an admin to connect an AI.',
            ],
            'pages' => [
                ['Main Dashboard', '/admin', 'today against yesterday, this month against last, how leads are handled, the agents, recent deals'],
                ['Create Listing', '/admin/create-listing', 'the form for a new listing'],
                ['Insights & Analytics', '/admin/insights-analytics', 'tiles for every insight page'],
                ['Listings & Projects', '/admin/listings-projects', 'tiles for listings, projects and audit'],
                ['Agents & Teams', '/admin/agents-teams', 'tiles for agents, teams and reactivation requests'],
                ['Company Ecosystem', '/admin/company-ecosystem', 'tiles for magazines, offices and ads'],
                ['System Settings', '/admin/system-settings', 'switches and settings'],
            ],
            'ask' => [
                ['What can I ask you about the numbers?', 'fh_guide'],
                ['What needs my attention today?', 'fh_today'],
                ['Find an agent, listing, team or event by name and give me its page.', 'fh_find'],
            ],
            'see_also' => ['where', 'system'],
        ];
    }

    /** @return array<string, mixed> */
    private static function whereTopic(): array
    {
        return [
            'how' => [
                'Each page below says what it is for. Open it with its link; the person signs in first if they have not.',
                'To go to one agent, listing, team or event, fh_find gives the link to its page. An agent\'s own page is /admin/agents/{id}.',
                'Business Card (a shareable digital business card) and ATS Form (an Authority to Sell form) open from the Agent Resource hub.',
                'NATCON, the convention, has its own admin area with its own menu.',
            ],
            'pages' => [
                ['Create Listing', '/admin/create-listing', 'make or edit a listing'],
                ['All Listings', '/admin/listings-projects/all-listings', 'every listing: status, visibility, ATS'],
                ['My Listings', '/admin/listings-projects/my-listings', 'the listings you made'],
                ['Audit Listings', '/admin/listings-projects/audit', 'the audit queue'],
                ['Projects', '/admin/listings-projects/projects', 'developments and their listings'],
                ['Agents', '/admin/agents-teams/agents', 'agent accounts and status'],
                ['Teams', '/admin/agents-teams/teams', 'teams and their members'],
                ['Reactivation Requests', '/admin/agents-teams/reactivation-requests', 'deactivated agents asking to come back'],
                ['Listing Inquiries', '/admin/listing-inquiries', 'clients\' inquiries on listings', ['tab' => 'inquiries']],
                ['Messages', '/admin/listing-inquiries', 'clients\' direct messages to agents', ['tab' => 'messages']],
                ['Unanswered Inquiries', '/admin/unanswered-inquiries', 'approved inquiries nobody answered'],
                ['Contact Inbox', '/admin/contact-inbox', 'what visitors send through the website forms'],
                ['Mailbox', '/admin/mailbox', 'the company mailbox'],
                ['Buyer & Seller Leads', '/admin/buyers-link', 'briefs sent through the agents\' links'],
                ['Events', '/admin/events', 'company events and their sign-ups'],
                ['Photo Albums', '/admin/albums', 'the public photo albums'],
                ['Agent Resource', '/admin/agent-resource', 'the hub: website builder, agent pages, meeting poster, business card, ATS form'],
                ['Website Builder', '/admin/agent-resource/page-builder', 'design and publish agent landing pages'],
                ['Agent Pages', '/admin/agent-resource/page-list', 'manage the published agent pages'],
                ['Meeting Poster', '/admin/agent-resource/meeting-poster', 'meeting and event posters with speakers'],
                ['Magazines', '/admin/company-ecosystem/magazines', 'publish and manage digital magazines'],
                ['Offices', '/admin/company-ecosystem/offices', 'office branches and locations'],
                ['Advertisements', '/admin/company-ecosystem/ads', 'ad campaigns and placements'],
                ['AI Report', '/admin/insights-analytics/ai-report', 'FH\'s numbers read and explained by AI'],
                ['System Users', '/admin/system-users', 'who can sign in, and with which role'],
                ['System Logs', '/admin/system-logs', 'who did what'],
                ['System Settings', '/admin/system-settings', 'switches and settings'],
                ['SEO Manage', '/admin/system-settings/seo-manage', 'the SEO pages and their jobs'],
                ['NATCON', '/natcon/admin', 'the NATCON admin'],
            ],
            'ask' => [
                ['Give me the page of an agent, by name.', 'fh_find'],
                ['What do I open to audit a listing?', 'fh_site_guide'],
            ],
            'see_also' => ['overview', 'system'],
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
                'Every agent and every admin has one permanent Buyers & Sellers Link, made the first time its owner opens the page (Buyer & Seller Leads for an admin, Buyers & Sellers Link in an agent\'s portal). It has two public pages: /buy-with/{slug} for buyers and /sell-with/{slug} for owners who want to sell.',
                'A client answers a four-step brief there. A buyer\'s steps: '.$steps('buyer').'. A seller\'s steps: '.$steps('seller').'.',
                'Required for a buyer: '.$required('buyer').', and a budget. Required for a seller: '.$required('seller').', where the property is, and at least '.Briefs::MIN_PHOTOS.' photos.',
                'The answers land on the owner\'s Buyer & Seller Leads page and in an email to the owner.',
                'A buyer\'s brief gets a grade so the agent knows who to call first (see leads).',
                'A link stops working when its agent\'s account is switched off (any status but active). An admin\'s own link stays up.',
                'Buyer & Seller Leads has a Buyers view and a Sellers view. An admin sees every agent\'s briefs and can narrow them to one owner. From a seller\'s brief an agent starts a listing with the answers and photos filled in.',
                'The link started on Nov 4, 2026, so there are no older briefs.',
                'Buyer Form (registration forms an agent shares as a link or QR code) is a separate tool. The admin menu no longer lists it, but its page still opens. A client who registers through one is a lead: a Buyer Form registration.',
            ],
            'pages' => [
                ['Buyer & Seller Leads: buyers', '/admin/buyers-link', 'every buyer brief, with its grade'],
                ['Buyer & Seller Leads: sellers', '/admin/buyers-link', 'every seller brief', ['view' => 'sellers']],
                ['Buyer Form (not in the menu)', '/admin/buyer-form', 'registration forms with a QR code'],
            ],
            'ask' => [
                ['How many briefs came in this month?', 'fh_metric', 'briefs.received'],
                ['Which teams got the most briefs?', 'fh_metric_breakdown', 'briefs.received', 'team'],
                ['List the Buyer Form registrations.', 'fh_metric_records', 'open_house.registrations'],
                ['How many buyer briefs and how many seller briefs came in this month?', 'fh_metric', 'briefs.buyer'],
            ],
            'see_also' => ['leads', 'agents'],
        ];
    }

    /** @return array<string, mixed> */
    private static function leadsTopic(): array
    {
        $grades = implode('; ', array_map(
            static fn (array $grade): string => $grade['label'].' ('.lcfirst($grade['why']).')',
            array_values((array) config('briefs.grade.labels')),
        ));

        return [
            'how' => [
                'A lead is a client who asked about a listing, messaged an agent directly, sent a Buyer & Seller Link brief or registered through an agent\'s Buyer Form.',
                'A chat lead reaches an agent when a listing inquiry is approved, or when a client messages the agent directly.',
                'A chat lead is answered when a person on the agent\'s side replies in the FH chat (the assistant\'s automatic messages do not count). Calls, texts and WhatsApp count only when the agent marked the inquiry as contacted. One with no reply after 24 hours counts as never answered.',
                'Leads that went to an agent who did nothing on FH in the same days are counted on their own ("Leads to agents not on FH").',
                'Where to see them: Listing Inquiries and Messages (chat leads), Unanswered Inquiries (approved inquiries with no reply), Buyer & Seller Leads (briefs), and the AI Report\'s Leads and inquiries page. fh_inquiry_summary gives inquiries by office region for a day or a period (what the secretaries and team leaders get by email each morning), with each region\'s agents.',
                'Only a buyer\'s brief is graded: '.$grades.'.',
            ],
            'pages' => [
                ['Listing Inquiries', '/admin/listing-inquiries', 'clients\' inquiries on listings', ['tab' => 'inquiries']],
                ['Messages', '/admin/listing-inquiries', 'clients\' direct messages to agents', ['tab' => 'messages']],
                ['Unanswered Inquiries', '/admin/unanswered-inquiries', 'approved inquiries nobody answered'],
                ['Buyer & Seller Leads', '/admin/buyers-link', 'briefs, with the buyer\'s grade'],
                ['AI Report: leads and inquiries', '/admin/insights-analytics/ai-report/leads', 'what clients ask about, where from, who still waits'],
                ['Inquiry Analytics', '/admin/insights-analytics/inquiry-analytics', 'inquiries by location, category, type, price and top clients'],
            ],
            'ask' => [
                ['How many leads came in this month, from every source?', 'fh_metric', 'leads.all'],
                ['Which teams have the most leads nobody answered?', 'fh_metric_breakdown', 'leads.waiting', 'team'],
                ['How many leads went to agents who were not on FH?', 'fh_metric', 'leads.to_idle_agents'],
                ['Show the leads nobody answered.', 'fh_metric_records', 'leads.waiting'],
                ['Show the new buyer leads, hottest first, with a link to each.', 'fh_leads'],
            ],
            'see_also' => ['links', 'inquiries'],
        ];
    }

    /** @return array<string, mixed> */
    private static function agentsTopic(): array
    {
        $dormant = User::DORMANT_DAYS;
        $request = self::orList([ReactivationRequest::PENDING, ReactivationRequest::APPROVED, ReactivationRequest::DECLINED]);

        return [
            'how' => [
                'An agent\'s status is one of: '.implode(', ', Agent::STATUSES).'. Only an active agent can use the dashboard, and only an active agent\'s listings are public. Any other status switches the account off: no access and no public listings. Admins are never switched off this way.',
                'An admin sets the status in the Status column of the Agents page. The site asks to confirm, and says how many public listings will leave the website.',
                'Deactivated is for an agent who has been away: not online for '.$dormant.' days (the dormancy rule). For an agent seen more recently the site refuses it and says to use Inactive.',
                'When the system applies the dormancy rule itself, System Logs shows "Auto-deactivated (dormant '.$dormant.'d)".',
                'Only a deactivated agent can send a reactivation request, with a reason. A request is '.$request.'. Admins accept or decline it under Reactivation Requests. Accepting sets the agent Active and restarts the '.$dormant.'-day clock.',
                'A status an admin sets, or a reactivation an admin accepts, is final: the Leuterio Realty status sync does not undo it.',
                'The Agents page shows each agent\'s public and private listings, sold, rented and leased counts, and ongoing and closed inquiries. One toggle shows admins who also have an agent profile; another shows deleted agents, who can be restored.',
                'Log in as agent, in a row\'s menu, opens that agent\'s dashboard as them. It is recorded in System Logs, and Return to admin comes back without signing in again.',
                'The number "Dormant 30+ days" counts agents who have not opened FH in 30 days. The deactivation rule uses '.$dormant.'.',
                'People who have left Filipino Homes (resigned, terminated, or their agent profile removed) are not in what Claude is shown: not named, not listed with their listings, leads, inquiries or activity, and not counted. Inactive and deactivated agents are shown. Bringing someone back is done on the Agents page.',
            ],
            'pages' => [
                ['Agents', '/admin/agents-teams/agents', 'status, listings and inquiries of every agent'],
                ['Reactivation Requests', '/admin/agents-teams/reactivation-requests', 'requests from deactivated agents'],
                ['Agent Insights', '/admin/insights-analytics/agent-insights', 'who lists, who closes, who has not listed yet'],
                ['Agent Feedback', '/admin/insights-analytics/agent-feedback', 'agent ratings and client reviews'],
                ['AI Report: agents', '/admin/insights-analytics/ai-report/agents', 'who gets leads and answers them, quiet agents'],
                ['System Logs', '/admin/system-logs', 'status changes are recorded here'],
            ],
            'ask' => [
                ['How many agents are active right now?', 'fh_metric', 'agents.headcount'],
                ['Which agents have not opened FH in a month?', 'fh_metric_records', 'agents.dormant_30d'],
                ['How many agents never used FH at all?', 'fh_metric', 'agents.never_used'],
                ['Which teams have the most agents who stopped this period?', 'fh_metric_breakdown', 'agents.gone_quiet', 'team'],
                ['Find an agent by name.', 'fh_find'],
                ['Which agents have been away for 45 days, and who is asking to be reactivated?', 'fh_agents'],
            ],
            'see_also' => ['teams', 'system'],
        ];
    }

    /** @return array<string, mixed> */
    private static function teamsTopic(): array
    {
        return [
            'how' => [
                'FH has no team-leader role. A team leader is an agent whose membership of an active team is marked as leader, so the role comes and goes with the team data.',
                'A team has a name, a status and a logo, and agents join it as members. The Teams page lists the teams with their members; a switch there shows the team agents list.',
                'An agent can be on more than one team. The reports count that agent only for the team with the lowest id.',
                'A team leader works in the agent portal, which adds a Team group: Team Activity, Team Inquiries, Team Messages, Audit Team Listings, Team Listings, Team Agents and Listings Insights.',
                'A team leader can accept or reject their members\' pending inquiries, and audit their members\' listings.',
                'The numbers also count teams that have agents but nobody marked as leader, and teams with no activity.',
            ],
            'pages' => [
                ['Teams', '/admin/agents-teams/teams', 'teams, members and leaders'],
                ['AI Report: agents', '/admin/insights-analytics/ai-report/agents', 'the most and least active teams'],
                ['Top Listing Creators', '/admin/insights-analytics/top-listing-creators', 'top agents, teams, cities and office regions by listings created'],
            ],
            'ask' => [
                ['How many teams are there, and how many have no leader?', 'fh_metric', 'teams.no_leader'],
                ['Which teams have gone quiet?', 'fh_metric_records', 'teams.inactive'],
                ['Which teams have the most hanging inquiries?', 'fh_metric_breakdown', 'inquiries.hanging.total', 'team'],
                ['Which teams added the most listings?', 'fh_metric_breakdown', 'listings.added', 'team'],
                ['Find a team by name.', 'fh_find'],
            ],
            'see_also' => ['agents', 'inquiries'],
        ];
    }

    /** @return array<string, mixed> */
    private static function inquiriesTopic(): array
    {
        $ai = InquiryAiReplyService::DEFAULTS;
        $approver = InquiryAutoApprovalService::DEFAULTS;

        return [
            'how' => [
                'A listing inquiry is a conversation a client starts on a listing. Its status is pending, accepted, rejected or closed.',
                'A new inquiry waits as pending. An admin, or the team leader of the agent it is for, accepts or rejects it, and only an accepted one reaches the agent. One sent by an admin or a team leader is accepted at once.',
                'Messages are different: a client writes straight to an agent from the agent\'s profile or page, and it is accepted at once.',
                'Inquiries Approver (System Settings) starts '.($approver['enabled'] ? 'on' : 'off').'; an admin turns it on or off. When on, it accepts pending inquiries on the days and hours the admin sets (the default days are '.$approver['days'].').',
                'Unanswered Inquiries lists accepted listing inquiries that nobody on our side has answered. Our side is the agent, a team leader or an admin; the assistant\'s automatic messages do not count.',
                'Its filters: All; Unanswered (the assistant already gave the client the office number); Active agents; Inactive agents (the owner never logged in, or has not logged in or been active for the assistant\'s "inactive after" days, '.$ai['inactive_agent_days'].' by default).',
                'Inquiry FH Assistant (System Settings) starts '.($ai['enabled'] ? 'on' : 'off').'; an admin turns it on or off. When on, it posts a first reply right after approval. If the agent has not answered after '.$ai['escalation_after_minutes'].' minutes (the default), it gives the client the office number, in office hours only.',
                'A hanging inquiry is one over 24 hours old that is waiting for approval, was never answered, or has a client waiting for a reply. One that reached the agent less than 24 hours ago with no reply yet is not hanging: it is counted apart, as waiting under a day, and becomes never answered at 24 hours.',
                'An inquiry counts as answered only when a person replied in the FH chat: the agent, a team leader or an admin. The assistant\'s automatic messages do not count, as on the Unanswered Inquiries page. Calls, texts and WhatsApp count only when marked as contacted.',
                'A person can open up to '.ChatRateLimitService::DAILY_LIMIT.' new conversations a day.',
                'The inbox groups conversations by person or by listing.',
            ],
            'pages' => [
                ['Listing Inquiries', '/admin/listing-inquiries', 'clients\' inquiries on listings', ['tab' => 'inquiries']],
                ['Messages', '/admin/listing-inquiries', 'clients\' direct messages to agents', ['tab' => 'messages']],
                ['Unanswered Inquiries', '/admin/unanswered-inquiries', 'approved inquiries nobody answered'],
                ['Inquiry Analytics', '/admin/insights-analytics/inquiry-analytics', 'inquiries by location, category, type, price and top clients'],
                ['Chat Statistics', '/admin/insights-analytics/chat-statistics', 'conversation volume and response performance'],
                ['System Settings', '/admin/system-settings', 'Inquiries Approver and Inquiry FH Assistant'],
            ],
            'ask' => [
                ['How many inquiries came in this month?', 'fh_metric', 'inquiries.received'],
                ['How many inquiries are hanging right now?', 'fh_metric', 'inquiries.hanging.total'],
                ['What is the median time to a first reply?', 'fh_metric', 'inquiries.first_reply_minutes'],
                ['Which inquiries are waiting for approval?', 'fh_metric_records', 'inquiries.pending_now'],
                ['Which inquiries did the agent never answer?', 'fh_metric_records', 'inquiries.hanging.no_reply'],
                ['How many inquiries reached an agent less than a day ago and have no reply yet?', 'fh_metric', 'inquiries.waiting.under_24h'],
                ['Who reassigned inquiries this week, and to which agent? (event reassigned)', 'fh_activity'],
                ['How many inquiries came in Cebu this month, and which agents got them? (from and to, region)', 'fh_inquiry_summary'],
                ['Which inquiries are unanswered in Davao right now? (region)', 'fh_inquiries'],
                ['Which regions have answered the fewest inquiries?', 'fh_metric_breakdown', 'inquiries.answered', 'office_region'],
            ],
            'see_also' => ['leads', 'inbox'],
        ];
    }

    /** @return array<string, mixed> */
    private static function listingsTopic(): array
    {
        return [
            'how' => [
                'Create Listing opens the form for a new listing, and the same form edits one. A listing\'s web address is made once and does not change when the title is edited.',
                'The categories are For Sale, For Rent, Foreclosed and Assume Balance (pasalo). The price of an Assume Balance listing is the cash-out: what the buyer pays the current owner.',
                'A listing\'s status is Active, Sold, Rented or Leased. Marking one sold, rented or leased needs a date and can carry a remark.',
                'Visibility is Public or Private. Private listings show only in the dashboard. A public listing shows on the website only while its agent is active.',
                'My Listings holds the listings you made, All Listings every agent\'s, and Projects the developments and their listings. All Listings shows counts by status, visibility, audit state and ATS.',
                'On a listing card an admin changes status, visibility and ATS status, or deletes the listing. A deleted listing can be restored.',
                'Live listings are public and still available. All listings is every listing that is not deleted.',
                'An agent who tells a client a listing is sold but does not mark it sold shows in the AI Report as "Said sold, still listed".',
                'Listing quality: fh_listing_quality (the "'.Capability::Records->title().'" switch) says which live listings fall short on photos, description, map pin, city, area, price, amenities, Authority to Sell, audit and title (including a title or description another listing also has), and which are not in search and why. With no argument it counts how many fail each check, for the company, an office region, a team or one agent, and names the agents with the most to fix; with check it lists the listings that fail one; with listing_id it opens one with every check and what to do about it. Live means public, with an active property and an active agent. The checks the Needs Improvement page also makes are counted as that page counts them, and every answer links to it: that is where an AI-suggested title or description is asked for. It gives counts, ids, names and lengths: no photo address, contact detail or description text.',
            ],
            'pages' => [
                ['Create Listing', '/admin/create-listing', 'make or edit a listing'],
                ['All Listings', '/admin/listings-projects/all-listings', 'every listing, with counts and filters'],
                ['My Listings', '/admin/listings-projects/my-listings', 'the listings you made'],
                ['Projects', '/admin/listings-projects/projects', 'developments and their listings'],
                ['Listings Heatmap', '/admin/insights-analytics/listings-heatmap', 'every province and city shaded by listings'],
                ['Listing Insights', '/admin/insights-analytics/listing-insights', 'listings by type, city and transaction status'],
            ],
            'ask' => [
                ['How many listings were added this month?', 'fh_metric', 'listings.added'],
                ['Which cities have the most live listings?', 'fh_metric_breakdown', 'listings.live', 'city'],
                ['What is the median price per sqm for sale?', 'fh_metric', 'listings.ppsqm_sale'],
                ['Which listings were said to be sold but never marked?', 'fh_metric_records', 'claims.sold_unmarked'],
                ['Find a listing by its name.', 'fh_find'],
                ['Open listing 12345 in full: its audit, Authority to Sell and how many inquiries wait.', 'fh_listings'],
                ['Which listings were viewed the most in the last 30 days?', 'fh_listings'],
                ['Which listings need more photos, a longer description or a better title?', 'fh_listing_quality'],
            ],
            'see_also' => ['audit', 'agents'],
        ];
    }

    /** @return array<string, mixed> */
    private static function auditTopic(): array
    {
        return [
            'how' => [
                'An audit gives a listing one of four statuses. Verified: audited and passed, but not every checklist item was confirmed. Fully Verified: every item confirmed, with the gold badge. Flagged: issues found, and the agent is told to fix them. Pending Re-audit: waiting to be checked again. A listing never audited is Not Audited.',
                'Audit Listings (Listings & Projects) is the queue. The tiles Not Audited, Pending Re-audit, Verified and Flagged open the same page with the audit status fixed.',
                'The Not Audited tile lists listings with no audit result and an approved Authority to Sell, and audit.queue is exactly that count. The "Not audited" and "Not verified" numbers in the catalog count every listing with no audit result, whatever its Authority to Sell, so they are larger.',
                'An admin audits any listing. A team leader audits their team\'s listings, and a secretary those of agents in their region.',
                'An audit can carry notes and a checklist, and is recorded in System Logs under Audit Listings. Verified and Flagged email the agent and send a push; Fully Verified sends a push only. An agent whose account is switched off is not notified.',
                'A listing goes to Pending Re-audit when its agent edits it while it is flagged, when its agent changes the price of a Verified or Fully Verified listing, or when its ATS expires (a daily check moves Verified and Fully Verified listings with an expired ATS).',
                'ATS (Authority to Sell) status is Pending, Approved, Expired or Rejected. Not Approved means pending, expired or rejected. A new listing starts as Pending. Any change to the ATS files, the expiry date or the agent\'s ATS note puts it back to Pending, and an ATS past its expiry date becomes Expired.',
                'Only admins set the ATS status, from the listing card or the audit window. The ATS counts include only listings with an ATS file uploaded; No ATS counts the rest.',
            ],
            'pages' => [
                ['Audit Listings', '/admin/listings-projects/audit', 'the audit queue'],
                ['Not Audited', '/admin/listings-projects/unaudited', 'approved ATS, not checked yet'],
                ['Pending Re-audit', '/admin/listings-projects/pending-reaudit', 'edited by the agent, check again'],
                ['Verified', '/admin/listings-projects/verified', 'Verified and Fully Verified'],
                ['Flagged', '/admin/listings-projects/flagged', 'waiting for the agent to fix issues'],
                ['Audit Insights', '/admin/insights-analytics/audit-insights', 'every listing by audit status, ATS and dates'],
            ],
            'ask' => [
                ['How many listings are waiting in the audit queue (the Not Audited tile)?', 'fh_metric', 'audit.queue'],
                ['How many listings have never been audited, whatever their ATS?', 'fh_metric', 'audit.not_audited'],
                ['Which teams have the most flagged listings?', 'fh_metric_breakdown', 'audit.flagged', 'team'],
                ['Which Authority to Sell expires in the next 30 days?', 'fh_metric_records', 'ats.expiring_30d'],
                ['Which listings wait to be audited again?', 'fh_metric_records', 'audit.pending_review'],
            ],
            'see_also' => ['listings', 'teams'],
        ];
    }

    /** @return array<string, mixed> */
    private static function eventsTopic(): array
    {
        return [
            'how' => [
                'Events (in the menu\'s Agents group) is the company events manager: title, description, start and end time, place, a video link and pictures. An event can run up to 7 consecutive days, each with its own time and seats. Times are shown in the event\'s own time zone, Asia/Manila unless changed.',
                'Each event has a public page with a registration form, on the Filipino Homes events page. Its address is made once from the title and never changes, so shared links keep working. An event you make is a company event and is always on that page.',
                'Agents make events too, on their own Events page, once they have a page of their own: the event appears on it. The setting "Agents\' events" in System Settings decides where: on the agent\'s page only (the default), or wherever each agent chooses (their page, the events page, or both). Changing it moves every agent\'s events at once and keeps each choice. An agent who is not active has their events not shown until they are back.',
                'An event can be taken off the public site without deleting it (not public), and registration can be closed. An optional capacity limits sign-ups (each day of a longer event can have its own). Registration also closes by itself a day after the last day of the event starts, or when it ends if that is later, and a person can register once per mobile number.',
                'The sign-up form asks name, email and mobile number, which days (for an event of several days), the event\'s own questions (up to 20: short or long text, number, date, email, phone, dropdown or yes/no) and who invited the person.',
                'An event card has: who signed up (a list, a CSV and a printable attendance sheet as a PDF), a QR code for the public page, a raffle drawn from the people who signed up, edit and delete.',
                'The raffle is not saved: its winners are gone when the window closes.',
                'Deleting an event only changes its status from active to deleted, so its photos are kept. Deleting one sign-up removes it for good.',
                'A picture can be a JPEG, PNG or WebP of up to 15 MB.',
                'Photo Albums (the public albums) and NATCON are separate from company events.',
            ],
            'pages' => [
                ['Events', '/admin/events', 'create, edit and delete events; sign-ups, QR code, raffle'],
                ['Photo Albums', '/admin/albums', 'the public photo albums'],
                ['NATCON', '/natcon/admin', 'the NATCON admin'],
            ],
            'ask' => [
                ['Find an event by name and give me its page.', 'fh_find'],
                ['What is happening today?', 'fh_today'],
            ],
            'see_also' => ['where', 'inbox'],
        ];
    }

    /** @return array<string, mixed> */
    private static function inboxTopic(): array
    {
        return [
            'how' => [
                'The inbox group of the menu has five pages: Listing Inquiries and Messages (two tabs of one page), Unanswered Inquiries, Contact Inbox and Mailbox. The menu shows unread counts for inquiries, messages and the contact inbox.',
                'Listing Inquiries holds clients\' inquiries on listings, and Messages their direct messages to agents. An admin accepts or rejects pending inquiries there (see inquiries).',
                'Contact Inbox holds what visitors send through the website\'s Get In Touch and Contact Us forms. An admin can reply from it and mark one done. Each admin has their own read state.',
                'Mailbox is the company mailbox, read from the mail server, so webmail and phones see the same mail. Its folders are inbox, starred, sent, drafts, spam, trash and archive; older emails may be moved to the archive.',
                'The inbox hides the left menu to give the page room, and the Mailbox swaps it for its own folders. The Dashboard link in the top bar goes back.',
            ],
            'pages' => [
                ['Listing Inquiries', '/admin/listing-inquiries', 'clients\' inquiries on listings', ['tab' => 'inquiries']],
                ['Messages', '/admin/listing-inquiries', 'clients\' direct messages to agents', ['tab' => 'messages']],
                ['Unanswered Inquiries', '/admin/unanswered-inquiries', 'approved inquiries nobody answered'],
                ['Contact Inbox', '/admin/contact-inbox', 'the website forms\' messages'],
                ['Mailbox', '/admin/mailbox', 'the company mailbox'],
            ],
            'ask' => [
                ['How many inquiries are waiting for approval now?', 'fh_metric', 'inquiries.pending_now'],
                ['What needs my attention today?', 'fh_today'],
            ],
            'see_also' => ['inquiries', 'leads'],
        ];
    }

    /** @return array<string, mixed> */
    private static function insightsTopic(): array
    {
        return [
            'how' => [
                'Insights & Analytics is a hub of tiles. Four tiles open a sub-hub with two pages each: ASA-GPT Insights, AI & Audience Insights, Client & Agent Insights and Listing & Project Insights.',
                'Traffic Source opens as a panel on the hub page, and so does Audit Insights, which also has a page of its own.',
                'Audience Insights, AI Visibility and Client Insights show the same numbers as the tools fh_traffic, fh_ai_visibility and fh_clients.',
                'The Listings Heatmap refreshes by itself and hides the left menu.',
                'The AI Report is a tile of this hub too (see ai).',
            ],
            'pages' => [
                ['Insights & Analytics', '/admin/insights-analytics', 'the hub'],
                ['Audience Insights', '/admin/insights-analytics/audience-insights', 'visitors, new and returning clients, traffic sources, geography'],
                ['AI Visibility', '/admin/insights-analytics/ai-visibility', 'how often AI assistants show and send people to the website'],
                ['Client Insights', '/admin/insights-analytics/client-insights', 'who clients are, how they found FH, how far they go'],
                ['Agent Insights', '/admin/insights-analytics/agent-insights', 'who lists, who closes, who has not listed yet'],
                ['Listing Insights', '/admin/insights-analytics/listing-insights', 'listings by type, city and transaction status'],
                ['Project Insights', '/admin/insights-analytics/project-insights', 'project performance and leaderboards'],
                ['Listings Heatmap', '/admin/insights-analytics/listings-heatmap', 'every province and city shaded by listings'],
                ['Top Listing Creators', '/admin/insights-analytics/top-listing-creators', 'top agents, teams, cities and office regions'],
                ['Inquiry Analytics', '/admin/insights-analytics/inquiry-analytics', 'inquiries by location, category, type, price and top clients'],
                ['Audit Insights', '/admin/insights-analytics/audit-insights', 'every listing by audit status, ATS and dates'],
                ['Agent Feedback', '/admin/insights-analytics/agent-feedback', 'agent ratings and client reviews'],
                ['Chat Statistics', '/admin/insights-analytics/chat-statistics', 'conversation volume and response performance'],
                ['ASA-GPT Questions', '/admin/insights-analytics/asa-questions', 'what people ask ASA, and what it could not answer'],
                ['Listings ASA Can\'t Use', '/admin/insights-analytics/asa-data-quality', 'listings missing a real price, size, bedrooms, pin or address'],
            ],
            'ask' => [
                ['Where do the website\'s visitors come from?', 'fh_traffic'],
                ['How many people came from ChatGPT this month?', 'fh_ai_visibility'],
                ['What does a missed reply cost us?', 'fh_clients'],
                ['Which agents added the most listings?', 'fh_metric_breakdown', 'listings.added', 'agent'],
            ],
            'see_also' => ['numbers', 'ai'],
        ];
    }

    /** @return array<string, mixed> */
    private static function numbersTopic(): array
    {
        $since = [];

        foreach (MetricRegistry::DATA_SINCE as $source => $day) {
            $since[] = MetricRegistry::DATA_SINCE_LABELS[$source].' from '.$day;
        }

        return [
            'how' => [
                'Days are '.ReportRange::TZ.' calendar days, both ends included. With no dates a number covers the last 30 days, and a range can be at most '.ReportRange::MAX_DAYS.' days.',
                'Some numbers are measured over the days asked. Others are "as of now", such as live listings, hanging inquiries and the audit and ATS counts, and do not change with the days. Only the first kind can be compared with the span just before: asking an "as of now" number to compare answers compare_status "not_applicable" with a note, and to see how it moved you ask for it again with the earlier dates.',
                'Data starts on different days: '.implode('; ', $since).'. A range that starts earlier is marked partial.',
                '"Answered" means a person replied in the FH chat (the assistant\'s automatic messages do not count). Calls, texts and WhatsApp count only when marked as contacted, so replies can be undercounted.',
                'A deal is a listing marked sold, rented or leased with a deal date. FH records no bookings.',
                'A figure in the AI Report is the figure fh_metric gives for the same days.',
                'Every number has an id such as inquiries.hanging.total. fh_metrics_catalog lists them with what each one counts. A number can be split by '.self::splits().', where the number allows it. fh_lookup finds the id of a '.self::lookupKinds().' from part of its name.',
                'No number shows anyone\'s contact details.',
            ],
            'pages' => [
                ['AI Report', '/admin/insights-analytics/ai-report', 'the numbers by topic; each one opens the records behind it'],
                ['Main Dashboard', '/admin', 'the owner\'s glance at today and this month'],
                ['Insights & Analytics', '/admin/insights-analytics', 'the insight pages'],
            ],
            'ask' => [
                ['What numbers can you report?', 'fh_metrics_catalog'],
                ['How many deals were marked this month, compared with last?', 'fh_metric', 'deals.total'],
                ['Which teams marked the most deals?', 'fh_metric_breakdown', 'deals.total', 'team'],
                ['Which id is the team called Alpha?', 'fh_lookup'],
            ],
            'see_also' => ['tools', 'insights'],
        ];
    }

    /** @return array<string, mixed> */
    private static function systemTopic(): array
    {
        return [
            'how' => [
                'System Users lists who can sign in and with which role: admin, agent, client, editor or secretary. Changing a role asks for confirmation.',
                'A role can be forced, so the Leuterio Realty sign-in sync does not change it. The Status column shows a forced role and an admin whose emails are muted.',
                'System Logs has four tabs: Overview, All Logs, Security Events and Management. A log row says who did what, in a category such as Listings, Audit Listings, Agents, Inquiries, Auth, Mailer, System or Security. Management shows log storage, clears old logs and exports them as CSV or JSON.',
                'System Settings has these cards: System Maintenance (website maintenance, mobile app maintenance and a forced app update), Pasalo Financing Rates, Inquiries Approver, Partner Listings Feed, Inquiry FH Assistant, SEO Manager, Email Health, Listing Map Provider, AI access (MCP) and App Versions.',
                'SEO Manage is reached from System Settings. Its tiles: Website Analytics, Overview, Facilities, Scan Candidates, Jobs & Schedule and Barangays.',
                'An admin\'s AI can read both when their switches are on (fh_system_status is with More answers, fh_activity with Leads and inquiries). fh_system_status says how the website is doing: whether the website or the app is in maintenance, whether outgoing messages are going out and why not, the inquiry approver and the Filipino Homes Assistant (their rules and last run), whether the queue is being worked, and what the AI may do. fh_activity reads the activity log: who did what, by days, category, person or record, and what an AI did through a confirmed change. Neither shows emails, IP addresses, phone numbers or what a change set a field to (status and price say from what to what); the switches themselves are moved on System Settings.',
                'Only admins open these pages.',
            ],
            'pages' => [
                ['System Users', '/admin/system-users', 'who can sign in, and with which role'],
                ['System Logs', '/admin/system-logs', 'who did what, with security events and log management'],
                ['System Settings', '/admin/system-settings', 'switches and settings'],
                ['SEO Manage', '/admin/system-settings/seo-manage', 'inventory, facilities, scan candidates, jobs, barangays'],
            ],
            'ask' => [
                ['How many agents are active right now?', 'fh_metric', 'agents.headcount'],
                ['What needs my attention today?', 'fh_today'],
                ['Is everything running: emails, the queue, maintenance?', 'fh_system_status'],
                ['Are our sitemaps OK?', 'fh_sitemap_status'],
                ['Who changed that listing\'s price?', 'fh_activity'],
            ],
            'see_also' => ['ai', 'agents'],
        ];
    }

    /** @return array<string, mixed> */
    private static function aiTopic(): array
    {
        $switches = [];

        foreach (Capability::shippedOnes() as $capability) {
            $switches[] = 'The "'.$capability->title().'" switch opens '.lcfirst($capability->summary());
        }

        $modes = self::orList(array_map(static fn (string $mode): string => self::MODE_NAMES[$mode], CapabilitySwitch::MODES));

        return [
            'how' => [
                'The AI Report (a tile of Insights & Analytics) reads and explains FH\'s numbers. Its hub has the company-wide summary, then five topic pages: Agents and their leads, Leads and inquiries, Deals, Market and prices, and People using FH. Every number opens the records behind it.',
                'The AI summaries are written ahead each morning at 05:00 Manila time for "Last 30 days" and "This month", so they open ready.',
                'AI Connections (in the menu) is where a person connects their own Claude or ChatGPT with their Filipino Homes login, and sees or removes their connections.',
                'System Settings has an "AI access (MCP)" card. Its switches are each '.$modes.': who may connect their own AI, ChatGPT\'s own switch, and Claude preparing listings. Admins also make keys for people there (a key is shown once, when it is made) and see every connection and every call an AI made.',
                implode(' ', $switches),
                'An admin\'s AI sees the whole company. An agent\'s sees only that agent\'s own numbers, and a team leader\'s also their team\'s. ChatGPT cannot use a key: people connect it from AI Connections.',
                'An AI cannot delete anything, and cannot change anything by itself. Claude can save a prepared listing, which the agent finishes on the website, and, with the "Changes" switch on, a new event saved (not public yet) or a change that a person confirms on the website.',
            ],
            'pages' => [
                ['AI Report', '/admin/insights-analytics/ai-report', 'the hub: the summary and the five topics'],
                ['AI Report: agents', '/admin/insights-analytics/ai-report/agents', 'agents and their leads, quiet agents, teams'],
                ['AI Report: leads and inquiries', '/admin/insights-analytics/ai-report/leads', 'inquiries, where from, who waits'],
                ['AI Report: deals', '/admin/insights-analytics/ai-report/deals', 'sold, rented, leased, and "said sold"'],
                ['AI Report: market and prices', '/admin/insights-analytics/ai-report/market', 'price per sqm and the market explorer'],
                ['AI Report: people using FH', '/admin/insights-analytics/ai-report/people', 'users, clients, sign-ups'],
                ['AI Connections', '/admin/ai-connections', 'connect your own AI'],
                ['System Settings', '/admin/system-settings', 'the AI access card and its switches'],
            ],
            'ask' => [
                ['How many people came from AI assistants this month?', 'fh_ai_visibility'],
                ['What can I ask about the numbers?', 'fh_guide'],
                ['Which deals were marked this quarter?', 'fh_metric_records', 'deals.total'],
            ],
            'see_also' => ['tools', 'numbers'],
        ];
    }

    /** @return array<string, mixed> */
    private static function toolsTopic(): array
    {
        $more = Capability::More;
        $records = Capability::Records;

        return [
            'how' => [
                'These tools are for admins, and all but two only read. Agents have my_* tools (their own numbers and events) and team leaders team_* tools (their team\'s). No tool deletes anything, runs a query or reaches a file; the only things they save are the changes prepared under the "Changes" switch (company events below), which a person confirms on the website.',
                'fh_guide: what an admin can ask of the numbers, by topic, with example questions.',
                'fh_metrics_catalog: the numbers FH can report, each with its id, what it counts, and the filters and splits it takes.',
                'fh_metric: one company number for some days, optionally with the span before it.',
                'fh_metric_breakdown: a number split by '.self::splits().'.',
                'fh_metric_records: the records a number counts (listings, inquiries, deals), a page at a time.',
                'fh_lookup: the id of a '.self::lookupKinds().' from part of its name.',
                'fh_traffic: website visitors and where they came from (the Audience Insights numbers).',
                'fh_ai_visibility: what AI assistants see and send us (AI Visibility). fh_sitemap_status: sitemaps.',
                'fh_clients: the client journey, repeat inquiries and what a missed reply costs (the Client Insights numbers).',
                'fh_events: the company events, with how many signed up, where each appears and its public page (with an event_id, one in full). With the "Changes" switch on, fh_event_prepare asks for what is missing and saves a new event, not public yet and not taking sign-ups (the person adds its photo and makes it public on the Events page), or prepares a change to an event, which the person confirms on the website. It cannot delete an event, pin its venue or show who signed up.',
                'fh_site_guide: how the website works (this guide).',
                'fh_find: finds an agent, listing, team or event by name and gives the link to its page. fh_today: a one-call morning check. fh_system_status: how the website is doing (maintenance, outgoing messages, the approver and the assistant, the queue, the AI switches).',
                implode(', ', $more->tools()).' open with the "'.$more->title().'" switch (System Settings > AI access: Off, Admins only or Everyone). They are not listed while it is Off. Their answers link to the page on the website.',
                implode(', ', $records->tools()).' open with the "'.$records->title().'" switch (the same card). fh_leads lists the buyer and seller leads, newest first, with the buyer\'s grade, and opens one. fh_agents shows agents\' status, who has been away 30 or 45 days and who is waiting to be reactivated, or one agent in full. fh_inquiries lists the inquiries waiting for approval and the ones nobody has answered, and opens one thread without marking it read. fh_listings opens one listing in full, or ranks the most viewed and the most inquired. my_messages: own messages. fh_activity says who did what on the website (the activity log; no email rows, IP addresses or field values). fh_ai_adoption: who connected Claude. Each record has a link; a contact block says only what is on file and the best time.',
                implode(', ', array_filter(Capability::Actions->tools(), fn (string $tool): bool => str_starts_with($tool, 'fh_'))).' open with the "'.Capability::Actions->title().'" switch (the same card). fh_agent_status_prepare only prepares: it sets one agent\'s status (active, inactive, resigned, deactivated or terminated) for an admin to confirm on the website, where the page shows the status before and after, how many public listings leave or come back and how many inquiries are still waiting for a reply, with one button. Nothing changes until the admin presses it, and it runs what the Agents page\'s own status menu runs, so deactivated is only for an agent who has been away for '.User::DORMANT_DAYS.' days. It is refused for an admin, for the admin\'s own profile and for anyone who has left. fh_inquiry_moderation_prepare only prepares too: it accepts or rejects up to ten inquiries that wait for approval (the ones fh_inquiries lists as pending_approval), and the admin confirms on the website, where the page lists each inquiry and says that an accepted one reaches its agent and a rejected one does not; it runs what the Accept and Reject buttons of Listing Inquiries run. fh_reactivation_prepare prepares approving or declining one deactivated agent\'s request to be switched back on (fh_agents shows the request\'s id), for an admin to confirm on the website: the page shows what the agent wrote, the status and the request before and after, how many public listings come back and that the approval email is sent, and runs what the Reactivation Requests page\'s own Approve and Decline buttons run. A decline may carry a note the agent sees, and clears a request even when the agent is no longer deactivated. fh_actions only reads: it says whether each prepared change is still waiting for the admin, was made, was cancelled, ran out or could not be made, so that Claude can tell what happened after the admin has been to the website.',
                'zonal_value, magazines, find_listings, find_projects, market_prices, find_offices and loan_calculator (monthly payments): every role has them, no switch.',
                'No answer shows email addresses or phone numbers.',
            ],
            'pages' => [
                ['System Settings', '/admin/system-settings', 'the AI access card with the switches'],
                ['AI Connections', '/admin/ai-connections', 'connect your own AI'],
            ],
            'ask' => [
                ['What can I ask you?', 'fh_guide'],
                ['Which numbers exist about inquiries?', 'fh_metrics_catalog'],
                ['What needs my attention today?', 'fh_today'],
            ],
            'see_also' => ['numbers', 'ai'],
        ];
    }

    /**
     * Which page opens which kind of record for an admin: what RecordLinks chooses, in words. It is a reference for
     * explaining a link, never a recipe for making one (an address template would invite exactly that), so the pages are
     * named and the addresses are not spelled out. A test holds this topic and RecordLinks together: a page the code starts
     * linking to has to be named here, and a page named here has to be one the code links to.
     *
     * @return array<string, mixed>
     */
    private static function openTopic(): array
    {
        return [
            'how' => [
                'Every record in an answer comes with a link: the page that opens that record for the person asking. The lines below say which page that is, so a link can be explained. An address is not put together from them.',
                'A listing opens on its public page while it is on the website: public, and its agent active. A private listing, or one whose agent is not active, has no public page, so its link opens it in the audit view of the admin side, which shows any listing. The Create Listing form with the listing in it is where it is changed.',
                'An agent opens on their page in the admin, whatever their status. Their public profile is only there while they are active. Someone who has left Filipino Homes is not in any answer, so has no link.',
                'An inquiry opens on its thread in Listing Inquiries. The same link opens it in the agent\'s own inbox for the agent, and for the team leader of that agent.',
                'A lead (a buyer\'s or a seller\'s brief) opens on Buyer & Seller Leads, on its own view, with that lead open.',
                'An event opens in its editor on the Events page. Its public page is only there once the event is public, at the address where it appears.',
                'A team has no page of its own: it opens the Agents page narrowed to that team. Teams are made and changed on the Teams page.',
                'A record with no page says so: its link is empty. A client has none, and neither has a registration on a Buyer Form.',
            ],
            'pages' => [
                ['Audit view', '/admin/listing-audit-queue', 'one listing open to read, whatever its visibility'],
                ['Agents', '/admin/agents-teams/agents', 'the agents, narrowed to a team when a team is opened'],
                ['Listing Inquiries', '/admin/listing-inquiries', 'an inquiry\'s thread', ['tab' => 'inquiries']],
                ['Buyer & Seller Leads', '/admin/buyers-link', 'a lead, open on its view'],
                ['Events', '/admin/events', 'an event, open in its editor'],
            ],
            'ask' => [
                ['Find a listing by its code and give me its link.', 'fh_find'],
                ['List the listings of one agent in one town, each with its link.', 'fh_metric_records', 'listings.total'],
            ],
            'see_also' => ['where', 'listings'],
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────

    /** "a, b or c". */
    private static function orList(array $items): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' or '.$last;
    }

    /** What a number can be split by, as a person says it ("team, office region or agent"). */
    private static function splits(): string
    {
        return self::orList(array_map(static fn (array $dimension): string => strtolower($dimension['label']), array_values(BreakdownService::DIMENSIONS)));
    }

    /** The kinds of name fh_lookup takes, as a person says them. A kind added to the lookup has to be named here. */
    private static function lookupKinds(): string
    {
        return self::orList(array_map(static fn (string $type): string => self::LOOKUP_NAMES[$type], array_keys(LookupService::TYPES)));
    }
}
