<?php

namespace Tests\Feature;

use App\Http\Controllers\ListingController;
use App\Models\Role;
use App\Models\User;
use App\Services\FhOne\MetricService;
use App\Services\Inquiry\UnansweredInquiryService;
use App\Services\Reports\Executive\DrillService;
use App\Services\Reports\Executive\ExecutiveReportService;
use App\Services\Reports\Executive\LeadQueries;
use App\Services\Reports\Executive\MetricEngine;
use App\Services\Reports\Executive\MetricRegistry;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Seven shared definitions of the AI Report, made less misleading (MCP v2, phase 7). The report, FH One and Claude's
 * tools read the same numbers, so each change is pinned here on the shared Executive fixture:
 *
 *  - "answered" does not count the Filipinohomes Assistant's automatic messages, by the Unanswered Inquiries page's own
 *    rule, and a new figure counts the inquiries still inside their first 24 hours;
 *  - the audit queue is what the Audit Listings page's "Not Audited" tile counts;
 *  - briefs are split into buyers and sellers and an admin's own link is counted;
 *  - a compare that cannot apply says so;
 *  - the Buyer Form registrations are not called open-house registrations;
 *  - a changed definition is not served from a cache written under the old one.
 *
 * Today is frozen at Nov 10, 2026, 2 PM Manila; the range is Nov 1–10.
 */
class ExecutiveNumbersTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private ReportRange $range;

    private Carbon $now;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->now = Carbon::parse('2026-11-10 14:00', 'Asia/Manila');
        Carbon::setTestNow($this->now);
        $this->createExecutiveReportTables();
        (require database_path('migrations/2026_11_11_000002_create_inquiry_ai_replies.php'))->up();
        $this->id = $this->seedExecutiveScenario();
        $this->range = ReportRange::resolve('2026-11-01', '2026-11-10');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function engine(): MetricEngine
    {
        return app(MetricEngine::class);
    }

    private function value(string $key, array $filters = []): int|float|null
    {
        return $this->engine()->value($key, $this->range, $this->now, $filters);
    }

    private function drillTotal(string $key, array $filters = []): int
    {
        return app(DrillService::class)->drill($key, $this->range, $this->now, $filters, 1, 200)['meta']['total'];
    }

    /** @return list<int> the chats a lifecycle metric counts */
    private function chats(string $key): array
    {
        [$base, $id] = $this->engine()->source($key, $this->range, $this->now);
        $ids = (clone $base)->distinct()->pluck($id)->map(fn ($v) => (int) $v)->all();
        sort($ids);

        return $ids;
    }

    // ── 1 + 2. Automatic messages are not an answer; the first 24 hours ─────

    /**
     * Six threads that each break a different old reading. The assistant ("Filipinohomes Assistant") posts an
     * automatic acknowledgement right after an inquiry is approved; it is a message from someone who is not the client.
     *
     * @return array<string, int> chat ids by name
     */
    private function assistantThreads(): array
    {
        $assistant = $this->makeUser(self::ADMIN, ['name' => 'Filipinohomes Assistant']);
        [$u1, $u3, $c1, $c2, $c3] = [$this->id['u1'], $this->id['u3'], $this->id['c1'], $this->id['c2'], $this->id['c3']];
        $reached = fn (int $agentUser, string $at) => ['agent_user_id' => $agentUser, 'reviewed_at' => $this->utc($at)];

        return [
            // Reached the agent Nov 8; only the assistant wrote back. Nobody has answered for two days.
            'ack_only' => $this->makeInquiry($this->id['L1'], $c1, '2026-11-08 09:00', $reached($u1, '2026-11-08 09:10'), [
                [$c1, '2026-11-08 09:00'], [$assistant, '2026-11-08 09:12', 'We got your inquiry.', 'active', true],
            ]),
            // The assistant, then the agent: answered, and the agent's own message is the first reply.
            'ack_then_agent' => $this->makeInquiry($this->id['L1'], $c2, '2026-11-08 10:00', $reached($u1, '2026-11-08 10:10'), [
                [$c2, '2026-11-08 10:00'], [$assistant, '2026-11-08 10:12', 'We got your inquiry.', 'active', true], [$u1, '2026-11-08 12:10', 'Yes, still available.'],
            ]),
            // Reached the agent 4 hours ago, only the assistant wrote: still inside the first 24 hours.
            'fresh_ack' => $this->makeInquiry($this->id['L4'], $c3, '2026-11-10 10:00', $reached($u3, '2026-11-10 10:05'), [
                [$c3, '2026-11-10 10:00'], [$assistant, '2026-11-10 10:06', 'We got your inquiry.', 'active', true],
            ]),
            // Reached the agent 2 hours ago, nobody has written.
            'fresh_plain' => $this->makeInquiry($this->id['L4'], $c1, '2026-11-10 12:00', $reached($u3, '2026-11-10 12:05'), [
                [$c1, '2026-11-10 12:00'],
            ]),
            // The agent answered, the client wrote again (Nov 8), then the assistant posted a note: the client is waiting on a person.
            'client_last_after_ack' => $this->makeInquiry($this->id['L1'], $c3, '2026-11-06 09:00', $reached($u1, '2026-11-06 09:10'), [
                [$c3, '2026-11-06 09:00'], [$u1, '2026-11-06 10:00'], [$c3, '2026-11-08 10:00'], [$assistant, '2026-11-08 10:05', 'A reminder.', 'active', true],
            ]),
            // Nov 1, only the assistant wrote and the client has been silent over 7 days: not "the agent replied last".
            'stalled_ack' => $this->makeInquiry($this->id['L4'], $c2, '2026-11-01 08:00', $reached($u3, '2026-11-01 08:10'), [
                [$c2, '2026-11-01 08:00'], [$assistant, '2026-11-01 08:12', 'We got your inquiry.', 'active', true],
            ]),
        ];
    }

    public function test_an_automatic_message_is_not_an_answer(): void
    {
        $t = $this->assistantThreads();

        $answered = $this->chats('inquiries.answered');
        $this->assertContains($t['ack_then_agent'], $answered);
        $this->assertContains($t['client_last_after_ack'], $answered, 'The agent did answer it earlier.');
        foreach (['ack_only', 'fresh_ack', 'fresh_plain', 'stalled_ack'] as $name) {
            $this->assertNotContains($t[$name], $answered, "{$name}: only the assistant (or nobody) wrote back");
        }

        $reached = $this->chats('inquiries.reached_agent');
        foreach ($t as $name => $chat) {
            $this->assertContains($chat, $reached, "{$name} reached its agent");
        }

        // Two days with nobody but the assistant, and Nov 1: never answered. Not "gone quiet", which is the agent's last word.
        $noReply = $this->chats('inquiries.hanging.no_reply');
        $this->assertContains($t['ack_only'], $noReply);
        $this->assertContains($t['stalled_ack'], $noReply);
        $this->assertNotContains($t['ack_then_agent'], $noReply);
        $this->assertNotContains($t['stalled_ack'], $this->chats('inquiries.stalled'));

        // The client wrote after the last person did; the assistant's note after that does not turn it round.
        $this->assertContains($t['client_last_after_ack'], $this->chats('inquiries.hanging.client_waiting'));
        $this->assertContains($t['client_last_after_ack'], $this->chats('inquiries.hanging.total'));
    }

    public function test_the_first_reply_is_the_agents_own_message_not_the_assistants(): void
    {
        $t = $this->assistantThreads();

        $firstReplies = $this->chats('inquiries.first_reply_minutes');
        $this->assertContains($t['ack_then_agent'], $firstReplies);
        $this->assertNotContains($t['ack_only'], $firstReplies, 'The assistant is not the agent.');

        // 10:10 approved → the agent's 12:10 message: 120 minutes, not the assistant's 2.
        [$base] = $this->engine()->source('inquiries.first_reply_minutes', $this->range, $this->now);
        $row = (clone $base)->where('t.chat_id', $t['ack_then_agent'])->first(['t.received_at', 't.reviewed_at', 't.first_agent_at']);
        $this->assertEquals(120.0, MetricEngine::firstReplyMinutes($row->reviewed_at, $row->received_at, $row->first_agent_at));
    }

    public function test_an_inquiry_in_its_first_day_is_counted_apart_from_the_hanging_ones(): void
    {
        // The fixture has one already: the lead that came in after the agent said "sold", 4 hours ago, unanswered.
        $inFixture = $this->chats('inquiries.waiting.under_24h');
        $this->assertCount(1, $inFixture);
        $t = $this->assistantThreads();

        $this->assertTrue(MetricRegistry::has('inquiries.waiting.under_24h'));
        $def = MetricRegistry::get('inquiries.waiting.under_24h');
        $this->assertSame(['lifecycle', 'inquiry', 'now', 'count', 'chats'], [$def['family'], $def['entity'], $def['as_of'], $def['kind'], $def['source']]);
        $this->assertStringContainsString('inquiries.hanging.no_reply', $def['hint'], 'Its hint says where it goes after 24 hours.');

        $fresh = $this->chats('inquiries.waiting.under_24h');
        $this->assertSame([...$inFixture, $t['fresh_ack'], $t['fresh_plain']], $fresh);

        // Not hanging yet: it is in neither bucket nor in the total.
        $hanging = $this->chats('inquiries.hanging.total');
        $this->assertSame([], array_intersect($fresh, $hanging));
        $this->assertSame(count($hanging), $this->value('inquiries.hanging.total'));

        // The fixture's own no-reply inquiry (L4, reached Nov 8) is hanging, not fresh.
        $this->assertNotContains($this->chats('inquiries.hanging.no_reply')[0], $fresh);
        $this->assertSame(3, $this->value('inquiries.waiting.under_24h'));
        $this->assertSame($this->value('inquiries.waiting.under_24h'), $this->drillTotal('inquiries.waiting.under_24h'));
    }

    public function test_a_fresh_inquiry_moves_to_never_answered_once_its_24_hours_pass(): void
    {
        $t = $this->assistantThreads();
        $this->assertContains($t['fresh_plain'], $this->chats('inquiries.waiting.under_24h'));

        // The same inquiry the next afternoon, still unanswered.
        $later = Carbon::parse('2026-11-11 13:00', 'Asia/Manila');
        Carbon::setTestNow($later);
        [$base, $id] = $this->engine()->source('inquiries.hanging.no_reply', $this->range, $later);
        $noReply = (clone $base)->distinct()->pluck($id)->map(fn ($v) => (int) $v)->all();
        [$fresh, $freshId] = $this->engine()->source('inquiries.waiting.under_24h', $this->range, $later);
        $stillFresh = (clone $fresh)->distinct()->pluck($freshId)->map(fn ($v) => (int) $v)->all();

        $this->assertContains($t['fresh_plain'], $noReply);
        $this->assertContains($t['fresh_ack'], $noReply);
        $this->assertSame([], $stillFresh);
    }

    public function test_the_fresh_figure_follows_the_same_rules_as_every_lifecycle_number(): void
    {
        $this->assistantThreads();

        // Narrows like its siblings: by agent, and drills to exactly its count, listing its waiting time.
        $a3 = ['agent_id' => $this->id['a3']];
        $this->assertSame(2, $this->value('inquiries.waiting.under_24h', $a3));
        $this->assertSame(1, $this->value('inquiries.waiting.under_24h', ['agent_id' => $this->id['a1']]), 'The fixture\'s own, on a1\'s listing.');
        $this->assertSame(2, $this->value('inquiries.waiting.under_24h', ['team_id' => $this->id['bravo']]));
        $page = app(DrillService::class)->drill('inquiries.waiting.under_24h', $this->range, $this->now, [], 1, 25);
        $this->assertSame(3, $page['meta']['total']);
        $this->assertSame('waiting', $page['sort']['by']);
        $this->assertContains('waiting', array_column($page['columns'], 'key'));
        foreach ($page['rows'] as $row) {
            $this->assertLessThan(24, $row['waiting'], 'Hours since it reached the agent: all inside the first day.');
        }

        // The summary's tile for it, and the same through FH One's service.
        $stat = app(ExecutiveReportService::class)->context($this->range, $this->now)->stat('inquiries.waiting.under_24h');
        $this->assertSame(3, $stat['value']);
        $this->assertSame(3, app(MetricService::class)->value('inquiries.waiting.under_24h', $this->range, [], false)['value']);
    }

    /**
     * The Unanswered Inquiries page is the admin's own list of "needs a reply". A report that disagreed with it about who
     * has answered would give the boss two answers to one question.
     */
    public function test_the_report_agrees_with_the_unanswered_inquiries_page(): void
    {
        $this->assistantThreads();

        $page = (clone app(UnansweredInquiryService::class)->queue('all'))->pluck('c.chat_id')->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
        $report = array_values(array_unique([...$this->chats('inquiries.hanging.no_reply'), ...$this->chats('inquiries.waiting.under_24h')]));
        sort($report);

        $this->assertNotSame([], $page);
        $this->assertSame($page, $report, 'Reached the agent, and no person has written: the page lists it, the report counts it.');

        // …and every other reached inquiry has a person's message in it.
        $reachedAnswered = $this->chats('inquiries.answered');
        $this->assertSame([], array_intersect($page, $reachedAnswered));
        $this->assertSame(count($this->chats('inquiries.reached_agent')), count($reachedAnswered) + count($page));
    }

    public function test_the_other_numbers_built_on_answered_follow(): void
    {
        $before = ['answered' => $this->value('leads.answered'), 'waiting' => $this->value('leads.waiting'), 'agents_unanswered' => $this->value('agents.unanswered')];
        $t = $this->assistantThreads();

        // Chat leads: the two never-answered threads are waiting leads and not answered ones.
        $this->assertSame($before['waiting'] + 2, $this->value('leads.waiting'));
        $this->assertSame($before['answered'] + 2, $this->value('leads.answered'), 'ack_then_agent and client_last_after_ack, never the assistant-only ones.');
        $waiting = app(DrillService::class)->drill('leads.waiting', $this->range, $this->now, [], 1, 50);
        $this->assertSame($this->value('leads.waiting'), $waiting['meta']['total']);
        $this->assertContains($t['ack_only'] * 10 + LeadQueries::SOURCES['listing'], $this->leadKeys('leads.waiting'));
    }

    /** @return list<int> */
    private function leadKeys(string $key): array
    {
        $ids = app(LeadQueries::class)->source($key, $this->range, $this->now)->pluck('ld.lead_key')->map(fn ($v) => (int) $v)->all();
        sort($ids);

        return $ids;
    }

    // ── 3. The audit queue is the page's own tile ───────────────────────────

    /** The Audit Listings page's "Not Audited" tile: GET /all-listings with the tile's fixed filters. */
    private function pageTile(array $extra = []): int
    {
        // What All Listings reads and the report's fixture leaves out.
        if (! Schema::hasColumn('listings', 'is_featured')) {
            Schema::table('listings', function (Blueprint $t) {
                $t->boolean('is_featured')->default(false);
                $t->timestamp('featured_until')->nullable();
                $t->unsignedBigInteger('clicks')->default(0);
                $t->string('photos_migration_note')->nullable();
            });
        }

        if (! Schema::hasColumn('property_attributes', 'deleted_at')) {
            Schema::table('property_attributes', function (Blueprint $t) {
                $t->softDeletes();
            });
        }
        if (! Schema::hasTable('conversation_users')) {
            Schema::create('conversation_users', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('conversation_id');
                $t->unsignedBigInteger('user_id');
                $t->timestamp('archived_at')->nullable();
                $t->timestamp('removed_at')->nullable();
                $t->timestamp('purged_at')->nullable();
            });
        }

        $user = new User;
        $user->id = 1;
        $user->setRelation('role', (new Role)->forceFill(['name' => 'admin']));
        $request = Request::create('/api/all-listings', 'GET', ['verification_status' => 'unverified', 'ats_status' => 'approved', 'sort' => 'created', 'per_page' => 5] + $extra);
        $request->setUserResolver(fn () => $user);

        return app(ListingController::class)->allListings($request)->resource->total();
    }

    public function test_the_audit_queue_counts_what_the_audit_pages_not_audited_tile_counts(): void
    {
        $this->assertTrue(MetricRegistry::has('audit.queue'));
        $def = MetricRegistry::get('audit.queue');
        $this->assertSame(['listing', 'listing', 'now', 'count'], [$def['family'], $def['entity'], $def['as_of'], $def['kind']]);

        // The fixture: L2 L5 L7 L10 are unaudited with an approved ATS; L4 (pending), L6 (rejected) are unaudited without.
        $this->assertSame(4, $this->value('audit.queue'));
        $this->assertSame(6, $this->value('audit.unverified'), 'Every listing with no verification status, whatever its ATS.');
        $this->assertSame($this->pageTile(), $this->value('audit.queue'));
        $this->assertSame($this->drillTotal('audit.queue'), $this->value('audit.queue'));
    }

    public function test_the_audit_queue_has_the_pages_own_scope_not_the_reports_lens(): void
    {
        // A fourth category, a listing whose property was marked deleted, a deleted listing and a deleted property:
        // the page lists the first two, never the last two.
        DB::table('categories')->insert(['id' => 4, 'name' => 'Assume Balance']);
        [$a] = [$this->id['a1']];
        $assume = $this->makeListing($a, ['category' => 4]);
        $marked = $this->makeListing($a, ['status' => 'deleted']);
        $trashed = $this->makeListing($a);
        DB::table('listings')->where('id', $trashed)->update(['deleted_at' => $this->utc('2026-11-09 10:00')]);
        $orphan = $this->makeListing($a);
        DB::table('properties')->where('id', DB::table('listings')->where('id', $orphan)->value('property_id'))->update(['deleted_at' => $this->utc('2026-11-09 10:00')]);

        $this->assertSame(6, $this->value('audit.queue'));
        $this->assertSame(6, $this->pageTile());
        $this->assertSame(6, $this->drillTotal('audit.queue'));

        // The list behind the number holds every one of them, the fourth category's and the marked-deleted one's included.
        $rows = app(DrillService::class)->drill('audit.queue', $this->range, $this->now, [], 1, 25)['rows'];
        $this->assertCount(6, $rows);
        $this->assertContains($assume, array_map(fn ($r) => $r['listing']['id'], $rows));
        $this->assertContains($marked, array_map(fn ($r) => $r['listing']['id'], $rows));

        // Its filters narrow it as the page's agent filter does.
        $this->assertSame($this->pageTile(['agent_id' => $this->id['a1']]), $this->value('audit.queue', ['agent_id' => $this->id['a1']]));
        $this->assertSame(0, $this->value('audit.queue', ['agent_id' => $this->id['a6']]));
    }

    // ── 4. Briefs: buyers and sellers, and an admin's own link ──────────────

    public function test_an_admin_links_briefs_are_counted_and_briefs_are_split_by_kind(): void
    {
        // The fixture has one buyer brief on a1's link and one on an admin's own link (no agent). Add a seller on a3's.
        $this->makeBrief($this->id['a3'], '2026-11-08 09:00', 'seller', 'Sam Seller');
        $this->makeBrief(null, '2026-11-09 09:00', 'seller', 'Admin Seller');

        $this->assertSame(4, $this->value('briefs.received'), 'Every brief on any Buyer & Seller Link, an admin\'s included.');
        $this->assertSame(2, $this->value('briefs.buyer'));
        $this->assertSame(2, $this->value('briefs.seller'));
        $this->assertSame($this->value('briefs.received'), $this->value('briefs.buyer') + $this->value('briefs.seller'));

        foreach (['briefs.received', 'briefs.buyer', 'briefs.seller'] as $key) {
            $this->assertSame($this->value($key), $this->drillTotal($key), "drill of {$key}");
        }

        // They are leads too, so All leads takes them (10 before: 6 inquiries, 2 messages, a brief, a registration).
        $this->assertSame(10 + 3, $this->value('leads.all'));
    }

    public function test_an_admin_links_brief_belongs_to_no_agent_and_no_team(): void
    {
        $this->makeBrief(null, '2026-11-09 09:00', 'seller', 'Admin Seller');

        // The company total has it; an agent's, a team's and the "no team" cut do not (it has no agent).
        $this->assertSame(3, $this->value('briefs.received'));
        $this->assertSame(1, $this->value('briefs.received', ['agent_id' => $this->id['a1']]));
        $this->assertSame(1, $this->value('briefs.received', ['team_id' => $this->id['alpha']]));
        $this->assertSame(0, $this->value('briefs.received', ['team_id' => 0]));
        // …and it sits under "No office region", as the agents page folds a row with no office.
        $this->assertSame(2, $this->value('briefs.received', ['office_region' => 'unassigned']));
        $this->assertSame(1, $this->value('briefs.received', ['office_region' => 'cebu']));

        // An agent with leads is one with a lead of their own: the admin's link makes no agent.
        $this->assertSame(4, $this->value('agents.with_leads'));

        // Its row in the list says so rather than naming someone.
        $page = app(DrillService::class)->drill('briefs.seller', $this->range, $this->now, [], 1, 10);
        $this->assertSame(1, $page['meta']['total']);
        $this->assertNull($page['rows'][0]['agent']);
        $this->assertSame('Wants to sell', $page['rows'][0]['about']);
    }

    public function test_briefs_by_kind_narrow_like_every_lead_number(): void
    {
        $this->makeBrief($this->id['a1'], '2026-11-07 15:00', 'seller', 'Sara Seller');

        $this->assertSame(1, $this->value('briefs.buyer', ['agent_id' => $this->id['a1']]));
        $this->assertSame(1, $this->value('briefs.seller', ['agent_id' => $this->id['a1']]));
        $this->assertSame(0, $this->value('briefs.buyer', ['agent_id' => $this->id['a3']]));
        $this->assertSame(2, $this->value('briefs.received', ['team_id' => $this->id['alpha']]));
    }

    // ── 5. A compare that cannot apply says so ──────────────────────────────

    public function test_a_compare_asked_of_a_number_measured_now_says_it_does_not_apply(): void
    {
        $c = app(ExecutiveReportService::class)->context($this->range, $this->now);

        $now = $c->stat('inquiries.hanging.total', compare: true);
        $this->assertSame('not_applicable', $now['compare_status']);
        $this->assertStringContainsString('as of now', $now['compare_note']);
        $this->assertArrayNotHasKey('previous', $now);

        $range = $c->stat('deals.sold', compare: true);
        $this->assertArrayHasKey('previous', $range);
        $this->assertArrayNotHasKey('compare_status', $range, 'Nothing new on a stat the compare applied to.');

        // Not asked, nothing added: the website's tiles that never compare are as they were.
        $this->assertArrayNotHasKey('compare_status', $c->stat('inquiries.hanging.total'));
    }

    public function test_fh_ones_answer_says_whether_the_compare_was_given(): void
    {
        $service = app(MetricService::class);

        $now = $service->value('listings.live', $this->range, [], true);
        $this->assertNull($now['compare']);
        $this->assertSame('not_applicable', $now['compare_status']);
        $this->assertNotEmpty($now['compare_note']);

        $range = $service->value('deals.sold', $this->range, [], true);
        $this->assertSame('applied', $range['compare_status']);
        $this->assertNotNull($range['compare']);
        $this->assertNull($range['compare_note']);

        $plain = $service->value('deals.sold', $this->range, [], false);
        $this->assertSame('not_requested', $plain['compare_status']);
        $this->assertNull($plain['compare']);

        // Through the batch, per metric.
        $batch = $service->batch(['listings.live', 'deals.sold'], ['listings.live', 'deals.sold'], $this->range, []);
        $this->assertSame(['not_applicable', 'applied'], [$batch['results']['listings.live']['compare_status'], $batch['results']['deals.sold']['compare_status']]);
    }

    // ── 7. Buyer Form registrations ─────────────────────────────────────────

    public function test_the_buyer_form_leads_are_not_called_open_house_registrations(): void
    {
        $def = MetricRegistry::get('open_house.registrations');
        $this->assertSame('Buyer Form registrations', $def['label']);
        $this->assertSame('Buyer Form registrations', $def['ai']);
        $this->assertSame('Buyer Form registration', LeadQueries::LABELS['open_house']);

        // The stored key and the source digit stay: nothing kept or cached under them breaks.
        $this->assertSame(4, LeadQueries::SOURCES['open_house']);
        $this->assertSame(1, $this->value('open_house.registrations'));

        foreach (MetricRegistry::keys() as $key) {
            $d = MetricRegistry::get($key);
            $this->assertDoesNotMatchRegularExpression('/open[- ]house/i', $d['label'].' '.$d['ai'].' '.$d['hint'], "{$key}'s words");
        }

        $row = app(DrillService::class)->drill('open_house.registrations', $this->range, $this->now, [], 1, 5)['rows'][0];
        $this->assertSame('Buyer Form registration', $row['source']);
    }

    // ── A changed definition is not served from an old cache ────────────────

    public function test_numbers_kept_under_the_old_definitions_are_not_served(): void
    {
        // What an earlier release left in the shared cache for these dates.
        $summaryKey = 'exec-report:v1:summary:'.$this->range->key();
        Cache::put($summaryKey, ['stale' => true, 'meta' => ['built_at' => $this->now->getTimestamp(), 'ttl' => 600]], 600);
        $drillKey = 'exec-report:v1:drill:'.$this->range->key().':'.sha1(json_encode(['inquiries.answered', [], 1, 25, null, null]));
        Cache::put($drillKey, ['stale' => true], 600);
        $valueKey = 'fhone:v1:value:'.sha1(json_encode(['inquiries.answered', $this->range->key(), [], false]));
        Cache::put($valueKey, ['stale' => true], 600);

        $this->assertArrayNotHasKey('stale', app(ExecutiveReportService::class)->summary($this->range, $this->now));
        $this->assertArrayNotHasKey('stale', app(DrillService::class)->drill('inquiries.answered', $this->range, $this->now, [], 1, 25));
        $this->assertArrayNotHasKey('stale', app(MetricService::class)->value('inquiries.answered', $this->range, [], false));
    }
}
