<?php

namespace Tests\Feature;

use App\Mail\InquiryDaySummaryMailer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Reports\Digest\InquiryDaySummary;
use App\Services\Reports\Digest\InquirySummaryRecipients;
use App\Services\Reports\Digest\InquirySummarySettings;
use App\Services\Reports\Executive\ReportRange;
use App\Services\Reports\InquiryDigestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The daily inquiry summary: the numbers (every conversation started that day, as InquiryDigestService counts them, by office
 * region or team), who each summary goes to, what the scheduled command sends under each send mode, and the admin's settings endpoints.
 *
 * "Now" is Nov 10, 2026, 2 PM in Manila. The shared fixture has inquiries on other days; the day built here, Nov 6, has
 * none of its own, so every count below is this test's.
 */
class InquiryDaySummaryTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const DAY = '2026-11-06';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();
        $this->id = $this->seedExecutiveScenario();
        config(['digests.send_mode' => 'live', 'digests.test_recipients' => [], 'digests.claim_store' => 'array']);
        Mail::fake();

        $this->seedDay();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── The day ─────────────────────────────────────────────────────────────

    /**
     * Nov 6: three Cebu inquiries (one answered by the agent, one not, one that only the Assistant answered), a Davao one
     * still waiting for a moderator, a Bohol one that was turned down, one for an agent with no office region, and one from an
     * agent's own account (counted: every conversation is), and, to be left out, one on another day.
     */
    private function seedDay(): void
    {
        [$ana, $anaUser] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Reyes', 'region' => 'cebu']);
        [$ben, $benUser] = $this->makeAgent(['first_name' => 'Ben', 'last_name' => 'Cruz', 'region' => 'davao']);
        [$cara, $caraUser] = $this->makeAgent(['first_name' => 'Cara', 'last_name' => 'Dela', 'region' => 'bohol']);
        [$dan, $danUser] = $this->makeAgent(['first_name' => 'Dan', 'last_name' => 'Yu', 'region' => null]);
        $assistant = $this->makeUser(self::AGENT, ['name' => 'Filipinohomes Assistant']);

        $client = fn (string $name, string $email): int => $this->makeUser(self::CLIENT, ['name' => $name, 'email' => $email]);
        $c1 = $client('Clara One', 'clara.one.secret@example.test');
        $c2 = $client('Carlo Two', 'carlo.two.secret@example.test');
        $c3 = $client('Cora Three', 'cora.three.secret@example.test');
        $c4 = $client('Cesar Four', 'cesar.four.secret@example.test');
        $c5 = $client('Celia Five', 'celia.five.secret@example.test');
        $c6 = $client('Carmen Six', 'carmen.six.secret@example.test');
        $c7 = $client('Cris Seven', 'cris.seven.secret@example.test');

        $sunny = $this->makeListing($ana, ['name' => 'Sunny Condo', 'city' => 10]);
        $shady = $this->makeListing($ana, ['name' => 'Shady House', 'city' => 10, 'subtype' => 21]);
        $davao = $this->makeListing($ben, ['name' => 'Davao Lot', 'city' => 20, 'subtype' => 31, 'lot' => 200, 'floor' => 0]);
        $bohol = $this->makeListing($cara, ['name' => 'Bohol Villa', 'city' => 11, 'subtype' => 21]);
        $nowhere = $this->makeListing($dan, ['name' => 'Nowhere Flat', 'city' => 10]);

        // Cebu: answered by the agent, not answered, and answered only by the Assistant.
        $this->makeInquiry($sunny, $c1, '2026-11-06 09:00', ['agent_user_id' => $anaUser], [[$c1, '2026-11-06 09:00'], [$anaUser, '2026-11-06 09:30']]);
        $this->makeInquiry($sunny, $c2, '2026-11-06 10:00', ['agent_user_id' => $anaUser], [[$c2, '2026-11-06 10:00']]);
        $this->makeInquiry($shady, $c3, '2026-11-06 11:00', ['agent_user_id' => $anaUser], [[$c3, '2026-11-06 11:00'], [$assistant, '2026-11-06 11:01', 'Thanks!', 'active', true]]);
        // Davao: still waiting for approval. Bohol: turned down. No region: accepted.
        $this->makeInquiry($davao, $c4, '2026-11-06 12:00', ['status' => 'pending', 'agent_user_id' => $benUser], [[$c4, '2026-11-06 12:00']]);
        $this->makeInquiry($bohol, $c5, '2026-11-06 13:00', ['status' => 'rejected', 'agent_user_id' => $caraUser], [[$c5, '2026-11-06 13:00']]);
        $this->makeInquiry($nowhere, $c6, '2026-11-06 14:00', ['agent_user_id' => $danUser], [[$c6, '2026-11-06 14:00']]);
        // Not this day, and not a client.
        $this->makeInquiry($sunny, $c7, '2026-11-05 23:30', ['agent_user_id' => $anaUser], [[$c7, '2026-11-05 23:30']]);
        $this->makeInquiry($sunny, $caraUser, '2026-11-06 15:00', ['agent_user_id' => $anaUser], [[$caraUser, '2026-11-06 15:00']]);

        $this->id += compact('ana', 'anaUser', 'ben', 'cara', 'dan', 'sunny', 'shady');
    }

    /** @return array<string, mixed> */
    private function summary(?string $region = null): array
    {
        return app(InquiryDaySummary::class)->forDay(self::DAY, $region);
    }

    public function test_the_day_is_counted_by_office_region_in_the_maps_order_with_no_region_last(): void
    {
        $summary = $this->summary();

        $this->assertSame(['cebu', 'davao', 'bohol', 'unassigned'], array_keys($summary['regions']));
        $this->assertSame('Friday, November 6, 2026', $summary['label']);
        $zero = InquiryDaySummary::zero();
        $this->assertSame([...$zero, 'received' => 7, 'pending_approval' => 1, 'rejected' => 1, 'reached_agent' => 5, 'answered' => 1, 'not_answered' => 4], $summary['totals']);

        // Cebu's fourth is the one from an agent's own account: every conversation counts, whoever started it.
        $this->assertSame([...$zero, 'received' => 4, 'reached_agent' => 4, 'answered' => 1, 'not_answered' => 3], $summary['regions']['cebu']['totals']);
        $this->assertSame([...$zero, 'received' => 1, 'pending_approval' => 1], $summary['regions']['davao']['totals']);
        $this->assertSame(1, $summary['regions']['bohol']['totals']['rejected']);
        $this->assertSame('No office region', $summary['regions']['unassigned']['label']);
        $this->assertSame(1, $summary['regions']['unassigned']['totals']['received']);
    }

    public function test_an_inquiry_only_the_assistant_answered_is_not_answered(): void
    {
        $cebu = $this->summary('cebu')['regions']['cebu'];
        $shady = collect($cebu['inquiries'])->firstWhere('listing', 'Shady House');

        $this->assertSame('not_answered', $shady['state']);
        $this->assertSame('Not answered yet', $shady['state_label']);
    }

    public function test_the_numbers_are_the_daily_reports_for_the_same_day_and_region(): void
    {
        $digest = app(InquiryDigestService::class);
        $day = $digest->build(self::DAY);
        $summary = $this->summary();

        foreach (['cebu', 'davao', 'bohol'] as $region) {
            $userIds = DB::table('agents')->where('region', $region)->whereNotNull('user_id')->pluck('user_id')->all();
            $report = $digest->reportFor($day, $userIds);
            $totals = $summary['regions'][$region]['totals'];

            // The report's "all" leaves out the turned-down ones, which it counts on their own.
            $this->assertSame($report['totals']['all'], $totals['received'] - $totals['rejected'], $region);
            $this->assertSame($report['totals']['rejected'], $totals['rejected'], $region);
            $this->assertSame($report['totals']['answered'], $totals['answered'], $region);
            $this->assertSame($report['totals']['unanswered'], $totals['not_answered'], $region);
            $this->assertSame($report['totals']['pending'], $totals['pending_approval'], $region);
            $this->assertSame($report['totals']['closed'], $totals['closed'], $region);

            // The same clients and listings, whichever way they are listed.
            $theirs = collect($report['agents'])->flatMap(fn (array $agent) => $agent['rows'])->map(fn (array $row): string => $row['client'].' / '.$row['listing'])->sort()->values()->all();
            $ours = collect($summary['regions'][$region]['inquiries'])->reject(fn (array $row): bool => $row['state'] === 'rejected')->map(fn (array $row): string => $row['client'].' / '.$row['listing'])->sort()->values()->all();
            $this->assertSame($theirs, $ours, $region);
        }

        // And on a day the shared fixture has inquiries on: every conversation of the day, counted straight from the tables.
        $fixtureDay = '2026-11-09';
        $range = ReportRange::between($fixtureDay, $fixtureDay);
        $raw = DB::table('conversations as c')->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->where('ch.type', 'listing')->whereNull('c.deleted_at')->whereNull('ch.deleted_at')
            ->where('c.created_at', '>=', $range->fromUtc())->where('c.created_at', '<', $range->toUtc())->count();

        $this->assertGreaterThan(0, $raw);
        $this->assertSame($raw, app(InquiryDaySummary::class)->forDay($fixtureDay)['totals']['received']);
    }

    public function test_an_assume_balance_inquiry_a_repeat_inquiry_and_a_closed_one_are_all_counted(): void
    {
        DB::table('categories')->insert(['id' => 9, 'name' => 'Assume Balance']);
        $pasalo = $this->makeListing($this->id['ana'], ['name' => 'Pasalo Condo', 'city' => 10, 'category' => 9]);
        $client = $this->makeUser(self::CLIENT, ['name' => 'Pia Pasalo']);
        $this->makeInquiry($pasalo, $client, '2026-11-07 09:00', ['agent_user_id' => $this->id['anaUser']], [[$client, '2026-11-07 09:00']]);

        // A client who asked about the same listing a week ago asks again: a new conversation in the same chat.
        $old = $this->makeInquiry($this->id['sunny'], $client, '2026-10-31 09:00', ['agent_user_id' => $this->id['anaUser']], [[$client, '2026-10-31 09:00']]);
        DB::table('conversations')->insert(['chat_id' => $old, 'status' => 'accepted', 'agent_user_id' => $this->id['anaUser'], 'created_at' => $this->utc('2026-11-07 10:00'), 'updated_at' => $this->utc('2026-11-07 10:00')]);

        // One closed with no reply, one answered and then closed (it stays answered).
        $closed = $this->makeUser(self::CLIENT, ['name' => 'Cleo Closed']);
        $this->makeInquiry($this->id['shady'], $closed, '2026-11-07 11:00', ['status' => 'closed', 'agent_user_id' => $this->id['anaUser']], [[$closed, '2026-11-07 11:00']]);
        $both = $this->makeUser(self::CLIENT, ['name' => 'Bea Both']);
        $this->makeInquiry($this->id['shady'], $both, '2026-11-07 12:00', ['status' => 'closed', 'agent_user_id' => $this->id['anaUser']], [[$both, '2026-11-07 12:00'], [$this->id['anaUser'], '2026-11-07 12:10']]);

        $cebu = app(InquiryDaySummary::class)->forDay('2026-11-07', 'cebu')['regions']['cebu'];

        $this->assertSame([...InquiryDaySummary::zero(), 'received' => 4, 'reached_agent' => 4, 'answered' => 1, 'not_answered' => 2, 'closed' => 1], $cebu['totals']);
        $this->assertContains('Pasalo Condo', array_column($cebu['inquiries'], 'listing'));
        $this->assertSame('Closed', collect($cebu['inquiries'])->firstWhere('client', 'Cleo Closed')['state_label']);
        $this->assertSame('answered', collect($cebu['inquiries'])->firstWhere('client', 'Bea Both')['state']);
    }

    public function test_a_teams_cut_is_the_inquiries_of_its_agents_whatever_their_region(): void
    {
        [$lead, $leadUser] = $this->makeAgent(['first_name' => 'Lia', 'last_name' => 'Lead', 'region' => 'bohol']);
        $listing = $this->makeListing($lead, ['name' => 'Team Lot', 'city' => 11]);
        $client = $this->makeUser(self::CLIENT, ['name' => 'Tomas Team']);
        $this->makeInquiry($listing, $client, '2026-11-06 16:00', ['agent_user_id' => $leadUser], [[$client, '2026-11-06 16:00']]);

        $service = app(InquiryDaySummary::class);
        $loaded = $service->load(self::DAY);
        $team = $service->forAgents(self::DAY, [$this->id['anaUser'], $leadUser], 'Team Alpha', $loaded);

        $this->assertSame('team', $team['kind']);
        $this->assertSame('Team Alpha', $team['label']);
        // Ana's four (Cebu) and Lia's one (Bohol).
        $this->assertSame([...InquiryDaySummary::zero(), 'received' => 5, 'reached_agent' => 5, 'answered' => 1, 'not_answered' => 4], $team['totals']);
        $this->assertSame(['Ana Reyes', 'Lia Lead'], array_column($team['agents'], 'name'));
        $this->assertSame($team, $service->forAgents(self::DAY, [$this->id['anaUser'], $leadUser], 'Team Alpha'), 'the same with or without the day read ahead');
        $this->assertSame(InquiryDaySummary::zero(), $service->forAgents(self::DAY, [], 'Nobody', $loaded)['totals']);
    }

    public function test_a_region_lists_its_agents_its_most_inquired_listings_and_each_inquiry_with_the_clients_name(): void
    {
        $cebu = $this->summary()['regions']['cebu'];

        $this->assertSame([['agent_id' => $this->id['ana'], 'name' => 'Ana Reyes', 'received' => 4, 'answered' => 1, 'not_answered' => 3]], $cebu['agents']);
        $this->assertSame(['Sunny Condo' => 3, 'Shady House' => 1], collect($cebu['top_listings'])->pluck('inquiries', 'name')->all());
        $this->assertStringEndsWith('/'.DB::table('listings')->where('id', $this->id['sunny'])->value('slug'), $cebu['top_listings'][0]['url']);

        $first = collect($cebu['inquiries'])->firstWhere('state', 'answered');
        $this->assertSame('9:00 AM', $first['time'], 'Manila time');
        $this->assertSame('Clara One', $first['client']);
        $this->assertSame('Sunny Condo', $first['listing']);
        $this->assertSame('Ana Reyes', $first['agent']);
        $this->assertSame('answered', $first['state']);
        // Those that need someone first (not answered), each in the order they came in, then the answered one.
        $this->assertSame(['10:00 AM', '11:00 AM', '3:00 PM', '9:00 AM'], array_column($cebu['inquiries'], 'time'));
    }

    public function test_the_summary_names_no_contact_detail(): void
    {
        $text = json_encode($this->summary());

        $this->assertStringContainsString('Clara One', $text);
        $this->assertStringNotContainsString('secret@example.test', $text);
        $this->assertStringNotContainsString('@', $text);
    }

    public function test_a_long_day_lists_the_first_inquiries_and_counts_the_rest(): void
    {
        $listing = $this->id['sunny'];

        foreach (range(1, InquiryDaySummary::LISTED_INQUIRIES + 5) as $n) {
            $client = $this->makeUser(self::CLIENT, ['name' => "Bulk Client {$n}"]);
            $this->makeInquiry($listing, $client, '2026-11-07 08:00', ['agent_user_id' => $this->id['anaUser']], [[$client, '2026-11-07 08:00']]);
        }

        $cebu = app(InquiryDaySummary::class)->forDay('2026-11-07', 'cebu')['regions']['cebu'];

        $this->assertSame(InquiryDaySummary::LISTED_INQUIRIES + 5, $cebu['totals']['received']);
        $this->assertCount(InquiryDaySummary::LISTED_INQUIRIES, $cebu['inquiries']);
        $this->assertSame(5, $cebu['inquiries_more']);
    }

    public function test_a_day_with_no_inquiries_has_no_regions(): void
    {
        $summary = app(InquiryDaySummary::class)->forDay('2026-10-01');

        $this->assertSame([], $summary['regions']);
        $this->assertSame(InquiryDaySummary::zero(), $summary['totals']);
    }

    // ── Who gets it ─────────────────────────────────────────────────────────

    public function test_a_region_goes_to_its_active_secretaries_and_the_extra_addresses_and_nobody_else(): void
    {
        $this->makeAgent(['region' => 'cebu'], ['name' => 'Sec Cebu', 'email' => 'Sec.Cebu@example.test'], self::SECRETARY);
        $this->makeAgent(['region' => 'davao', 'status' => 'inactive'], ['email' => 'inactive.sec@example.test'], self::SECRETARY);
        $this->makeAgent(['region' => 'davao', 'deleted_at' => now()], ['email' => 'deleted.sec@example.test'], self::SECRETARY);
        $this->makeAgent(['region' => null], ['email' => 'no.region.sec@example.test'], self::SECRETARY);
        $this->makeAgent(['region' => 'cebu'], ['email' => 'staff.secretary@filipinohomes.com'], self::SECRETARY);
        $this->makeAgent(['region' => 'cebu'], ['email' => 'an.agent@example.test'], self::AGENT);
        [, $twice] = $this->makeAgent(['region' => 'bohol'], ['name' => 'Two Rows', 'email' => 'two.rows@example.test'], self::SECRETARY);
        DB::table('agents')->insert(['user_id' => $twice, 'first_name' => 'Two', 'last_name' => 'Rows', 'status' => 'active', 'region' => 'bohol', 'created_at' => now(), 'updated_at' => now()]);

        app(InquirySummarySettings::class)->save(['enabled' => true, 'send_time' => '07:00', 'extra_recipients' => ['cebu' => ['Office@Cebu.example.test', 'sec.cebu@example.test'], 'davao' => ['davao.office@example.test']]]);

        $recipients = app(InquirySummaryRecipients::class);

        $this->assertSame(['sec.cebu@example.test', 'office@cebu.example.test'], $recipients->addressesFor('cebu'));
        $this->assertSame(['davao.office@example.test'], $recipients->addressesFor('davao'));
        $this->assertSame(['two.rows@example.test'], $recipients->addressesFor('bohol'));
        $this->assertSame([], $recipients->addressesFor('iloilo'));
        $this->assertSame([], $recipients->addressesFor('unassigned'));

        $rows = collect($recipients->byRegion())->keyBy('key');
        $this->assertCount(13, $rows);
        $this->assertSame([['name' => 'Sec Cebu', 'email' => 'sec.cebu@example.test']], $rows['cebu']['secretaries']);
        $this->assertSame('Cebu', $rows['cebu']['label']);
    }

    // ── The settings ────────────────────────────────────────────────────────

    public function test_the_settings_start_off_at_seven_and_are_cleaned_when_saved(): void
    {
        $settings = app(InquirySummarySettings::class);

        $this->assertSame(['enabled' => false, 'send_time' => '07:00', 'team_leaders' => true, 'extra_recipients' => []], $settings->settings());

        $saved = $settings->save([
            'enabled' => true,
            'send_time' => '06:45',
            'extra_recipients' => [
                'cebu' => ['A@x.test', 'a@x.test', 'not an address', ' b@x.test '],
                'mars' => ['c@x.test'],
                'davao' => array_map(fn (int $n): string => "d{$n}@x.test", range(1, 14)),
                'bohol' => [],
            ],
        ]);

        $this->assertTrue($saved['enabled']);
        $this->assertSame('06:45', $saved['send_time']);
        $this->assertSame(['a@x.test', 'b@x.test'], $saved['extra_recipients']['cebu']);
        $this->assertArrayNotHasKey('mars', $saved['extra_recipients']);
        $this->assertArrayNotHasKey('bohol', $saved['extra_recipients']);
        $this->assertCount(InquirySummarySettings::MAX_EXTRA, $saved['extra_recipients']['davao']);
        $this->assertSame('06:45', InquirySummarySettings::sendTime());
    }

    public function test_a_bad_stored_time_falls_back_and_the_scheduler_time_never_throws(): void
    {
        Setting::set(InquirySummarySettings::KEY, json_encode(['enabled' => true, 'send_time' => '25:99']));

        $this->assertSame('07:00', app(InquirySummarySettings::class)->settings()['send_time']);
        $this->assertSame('07:00', InquirySummarySettings::sendTime());

        Schema::drop('settings');
        $this->assertSame('07:00', InquirySummarySettings::sendTime(), 'no settings table yet: artisan still starts');
    }

    // ── The command ─────────────────────────────────────────────────────────

    private function recipients(): void
    {
        $this->makeAgent(['region' => 'cebu'], ['name' => 'Sec Cebu', 'email' => 'sec.cebu@example.test'], self::SECRETARY);
        $this->makeAgent(['region' => 'bohol'], ['name' => 'Sec Bohol', 'email' => 'sec.bohol@example.test'], self::SECRETARY);
        app(InquirySummarySettings::class)->save(['enabled' => true, 'send_time' => '07:00', 'extra_recipients' => ['cebu' => ['office@cebu.example.test']]]);
    }

    private function summaryCommand(array $arguments = []): PendingCommand
    {
        return $this->artisan('reports:send-inquiry-summaries', $arguments + ['--date' => self::DAY]);
    }

    public function test_while_the_setting_is_off_nothing_is_sent_even_in_live_mode(): void
    {
        $this->recipients();
        app(InquirySummarySettings::class)->save(['enabled' => false, 'send_time' => '07:00', 'extra_recipients' => []]);

        $this->summaryCommand()->expectsOutputToContain('switched off')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_live_sends_each_region_with_inquiries_to_each_recipient_one_email_each(): void
    {
        $this->recipients();

        $this->summaryCommand()->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, 3);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('sec.cebu@example.test') && count($m->to) === 1 && $m->region['region'] === 'cebu');
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('office@cebu.example.test') && count($m->to) === 1);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('sec.bohol@example.test') && $m->region['region'] === 'bohol' && $m->subjectPrefix === '');
        // Davao had an inquiry and nobody to send it to; the region with no office region is never mailed.
        Mail::assertNotSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => in_array($m->region['region'], ['davao', 'unassigned'], true));
    }

    public function test_a_second_run_the_same_day_sends_nothing_again(): void
    {
        $this->recipients();

        $this->summaryCommand()->assertExitCode(0);
        Mail::assertSent(InquiryDaySummaryMailer::class, 3);

        $this->summaryCommand()->expectsOutputToContain('already sent 3')->assertExitCode(0);
        Mail::assertSent(InquiryDaySummaryMailer::class, 3);
    }

    public function test_a_failed_send_gives_its_claim_back_so_the_next_run_tries_again(): void
    {
        $this->recipients();

        $fake = Mail::getFacadeRoot();
        $broken = \Mockery::mock();
        $broken->shouldReceive('to')->andReturnSelf();
        $broken->shouldReceive('send')->andThrow(new \RuntimeException('SMTP down'));
        Mail::swap($broken);

        $this->summaryCommand()->assertExitCode(1);

        Mail::swap($fake);

        $this->summaryCommand()->assertExitCode(0);
        Mail::assertSent(InquiryDaySummaryMailer::class, 3);
    }

    public function test_off_resolves_and_reports_but_sends_nothing(): void
    {
        $this->recipients();
        config(['digests.send_mode' => 'off']);

        $this->summaryCommand()->expectsOutputToContain('nothing will be sent')->expectsOutputToContain('sec.cebu@example.test')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_whitelist_sends_one_email_per_region_to_the_test_addresses_only(): void
    {
        $this->recipients();
        config(['digests.send_mode' => 'whitelist', 'digests.test_recipients' => ['tester@example.test']]);

        $this->summaryCommand()->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, 2);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('tester@example.test') && str_starts_with($m->subjectPrefix, '[TEST for Cebu: 2 recipient(s)] '));
        Mail::assertNotSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('sec.cebu@example.test') || $m->hasTo('sec.bohol@example.test'));
    }

    public function test_whitelist_without_test_addresses_and_an_unknown_mode_are_refused(): void
    {
        $this->recipients();

        config(['digests.send_mode' => 'whitelist', 'digests.test_recipients' => []]);
        $this->summaryCommand()->assertExitCode(1);

        config(['digests.send_mode' => 'sometimes']);
        $this->summaryCommand()->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_the_region_and_the_date_have_to_be_real(): void
    {
        $this->recipients();

        $this->summaryCommand(['--region' => 'mars'])->assertExitCode(1);
        $this->artisan('reports:send-inquiry-summaries', ['--date' => 'yesterday'])->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_one_region_can_be_run_alone(): void
    {
        $this->recipients();

        $this->summaryCommand(['--region' => 'bohol'])->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, 1);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->region['region'] === 'bohol');
    }

    public function test_force_runs_while_the_setting_is_off_but_the_send_mode_still_applies(): void
    {
        $this->recipients();
        app(InquirySummarySettings::class)->save(['enabled' => false, 'send_time' => '07:00', 'extra_recipients' => []]);
        config(['digests.send_mode' => 'off']);

        $this->summaryCommand(['--force' => true])->expectsOutputToContain('nothing will be sent')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_the_default_day_is_yesterday_in_manila(): void
    {
        $this->recipients();
        // Nov 9 is yesterday; the shared fixture has inquiries on it, in Cebu among others.
        $this->artisan('reports:send-inquiry-summaries')->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => str_contains($m->dateLabel, 'November 9, 2026'));
    }

    public function test_a_sample_goes_to_the_one_address_it_is_given_whatever_the_setting_and_the_mode(): void
    {
        app(InquirySummarySettings::class)->save(['enabled' => false, 'send_time' => '07:00', 'extra_recipients' => []]);
        config(['digests.send_mode' => 'off']);

        $this->summaryCommand(['email' => 'boss@example.test'])->expectsOutputToContain('Sample sent to boss@example.test: Cebu, 4 inquiries')->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, 1);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('boss@example.test') && $m->subjectPrefix === '[SAMPLE] ' && $m->region['region'] === 'cebu');
    }

    public function test_a_sample_looks_back_for_a_busy_day_and_says_so_when_there_is_none(): void
    {
        // Nov 8 had no inquiries of this test's; the latest busy day within two weeks is looked for from yesterday (Nov 9).
        $this->artisan('reports:send-inquiry-summaries', ['email' => 'boss@example.test'])->assertExitCode(0);
        Mail::assertSent(InquiryDaySummaryMailer::class, 1);

        $this->summaryCommand(['email' => 'boss@example.test', '--date' => '2026-10-01'])->expectsOutputToContain('no inquiries')->assertExitCode(1);
    }

    // ── The email ───────────────────────────────────────────────────────────

    public function test_the_email_says_the_region_the_counts_the_agents_and_the_clients_and_no_address(): void
    {
        $data = $this->summary('cebu')['regions']['cebu'];
        $mail = new InquiryDaySummaryMailer($data, 'Friday, November 6, 2026', 'Nov 6');

        $html = $mail->render();

        $this->assertStringContainsString('Cebu — inquiries', $html);
        $this->assertStringContainsString('Friday, November 6, 2026', $html);
        $this->assertStringContainsString('Ana Reyes', $html);
        $this->assertStringContainsString('Clara One', $html);
        $this->assertStringContainsString('Sunny Condo', $html);
        $this->assertStringContainsString('Not answered yet', $html);
        $this->assertStringNotContainsString('secret@example.test', $html);
        $this->assertSame('Filipino Homes — Cebu: 4 new inquiries on Nov 6', $mail->envelope()->subject);
    }

    public function test_one_inquiry_is_singular_in_the_subject(): void
    {
        $data = $this->summary('bohol')['regions']['bohol'];

        $this->assertSame('Filipino Homes — Bohol: 1 new inquiry on Nov 6', (new InquiryDaySummaryMailer($data, 'x', 'Nov 6'))->envelope()->subject);
    }

    // ── The admin's endpoints ───────────────────────────────────────────────

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    public function test_only_an_admin_reaches_the_settings(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/inquiry-summary/settings')->assertUnauthorized();

        foreach ([$this->id['u1'], $this->makeUser(self::SECRETARY), $this->makeUser(self::CLIENT), $this->makeUser(self::EDITOR)] as $userId) {
            $this->as($userId);
            $this->getJson('/api/admin/inquiry-summary/settings')->assertForbidden();
            $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '07:00', 'extra_recipients' => (object) []])->assertForbidden();
            $this->postJson('/api/admin/inquiry-summary/test')->assertForbidden();
        }

        $this->assertNull(Setting::get(InquirySummarySettings::KEY));
    }

    public function test_the_admin_reads_the_settings_with_every_region_and_its_secretaries(): void
    {
        $this->recipients();
        $this->as($this->makeUser(self::ADMIN, ['email' => 'boss@example.test']));

        $json = $this->getJson('/api/admin/inquiry-summary/settings')->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('send_time', '07:00')->assertJsonPath('send_mode', 'live');

        $this->assertCount(13, $json->json('regions'));
        $this->assertSame(['key' => 'cebu', 'label' => 'Cebu', 'secretaries' => [['name' => 'Sec Cebu', 'email' => 'sec.cebu@example.test']]], $json->json('regions.0'));
        $this->assertSame(['office@cebu.example.test'], $json->json('extra_recipients.cebu'));
    }

    public function test_the_admin_saves_the_settings_and_a_bad_one_is_refused(): void
    {
        $this->as($this->makeUser(self::ADMIN));

        $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '08:15', 'extra_recipients' => ['iloilo' => ['Head@Iloilo.example.test']]])
            ->assertOk()->assertJsonPath('send_time', '08:15')->assertJsonPath('extra_recipients.iloilo.0', 'head@iloilo.example.test');

        $this->assertSame('08:15', InquirySummarySettings::sendTime());

        foreach ([
            ['enabled' => true, 'send_time' => '8:15', 'extra_recipients' => (object) []],
            ['enabled' => 'maybe', 'send_time' => '08:15', 'extra_recipients' => (object) []],
            ['enabled' => true, 'send_time' => '08:15', 'extra_recipients' => ['cebu' => ['not an address']]],
            ['enabled' => true, 'send_time' => '08:15', 'extra_recipients' => ['mars' => ['a@x.test']]],
            ['enabled' => true, 'send_time' => '08:15', 'extra_recipients' => ['cebu' => array_map(fn (int $n): string => "a{$n}@x.test", range(1, 11))]],
            ['enabled' => true, 'send_time' => '08:15'],
        ] as $body) {
            $this->putJson('/api/admin/inquiry-summary/settings', $body)->assertStatus(422);
        }

        $this->assertSame('08:15', InquirySummarySettings::sendTime(), 'a refused save changed nothing');
    }

    public function test_the_test_button_sends_a_sample_to_the_calling_admin_only(): void
    {
        $this->as($this->makeUser(self::ADMIN, ['email' => 'boss@example.test']));

        $this->postJson('/api/admin/inquiry-summary/test', ['email' => 'someone.else@example.test'])->assertOk()->assertJsonPath('message', 'A sample was sent to boss@example.test.');

        Mail::assertSent(InquiryDaySummaryMailer::class, 1);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('boss@example.test') && ! $m->hasTo('someone.else@example.test'));
    }

    public function test_the_test_button_says_so_when_there_is_nothing_to_show(): void
    {
        DB::table('chats')->delete();
        $this->as($this->makeUser(self::ADMIN, ['email' => 'boss@example.test']));

        $this->postJson('/api/admin/inquiry-summary/test')->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'no inquiries'));

        Mail::assertNothingSent();
    }

    // ── What a name can carry ───────────────────────────────────────────────

    public function test_a_client_named_after_the_front_of_their_email_address_is_shown_as_named_but_never_the_address(): void
    {
        $listing = $this->id['sunny'];
        $byCode = $this->makeUser(self::CLIENT, ['name' => 'juan.delacruz77', 'email' => 'Juan.DelaCruz77@example.test']);
        $this->makeInquiry($listing, $byCode, '2026-11-07 09:00', ['agent_user_id' => $this->id['anaUser']], [[$byCode, '2026-11-07 09:00']]);
        $real = $this->makeUser(self::CLIENT, ['name' => 'Maria Santos', 'email' => 'maria.santos@example.test']);
        $this->makeInquiry($listing, $real, '2026-11-07 10:00', ['agent_user_id' => $this->id['anaUser']], [[$real, '2026-11-07 10:00']]);

        $cebu = app(InquiryDaySummary::class)->forDay('2026-11-07', 'cebu')['regions']['cebu'];

        $this->assertSame(['juan.delacruz77', 'Maria Santos'], array_column($cebu['inquiries'], 'client'));
        $this->assertStringNotContainsString('@', json_encode($cebu));
    }

    public function test_a_name_with_a_link_a_number_markup_or_a_great_length_is_cleaned_and_a_title_with_a_number_loses_it(): void
    {
        $names = [
            'Verify your agent account at http://evil.example.test/login now' => 'Verify your agent account at now',
            '09171234567' => 'A client',
            'Call me 0917 123 4567' => 'A client',
            'write@to.me' => 'A client',
            '<b>Bold</b> Name' => 'A client',
            str_repeat('Very Long Name ', 20) => 'A client',
        ];
        $listing = $this->makeListing($this->id['ana'], ['name' => 'Lot for sale 0917 123 4567 www.spam.example', 'city' => 10]);

        foreach (array_keys($names) as $i => $name) {
            $client = $this->makeUser(self::CLIENT, ['name' => $name, 'email' => "other{$i}@example.test"]);
            $this->makeInquiry($listing, $client, '2026-11-07 '.(8 + $i).':00', ['agent_user_id' => $this->id['anaUser']], [[$client, '2026-11-07 '.(8 + $i).':00']]);
        }

        $cebu = app(InquiryDaySummary::class)->forDay('2026-11-07', 'cebu')['regions']['cebu'];

        $this->assertSame(array_values($names), array_column($cebu['inquiries'], 'client'));
        $title = $cebu['inquiries'][0]['listing'];
        $this->assertStringNotContainsString('0917', $title);
        $this->assertStringNotContainsString('spam.example', $title);
        $this->assertStringContainsString('Lot for sale', $title);
    }

    public function test_the_email_says_the_names_are_as_on_the_account_and_no_contact_detail(): void
    {
        $data = $this->summary('cebu')['regions']['cebu'];
        $html = (new InquiryDaySummaryMailer($data, 'Friday, November 6, 2026', 'Nov 6'))->render();

        $this->assertStringContainsString('their phone number and email address are not included', $html);
        $this->assertStringNotContainsString('never included', $html);
    }

    public function test_a_secretary_not_seen_for_three_months_gets_no_summary_but_one_never_seen_does(): void
    {
        $this->makeAgent(['region' => 'cebu'], ['email' => 'fresh@example.test', 'last_online_at' => now()->subDays(10)], self::SECRETARY);
        $this->makeAgent(['region' => 'cebu'], ['email' => 'stale@example.test', 'last_online_at' => now()->subDays(InquirySummaryRecipients::STALE_DAYS + 1)], self::SECRETARY);
        $this->makeAgent(['region' => 'cebu'], ['email' => 'never@example.test', 'last_online_at' => null], self::SECRETARY);

        $this->assertSame(['fresh@example.test', 'never@example.test'], app(InquirySummaryRecipients::class)->addressesFor('cebu'));
    }

    // ── Who changed whom, and where it may go ───────────────────────────────

    private function fullAuditsTable(): void
    {
        Schema::dropIfExists('audits');
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->longText('old_values')->nullable();
            $table->longText('new_values')->nullable();
            $table->text('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            $table->string('category', 64)->nullable();
            $table->string('source', 64)->nullable();
            $table->string('subject_label')->nullable();
            $table->string('user_role', 32)->nullable();
            $table->string('user_name', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });
    }

    public function test_every_change_of_the_settings_is_in_system_logs_with_who_and_which_address_was_added_or_removed(): void
    {
        $this->fullAuditsTable();
        $admin = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.test']);
        $this->as($admin);

        $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '08:00', 'extra_recipients' => ['cebu' => ['office@cebu.example.test']]])->assertOk();
        $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '08:00', 'extra_recipients' => ['cebu' => ['other@cebu.example.test'], 'bohol' => ['head@bohol.example.test']]])->assertOk();
        $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '08:00', 'extra_recipients' => ['cebu' => ['other@cebu.example.test'], 'bohol' => ['head@bohol.example.test']]])->assertOk();

        $rows = DB::table('audits')->where('source', 'inquiry_summary_settings')->orderBy('id')->get();

        $this->assertCount(2, $rows, 'a save that changed nothing is not a row');
        $this->assertSame('system', $rows[0]->category);
        $this->assertSame($admin, (int) $rows[0]->user_id);
        $this->assertSame('The Boss', $rows[0]->user_name);
        $this->assertStringContainsString('sending turned on', $rows[0]->description);
        $this->assertStringContainsString('time changed from 07:00 to 08:00 Manila time', $rows[0]->description);
        $this->assertStringContainsString('added office@cebu.example.test to Cebu', $rows[0]->description);
        $this->assertStringContainsString('removed office@cebu.example.test from Cebu', $rows[1]->description);
        $this->assertStringContainsString('added other@cebu.example.test to Cebu', $rows[1]->description);
        $this->assertStringContainsString('added head@bohol.example.test to Bohol', $rows[1]->description);
    }

    public function test_extra_addresses_may_be_held_to_the_companys_domains(): void
    {
        $this->as($this->makeUser(self::ADMIN));
        $body = fn (string $email): array => ['enabled' => true, 'send_time' => '07:00', 'extra_recipients' => ['cebu' => [$email]]];

        $this->putJson('/api/admin/inquiry-summary/settings', $body('anyone@gmail.test'))->assertOk();

        config(['digests.extra_domains' => ['filipinohomes.test']]);

        $this->putJson('/api/admin/inquiry-summary/settings', $body('cebu@Filipinohomes.test'))->assertOk();
        $this->putJson('/api/admin/inquiry-summary/settings', $body('attacker@evil.test'))->assertStatus(422)->assertJsonPath('errors.extra_recipients.0', fn (string $m) => str_contains($m, 'attacker@evil.test is not on an allowed domain'));

        $this->assertSame(['cebu@filipinohomes.test'], app(InquirySummarySettings::class)->settings()['extra_recipients']['cebu']);
    }

    public function test_a_failed_test_send_does_not_pass_the_mail_servers_words_to_the_browser(): void
    {
        $this->as($this->makeUser(self::ADMIN, ['email' => 'boss@example.test']));
        $broken = \Mockery::mock();
        $broken->shouldReceive('to')->andReturnSelf();
        $broken->shouldReceive('send')->andThrow(new \RuntimeException('535 5.7.8 Authentication failed for sender@secret-account.example.test'));
        Mail::swap($broken);

        $response = $this->postJson('/api/admin/inquiry-summary/test')->assertStatus(500);

        $this->assertSame('Send failed — check the server logs.', $response->json('message'));
        $this->assertStringNotContainsString('secret-account', $response->getContent());
    }

    // ── The command, again ──────────────────────────────────────────────────

    public function test_a_day_that_does_not_exist_is_refused_with_a_message_not_a_stack_trace(): void
    {
        $this->recipients();

        foreach (['2026-02-30', '2026-13-45', '2026-00-10'] as $date) {
            $this->summaryCommand(['--date' => $date])->expectsOutputToContain('real day')->assertExitCode(1);
        }

        Mail::assertNothingSent();
    }

    public function test_a_sample_never_shows_the_group_with_no_office_region_even_when_it_is_the_biggest(): void
    {
        [$none, $noneUser] = $this->makeAgent(['region' => null]);
        $listing = $this->makeListing($none, ['name' => 'Nowhere Big', 'city' => 10]);

        foreach (range(1, 5) as $n) {
            $client = $this->makeUser(self::CLIENT, ['name' => "Region Less {$n}"]);
            $this->makeInquiry($listing, $client, '2026-11-06 15:00', ['agent_user_id' => $noneUser], [[$client, '2026-11-06 15:00']]);
        }

        $this->summaryCommand(['email' => 'boss@example.test'])->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->region['region'] === 'cebu');
    }

    public function test_when_some_sends_fail_the_run_says_so_with_its_exit_code_and_a_retry_sends_only_what_is_missing(): void
    {
        $this->recipients();
        $fake = Mail::getFacadeRoot();
        $calls = 0;
        $flaky = \Mockery::mock();
        $flaky->shouldReceive('to')->andReturnSelf();
        $flaky->shouldReceive('send')->andReturnUsing(function () use (&$calls): void {
            if (++$calls === 1) {
                throw new \RuntimeException('SMTP hiccup');
            }
        });
        Mail::swap($flaky);

        $this->summaryCommand()->expectsOutputToContain('failed 1')->assertExitCode(1);

        Mail::swap($fake);
        $this->summaryCommand()->expectsOutputToContain('already sent 2')->assertExitCode(0);
        Mail::assertSent(InquiryDaySummaryMailer::class, 1);
    }

    public function test_an_address_the_form_would_take_but_the_settings_would_drop_is_refused_in_the_form(): void
    {
        $this->as($this->makeUser(self::ADMIN));

        $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '07:00', 'extra_recipients' => ['cebu' => ['head@localhost']]])->assertStatus(422);
    }

    public function test_the_email_says_what_the_numbers_leave_out(): void
    {
        $html = (new InquiryDaySummaryMailer($this->summary('cebu')['regions']['cebu'], 'Friday, November 6, 2026', 'Nov 6'))->render();

        $this->assertStringContainsString('including Assume Balance (pasalo)', $html);
        $this->assertStringContainsString('can be higher than the AI Report', $html);
        $this->assertStringContainsString('those that need someone first', $html);
    }

    // ── Team leaders ────────────────────────────────────────────────────────

    /** Ana (Cebu, four inquiries on the day) leads Alpha with Ben (Davao, one): a team's cut of five. */
    private function alphaTeam(): void
    {
        DB::table('users')->where('id', $this->id['anaUser'])->update(['email' => 'ana.lead@example.test']);
        $this->makeTeam('Alpha', [$this->id['ana'], $this->id['ben']], leader: $this->id['ana']);
    }

    public function test_a_team_leader_gets_their_teams_summary_as_one_more_email_and_only_once(): void
    {
        $this->recipients();
        $this->alphaTeam();

        $this->summaryCommand()->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, 4);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('ana.lead@example.test') && count($m->to) === 1
            && $m->region['kind'] === 'team' && $m->region['totals']['received'] === 5
            && $m->envelope()->subject === 'Filipino Homes — Team Alpha: 5 new inquiries on Nov 6');

        $this->summaryCommand()->expectsOutputToContain('already sent 4')->assertExitCode(0);
        Mail::assertSent(InquiryDaySummaryMailer::class, 4);
    }

    public function test_the_team_leaders_can_be_switched_off_and_a_single_region_run_leaves_them_out(): void
    {
        $this->recipients();
        $this->alphaTeam();

        $this->summaryCommand(['--region' => 'bohol'])->assertExitCode(0);
        Mail::assertSent(InquiryDaySummaryMailer::class, 1);

        app(InquirySummarySettings::class)->save(['enabled' => true, 'send_time' => '07:00', 'team_leaders' => false, 'extra_recipients' => []]);
        $this->summaryCommand()->assertExitCode(0);

        Mail::assertNotSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('ana.lead@example.test'));
    }

    public function test_whitelist_sends_the_team_leaders_email_to_the_test_addresses_too(): void
    {
        $this->recipients();
        $this->alphaTeam();
        config(['digests.send_mode' => 'whitelist', 'digests.test_recipients' => ['tester@example.test']]);

        $this->summaryCommand()->assertExitCode(0);

        Mail::assertSent(InquiryDaySummaryMailer::class, 3);
        Mail::assertSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('tester@example.test') && $m->subjectPrefix === '[TEST for Team Alpha (team leader): 1 recipient(s)] ');
        Mail::assertNotSent(InquiryDaySummaryMailer::class, fn (InquiryDaySummaryMailer $m) => $m->hasTo('ana.lead@example.test'));
    }

    public function test_off_names_the_team_leaders_it_would_send_to(): void
    {
        $this->alphaTeam();
        app(InquirySummarySettings::class)->save(['enabled' => true, 'send_time' => '07:00', 'extra_recipients' => []]);
        config(['digests.send_mode' => 'off']);

        $this->summaryCommand()->expectsOutputToContain('Alpha (team leader): 5 inquiries -> 1 recipient(s): ana.lead@example.test')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_team_leaders_are_the_leaders_of_active_teams_with_an_address_and_never_a_seeded_staff_account(): void
    {
        $this->alphaTeam();
        [$staff] = $this->makeAgent(['region' => 'cebu'], ['email' => 'staff.leader@filipinohomes.com']);
        $this->makeTeam('Staffers', [$staff], leader: $staff);
        [$gone] = $this->makeAgent(['region' => 'cebu'], ['email' => 'gone.leader@example.test']);
        $this->makeTeam('Gone', [$gone], leader: $gone, status: 'inactive');

        $leaders = app(InquirySummaryRecipients::class)->teamLeaders();

        $emails = array_column($leaders, 'email');
        $this->assertContains('ana.lead@example.test', $emails);
        $this->assertNotContains('staff.leader@filipinohomes.com', $emails);
        $this->assertNotContains('gone.leader@example.test', $emails);

        $alpha = collect($leaders)->firstWhere('email', 'ana.lead@example.test');
        $this->assertSame('Team Alpha', $alpha['scope']);
        $this->assertEqualsCanonicalizing([$this->id['anaUser'], DB::table('agents')->where('id', $this->id['ben'])->value('user_id')], $alpha['agent_user_ids']);

        app(InquirySummarySettings::class)->save(['enabled' => true, 'send_time' => '07:00', 'team_leaders' => false, 'extra_recipients' => []]);
        $this->assertSame([], app(InquirySummaryRecipients::class)->teamLeaders());
        $this->assertCount(count($leaders), app(InquirySummaryRecipients::class)->teamLeaders(false));
    }

    public function test_the_settings_endpoint_carries_the_team_leaders_switch_and_how_many_there_are_and_it_is_audited(): void
    {
        $this->fullAuditsTable();
        $this->alphaTeam();
        $this->as($this->makeUser(self::ADMIN, ['email' => 'boss@example.test']));

        $leaders = count(app(InquirySummaryRecipients::class)->teamLeaders(false));
        $this->assertGreaterThanOrEqual(1, $leaders);

        $this->getJson('/api/admin/inquiry-summary/settings')->assertOk()->assertJsonPath('team_leaders', true)->assertJsonPath('team_leaders_count', $leaders);

        $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '07:00', 'team_leaders' => false, 'extra_recipients' => (object) []])
            ->assertOk()->assertJsonPath('team_leaders', false)->assertJsonPath('team_leaders_count', $leaders);

        $this->assertFalse(app(InquirySummarySettings::class)->settings()['team_leaders']);
        $this->assertStringContainsString('summaries to team leaders turned off', DB::table('audits')->where('source', 'inquiry_summary_settings')->orderByDesc('id')->value('description'));

        $this->putJson('/api/admin/inquiry-summary/settings', ['enabled' => true, 'send_time' => '07:00', 'team_leaders' => 'sometimes', 'extra_recipients' => (object) []])->assertStatus(422);
    }

    public function test_a_team_leaders_email_says_it_is_their_team(): void
    {
        $this->alphaTeam();
        $service = app(InquiryDaySummary::class);
        $data = $service->forAgents(self::DAY, [$this->id['anaUser']], 'Team Alpha');

        $html = (new InquiryDaySummaryMailer($data, 'Friday, November 6, 2026', 'Nov 6'))->render();

        $this->assertStringContainsString('Your team — inquiries', $html);
        $this->assertStringContainsString('to the listings of the agents in Team Alpha.', $html);
        $this->assertStringNotContainsString('office region.', $html);
        $this->assertStringContainsString('Clara One', $html);
    }
}
