<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Mcp\Support\McpLinks;
use App\Models\Setting;
use App\Models\User;
use App\Services\FhOne\MetricService;
use App\Services\Inquiry\UnansweredInquiryService;
use App\Services\McpToday\TodayService;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AssertsRecordLinks;
use Tests\Concerns\CreatesCompanyEventTables;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * fh_today, the admin's morning check: what is waiting, each with a count, a line on what it means and a link to
 * the page that handles it. Behind the "More answers" switch, for admins only.
 *
 * Runs on the Executive Report's fixture (seedExecutiveScenario()), today being Nov 10, 2026, 2 PM in Manila.
 * What it holds that the check reads: one inquiry waiting for approval (L3's), two approved ones nobody answered
 * (L4's and the one after the "sold" claim), one listing sent back for re-review (L9), one flagged (L8), six that
 * were never audited, and Authority to Sell: L1's ends Nov 20, L3's is past its date, L8's is marked expired.
 * The website is https://example.test here.
 */
class FhTodayTest extends TestCase
{
    use AssertsRecordLinks;
    use CreatesCompanyEventTables;
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    private const SITE = 'https://example.test';

    /** The sections, in the order they are told. */
    private const SECTIONS = [
        'inquiries_pending_approval', 'inquiries_unanswered', 'contact_inbox_unread', 'new_leads', 'reactivation_requests',
        'audit_re_review', 'audit_flagged', 'audit_not_audited', 'ats', 'events',
    ];

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $otherAdminKey;

    private string $leaderKey;

    private string $agentKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        // Held in UTC like the app's own clock (a model reads its dates back in the clock's zone).
        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        config(['fhmcp.consent_url' => self::SITE.'/connect/claude']);
        $this->createExecutiveReportTables();

        // The Contact Inbox, as the website has it.
        Schema::create('inquiries', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->text('message');
            $table->string('source')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
            '2026_11_24_000002_add_who_to_mcp_keys_table.php',
            '2026_11_24_000003_let_mcp_keys_be_permanent.php',
            '2026_11_23_000001_create_inquiry_reads_table.php',
            '2026_11_11_000002_create_inquiry_ai_replies.php',
            '2026_11_20_000001_create_reactivation_requests_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        $this->createCompanyEventTables();

        // The brief's answers, which the grade reads (the fixture keeps only who and when).
        Schema::table('client_briefs', function (Blueprint $table) {
            $table->string('budget', 20)->nullable();
            $table->text('profile')->nullable();
        });

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->id['admin2'] = $this->makeUser(self::ADMIN, ['name' => 'The Other Boss', 'email' => 'other@example.com']);

        $this->seedWhatIsWaiting();

        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->otherAdminKey = $this->keyFor($this->id['admin2']);
        $this->leaderKey = $this->keyFor($this->id['u1']);
        $this->agentKey = $this->keyFor($this->id['u3']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── What the day holds ──────────────────────────────────────────────────

    private function seedWhatIsWaiting(): void
    {
        // Of the two approved inquiries nobody answered, the assistant already gave one client the office number,
        // and the other one's agent has not been on FH for a month.
        $chat = DB::table('chats')->where('type', 'listing')->where('type_id', $this->id['L4'])->value('id');
        DB::table('inquiry_ai_replies')->insert([
            'conversation_id' => DB::table('conversations')->where('chat_id', $chat)->value('id'),
            'stage' => 'escalation', 'status' => 'sent', 'created_at' => $this->utc('2026-11-08 12:00'), 'updated_at' => $this->utc('2026-11-08 12:00'),
        ]);
        DB::table('login_logs')->where('user_id', $this->id['u1'])->update(['logged_in_at' => $this->utc('2026-10-01 09:00')]);
        DB::table('users')->where('id', $this->id['u1'])->update(['last_online_at' => $this->utc('2026-10-01 09:00')]);

        // Deactivated agents asking to be switched back on: two waiting, two answered.
        foreach ([['a5', 'pending'], ['a6', 'pending'], ['a4', 'approved'], ['a3', 'declined']] as [$agent, $status]) {
            DB::table('reactivation_requests')->insert([
                'agent_id' => $this->id[$agent],
                'user_id' => DB::table('agents')->where('id', $this->id[$agent])->value('user_id'),
                'reason' => 'I was away and will sign in every week from now on.',
                'status' => $status, 'created_at' => $this->utc('2026-11-05 09:00'), 'updated_at' => $this->utc('2026-11-05 09:00'),
            ]);
        }

        // Briefs of the last three days (Nov 8, 9 and 10 in Manila). Two hot buyers (one on an admin's own link),
        // a warm one, one only exploring, one to nurture, one seller; and two that are too early to count.
        $hot = ['budget' => '5m_8m', 'profile' => ['buy_timeline' => '1_3m', 'readiness' => 'serious', 'payment' => 'cash']];
        $this->brief('buyer', '2026-11-10 09:00', $this->id['a1'], $hot, 'Hot Buyer One');
        $this->brief('buyer', '2026-11-09 18:00', null, $hot, 'Hot Buyer Admin Link');
        $this->brief('buyer', '2026-11-08 00:00', $this->id['a2'], ['budget' => '1m_2m', 'profile' => ['buy_timeline' => '6_12m', 'readiness' => 'serious', 'payment' => 'cash']], 'Warm Buyer');
        $this->brief('buyer', '2026-11-09 12:00', $this->id['a2'], ['budget' => '5m_8m', 'profile' => ['readiness' => 'exploring']], 'Exploring Buyer');
        $this->brief('buyer', '2026-11-10 08:00', $this->id['a3'], ['budget' => 'under_1m', 'profile' => []], 'Nurture Buyer');
        $this->brief('seller', '2026-11-09 10:00', $this->id['a3'], ['budget' => null, 'profile' => ['asking_price' => '4500000']], 'Seller One');
        $this->brief('buyer', '2026-11-07 23:59', $this->id['a1'], $hot, 'Too Early Buyer');

        // Contact Inbox: four submissions. The admin has read the first, so it is unread only for the other admin;
        // the third was read before reads were kept per admin (read for everyone without a read of their own); the
        // fourth the admin marked unread again.
        foreach ([
            ['Maria Contact', 'maria.contact@example.com', 'Please call me on 09171234567 about a lot', null],
            ['Juan Contact', 'juan.contact@example.com', 'Do you have condos near the IT Park?', null],
            ['Ana Contact', 'ana.contact@example.com', 'Old question, already read', $this->utc('2026-09-01 09:00')],
            ['Pedro Contact', 'pedro.contact@example.com', 'Selling my house in Talisay', null],
        ] as [$name, $email, $message, $read]) {
            DB::table('inquiries')->insert(['name' => $name, 'email' => $email, 'message' => $message, 'source' => 'contact_us', 'read_at' => $read, 'created_at' => $this->utc('2026-11-09 09:00'), 'updated_at' => $this->utc('2026-11-09 09:00')]);
        }
        DB::table('inquiry_reads')->insert([
            ['inquiry_id' => 1, 'user_id' => $this->id['admin'], 'read_at' => $this->utc('2026-11-09 10:00'), 'created_at' => $this->utc('2026-11-09 10:00'), 'updated_at' => $this->utc('2026-11-09 10:00')],
            ['inquiry_id' => 4, 'user_id' => $this->id['admin'], 'read_at' => null, 'created_at' => $this->utc('2026-11-09 10:00'), 'updated_at' => $this->utc('2026-11-09 10:00')],
        ]);

        // Company events: today's (it started this morning), two more this week, one hidden, one on the last day
        // of the window and one at its very end (the 24th at midnight is outside); yesterday's, a deleted one.
        $this->id['e_today'] = $this->event('Sales Huddle', '2026-11-10 09:00');
        $this->id['e_12'] = $this->event('Mantra Open House', '2026-11-12 09:00', ['capacity' => 50]);
        $this->id['e_15'] = $this->event('Closed Caravan', '2026-11-15 08:00', ['is_public' => false, 'registration_open' => false]);
        $this->id['e_18'] = $this->event('Cebu Expo', '2026-11-18 10:00');
        $this->id['e_20'] = $this->event('Year-End Party', '2026-11-20 18:00');
        $this->id['e_23'] = $this->event('Last Day Seminar', '2026-11-23 23:30');
        $this->event('Outside Window', '2026-11-24 00:00');
        $this->event('Yesterday Summit', '2026-11-09 09:00');
        $this->event('Cancelled Fair', '2026-11-13 09:00', ['status' => 'deleted']);
    }

    /** @param  array{budget: string|null, profile: array<string, mixed>}  $answers */
    private function brief(string $kind, string $at, ?int $agent, array $answers, string $name): int
    {
        return DB::table('client_briefs')->insertGetId([
            'agent_id' => $agent, 'kind' => $kind, 'name' => $name,
            'budget' => $answers['budget'], 'profile' => json_encode($answers['profile']),
            'created_at' => $this->utc($at), 'updated_at' => $this->utc($at),
        ]);
    }

    private function event(string $title, string $starts, array $over = []): int
    {
        return DB::table('company_events')->insertGetId($over + [
            'title' => $title,
            'slug' => Str::slug($title),
            'starts_at' => $this->utc($starts),
            'timezone' => 'Asia/Manila',
            'place' => 'Cebu City',
            'status' => 'active',
            'is_public' => true,
            'registration_open' => true,
        ]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function switchTo(string $mode): void
    {
        Setting::set(Capability::More->key(), $mode);
    }

    private function keyFor(int $userId): string
    {
        return McpKeys::issue(User::query()->findOrFail($userId), 'test')['key'];
    }

    private function rpc(string $method, array $params = [], ?string $key = null): TestResponse
    {
        // Each call is its own request: no one stays signed in from the one before.
        $this->app['auth']->forgetGuards();

        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'];

        if ($key !== null) {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $headers);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null}
     */
    private function tool(string $tool, array $arguments, string $key): array
    {
        $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $key);
        $text = (string) $response->json('result.content.0.text');

        return [
            'rpc_error' => $response->json('error.message'),
            'is_error' => (bool) $response->json('result.isError'),
            'text' => $text,
            'data' => json_decode($text, true),
        ];
    }

    /** @param  array{rpc_error: string|null, is_error: bool}  $answer */
    private function refused(array $answer): bool
    {
        return $answer['is_error'] || $answer['rpc_error'] !== null;
    }

    /** @return list<string> */
    private function toolsFor(string $key): array
    {
        $names = collect($this->rpc('tools/list', [], $key)->json('result.tools'))->pluck('name')->all();
        sort($names);

        return $names;
    }

    /**
     * The morning check, with the switch on.
     *
     * @return array<string, mixed>
     */
    private function today(?string $key = null): array
    {
        $this->switchTo('admins');

        $answer = $this->tool('fh_today', [], $key ?? $this->adminKey);

        $this->assertNull($answer['rpc_error'], (string) $answer['rpc_error']);
        $this->assertFalse($answer['is_error'], $answer['text']);

        return $answer['data'];
    }

    /**
     * One section of an answer.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function section(array $data, string $key): array
    {
        $section = collect($data['sections'])->firstWhere('key', $key);
        $this->assertNotNull($section, "no section {$key}");

        return $section;
    }

    /** What the AI Report itself says, asked the way the tool asks it. */
    private function reportNumbers(): array
    {
        $end = ReportRange::today();
        $range = ReportRange::resolve(Carbon::createFromFormat('!Y-m-d', $end, ReportRange::TZ)->subDays(29)->format('Y-m-d'), $end);
        $ids = ['inquiries.pending_now', 'audit.pending_review', 'audit.flagged', 'audit.unverified', 'ats.expiring_30d', 'ats.expired', 'ats.past_expiry'];

        $batch = app(MetricService::class)->batch($ids, [], $range, []);
        $this->assertSame([], $batch['errors']);

        return array_map(fn (array $result) => $result['value'], $batch['results']);
    }

    // ── Who is offered it ───────────────────────────────────────────────────

    public function test_with_the_switch_off_the_tool_is_not_listed_and_cannot_be_called_by_anyone(): void
    {
        $before = DB::table('mcp_calls')->count();

        foreach ([$this->adminKey, $this->leaderKey, $this->agentKey] as $key) {
            $this->assertNotContains('fh_today', $this->toolsFor($key));
            $this->assertTrue($this->refused($this->tool('fh_today', [], $key)));
        }

        // Nothing ran, so nothing is on record as run: the three attempts are on record as denied (RecordedCallTool).
        $this->assertSame($before + 3, DB::table('mcp_calls')->count());
        $this->assertSame(['denied', 'denied', 'denied'], DB::table('mcp_calls')->orderByDesc('id')->limit(3)->pluck('outcome')->all());
    }

    public function test_admins_only_shows_it_to_admins_and_everyone_does_not_widen_an_admin_tool(): void
    {
        foreach (['admins', 'on'] as $mode) {
            $this->switchTo($mode);

            $this->assertContains('fh_today', $this->toolsFor($this->adminKey), $mode);
            $this->assertFalse($this->refused($this->tool('fh_today', [], $this->adminKey)), $mode);

            // The company's numbers: a team leader and an agent are not shown it, and cannot call it by name.
            foreach ([$this->leaderKey, $this->agentKey] as $key) {
                $this->assertNotContains('fh_today', $this->toolsFor($key), $mode);
                $this->assertTrue($this->refused($this->tool('fh_today', [], $key)), $mode);
            }
        }

        $this->switchTo('off');
        $this->assertNotContains('fh_today', $this->toolsFor($this->adminKey));
        $this->assertTrue($this->refused($this->tool('fh_today', [], $this->adminKey)));
    }

    public function test_the_tool_is_read_only_takes_no_arguments_and_describes_what_it_returns(): void
    {
        $this->switchTo('admins');

        $tool = collect($this->rpc('tools/list', [], $this->adminKey)->json('result.tools'))->firstWhere('name', 'fh_today');

        $this->assertNotNull($tool);
        $this->assertSame('Filipino Homes: today', $tool['title']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertFalse($tool['annotations']['openWorldHint']);
        $this->assertDoesNotMatchRegularExpression('/(create|update|delete|drop|truncate|insert|exec|run|sql|shell|write|remove|send|query|command)/i', $tool['name']);
        $this->assertSame([], $tool['inputSchema']['properties'] ?? []);
        $this->assertStringContainsString('Read-only', $tool['description']);
        $this->assertStringNotContainsString('You must', $tool['description']);

        // An argument it does not declare is not taken in.
        $answer = $this->tool('fh_today', ['days' => 365, 'admin_id' => $this->id['admin2']], $this->adminKey);
        $this->assertFalse($answer['is_error'], $answer['text']);
    }

    // ── What it says ────────────────────────────────────────────────────────

    public function test_each_thing_waiting_has_a_count_a_line_on_what_it_means_and_a_link_to_where_it_is_handled(): void
    {
        $data = $this->today();

        $this->assertSame(['as_of', 'sections', 'how_counted'], array_keys($data));
        $this->assertSame('2026-11-10T14:00:00+08:00', $data['as_of']);
        $this->assertSame(self::SECTIONS, array_column($data['sections'], 'key'));

        $links = [
            'inquiries_pending_approval' => McpLinks::adminInquiries(),
            'inquiries_unanswered' => McpLinks::adminUnansweredInquiries(),
            'contact_inbox_unread' => McpLinks::adminContactInbox(),
            'new_leads' => McpLinks::adminBuyerSellerLeads(),
            'reactivation_requests' => McpLinks::adminReactivationRequests(),
            'audit_re_review' => McpLinks::adminListingsForReAudit(),
            'audit_flagged' => McpLinks::adminListingsFlagged(),
            'audit_not_audited' => McpLinks::adminListingsNotAudited(),
            'ats' => McpLinks::adminAuthorityToSell(),
            'events' => McpLinks::adminEvents(),
        ];

        foreach ($data['sections'] as $section) {
            $this->assertIsInt($section['count'], $section['key']);
            $this->assertNotSame('', trim($section['meaning']), $section['key']);
            $this->assertSame($links[$section['key']], $section['link'], $section['key']);
            $this->assertStringStartsWith(self::SITE.'/admin/', $section['link'], $section['key']);
            // A line, not a paragraph.
            $this->assertLessThan(140, strlen($section['meaning']), $section['key']);
        }

        $this->assertStringContainsString('as_of', $data['how_counted']);
    }

    public function test_the_counts_are_what_the_fixture_holds(): void
    {
        $data = $this->today();

        $this->assertSame(1, $this->section($data, 'inquiries_pending_approval')['count']);
        $this->assertSame(2, $this->section($data, 'inquiries_unanswered')['count']);
        $this->assertSame(['given_the_office_number' => 1, 'agent_not_on_fh' => 1], $this->section($data, 'inquiries_unanswered')['detail']);
        $this->assertSame(2, $this->section($data, 'reactivation_requests')['count']);
        $this->assertSame(1, $this->section($data, 'audit_re_review')['count']);
        $this->assertSame(1, $this->section($data, 'audit_flagged')['count']);
        $this->assertSame(6, $this->section($data, 'audit_not_audited')['count']);

        $ats = $this->section($data, 'ats');
        $this->assertSame(3, $ats['count']);
        $this->assertSame(['ending_within_30_days' => 1, 'marked_expired' => 1, 'past_date_still_approved' => 1], $ats['detail']);
    }

    public function test_the_numbers_are_the_ai_reports_own_and_the_pages_own(): void
    {
        $data = $this->today();
        $report = $this->reportNumbers();

        $this->assertSame($report['inquiries.pending_now'], $this->section($data, 'inquiries_pending_approval')['count']);
        $this->assertSame($report['audit.pending_review'], $this->section($data, 'audit_re_review')['count']);
        $this->assertSame($report['audit.flagged'], $this->section($data, 'audit_flagged')['count']);
        $this->assertSame($report['audit.unverified'], $this->section($data, 'audit_not_audited')['count']);
        $this->assertSame($report['ats.expiring_30d'] + $report['ats.expired'] + $report['ats.past_expiry'], $this->section($data, 'ats')['count']);

        // And the same numbers Claude's other tool gives for the same ask.
        foreach (['inquiries.pending_now' => 'inquiries_pending_approval', 'audit.flagged' => 'audit_flagged', 'ats.expired' => null] as $metric => $section) {
            $answer = $this->tool('fh_metric', ['metric' => $metric], $this->adminKey);
            $this->assertFalse($answer['is_error'], $answer['text']);
            $this->assertSame($report[$metric], $answer['data']['value'], $metric);
        }

        $unanswered = app(UnansweredInquiryService::class)->counts();
        $this->assertSame($unanswered['all'], $this->section($data, 'inquiries_unanswered')['count']);
        $this->assertSame($unanswered['office_number'], $this->section($data, 'inquiries_unanswered')['detail']['given_the_office_number']);
        $this->assertSame($unanswered['inactive_agent'], $this->section($data, 'inquiries_unanswered')['detail']['agent_not_on_fh']);
    }

    public function test_the_leads_of_the_last_three_days_say_how_many_buyers_are_hot_or_warm_and_name_no_one(): void
    {
        $data = $this->today();
        $leads = $this->section($data, 'new_leads');

        // Nov 8 00:00 (the first minute of the window) to Nov 10: six briefs; the one at 23:59 on the 7th and the
        // fixture's two on the 7th are too early.
        $this->assertSame(6, $leads['count']);
        $this->assertSame(['buyers' => 5, 'sellers' => 1, 'hot' => 2, 'warm' => 1], $leads['detail']);
        $this->assertSame(['key', 'count', 'meaning', 'link', 'detail'], array_keys($leads));

        $this->assertDoesNotMatchRegularExpression('/Hot Buyer|Warm Buyer|Exploring Buyer|Nurture Buyer|Seller One|Too Early|Brief Client|Ana Buyer/', json_encode($data), 'no one is named');
    }

    public function test_the_unread_contact_inbox_is_the_askers_own_and_only_a_count(): void
    {
        $mine = $this->section($this->today(), 'contact_inbox_unread');
        $theirs = $this->section($this->today($this->otherAdminKey), 'contact_inbox_unread');

        // The first is read for this admin only; the third was read before reads were kept per admin; the fourth
        // was marked unread again.
        $this->assertSame(2, $mine['count']);
        $this->assertSame(3, $theirs['count']);
        $this->assertSame(['key', 'count', 'meaning', 'link'], array_keys($mine), 'a count and nothing else');

        // Not who wrote, not what they wrote.
        $text = json_encode([$mine, $theirs]);
        $this->assertDoesNotMatchRegularExpression('/Maria Contact|Juan Contact|Ana Contact|Pedro Contact|@|0917|condos|Talisay/', $text);
    }

    public function test_events_from_today_through_the_next_fourteen_days_are_counted_and_the_first_few_named(): void
    {
        $events = $this->section($this->today(), 'events');

        // Today's (it started at 9 this morning), the 12th, the hidden one on the 15th, the 18th, the 20th and the
        // one at 11:30 PM on the 23rd. Not the 24th at midnight, not yesterday's, not the deleted one.
        $this->assertSame(6, $events['count']);
        $this->assertCount(5, $events['items'], 'five are named, the count says how many there are');

        // Each with the one link to show for it: the event's own editor, a hidden one's too.
        $editor = fn (string $event): string => self::SITE.'/admin/events?edit='.$this->id[$event];

        $this->assertSame([
            ['id' => $this->id['e_today'], 'name' => 'Sales Huddle', 'starts_at' => '2026-11-10T09:00:00+08:00', 'shown_on_website' => true, 'registration_open' => true, 'link' => $editor('e_today')],
            ['id' => $this->id['e_12'], 'name' => 'Mantra Open House', 'starts_at' => '2026-11-12T09:00:00+08:00', 'shown_on_website' => true, 'registration_open' => true, 'link' => $editor('e_12')],
            ['id' => $this->id['e_15'], 'name' => 'Closed Caravan', 'starts_at' => '2026-11-15T08:00:00+08:00', 'shown_on_website' => false, 'registration_open' => false, 'link' => $editor('e_15')],
            ['id' => $this->id['e_18'], 'name' => 'Cebu Expo', 'starts_at' => '2026-11-18T10:00:00+08:00', 'shown_on_website' => true, 'registration_open' => true, 'link' => $editor('e_18')],
            ['id' => $this->id['e_20'], 'name' => 'Year-End Party', 'starts_at' => '2026-11-20T18:00:00+08:00', 'shown_on_website' => true, 'registration_open' => true, 'link' => $editor('e_20')],
        ], $events['items']);
    }

    public function test_an_agents_event_that_no_page_shows_is_not_reported_as_shown_on_the_website(): void
    {
        $this->givePage($this->id['a3'], 'agent-three');
        $onPage = $this->event('Agent Page Fair', '2026-11-11 10:00', ['agent_id' => $this->id['a3'], 'placement' => 'own_page']);
        $nowhere = $this->event('Pageless Fair', '2026-11-11 11:00', ['agent_id' => $this->id['a6'], 'placement' => 'own_page']);

        $items = collect($this->section($this->today(), 'events')['items'])->keyBy('id');

        // Public, but no page shows the second (its agent has no page): the admin is not told the website shows it.
        $this->assertTrue($items[$onPage]['shown_on_website']);
        $this->assertFalse($items[$nowhere]['shown_on_website']);
        $this->assertSame(self::SITE.'/admin/events?edit='.$nowhere, $items[$nowhere]['link'], 'it is still the admin\'s to run');
    }

    public function test_a_day_with_nothing_waiting_says_zero_and_not_nothing(): void
    {
        foreach (['reactivation_requests', 'client_briefs', 'inquiry_reads', 'company_events'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('inquiries')->update(['read_at' => now()]);
        DB::table('conversations')->update(['status' => 'closed']);

        $data = $this->today();

        foreach (['inquiries_pending_approval', 'inquiries_unanswered', 'contact_inbox_unread', 'new_leads', 'reactivation_requests', 'events'] as $key) {
            $this->assertSame(0, $this->section($data, $key)['count'], $key);
        }

        $this->assertSame(['buyers' => 0, 'sellers' => 0, 'hot' => 0, 'warm' => 0], $this->section($data, 'new_leads')['detail']);
        $this->assertSame([], $this->section($data, 'events')['items']);
    }

    // ── Kept for two minutes ────────────────────────────────────────────────

    public function test_a_second_call_within_two_minutes_is_served_from_cache_but_the_admins_own_count_is_not(): void
    {
        $first = $this->today();

        // The company moves on, and so does this admin's inbox.
        DB::table('reactivation_requests')->insert([
            'agent_id' => $this->id['a2'], 'user_id' => DB::table('agents')->where('id', $this->id['a2'])->value('user_id'),
            'reason' => 'Back from leave.', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inquiry_reads')->where('inquiry_id', 4)->update(['read_at' => now()]);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        Carbon::setTestNow(now()->addSeconds(90));
        $second = $this->today();

        $this->assertSame($first['as_of'], $second['as_of'], 'the company\'s part was not worked out again');
        $this->assertSame(2, $this->section($second, 'reactivation_requests')['count'], 'the new request is not there yet');
        $this->assertSame($first['sections'][1], $second['sections'][1]);

        // Nothing the company's part reads was read again; the admin's own unread count was.
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => preg_match('/\b(reactivation_requests|client_briefs|company_events|conversations|listings|properties)\b/', $sql) === 1)));
        $this->assertSame(2, $this->section($first, 'contact_inbox_unread')['count']);
        $this->assertSame(1, $this->section($second, 'contact_inbox_unread')['count'], 'read at once, not kept');

        // After two minutes it is worked out again.
        Carbon::setTestNow(now()->addSeconds(40));
        $third = $this->today();

        $this->assertNotSame($first['as_of'], $third['as_of']);
        $this->assertSame(3, $this->section($third, 'reactivation_requests')['count']);
    }

    public function test_the_kept_part_is_one_for_every_admin_and_never_holds_an_admins_own_count(): void
    {
        $this->today();

        $kept = Cache::get(TodayService::CACHE_KEY);

        $this->assertIsArray($kept);
        $this->assertSame(['as_of', 'sections'], array_keys($kept));
        $this->assertArrayNotHasKey('contact_inbox_unread', $kept['sections']);
        $this->assertSame(120, TodayService::CACHE_SECONDS);

        // The other admin is served the same company part and has their own count.
        $other = $this->today($this->otherAdminKey);
        $this->assertSame($kept['as_of'], $other['as_of']);
        $this->assertSame(3, $this->section($other, 'contact_inbox_unread')['count']);
    }

    // ── When a source cannot be read ────────────────────────────────────────

    public function test_a_section_that_cannot_be_read_says_so_with_no_number_and_the_others_still_answer(): void
    {
        Exceptions::fake();
        Schema::drop('reactivation_requests');
        Schema::drop('company_events');

        $data = $this->today();

        foreach (['reactivation_requests' => McpLinks::adminReactivationRequests(), 'events' => McpLinks::adminEvents()] as $key => $link) {
            $section = $this->section($data, $key);

            $this->assertNull($section['count'], $key);
            $this->assertSame('Could not be read just now.', $section['note'], $key);
            $this->assertSame($link, $section['link'], $key);
            $this->assertNotSame('', $section['meaning'], $key);
        }

        $this->assertSame(1, $this->section($data, 'audit_flagged')['count']);
        $this->assertSame(2, $this->section($data, 'inquiries_unanswered')['count']);
        $this->assertSame(6, $this->section($data, 'new_leads')['count']);
        $this->assertSame(2, $this->section($data, 'contact_inbox_unread')['count']);

        // It is reported to us, with what went wrong, and never shown to the admin.
        Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), 'reactivation_requests'));
        Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), 'company_events'));
        $this->assertStringNotContainsString('SQLSTATE', json_encode($data));
    }

    public function test_when_the_ai_reports_numbers_cannot_be_had_only_their_sections_say_so(): void
    {
        Exceptions::fake();
        // Every number from the report reads the properties; the rest of the check does not.
        Schema::drop('properties');

        $data = $this->today();

        foreach (['inquiries_pending_approval', 'audit_re_review', 'audit_flagged', 'audit_not_audited', 'ats'] as $key) {
            $this->assertNull($this->section($data, $key)['count'], $key);
            $this->assertSame('Could not be read just now.', $this->section($data, $key)['note'], $key);
        }

        $this->assertSame(2, $this->section($data, 'inquiries_unanswered')['count']);
        $this->assertSame(2, $this->section($data, 'reactivation_requests')['count']);
        $this->assertSame(6, $this->section($data, 'events')['count']);
        $this->assertSame(2, $this->section($data, 'contact_inbox_unread')['count']);

        Exceptions::assertReported(QueryException::class);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($data));
    }

    // ── What it keeps out, and what it does not do ──────────────────────────

    public function test_the_answer_is_small_and_names_no_client_and_holds_no_contact_detail(): void
    {
        $answer = $this->tool('fh_today', [], (function (): string {
            $this->switchTo('admins');

            return $this->adminKey;
        })());

        $this->assertFalse($answer['is_error'], $answer['text']);
        $this->assertLessThan(6000, strlen($answer['text']), 'a morning check is read in one glance');

        $this->assertDoesNotMatchRegularExpression('/@|09\d{9}|\+63|example\.com|avatar|photo|\.png|\.jpg/i', $answer['text']);

        foreach ($answer['data']['sections'] as $section) {
            $this->assertSame([], array_values(array_filter(array_keys($section), fn (string $key): bool => preg_match('/(phone|mobile|email|whats|viber|avatar|photo|name)/i', $key) === 1)), $section['key']);
        }

        preg_match_all('#https?://[^"\s]+#', $answer['text'], $links);
        $named = count(collect($answer['data']['sections'])->firstWhere('key', 'events')['items'] ?? []);
        $this->assertGreaterThan(0, $named);
        $this->assertCount(10 + $named, $links[0], 'one link for each section, and one for each event that is named');

        foreach ($links[0] as $link) {
            $this->assertStringStartsWith(self::SITE.'/admin/', $link);
        }
    }

    public function test_there_is_no_unusual_section_because_the_business_pulse_flags_nothing(): void
    {
        $this->assertNotContains('unusual', array_column($this->today()['sections'], 'key'));
    }

    public function test_a_call_is_on_record_and_it_writes_nothing_but_the_audit(): void
    {
        $this->switchTo('admins');

        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        $rows = ['users', 'agents', 'listings', 'properties', 'teams', 'team_agents', 'company_events', 'chats', 'messages', 'conversations', 'client_briefs', 'reactivation_requests', 'inquiries', 'inquiry_reads', 'inquiry_ai_replies', 'settings'];
        $count = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), $rows);
        $before = $count();

        $answer = $this->tool('fh_today', [], $this->adminKey);
        $this->assertFalse($answer['is_error'], $answer['text']);

        $this->assertNotEmpty($writes, 'the audit is written');

        foreach ($writes as $sql) {
            $this->assertSame(1, preg_match('/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update(?:\s+or\s+\w+)?)\s+[`"\[]?(\w+)/i', $sql, $target), $sql);
            $this->assertContains($target[1], ['mcp_calls', 'mcp_keys'], 'a call wrote somewhere it should not: '.$sql);
        }

        $this->assertSame($before, $count(), 'looking at the inbox does not mark anything read');

        $call = DB::table('mcp_calls')->where('tool', 'fh_today')->first();
        $this->assertSame('ok', $call->outcome);
        $this->assertSame('admin', $call->role);
    }

    // ── Every row says where it opens ───────────────────────────────────────

    public function test_every_event_named_in_the_morning_check_says_where_it_opens(): void
    {
        $items = $this->section($this->today(), 'events')['items'];

        $this->assertEveryRowIsLinked($items, 'fh_today: the events');
        $this->assertNotContains(null, array_column($items, 'link'), 'an admin has the editor of every event, a hidden one too');
    }
}
