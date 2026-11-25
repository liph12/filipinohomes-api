<?php

namespace App\Mcp\Servers;

use App\Mcp\Support\McpInstructions;
use App\Mcp\Support\McpUrl;
use App\Mcp\Tools\Admin\FhAiVisibility;
use App\Mcp\Tools\Admin\FhClients;
use App\Mcp\Tools\Admin\FhGuide;
use App\Mcp\Tools\Admin\FhLookup;
use App\Mcp\Tools\Admin\FhMetric;
use App\Mcp\Tools\Admin\FhMetricBreakdown;
use App\Mcp\Tools\Admin\FhMetricRecords;
use App\Mcp\Tools\Admin\FhMetricsCatalog;
use App\Mcp\Tools\Admin\FhTraffic;
use App\Mcp\Tools\Agent\MyGuide;
use App\Mcp\Tools\Agent\MyLookup;
use App\Mcp\Tools\Agent\MyMetric;
use App\Mcp\Tools\Agent\MyMetricBreakdown;
use App\Mcp\Tools\Agent\MyMetricRecords;
use App\Mcp\Tools\Agent\MyMetricsCatalog;
use App\Mcp\Tools\Drafts\MyListingDrafts;
use App\Mcp\Tools\Drafts\SaveListingDraft;
use App\Mcp\Tools\TeamLeader\TeamGuide;
use App\Mcp\Tools\TeamLeader\TeamMetric;
use App\Mcp\Tools\TeamLeader\TeamMetricBreakdown;
use App\Mcp\Tools\TeamLeader\TeamMetricRecords;
use App\Mcp\Tools\TeamLeader\TeamMetricsCatalog;
use App\Mcp\Tools\TeamLeader\TeamRoster;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Schema\Icon;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\Tool;

/**
 * Filipino Homes as Claude sees it: twenty-one read-only tools: nine for admins (company-wide, fh_*: website
 * traffic, AI visibility, the client journey and a guide among them), six for agents (their own work
 * only, my_*) and six for team leaders (their team and its members, team_*), each role with a guide
 * to what it can ask. An admin or an agent is shown their own, a team leader the agent tools
 * (but not my_guide) and the team six (McpTool::shouldRegister), whatever the model asks for.
 *
 * Then two for preparing listings, shown only to the people the drafts switch
 * lets (DraftSwitch, off until someone turns it on): save_listing_draft, the one
 * tool of the server that writes, and my_listing_drafts, which reads. A prepared
 * listing is not a listing: nothing public shows it, and the agent publishes it
 * on the website.
 *
 * What is NOT here is the point. There is no tool that publishes, changes,
 * deletes, sends or runs anything, no way to reach the database, a file or a
 * server, and no generic "run this" tool to add one through. A request to
 * delete the tables has nothing to call. Adding a tool is a code change that
 * has to pass tests/Feature/FhMcpTest (which reads the tools' code for anything
 * that writes, and lists the one that may by name). See docs/mcp.md.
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
        FhClients::class,
        FhGuide::class,
        MyMetricsCatalog::class,
        MyMetric::class,
        MyMetricBreakdown::class,
        MyMetricRecords::class,
        MyLookup::class,
        MyGuide::class,
        TeamRoster::class,
        TeamMetricsCatalog::class,
        TeamMetric::class,
        TeamMetricBreakdown::class,
        TeamMetricRecords::class,
        TeamGuide::class,
        SaveListingDraft::class,
        MyListingDrafts::class,
    ];

    /**
     * What the server says about itself is per caller: the people who may prepare listings are told how, and
     * everyone else is told what they could always read. (The route's key gate has run by now, so this is who
     * is asking.)
     */
    protected function boot(): void
    {
        $user = Auth::user();

        $this->instructions = McpInstructions::for($user instanceof User ? $user : null);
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
