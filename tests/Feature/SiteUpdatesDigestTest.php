<?php

namespace Tests\Feature;

use App\Mail\SiteUpdatesDigestMailer;
use App\Services\SiteUpdateDigest;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesSiteUpdateTables;
use Tests\TestCase;

/**
 * The monthly "What's new" digest: who is in it, the queue, the paced send, and what stops it. The rule behind every case:
 * nothing leaves unless UPDATES_DIGEST_SEND_MODE=live, no more than the caps allow, and an error about the sending account
 * ends the run with the rest still queued.
 */
class SiteUpdatesDigestTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesSiteUpdateTables;

    private const PERIOD = '2026-11';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();
        $this->createSiteUpdateTables();
        config(['updates.digest' => [
            'send_mode' => 'live', 'test_recipients' => ['preview@example.test'], 'per_run' => 20, 'daily_cap' => 300, 'stale_days' => 90, 'max_attempts' => 3,
        ]]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An agent who signed in lately, with an address. Returns the user id. */
    private function reader(array $user = [], array $agent = []): int
    {
        static $n = 0;
        $n++;
        [, $userId] = $this->makeAgent($agent, $user + ['name' => "Reader {$n}", 'email' => "reader{$n}@example.test", 'last_online_at' => now()->subDays(2)->toDateTimeString()]);

        return $userId;
    }

    /** An entry published in November. */
    private function novEntry(array $o = []): int
    {
        return $this->makeSiteUpdate($o + ['published_at' => Carbon::parse('2026-11-10 10:00', 'Asia/Manila')->utc()->toDateTimeString()]);
    }

    private function sends(?string $status = null): array
    {
        return DB::table('site_update_digest_sends')->when($status, fn ($q) => $q->where('status', $status))->orderBy('id')->pluck('status', 'user_id')->all();
    }

    private function digest(): SiteUpdateDigest
    {
        return app(SiteUpdateDigest::class);
    }

    // ── Who ─────────────────────────────────────────────────────────────────

    public function test_the_audience_is_active_recent_agents_with_something_unopened(): void
    {
        $this->novEntry();
        $in = $this->reader();
        $seenAll = $this->reader();
        $stale = $this->reader(['last_online_at' => now()->subDays(91)->toDateTimeString()]);
        $never = $this->reader(['last_online_at' => null]);
        $noEmail = $this->reader(['email' => null]);
        $staff = $this->reader(['email' => 'staff.agent@example.test']);
        $resigned = $this->reader([], ['status' => 'resigned']);
        $inactive = $this->reader([], ['status' => 'inactive']);
        $newcomer = $this->reader(['created_at' => now()->toDateTimeString()]);
        $secretary = $this->makeUser(self::SECRETARY, ['email' => 'sec@example.test', 'last_online_at' => now()->toDateTimeString()]);
        $client = $this->makeUser(self::CLIENT, ['email' => 'client@example.test', 'last_online_at' => now()->toDateTimeString()]);
        $this->makeReceipt(DB::table('site_updates')->value('id'), $seenAll);

        $found = $this->digest()->recipients(self::PERIOD);

        $this->assertSame([$in], array_keys($found));
        $this->assertSame(strtolower(DB::table('users')->where('id', $in)->value('email')), $found[$in]);
        foreach ([$seenAll, $stale, $never, $noEmail, $staff, $resigned, $inactive, $newcomer, $secretary, $client] as $out) {
            $this->assertArrayNotHasKey($out, $found);
        }
    }

    public function test_only_the_months_agent_entries_count(): void
    {
        $reader = $this->reader();

        $this->makeSiteUpdate(['published_at' => Carbon::parse('2026-10-31 20:00', 'Asia/Manila')->utc()->toDateTimeString()]); // October
        $this->makeSiteUpdate(['published_at' => Carbon::parse('2026-12-01 00:30', 'Asia/Manila')->utc()->toDateTimeString()]); // December, in Manila
        $this->makeSiteUpdate(['status' => 'draft']);
        $this->novEntry(['audience' => ['admin']]);
        $this->assertSame([], $this->digest()->recipients(self::PERIOD));

        $this->novEntry(['audience' => ['secretary', 'agent']]);
        $this->assertSame([$reader], array_keys($this->digest()->recipients(self::PERIOD)));
    }

    public function test_a_team_leader_only_entry_reaches_only_leaders(): void
    {
        [$a1, $leader] = $this->makeAgent([], ['name' => 'Lea', 'email' => 'lea@example.test', 'last_online_at' => now()->toDateTimeString()]);
        $member = $this->reader();
        $this->makeTeam('Alpha', [$a1], $a1);
        $this->novEntry(['audience' => ['team_leader']]);

        $this->assertSame([$leader], array_keys($this->digest()->recipients(self::PERIOD)));
        $this->assertNotContains($member, array_keys($this->digest()->recipients(self::PERIOD)));
    }

    // ── The queue ───────────────────────────────────────────────────────────

    public function test_queueing_fills_the_log_once_and_a_second_run_adds_nobody(): void
    {
        $this->novEntry();
        $a = $this->reader();
        $b = $this->reader();

        $this->artisan('updates:queue-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('2 newly queued');
        $this->assertSame([$a => 'queued', $b => 'queued'], $this->sends());

        $this->artisan('updates:queue-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('0 newly queued');
        $this->assertCount(2, $this->sends());
    }

    public function test_the_default_period_is_last_month_in_manila(): void
    {
        $this->novEntry();
        $this->reader();

        $this->artisan('updates:queue-digest')->assertExitCode(0)->expectsOutputToContain('November 2026');
        $this->assertSame(self::PERIOD, DB::table('site_update_digest_sends')->value('period'));
    }

    public function test_off_and_dry_run_write_nothing(): void
    {
        $this->novEntry();
        $this->reader();

        config(['updates.digest.send_mode' => 'off']);
        $this->artisan('updates:queue-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('nothing is queued')->expectsOutputToContain('1 people have one');
        $this->assertSame(0, DB::table('site_update_digest_sends')->count());

        config(['updates.digest.send_mode' => 'live']);
        $this->artisan('updates:queue-digest', ['--period' => self::PERIOD, '--dry-run' => true])->assertExitCode(0)->expectsOutputToContain('Dry run');
        $this->assertSame(0, DB::table('site_update_digest_sends')->count());
    }

    public function test_a_wrong_mode_or_period_is_refused(): void
    {
        config(['updates.digest.send_mode' => 'yes']);
        $this->artisan('updates:queue-digest')->assertExitCode(1);
        $this->artisan('updates:drain-digest')->assertExitCode(1);

        config(['updates.digest.send_mode' => 'live']);
        $this->artisan('updates:queue-digest', ['--period' => '2026-13'])->assertExitCode(1);
        $this->artisan('updates:drain-digest', ['--period' => 'last month'])->assertExitCode(1);
    }

    // ── The drain ───────────────────────────────────────────────────────────

    public function test_live_sends_what_the_caps_allow_and_the_next_run_resumes(): void
    {
        $this->novEntry();
        $ids = [$this->reader(), $this->reader(), $this->reader()];
        $this->digest()->queue(self::PERIOD);
        config(['updates.digest.per_run' => 2]);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('Sent 2');
        $this->assertSame(1, DB::table('site_update_digest_sends')->where('status', 'queued')->count());
        Mail::assertSent(SiteUpdatesDigestMailer::class, 2);
        $this->assertSame(['sent', 'sent', 'queued'], array_values($this->sends()));

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('Sent 1');
        Mail::assertSent(SiteUpdatesDigestMailer::class, 3);
        $this->assertSame(['sent', 'sent', 'sent'], array_values($this->sends()));
        $this->assertCount(3, $ids);
    }

    public function test_the_daily_cap_counts_what_was_already_sent_today(): void
    {
        $this->novEntry();
        $this->reader();
        $this->reader();
        $this->digest()->queue(self::PERIOD);
        DB::table('site_update_digest_sends')->where('user_id', array_key_first($this->sends()))->update(['status' => 'sent', 'sent_at' => now()]);
        config(['updates.digest.daily_cap' => 1]);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('Sent 0');

        Mail::assertNothingSent();
        $this->assertSame(1, DB::table('site_update_digest_sends')->where('status', 'queued')->count());

        // Tomorrow it is allowed again.
        $this->travel(1)->days();
        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('Sent 1');
    }

    public function test_the_email_lists_only_what_that_person_has_not_opened(): void
    {
        $seen = $this->novEntry(['title' => 'Opened already']);
        $this->novEntry(['title' => 'Still unopened', 'summary' => 'Read this one.', 'where_to_find' => 'My Listings']);
        $reader = $this->reader(['name' => 'Ana Reyes']);
        $this->makeReceipt($seen, $reader);
        $this->digest()->queue(self::PERIOD);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0);

        Mail::assertSent(SiteUpdatesDigestMailer::class, function (SiteUpdatesDigestMailer $mail) {
            return $mail->hasTo(DB::table('users')->orderByDesc('id')->value('email'))
                && $mail->firstName === 'Ana'
                && array_column($mail->entries, 'title') === ['Still unopened']
                && $mail->monthLabel === 'November 2026'
                && str_ends_with($mail->url, '/agent/whats-new');
        });
        $this->assertStringContainsString('1 update from November 2026', Mail::sent(SiteUpdatesDigestMailer::class)->first()->envelope()->subject);
    }

    public function test_someone_who_read_everything_meanwhile_is_skipped_not_emailed(): void
    {
        $entry = $this->novEntry();
        $reader = $this->reader();
        $this->digest()->queue(self::PERIOD);
        $this->makeReceipt($entry, $reader);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('skipped 1');

        Mail::assertNothingSent();
        $this->assertSame([$reader => 'skipped'], $this->sends());
    }

    public function test_someone_who_left_since_the_queue_was_filled_is_skipped(): void
    {
        $this->novEntry();
        $reader = $this->reader();
        $this->digest()->queue(self::PERIOD);
        DB::table('agents')->where('user_id', $reader)->update(['status' => 'resigned']);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0);

        Mail::assertNothingSent();
        $this->assertSame([$reader => 'skipped'], $this->sends());
    }

    public function test_an_error_about_the_sending_account_stops_the_run_and_costs_nobody_an_attempt(): void
    {
        $this->novEntry();
        $a = $this->reader();
        $b = $this->reader();
        $this->digest()->queue(self::PERIOD);

        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('550 5.4.5 Daily user sending limit exceeded'));

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain("Stopped: the sending account reported 'limit'");

        // Both are still queued, the first with no attempt used, and the second was never tried.
        $this->assertSame([$a => 'queued', $b => 'queued'], $this->sends());
        $this->assertSame([0, 0], DB::table('site_update_digest_sends')->orderBy('id')->pluck('attempts')->map(fn ($n) => (int) $n)->all());
        $this->assertStringContainsString('limit', (string) DB::table('site_update_digest_sends')->orderBy('id')->value('error'));
    }

    public function test_a_bad_address_fails_at_once_and_the_run_goes_on(): void
    {
        $this->novEntry();
        $a = $this->reader();
        $b = $this->reader();
        $this->digest()->queue(self::PERIOD);

        $calls = 0;
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->twice()->andReturnUsing(function () use (&$calls) {
            if ($calls++ === 0) {
                throw new \RuntimeException('550 5.1.1 Recipient address rejected: User unknown');
            }
        });

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('failed 1');

        $this->assertSame([$a => 'failed', $b => 'sent'], $this->sends());
    }

    public function test_another_error_is_retried_and_then_given_up_on(): void
    {
        $this->novEntry();
        $a = $this->reader();
        $this->digest()->queue(self::PERIOD);

        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->times(3)->andThrow(new \RuntimeException('Something odd happened'));

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('will retry 1');
        $this->assertSame([$a => 'queued'], $this->sends());
        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0);
        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('failed 1');

        $this->assertSame([$a => 'failed'], $this->sends());
        $this->assertSame(3, (int) DB::table('site_update_digest_sends')->value('attempts'));
    }

    public function test_a_row_left_sending_by_a_dead_run_goes_back_to_the_queue(): void
    {
        $this->novEntry();
        $a = $this->reader();
        $this->digest()->queue(self::PERIOD);
        DB::table('site_update_digest_sends')->update(['status' => 'sending', 'updated_at' => now()->subMinutes(30)]);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('Sent 1');

        $this->assertSame([$a => 'sent'], $this->sends());
    }

    public function test_a_fresh_claim_is_left_to_the_run_that_made_it(): void
    {
        $this->novEntry();
        $this->reader();
        $this->digest()->queue(self::PERIOD);
        DB::table('site_update_digest_sends')->update(['status' => 'sending', 'updated_at' => now()->subMinutes(2)]);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('Sent 0');

        Mail::assertNothingSent();
    }

    // ── Modes ───────────────────────────────────────────────────────────────

    public function test_off_and_whitelist_send_nothing_from_the_queue(): void
    {
        $this->novEntry();
        $this->reader();
        $this->digest()->queue(self::PERIOD);

        foreach (['off', 'whitelist'] as $mode) {
            config(['updates.digest.send_mode' => $mode]);
            $this->artisan('updates:drain-digest', ['--period' => self::PERIOD])->assertExitCode(0)->expectsOutputToContain('nothing is sent');
        }

        Mail::assertNothingSent();
        $this->assertSame(1, DB::table('site_update_digest_sends')->where('status', 'queued')->count());
    }

    public function test_a_sample_goes_to_the_test_address_only_with_the_size_of_the_real_send(): void
    {
        $this->novEntry();
        $this->reader();
        $this->reader();
        config(['updates.digest.send_mode' => 'whitelist']);

        $this->artisan('updates:drain-digest', ['--period' => self::PERIOD, '--sample' => true])->assertExitCode(0)->expectsOutputToContain('Sent 1 preview');

        Mail::assertSent(SiteUpdatesDigestMailer::class, 1);
        $mail = Mail::sent(SiteUpdatesDigestMailer::class)->first();
        $this->assertTrue($mail->hasTo('preview@example.test'));
        $this->assertStringStartsWith('[TEST: 2 people would get this] ', $mail->envelope()->subject);
        // A preview marks nobody as sent.
        $this->assertSame(0, DB::table('site_update_digest_sends')->where('status', 'sent')->count());
    }

    public function test_a_sample_needs_a_mode_a_test_address_and_something_to_show(): void
    {
        $this->novEntry();
        $this->reader();

        config(['updates.digest.send_mode' => 'off']);
        $this->artisan('updates:drain-digest', ['--sample' => true, '--period' => self::PERIOD])->assertExitCode(1);

        config(['updates.digest.send_mode' => 'whitelist', 'updates.digest.test_recipients' => []]);
        $this->artisan('updates:drain-digest', ['--sample' => true, '--period' => self::PERIOD])->assertExitCode(1)->expectsOutputToContain('TEST_RECIPIENTS is empty');

        config(['updates.digest.test_recipients' => ['preview@example.test']]);
        $this->artisan('updates:drain-digest', ['--sample' => true, '--period' => '2026-01'])->assertExitCode(1)->expectsOutputToContain('Nothing sent');
        Mail::assertNothingSent();
    }

    // ── Before the migration, and the schedule ──────────────────────────────

    public function test_before_the_migration_both_commands_do_nothing_and_exit_cleanly(): void
    {
        (require database_path('migrations/2026_12_14_000001_create_site_updates_tables.php'))->down();

        $this->artisan('updates:queue-digest')->assertExitCode(0)->expectsOutputToContain('do not exist yet');
        $this->artisan('updates:drain-digest')->assertExitCode(0)->expectsOutputToContain('do not exist yet');
        $this->artisan('updates:drain-digest', ['--sample' => true])->assertExitCode(0);
    }

    public function test_the_schedule_queues_monthly_and_drains_every_five_minutes_in_manila_time(): void
    {
        Artisan::call('schedule:list');
        $events = collect(app(Schedule::class)->events());
        $find = fn (string $c) => $events->first(fn (Event $e) => str_contains((string) $e->command, $c));

        $queue = $find('updates:queue-digest');
        $drain = $find('updates:drain-digest');

        $this->assertNotNull($queue);
        $this->assertNotNull($drain);
        $this->assertSame('0 8 1 * *', $queue->expression);
        $this->assertSame('Asia/Manila', (string) $queue->timezone);
        $this->assertSame('*/5 * * * *', $drain->expression);
        $this->assertSame('Asia/Manila', (string) $drain->timezone);
        $this->assertTrue($queue->withoutOverlapping);
        $this->assertTrue($drain->withoutOverlapping);
    }

    public function test_the_shipped_default_is_off(): void
    {
        $key = 'UPDATES_DIGEST_SEND_MODE';
        $saved = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        try {
            $this->assertSame('off', (require config_path('updates.php'))['digest']['send_mode']);
        } finally {
            $saved[0] === false ? putenv($key) : putenv("{$key}={$saved[0]}");
            $saved[1] === null ? null : $_ENV[$key] = $saved[1];
            $saved[2] === null ? null : $_SERVER[$key] = $saved[2];
        }
    }
}
