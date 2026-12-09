<?php

namespace Tests\Feature;

use App\Services\Audience\AiVisibilityService;
use App\Services\FhOne\BreakdownService;
use App\Services\McpListingQuality\ListingQualityReader;
use App\Services\Reports\Digest\InquiryDaySummary;
use App\Services\Reports\Executive\DrillService;
use App\Services\Reports\Executive\LeadQueries;
use App\Services\Reports\Executive\MetricEngine;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\Executive\RowHydrator;
use App\Services\Reports\Executive\TeamDirectory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * People who have left Filipino Homes (LeftCompany: resigned, terminated, or a removed agent profile of an agent account)
 * are in none of the AI Report's, FH One's or the MCP's numbers, lists or names. Inactive agents, and an admin who
 * still carries a resigned agent row, are not "left" and keep counting.
 *
 * On the shared Executive fixture (today Nov 10, 2026, 2 PM Manila; range Nov 1–10), plus:
 *   resigned  an agent marked resigned, with a listing, a brief, a direct message, a team (leader) and an inquiry
 *   removed   an agent account whose agent profile was removed (soft-deleted), with a listing
 *   inactive  the fixture's a5 (inactive), given a listing: still counts
 *   staff     an admin whose agent row says resigned, with a listing: still counts
 */
class LeftCompanyReportsTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private ReportRange $range;

    private Carbon $now;

    /** @var array<string, int> */
    private array $id = [];

    /** listings.added before the extra people were added */
    private int $baselineAdded;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->now = Carbon::parse('2026-11-10 14:00', 'Asia/Manila');
        Carbon::setTestNow($this->now);
        $this->createExecutiveReportTables();
        $this->id = $this->seedExecutiveScenario();
        $this->range = ReportRange::resolve('2026-11-01', '2026-11-10');
        $this->baselineAdded = (int) $this->value('listings.added');

        $recent = $this->utc('2026-11-10 13:00');
        [$resigned, $resignedUser] = $this->makeAgent(['status' => 'resigned', 'first_name' => 'Rita', 'last_name' => 'Resigned'], ['last_online_at' => $recent]);
        [$removed, $removedUser] = $this->makeAgent(['first_name' => 'Rex', 'last_name' => 'Removed'], ['last_online_at' => $recent]);
        [$staff, $staffUser] = $this->makeAgent(['status' => 'resigned', 'first_name' => 'Sam', 'last_name' => 'Staff'], ['last_online_at' => $recent], self::ADMIN);
        $this->id += compact('resigned', 'resignedUser', 'removed', 'removedUser', 'staff', 'staffUser');

        $this->id['LR'] = $this->makeListing($resigned, ['city' => 10, 'added' => '2026-11-06 10:00']);
        $this->id['LX'] = $this->makeListing($removed, ['city' => 10, 'added' => '2026-11-06 10:00']);
        $this->id['LI'] = $this->makeListing($this->id['a5'], ['city' => 10, 'added' => '2026-11-06 10:00']);
        $this->id['LS'] = $this->makeListing($staff, ['city' => 10, 'added' => '2026-11-06 10:00']);
        // Removed after posting: the profile is soft-deleted, the account is still an agent.
        DB::table('agents')->where('id', $removed)->update(['deleted_at' => $this->utc('2026-11-08 10:00')]);

        $this->id['delta'] = $this->makeTeam('Delta', [$resigned, $removed, $this->id['a6']], leader: $resigned);
        $this->id['echo'] = $this->makeTeam('Echo', [$resigned], leader: $resigned);

        $this->id['chatR'] = $this->makeInquiry($this->id['LR'], $this->id['c1'], '2026-11-06 11:00',
            ['agent_user_id' => $resignedUser, 'reviewed_at' => $this->utc('2026-11-06 11:10')],
            [[$this->id['c1'], '2026-11-06 11:00']]);
        $this->id['chatI'] = $this->makeInquiry($this->id['LI'], $this->id['c2'], '2026-11-06 12:00',
            ['agent_user_id' => DB::table('agents')->where('id', $this->id['a5'])->value('user_id'), 'reviewed_at' => $this->utc('2026-11-06 12:10')],
            [[$this->id['c2'], '2026-11-06 12:00']]);
        $this->makeBrief($resigned, '2026-11-07 12:00', 'buyer', 'Left Brief');
        $this->makeDirectMessage($resignedUser, $this->id['c2'], '2026-11-07 09:00', [[$this->id['c2'], '2026-11-07 09:00']]);
        $this->makeRegistration($resigned, $this->id['c3'], '2026-11-08 10:00', 'Left Form');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function value(string $key, array $filters = []): int|float|null
    {
        return app(MetricEngine::class)->value($key, $this->range, $this->now, $filters);
    }

    /** @return list<int> */
    private function ids(string $key, array $filters = []): array
    {
        [$base, $id] = app(MetricEngine::class)->source($key, $this->range, $this->now, $filters);
        $ids = (clone $base)->distinct()->pluck($id)->map(fn ($v) => (int) $v)->all();
        sort($ids);

        return $ids;
    }

    public function test_listings_of_people_who_left_are_in_no_count(): void
    {
        // Two of the four new listings count: the inactive agent's and the admin's.
        $this->assertSame($this->baselineAdded + 2, (int) $this->value('listings.added'));

        $listings = $this->ids('listings.total');
        $this->assertNotContains($this->id['LR'], $listings, 'a resigned agent\'s listing');
        $this->assertNotContains($this->id['LX'], $listings, 'a removed agent\'s listing');
        $this->assertContains($this->id['LI'], $listings, 'an inactive agent still counts');
        $this->assertContains($this->id['LS'], $listings, 'an admin with a resigned agent row still counts');
        $this->assertContains($this->id['L1'], $listings, 'an active agent still counts');

        $this->assertSame(0, (int) $this->value('listings.total', ['agent_id' => $this->id['resigned']]));
        $this->assertSame(0, app(DrillService::class)->drill('listings.added', $this->range, $this->now, ['agent_id' => $this->id['removed']])['meta']['total']);
    }

    public function test_a_by_agent_breakdown_leaves_them_out(): void
    {
        $breakdown = app(BreakdownService::class)->build('listings.added', 'agent', $this->range, $this->now, [], 50);
        $agents = array_column($breakdown['rows'], 'key');

        $this->assertNotContains($this->id['resigned'], $agents);
        $this->assertNotContains($this->id['removed'], $agents);
        $this->assertContains($this->id['a5'], $agents);
        $this->assertContains($this->id['staff'], $agents);
        $this->assertTrue($breakdown['reconciled']);
        $this->assertSame($this->baselineAdded + 2, $breakdown['total']);

        $labels = array_column($breakdown['rows'], 'label');
        $this->assertNotContains('Rita Resigned', $labels);
        $this->assertNotContains('Rex Removed', $labels);
    }

    public function test_inquiries_and_leads_of_people_who_left_drop_out(): void
    {
        $inquiries = $this->ids('inquiries.received');
        $this->assertNotContains($this->id['chatR'], $inquiries);
        $this->assertContains($this->id['chatI'], $inquiries, 'the inactive agent\'s inquiry');

        $leadAgents = DB::query()->fromSub(app(LeadQueries::class)->all($this->range, $this->now), 'ld')
            ->pluck('agent_id')->filter()->map(fn ($v) => (int) $v)->unique()->all();
        $this->assertNotContains($this->id['resigned'], $leadAgents, 'no brief, direct message, registration or inquiry of theirs');
        $this->assertContains($this->id['a1'], $leadAgents);

        // The admin link's brief (no agent) still counts: two briefs from the fixture, not the resigned agent's.
        $this->assertSame(2, (int) $this->value('briefs.received'));
    }

    public function test_the_agent_and_user_families_leave_them_out(): void
    {
        $posting = $this->ids('agents.posting');
        $this->assertNotContains($this->id['resigned'], $posting);
        $this->assertNotContains($this->id['removed'], $posting);
        $this->assertContains($this->id['a5'], $posting, 'an inactive agent who posted still counts');

        $new = $this->ids('agents.new');
        $this->assertNotContains($this->id['resigned'], $new);

        $users = $this->ids('usage.total_users');
        $this->assertNotContains($this->id['resignedUser'], $users);
        $this->assertNotContains($this->id['removedUser'], $users);
        $this->assertContains($this->id['staffUser'], $users, 'an admin is never "left"');
        $this->assertContains($this->id['u1'], $users);
    }

    public function test_teams_have_no_member_or_leader_who_left(): void
    {
        $teams = app(TeamDirectory::class);

        $this->assertSame([$this->id['a6']], $teams->members($this->id['delta']));
        $this->assertSame([], $teams->leaders($this->id['delta']), 'its only leader left');
        $this->assertNull($teams->teamOf($this->id['resigned']));
        $this->assertNull($teams->teamOf($this->id['removed']));
        $this->assertArrayNotHasKey($this->id['echo'], $teams->teams(), 'a team of only people who left drops out');

        $noLeader = app(MetricEngine::class)->teamIds('teams.no_leader', $this->range, $this->now);
        $this->assertContains($this->id['delta'], $noLeader);

        $rows = app(RowHydrator::class)->teams([$this->id['delta']], [], []);
        $this->assertNull($rows[0]['leaders']);
    }

    public function test_no_name_of_someone_who_left(): void
    {
        $labels = app(DrillService::class)->filterLabels(['agent_id' => $this->id['resigned']]);
        $this->assertSame("Agent #{$this->id['resigned']}", $labels['agent_id']);
        $this->assertSame('Agent '.$this->id['u1'], app(DrillService::class)->filterLabels(['agent_id' => $this->id['a1']])['agent_id']);

        $hydrator = app(RowHydrator::class);
        $this->assertSame([], $hydrator->agents([$this->id['resigned'], $this->id['removed']]));
        $this->assertSame([], $hydrator->users([$this->id['resignedUser']]));
        $this->assertCount(1, $hydrator->agents([$this->id['a5']]));
    }

    public function test_the_daily_inquiry_summary_leaves_them_out(): void
    {
        $day = app(InquiryDaySummary::class)->load('2026-11-06');
        $chats = array_column($day['rows'], 'chat_id');

        $this->assertNotContains($this->id['chatR'], $chats);
        $this->assertContains($this->id['chatI'], $chats);
        $this->assertArrayNotHasKey($this->id['resignedUser'], $day['agents']);
    }

    public function test_listing_quality_refuses_an_agent_who_left_and_counts_without_them(): void
    {
        $reader = app(ListingQualityReader::class);

        foreach (['resigned', 'removed'] as $who) {
            try {
                $reader->adminScope(null, null, $this->id[$who]);
                $this->fail("{$who} agent accepted");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('There is no agent with that id', $e->getMessage());
            }
        }

        $this->assertSame([$this->id['a5']], $reader->adminScope(null, null, $this->id['a5'])->agentIds);
    }

    public function test_ai_visibility_top_pages_skip_the_pages_of_people_who_left(): void
    {
        Schema::create('ai_events', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 8);
            $table->string('source', 32);
            $table->string('agent', 64)->nullable();
            $table->string('path', 512);
            $table->timestamp('created_at')->nullable();
        });
        $slug = fn (int $listing): string => (string) DB::table('listings')->where('id', $listing)->value('slug');
        $views = [
            '/'.$slug($this->id['LR']) => 5,
            '/agents/rita-resigned-'.$this->id['resigned'] => 4,
            '/agents/'.$this->id['removed'] => 4,
            '/'.$slug($this->id['L1']) => 3,
            '/agents/agent-'.$this->id['a5'] => 2,
        ];
        foreach ($views as $path => $n) {
            for ($i = 0; $i < $n; $i++) {
                DB::table('ai_events')->insert(['kind' => 'view', 'source' => 'chatgpt', 'path' => $path, 'created_at' => $this->now->copy()->utc()]);
            }
        }

        $overview = app(AiVisibilityService::class)->overview($this->now->copy()->startOfDay(), $this->now->copy()->endOfDay(), 2);

        $this->assertSame(['/'.$slug($this->id['L1']), '/agents/agent-'.$this->id['a5']], array_column($overview['top_pages'], 'path'));
        $this->assertSame('Listing '.substr($slug($this->id['L1']), strlen('listing-')), $overview['top_pages'][0]['title']);
    }
}
