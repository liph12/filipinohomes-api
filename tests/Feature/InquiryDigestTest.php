<?php

namespace Tests\Feature;

use App\Mail\InquiryDigestMailer;
use App\Services\Reports\InquiryDigestService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The daily listing-inquiry report (reports:send-inquiry-digest): yesterday's inquiries on the listings of the
 * agents a person looks after, to each secretary (their office region's agents) and each team leader (their
 * team's members).
 *
 * The people: Lead (cebu) leads Alpha with Mia (cebu); Dana (davao) is alone in Bravo, which has no leader; Sam
 * (cebu) is in no team. Two secretaries, of the Cebu and the Davao office, and a third with no region.
 * It is 7:10 AM on Nov 10, 2026 in Manila, so the day reported is Nov 9.
 */
class InquiryDigestTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const DAY = '2026-11-09';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-10 07:10', 'Asia/Manila')->utc());
        config(['services.frontend.url' => 'https://example.test']);
        $this->createExecutiveReportTables();

        [$a1, $u1] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Lead', 'last_name' => 'Er'], ['email' => 'lead@example.com']);
        [$a2, $u2] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Mia', 'last_name' => 'Member'], ['email' => 'mia@example.com']);
        [$a3, $u3] = $this->makeAgent(['region' => 'davao', 'first_name' => 'Dana', 'last_name' => 'Davao'], ['email' => 'dana@example.com']);
        [$a4, $u4] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Sam', 'last_name' => 'Solo'], ['email' => 'sam@example.com']);
        [, $s1] = $this->makeAgent(['region' => 'cebu'], ['name' => 'Cely Cebu', 'email' => 'sec.cebu@example.com'], self::SECRETARY);
        [, $s2] = $this->makeAgent(['region' => 'davao'], ['name' => 'Dina Davao', 'email' => 'sec.davao@example.com'], self::SECRETARY);
        [, $s3] = $this->makeAgent(['region' => null], ['name' => 'Nora Noregion', 'email' => 'sec.none@example.com'], self::SECRETARY);
        $this->makeTeam('Alpha', [$a1, $a2], leader: $a1);
        $this->makeTeam('Bravo', [$a3]);

        [$c1, $c2, $c3] = [
            $this->makeUser(self::CLIENT, ['name' => 'Juan Dela Cruz', 'email' => 'juan.client@example.com']),
            $this->makeUser(self::CLIENT, ['name' => 'Ana Reyes', 'email' => 'ana.client@example.com']),
            $this->makeUser(self::CLIENT, ['name' => 'Rosa Lim', 'email' => 'rosa.client@example.com']),
        ];
        $assistant = $this->makeUser(self::ADMIN, ['name' => 'Assistant']);

        $L1 = $this->makeListing($a1, ['name' => 'Condo in Lahug']);
        $L2 = $this->makeListing($a2, ['name' => 'House in Talamban']);
        $L3 = $this->makeListing($a3, ['name' => 'Lot in Davao']);
        $L4 = $this->makeListing($a4, ['name' => 'Studio in Mandaue']);
        $this->id = compact('a1', 'a2', 'a3', 'a4', 'u1', 'u2', 'u3', 'u4', 's1', 's2', 's3', 'c1', 'c2', 'c3', 'L1', 'L2', 'L3', 'L4');

        // Lead's, answered by Lead.
        $this->makeInquiry($L1, $c1, '2026-11-09 09:00', ['agent_user_id' => $u1], [[$c1, '2026-11-09 09:00', 'SECRET-MESSAGE call me 09171234567'], [$u1, '2026-11-09 09:30']]);
        // Mia's: only the client and the assistant wrote, so nobody has answered.
        $this->makeInquiry($L2, $c2, '2026-11-09 10:00', ['agent_user_id' => $u2], [[$c2, '2026-11-09 10:00'], [$assistant, '2026-11-09 10:01', 'Auto reply', 'active', true]]);
        // On Mia's listing, the last minutes of the day, still waiting for approval: nobody has been given it.
        $this->makeInquiry($L2, $c3, '2026-11-09 23:30', ['status' => 'pending'], [[$c3, '2026-11-09 23:30']]);
        // Dana's (Davao), not answered.
        $this->makeInquiry($L3, $c1, '2026-11-09 12:00', ['agent_user_id' => $u3], [[$c1, '2026-11-09 12:00']]);
        // Sam's (Cebu, no team), answered.
        $this->makeInquiry($L4, $c2, '2026-11-09 13:00', ['agent_user_id' => $u4], [[$c2, '2026-11-09 13:00'], [$u4, '2026-11-09 15:00']]);
        // Rejected: counted apart, never listed.
        $this->makeInquiry($L1, $c3, '2026-11-09 14:00', ['status' => 'rejected', 'agent_user_id' => $u1], [[$c3, '2026-11-09 14:00']]);

        // Not that day's: the minute before it began and the minute after it ended.
        $this->makeInquiry($L1, $c2, '2026-11-08 23:59', ['agent_user_id' => $u1], [[$c2, '2026-11-08 23:59']]);
        $this->makeInquiry($L1, $c2, '2026-11-10 00:00', ['agent_user_id' => $u1], [[$c2, '2026-11-10 00:00']]);
        // Not a listing inquiry: a direct message to Lead. And a listing inquiry whose chat was deleted.
        $this->makeDirectMessage($u1, $c1, '2026-11-09 16:00', [[$c1, '2026-11-09 16:00']]);
        $gone = $this->makeInquiry($L1, $c1, '2026-11-09 17:00', ['agent_user_id' => $u1], [[$c1, '2026-11-09 17:00']]);
        DB::table('chats')->where('id', $gone)->update(['deleted_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): InquiryDigestService
    {
        return app(InquiryDigestService::class);
    }

    /** @return array<string, array<string, mixed>> the recipients by email address */
    private function recipients(): array
    {
        return collect($this->service()->recipients())->keyBy('email')->all();
    }

    public function test_the_people_who_get_a_report_and_whose_inquiries_are_theirs(): void
    {
        $people = $this->recipients();

        $this->assertEqualsCanonicalizing(['sec.cebu@example.com', 'sec.davao@example.com', 'lead@example.com'], array_keys($people));

        $this->assertSame('secretary', $people['sec.cebu@example.com']['role']);
        $this->assertSame('Agents under Cebu', $people['sec.cebu@example.com']['scope']);
        // Every agent of the region, in a team or not (and the secretary's own profile, which has no listings).
        $this->assertEqualsCanonicalizing([$this->id['u1'], $this->id['u2'], $this->id['u4'], $this->id['s1']], $people['sec.cebu@example.com']['agent_user_ids']);
        $this->assertEqualsCanonicalizing([$this->id['u3'], $this->id['s2']], $people['sec.davao@example.com']['agent_user_ids']);

        $this->assertSame('team_leader', $people['lead@example.com']['role']);
        $this->assertSame('Team Alpha', $people['lead@example.com']['scope']);
        $this->assertSame('Lead Er', $people['lead@example.com']['name']);
        $this->assertEqualsCanonicalizing([$this->id['u1'], $this->id['u2']], $people['lead@example.com']['agent_user_ids']);
    }

    public function test_a_leader_of_a_switched_off_team_or_with_no_address_gets_none(): void
    {
        DB::table('teams')->where('name', 'Alpha')->update(['status' => 'inactive']);
        $this->assertArrayNotHasKey('lead@example.com', $this->recipients());

        DB::table('teams')->where('name', 'Alpha')->update(['status' => 'active']);
        DB::table('users')->where('id', $this->id['u1'])->update(['email' => null]);
        $this->assertCount(2, $this->recipients());

        // A team whose name already says "Team" is not called "Team Team A".
        DB::table('users')->where('id', $this->id['u1'])->update(['email' => 'lead@example.com']);
        DB::table('teams')->where('name', 'Alpha')->update(['name' => 'Team A']);
        $this->assertSame('Team A', $this->recipients()['lead@example.com']['scope']);

        // A member who left the team is no longer the leader's.
        DB::table('team_agents')->where('agent_id', $this->id['a2'])->update(['status' => 'inactive']);
        $this->assertSame([$this->id['u1']], $this->recipients()['lead@example.com']['agent_user_ids']);
    }

    public function test_a_team_leader_reads_the_team_and_a_secretary_the_region(): void
    {
        $day = $this->service()->build(self::DAY);
        $people = $this->recipients();

        $team = $this->service()->reportFor($day, $people['lead@example.com']['agent_user_ids']);
        $this->assertSame(['all' => 3, 'answered' => 1, 'unanswered' => 1, 'pending' => 1, 'closed' => 0, 'rejected' => 1], $team['totals']);
        // Mia has two (one waiting for approval, on her listing though nobody has been given it), Lead one.
        $this->assertSame(['Mia Member', 'Lead Er'], array_column($team['agents'], 'name'));
        $this->assertSame([2, 1], array_column($team['agents'], 'count'));
        $this->assertSame(['Not answered yet', 'Waiting for approval'], array_column($team['agents'][0]['rows'], 'state_label'));
        $this->assertSame(['10:00 AM', '11:30 PM'], array_column($team['agents'][0]['rows'], 'time'));
        $this->assertSame('Ana Reyes', $team['agents'][0]['rows'][0]['client']);
        $this->assertSame('House in Talamban', $team['agents'][0]['rows'][0]['listing']);
        $this->assertStringStartsWith('https://example.test/listing-', $team['agents'][0]['rows'][0]['link']);

        $cebu = $this->service()->reportFor($day, $people['sec.cebu@example.com']['agent_user_ids']);
        $this->assertSame(['all' => 4, 'answered' => 2, 'unanswered' => 1, 'pending' => 1, 'closed' => 0, 'rejected' => 1], $cebu['totals']);
        $this->assertEqualsCanonicalizing(['Mia Member', 'Lead Er', 'Sam Solo'], array_column($cebu['agents'], 'name'));

        $davao = $this->service()->reportFor($day, $people['sec.davao@example.com']['agent_user_ids']);
        $this->assertSame(1, $davao['totals']['all']);
        $this->assertSame(['Dana Davao'], array_column($davao['agents'], 'name'));
    }

    public function test_it_sends_each_person_their_own_and_gives_out_no_contact_detail_or_message(): void
    {
        Mail::fake();

        $this->artisan('reports:send-inquiry-digest')->assertSuccessful();

        Mail::assertSent(InquiryDigestMailer::class, 3);
        Mail::assertSent(InquiryDigestMailer::class, fn (InquiryDigestMailer $mail) => $mail->hasTo('lead@example.com') && $mail->report['totals']['all'] === 3 && $mail->scope === 'Team Alpha');
        Mail::assertSent(InquiryDigestMailer::class, fn (InquiryDigestMailer $mail) => $mail->hasTo('sec.cebu@example.com') && $mail->report['totals']['all'] === 4);
        Mail::assertSent(InquiryDigestMailer::class, fn (InquiryDigestMailer $mail) => $mail->hasTo('sec.davao@example.com') && $mail->report['totals']['all'] === 1);

        $day = $this->service()->build(self::DAY);

        foreach ($this->recipients() as $person) {
            $mail = new InquiryDigestMailer($this->service()->reportFor($day, $person['agent_user_ids']), 'Nov 9, 2026', $person['scope'], $person['role'], $person['name']);
            $html = $mail->render();

            foreach (['client@example.com', 'SECRET-MESSAGE', '09171234567', 'Auto reply'] as $never) {
                $this->assertStringNotContainsString($never, $html);
            }

            $this->assertStringContainsString($person['scope'], $html);
            // A secretary is told whose agents these are; a team leader, which team.
            $this->assertStringContainsString($person['role'] === 'secretary'
                ? 'here are the listing inquiries of the agents under '.substr($person['scope'], strlen('Agents under ')).' on Nov 9, 2026'
                : 'here are the listing inquiries of Team Alpha on Nov 9, 2026', $html);
            // Only a team leader has an inbox that shows these.
            $this->assertStringNotContainsString('/secretary/listing-inquiries', $html);
            $this->assertSame($person['role'] === 'team_leader', str_contains($html, 'https://example.test/agent/listing-inquiries?tab=inquiries&amp;scope=moderating'));
        }

        // Davao's secretary reads nothing of Cebu's.
        $davao = (new InquiryDigestMailer($this->service()->reportFor($day, $this->recipients()['sec.davao@example.com']['agent_user_ids']), 'Nov 9, 2026', 'Agents under Davao', 'secretary', 'Dina'))->render();
        $this->assertStringContainsString('Lot in Davao', $davao);
        $this->assertStringNotContainsString('Condo in Lahug', $davao);
        $this->assertStringNotContainsString('Mia Member', $davao);
    }

    public function test_a_day_is_sent_once_unless_forced(): void
    {
        Mail::fake();

        $this->artisan('reports:send-inquiry-digest')->assertSuccessful();
        $this->artisan('reports:send-inquiry-digest')->assertSuccessful();
        Mail::assertSent(InquiryDigestMailer::class, 3);

        $this->artisan('reports:send-inquiry-digest', ['--force' => true])->assertSuccessful();
        Mail::assertSent(InquiryDigestMailer::class, 6);
    }

    public function test_a_dry_run_and_a_test_address_send_nothing_to_the_people(): void
    {
        Mail::fake();

        $this->artisan('reports:send-inquiry-digest', ['--dry-run' => true])->assertSuccessful();
        Mail::assertNothingSent();

        // To the test address only, two at most, and nobody is marked as sent.
        $this->artisan('reports:send-inquiry-digest', ['email' => 'me@example.com'])->assertSuccessful();
        Mail::assertSent(InquiryDigestMailer::class, 2);
        Mail::assertSent(InquiryDigestMailer::class, fn (InquiryDigestMailer $mail) => $mail->hasTo('me@example.com') && str_contains((string) $mail->subjectSuffix, 'test for'));
        Mail::assertNotSent(InquiryDigestMailer::class, fn (InquiryDigestMailer $mail) => $mail->hasTo('lead@example.com'));

        $this->artisan('reports:send-inquiry-digest')->assertSuccessful();
        Mail::assertSent(InquiryDigestMailer::class, 5);
    }

    public function test_nobody_is_written_to_about_a_day_with_nothing_in_it(): void
    {
        Mail::fake();

        $this->artisan('reports:send-inquiry-digest', ['--date' => '2026-11-01'])->assertSuccessful();
        Mail::assertNothingSent();

        $this->artisan('reports:send-inquiry-digest', ['--date' => 'yesterday'])->assertFailed();
        $this->artisan('reports:send-inquiry-digest', ['--date' => '2026-02-31'])->assertFailed();
        Mail::assertNothingSent();
    }

    public function test_a_long_day_is_counted_whole_and_listed_up_to_the_cap(): void
    {
        for ($i = 0; $i < 104; $i++) {
            $this->makeInquiry($this->id['L3'], $this->id['c2'], '2026-11-09 08:'.str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT), ['agent_user_id' => $this->id['u3']], [[$this->id['c2'], '2026-11-09 08:00']]);
        }

        $report = $this->service()->reportFor($this->service()->build(self::DAY), [$this->id['u3']]);

        $this->assertSame(105, $report['totals']['all']);
        $this->assertSame(100, $report['listed']);
        $this->assertSame(5, $report['not_listed']);
        $this->assertCount(100, $report['agents'][0]['rows']);
        $this->assertSame(105, $report['agents'][0]['count']);
    }
}
