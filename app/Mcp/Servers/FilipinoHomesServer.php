<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\Admin\ListingQualityReview;
use App\Mcp\Prompts\Admin\MorningCheck;
use App\Mcp\Prompts\Admin\QuietAgentsReview;
use App\Mcp\Prompts\Admin\SellerLeadReview;
use App\Mcp\Prompts\Admin\WeeklyOwnerReport;
use App\Mcp\Prompts\Agent\FindForAClient;
use App\Mcp\Prompts\Agent\FixMyListings;
use App\Mcp\Prompts\Agent\NewListingFromFlyer;
use App\Mcp\Prompts\Agent\ReplyToMyInquiries;
use App\Mcp\Support\McpInstructions;
use App\Mcp\Support\McpUrl;
use App\Mcp\Support\RecordedCallTool;
use App\Mcp\Tools\Actions\FhActions;
use App\Mcp\Tools\Actions\FhAgentStatusPrepare;
use App\Mcp\Tools\Actions\FhEventPrepare;
use App\Mcp\Tools\Actions\FhInquiryModerationPrepare;
use App\Mcp\Tools\Actions\FhReactivationPrepare;
use App\Mcp\Tools\Actions\MyActions;
use App\Mcp\Tools\Actions\MyEventPrepare;
use App\Mcp\Tools\Actions\MyListingChangePrepare;
use App\Mcp\Tools\Actions\InquiryReplyFromApp;
use App\Mcp\Tools\Actions\MyReplyConfirm;
use App\Mcp\Tools\Actions\MyReplyPrepare;
use App\Mcp\Tools\Actions\MySaveReplyDraft;
use App\Mcp\Tools\Admin\FhActivity;
use App\Mcp\Tools\Admin\FhAgents;
use App\Mcp\Tools\Admin\FhAiAdoption;
use App\Mcp\Tools\Admin\FhAiVisibility;
use App\Mcp\Tools\Admin\FhClients;
use App\Mcp\Tools\Admin\FhEvents;
use App\Mcp\Tools\Admin\FhFind;
use App\Mcp\Tools\Admin\FhGuide;
use App\Mcp\Tools\Admin\FhInquiries;
use App\Mcp\Tools\Admin\FhInquirySummary;
use App\Mcp\Tools\Admin\FhLeads;
use App\Mcp\Tools\Admin\FhListingQuality;
use App\Mcp\Tools\Admin\FhListings;
use App\Mcp\Tools\Admin\FhLookup;
use App\Mcp\Tools\Admin\FhMetric;
use App\Mcp\Tools\Admin\FhMetricBreakdown;
use App\Mcp\Tools\Admin\FhMetricRecords;
use App\Mcp\Tools\Admin\FhMetricsCatalog;
use App\Mcp\Tools\Admin\FhSiteGuide;
use App\Mcp\Tools\Admin\FhSitemapStatus;
use App\Mcp\Tools\Admin\FhSystemStatus;
use App\Mcp\Tools\Admin\FhToday;
use App\Mcp\Tools\Admin\FhTraffic;
use App\Mcp\Tools\Agent\MyEvents;
use App\Mcp\Tools\Agent\MyFindListings;
use App\Mcp\Tools\Agent\MyGuide;
use App\Mcp\Tools\Agent\MyInbox;
use App\Mcp\Tools\Agent\MyMessages;
use App\Mcp\Tools\Agent\MyLeads;
use App\Mcp\Tools\Agent\MyListingQuality;
use App\Mcp\Tools\Agent\MyListings;
use App\Mcp\Tools\Agent\MyLookup;
use App\Mcp\Tools\Agent\MyMarketPrices;
use App\Mcp\Tools\Agent\MyMetric;
use App\Mcp\Tools\Agent\MyMetricBreakdown;
use App\Mcp\Tools\Agent\MyMetricRecords;
use App\Mcp\Tools\Agent\MyMetricsCatalog;
use App\Mcp\Tools\Agent\MyToday;
use App\Mcp\Tools\Drafts\MyListingDrafts;
use App\Mcp\Tools\Drafts\SaveListingDraft;
use App\Mcp\Tools\Content\Magazines;
use App\Mcp\Tools\Places\AskingPrices;
use App\Mcp\Tools\Places\FindListings;
use App\Mcp\Tools\Places\FindOffices;
use App\Mcp\Tools\Places\FindProjects;
use App\Mcp\Tools\Places\LoanCalculator;
use App\Mcp\Tools\Places\ZonalValue;
use App\Mcp\Tools\TeamLeader\TeamGuide;
use App\Mcp\Tools\TeamLeader\TeamInbox;
use App\Mcp\Tools\TeamLeader\TeamListingQuality;
use App\Mcp\Tools\TeamLeader\TeamListings;
use App\Mcp\Tools\TeamLeader\TeamMetric;
use App\Mcp\Tools\TeamLeader\TeamMetricBreakdown;
use App\Mcp\Tools\TeamLeader\TeamMetricRecords;
use App\Mcp\Tools\TeamLeader\TeamMetricsCatalog;
use App\Mcp\Tools\TeamLeader\TeamRoster;
use App\Mcp\Tools\TeamLeader\TeamToday;
use App\Mcp\Apps\EventCoverApp;
use App\Mcp\Apps\InquiryReplyApp;
use App\Mcp\Apps\ListingsApp;
use App\Mcp\Apps\LoanApp;
use App\Mcp\Apps\MagazinesApp;
use App\Mcp\Apps\OfficesApp;
use App\Mcp\Apps\PricesApp;
use App\Mcp\Apps\ProjectsApp;
use App\Mcp\Apps\ZonalApp;
use App\Mcp\Tools\Actions\EventCoverFromApp;
use App\Mcp\Tools\Actions\EventCoverPhoto;
use App\Mcp\Tools\Actions\EventCoverUploadLink;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Schema\Icon;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\Tool;
use ReflectionClass;

/**
 * Filipino Homes as Claude sees it: tools for admins (company-wide, fh_*: the numbers, website traffic, AI visibility, the
 * sitemaps, the client journey, the company events and a guide among them, and more behind the switches, below), for agents (their own
 * work and their own events, my_*, some behind the records switch) and for team leaders (their team and its members, team_*,
 * some behind it), each role with a guide to what it can ask. An admin or an agent is shown their own, a team leader the
 * agent tools (but not my_guide) and the team ones (McpTool::shouldRegister), whatever the model asks for. The list of what a
 * person is offered is the one tools/list gives them; tests/Feature/FhMcpTest holds the count of every tool the server has.
 *
 * Four of the admin tools are opened by a capability switch (Capability::More, "More answers" in System Settings >
 * AI access): fh_site_guide, the guide to how the website works; fh_find, which finds an agent, a listing, a team or
 * a company event by name and says where to open it; fh_today, the morning check; and fh_system_status, how the website
 * is doing (maintenance, outgoing messages, the queue, the AI switches). Each is listed, and callable,
 * only while that switch lets the person's role in (CapabilitySwitch), and they are off until someone turns it on.
 * They only read, every link is built by McpLinks, and none gives a contact detail, a photo or an avatar.
 *
 * Six more are opened by the "Leads and inquiries" switch (Capability::Records): fh_leads (buyer and seller leads),
 * fh_agents (agents' status and activity), fh_inquiries (the inquiry queues, and one thread), fh_listings (one
 * listing in full, and the most viewed and most inquired), fh_activity (who did what: System Logs, without the mail
 * rows, IP addresses or field values) and fh_inquiry_summary (one day's inquiries by office region, as the secretaries'
 * morning email says them). They read the records themselves, so they are held to the
 * hardest rules: no contact detail is ever selected (a contact block says what is on file), what a client or an agent
 * wrote comes boxed as data (ClientText), a thread is read without being marked read, and the Listing and Property
 * models, which write when they are read, are not used.
 *
 * The same switch opens nine for agents and team leaders when it is set to Everyone (and, like the admin's four, only
 * for Claude: Capability::claudeOnly): my_today, my_inbox, my_leads, my_listings, my_find_listings and
 * my_market_prices for the person, and team_today, team_inbox and team_listings for a team leader's team. Whose
 * records they answer for is the server's (the caller's agent id, the teams they lead), never an argument's.
 *
 * Then two for preparing listings, shown only to the people the drafts switch
 * lets (DraftSwitch, off until someone turns it on): save_listing_draft, which
 * writes, and my_listing_drafts, which reads. A prepared listing is not a listing:
 * nothing public shows it, and the agent publishes it on the website.
 *
 * And two for company events, behind the "Changes" switch (Capability::Actions), built on ActionTool:
 * fh_event_prepare (an admin, any event) and my_event_prepare (an agent or team leader, only the events
 * they created). A new event is saved at once, not visible to the public yet and not taking sign-ups yet; a change to an
 * event that exists is only prepared, and the person confirms it on the website, where the dashboard's
 * own form service (CompanyEventWriter) makes it. They cannot delete an event or see who signed up
 * (Tools/Actions, Services/AiActions/EventPreparer).
 *
 * And seven for everyone, with no switch, on what is public: find_listings, our live listings by what is wanted
 * (Tools/Places/FindListings, ListingFinder without a buyer lead); find_projects, the developments we have units in
 * (Tools/Places/FindProjects, ProjectFinder); market_prices, what our live listings in a place ask (Tools/Places/
 * AskingPrices, MarketPrices, the figures my_market_prices gives agents behind its switch); find_offices, our offices
 * by name or nearest to a place or point (Tools/Places/FindOffices, OfficeFinder); loan_calculator, a home loan's
 * monthly payment or the price a budget reaches, ASA-GPT's arithmetic (Tools/Places/LoanCalculator, HomeLoan);
 * zonal_value, the BIR zonal values from zonalvalue.ph (a
 * city, a barangay, a street or building, a size and its taxes, a listing's own, a budget, bargains), the answers
 * ASA-GPT gives (Tools/Places/ZonalValue); and magazines, the published issues and the words on their pages
 * (Tools/Content/Magazines). They only read.
 *
 * What is NOT here is the point. There is no tool that publishes, deletes, sends
 * or runs anything, no way to reach the database, a file or a server, and no
 * generic "run this" tool to add one through. A request to delete the tables has
 * nothing to call. Adding a tool is a code change that has to pass
 * tests/Feature/FhMcpTest (which reads the tools' code for anything that writes,
 * and lists the ones that may save something by name, or build them on ActionTool). See docs/mcp.md.
 */
#[Name('Filipino Homes')]
#[Version('1.0.0')]
class FilipinoHomesServer extends Server
{
    /** Every tool in one tools/list page (the package's default is 15, and not every client asks for the next page). */
    public int $defaultPaginationLength = 50;

    /** @var array<int, class-string<Tool>> */
    protected array $tools = [
        FhMetricsCatalog::class,
        FhMetric::class,
        FhMetricBreakdown::class,
        FhMetricRecords::class,
        FhLookup::class,
        FhTraffic::class,
        FhAiVisibility::class,
        // Whether the sitemaps work, from the daily sitemap:check (admins, no switch, like fh_traffic).
        FhSitemapStatus::class,
        FhClients::class,
        FhGuide::class,
        FhSiteGuide::class,
        FhFind::class,
        FhToday::class,
        // How the website is doing (maintenance, outgoing messages, the approver and the assistant, the queue, the AI switches); behind the "More answers" switch (Capability::More).
        FhSystemStatus::class,
        // Buyer and seller leads, behind the "Leads and inquiries" switch (Capability::Records).
        FhLeads::class,
        FhListings::class,
        // Behind the Leads and inquiries switch (Capability::Records): the agents' status and activity.
        FhAgents::class,
        FhInquiries::class,
        // Who did what on the website (System Logs, without email rows, IP addresses or field values); behind the Leads and inquiries switch (Capability::Records).
        FhActivity::class,
        // Who has connected Claude (not Claude Code or ChatGPT), by team, office or role, or one team's members; behind the Leads and inquiries switch (Capability::Records).
        FhAiAdoption::class,
        // One day's inquiries by office region: the secretaries' morning email, asked for any day; behind the Leads and inquiries switch (Capability::Records).
        FhInquirySummary::class,
        FhEvents::class,
        // BIR zonal values (zonalvalue.ph) for every role and any AI: public reference data, no switch.
        ZonalValue::class,
        // The published magazines and the words on their pages, for every role and any AI: no switch.
        Magazines::class,
        // Our live public listings by what is wanted, for every role and any AI: no switch (a buyer lead's search stays in my_find_listings).
        FindListings::class,
        // The developments (the website's Projects) we have live units in, for every role and any AI: no switch.
        FindProjects::class,
        // What our live listings in a place ask, for every role and any AI: no switch (my_market_prices, the same figures, stays the agents').
        AskingPrices::class,
        // Our offices by name or nearest to a place or a point, for every role and any AI: no switch (no phone or email; the office's page has them).
        FindOffices::class,
        // A home loan's monthly payment, fees and cash up front, or what a budget reaches (ASA-GPT's arithmetic), for every role and any AI: no switch.
        LoanCalculator::class,
        // Company events for an admin: a new one saved (not public yet), or a change prepared for the person to confirm; behind the Changes switch (Capability::Actions).
        FhEventPrepare::class,
        // A one-time address for the cover photo of an event that is not public yet, for a photo attached in the chat (Claude's sandbox sends it).
        EventCoverUploadLink::class,
        // The "Add cover photo" box in the chat (EventCoverApp), and its own save (the box only).
        EventCoverPhoto::class,
        EventCoverFromApp::class,
        MyMetricsCatalog::class,
        MyMetric::class,
        MyMetricBreakdown::class,
        MyMetricRecords::class,
        MyLookup::class,
        MyGuide::class,
        MyEvents::class,
        // An agent's (and a team leader's) own listings that need attention; behind the Leads and inquiries switch (Capability::Records).
        MyListings::class,
        // An agent's (and a team leader's) own events, the same two things; behind the Changes switch (Capability::Actions).
        MyEventPrepare::class,
        TeamRoster::class,
        TeamMetricsCatalog::class,
        TeamMetric::class,
        TeamMetricBreakdown::class,
        TeamMetricRecords::class,
        TeamGuide::class,
        // The listings of the team a leader leads; behind the Leads and inquiries switch (Capability::Records).
        TeamListings::class,
        SaveListingDraft::class,
        MyListingDrafts::class,
        // Behind the Leads and inquiries switch (Capability::Records): an agent's (and a team leader's own) inbox of listing
        // inquiries, and a team leader's team's. Read-only; nothing is marked read.
        MyInbox::class,
        MyMessages::class,
        TeamInbox::class,
        // Behind the "Leads and inquiries" switch (Capability::Records), for agents and team leaders: live listings that
        // fit a client (or one of the caller's own buyer leads), and what listings for a place and a type are asking.
        MyFindListings::class,
        MyMarketPrices::class,
        // An agent's own leads and morning brief, and a team leader's brief for their team: behind the "Leads and
        // inquiries" switch (Capability::Records), Claude only. They read, name no contact detail, and are held to the caller.
        MyLeads::class,
        MyToday::class,
        TeamToday::class,
        // Listing quality and SEO checks (read-only): the company's, an agent's own and a team's; behind the "Leads and inquiries" switch (Capability::Records), Claude only.
        FhListingQuality::class,
        MyListingQuality::class,
        TeamListingQuality::class,
        // Behind the "Changes" switch (Capability::Actions): prepared for a person to confirm on the website, or (a reply) sent by the agent.
        FhActions::class,
        MyActions::class,
        FhAgentStatusPrepare::class,
        FhInquiryModerationPrepare::class,
        FhReactivationPrepare::class,
        MySaveReplyDraft::class,
        MyReplyPrepare::class,
        MyReplyConfirm::class,
        InquiryReplyFromApp::class,
        MyListingChangePrepare::class,
    ];

    /**
     * Ready-made requests a person picks in their AI's menu, each shown only to a person who is offered every tool it names
     * (Prompts/McpPrompt): the morning check, the weekly owner report, a seller lead review and a quiet agents review for an
     * admin; replying to inquiries, finding listings for a client and a listing from a flyer for an agent or a team leader.
     * They are text the person sends: nothing in them reads, writes or runs anything by itself.
     *
     * @var array<int, class-string<\Laravel\Mcp\Server\Prompt>>
     */
    protected array $prompts = [
        MorningCheck::class,
        WeeklyOwnerReport::class,
        SellerLeadReview::class,
        QuietAgentsReview::class,
        ReplyToMyInquiries::class,
        FindForAClient::class,
        NewListingFromFlyer::class,
        ListingQualityReview::class,
        FixMyListings::class,
    ];

    /** The boxes Claude shows in the chat (MCP Apps; they turn on the server's UI extension): "Add cover photo", "Reply to an inquiry", and the magazines' covers. */
    protected array $resources = [
        EventCoverApp::class,
        InquiryReplyApp::class,
        MagazinesApp::class,
        ZonalApp::class,
        ListingsApp::class,
        ProjectsApp::class,
        PricesApp::class,
        OfficesApp::class,
        LoanApp::class,
    ];

    /** @var list<string>|null */
    private static ?array $names = null;

    /**
     * The name of every tool this server has, whoever may be shown it. A call to a name that is not one of these is a
     * mistake or a probe, and the activity list does not keep the name (RecordedCallTool).
     *
     * @return list<string>
     */
    public static function toolNames(): array
    {
        return self::$names ??= array_values(array_map(
            fn (string $class): string => app($class)->name(),
            (new ReflectionClass(self::class))->getDefaultProperties()['tools'],
        ));
    }

    /**
     * What the server says about itself is per caller: the people who may prepare listings are told how, and
     * everyone else is told what they could always read. (The route's key gate has run by now, so this is who
     * is asking.)
     */
    protected function boot(): void
    {
        $user = Auth::user();

        $this->instructions = McpInstructions::for($user instanceof User ? $user : null);

        // A call to a tool this person is not shown is turned away as always, and is now on record as denied.
        $this->addMethod('tools/call', RecordedCallTool::class);
    }

    /**
     * The FH mark, offered to the client as this server's icon (and on every tool, McpTool::icons()). Claude decides whether to show
     * it (a custom connector may still get its own default); it is not relied on for anything.
     *
     * @return list<Icon>
     */
    protected function icons(): array
    {
        return McpUrl::icons();
    }
}
