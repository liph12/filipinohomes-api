<?php

namespace Tests\Feature;

use App\Mail\AdminAlertMailer;
use App\Mail\AdminMorningBriefMailer;
use App\Models\Setting;
use App\Models\User;
use App\Services\Reports\Digest\InquiryDaySummary;
use App\Services\Reports\Digest\MorningBrief;
use App\Services\Reports\Digest\MorningBriefSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The admins' morning brief and the urgent alerts: what the brief says (what is waiting, what is not running, yesterday's
 * inquiries), what is worth an alert, what each command sends under each send mode, and the admin's settings endpoints.
 *
 * "Now" is Nov 10, 2026, 2 PM in Manila.
 */
class MorningBriefTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** The admins with an email: the two made here, and the fixture's staff account. */
    private const ADMINS = 3;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        config([
            'fhmcp.consent_url' => 'https://example.test/connect/claude',
            'queue.default' => 'database',
            'digests.send_mode' => 'live',
            'digests.test_recipients' => [],
            'digests.claim_store' => 'array',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.username' => 'sender@example.test',
            'mail.mailers.smtp.label' => 'Example Mail',
            'mail.from.address' => 'info@filipinohomes.com',
        ]);
        $this->createExecutiveReportTables();

        // The Contact Inbox, and what the other readers of the brief need.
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
            '2026_11_24_000004_create_mcp_oauth_tables.php',
            '2026_11_23_000001_create_inquiry_reads_table.php',
            '2026_11_11_000002_create_inquiry_ai_replies.php',
            '2026_11_20_000001_create_reactivation_requests_table.php',
            '2026_09_07_000001_create_company_events_tables.php',
            '2026_09_15_000001_add_public_page_and_registrations_to_company_events.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        Schema::table('client_briefs', function (Blueprint $table) {
            $table->string('budget', 20)->nullable();
            $table->text('profile')->nullable();
        });

        // The System Users mute: the digests deliberately do not honor it.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('admin_emails_muted')->default(false);
        });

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
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.test']);
        $this->id['admin2'] = $this->makeUser(self::ADMIN, ['name' => 'The Other Boss', 'email' => 'other.boss@example.test', 'admin_emails_muted' => true]);

        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function on(bool $brief = true, bool $alerts = true, string $time = '07:00'): void
    {
        app(MorningBriefSettings::class)->save(['enabled' => $brief, 'alerts_enabled' => $alerts, 'send_time' => $time]);
    }

    /** A job that has been ready for this long, and not taken. */
    private function stuckJob(int $hours): void
    {
        $at = now()->getTimestamp() - $hours * 3600;
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => $at, 'created_at' => $at]);
    }

    private function mail(string $event, array $values, string $at): void
    {
        DB::table('audits')->insert(['event' => $event, 'category' => 'mailer', 'source' => $values['mailable_class'] ?? null, 'new_values' => json_encode($values), 'created_at' => $at, 'updated_at' => $at]);
    }

    /** @param  array<string, mixed>  $parts */
    private function health(array $parts): array
    {
        return $parts + ['maintenance' => ['website' => false, 'app' => false], 'outgoing_messages' => ['status' => 'ok'], 'queue' => ['verdict' => 'empty: nothing is waiting'], 'open' => 'https://example.test/admin/system-settings'];
    }

    // ── What is wrong, and what is worth an alert ───────────────────────────

    public function test_a_healthy_website_has_no_problems(): void
    {
        $this->assertSame([], MorningBrief::problems($this->health([])));
    }

    public function test_the_queue_stopped_and_email_on_its_second_account_are_the_two_that_are_alerts(): void
    {
        $problems = collect(MorningBrief::problems($this->health([
            'queue' => ['verdict' => 'stalled: the oldest job has waited for hours', 'oldest_ready_job_minutes' => 600],
            'outgoing_messages' => ['status' => 'fallback', 'cause' => ['meaning' => 'sending limit reached']],
            'maintenance' => ['website' => true, 'app' => true],
        ])))->keyBy('key');

        $this->assertEqualsCanonicalizing(['queue_stalled', 'mail_fallback'], $problems->where('alert', true)->keys()->all());
        $this->assertStringContainsString('10 hours', $problems['queue_stalled']['detail']);
        $this->assertStringContainsString('sending limit reached', $problems['mail_fallback']['detail']);
        $this->assertSame('urgent', $problems['queue_stalled']['level']);
        $this->assertFalse($problems['maintenance_website']['alert']);
        $this->assertArrayHasKey('maintenance_app', $problems->all());
    }

    public function test_email_down_or_partly_failing_and_a_queue_that_is_behind_are_told_but_not_alerted(): void
    {
        $down = collect(MorningBrief::problems($this->health(['outgoing_messages' => ['status' => 'down', 'cause' => ['meaning' => 'wrong username or password']]])))->first();
        $partial = collect(MorningBrief::problems($this->health(['outgoing_messages' => ['status' => 'partial']])))->first();
        $behind = collect(MorningBrief::problems($this->health(['queue' => ['verdict' => 'behind: jobs are waiting longer than they should', 'oldest_ready_job_minutes' => 45]])))->first();

        $this->assertSame(['mail_down', false, 'urgent'], [$down['key'], $down['alert'], $down['level']], 'nothing can be mailed when it is down: the push alert is the signal');
        $this->assertSame(['mail_partial', false], [$partial['key'], $partial['alert']]);
        $this->assertSame(['queue_behind', false], [$behind['key'], $behind['alert']]);
        $this->assertStringContainsString('45 minutes', $behind['detail']);
    }

    public function test_a_part_that_could_not_be_read_is_told(): void
    {
        $problems = MorningBrief::problems($this->health(['queue' => ['unavailable' => true]]));

        $this->assertSame(['unavailable_queue'], array_column($problems, 'key'));
        $this->assertSame('Could not check the queue', $problems[0]['title']);
    }

    // ── The brief ───────────────────────────────────────────────────────────

    public function test_the_brief_says_what_is_waiting_for_the_admin_and_yesterdays_inquiries(): void
    {
        $briefs = app(MorningBrief::class);
        $brief = $briefs->forAdmin($this->id['admin'], $briefs->shared());

        $this->assertSame('2026-11-09', $brief['date']);
        $this->assertSame('Monday, November 9, 2026', $brief['date_label']);
        $this->assertGreaterThan(0, $brief['inquiries']['totals']['received'], 'the shared fixture has inquiries on Nov 9');

        $titles = array_column($brief['waiting'], 'title');
        $this->assertContains('Inquiries waiting for approval', $titles);
        $this->assertSame([], array_filter($brief['waiting'], fn (array $item): bool => $item['count'] === 0), 'only what has something in it');
        $this->assertContainsOnlyString(array_column($brief['waiting'], 'link'));
        $this->assertFalse($brief['all_clear']);
    }

    public function test_the_contact_inbox_count_is_the_admins_own(): void
    {
        DB::table('inquiries')->insert(['name' => 'Visitor', 'email' => 'visitor@example.test', 'message' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);
        $briefs = app(MorningBrief::class);

        $mine = collect($briefs->forAdmin($this->id['admin'], $briefs->shared())['waiting'])->firstWhere('key', 'contact_inbox_unread');

        $this->assertSame(1, $mine['count']);
    }

    public function test_the_email_has_the_three_parts_and_no_contact_detail(): void
    {
        $this->stuckJob(10);
        $briefs = app(MorningBrief::class);
        $brief = $briefs->forAdmin($this->id['admin'], $briefs->shared());

        $mail = new AdminMorningBriefMailer($brief, 'The Boss');
        $html = $mail->render();

        $this->assertStringContainsString('Good morning, The Boss', $html);
        $this->assertStringContainsString('Not running as it should', $html);
        $this->assertStringContainsString('The queue has stopped', $html);
        $this->assertStringContainsString('Waiting for you', $html);
        $this->assertStringContainsString('Inquiries waiting for approval', $html);
        $this->assertStringContainsString("Yesterday's inquiries", $html);
        $this->assertStringNotContainsString('sender@example.test', $html);
        $this->assertSame('Filipino Homes morning brief — 1 thing to look at', $mail->envelope()->subject);
    }

    public function test_an_all_clear_brief_says_so(): void
    {
        $brief = ['date' => '2026-11-09', 'date_label' => 'Monday, November 9, 2026', 'problems' => [], 'waiting' => [], 'could_not_read' => [], 'all_clear' => true, 'inquiries' => ['totals' => InquiryDaySummary::zero(), 'regions' => []]];
        $mail = new AdminMorningBriefMailer($brief, 'Boss');

        $html = $mail->render();

        $this->assertStringContainsString('All clear', $html);
        $this->assertStringContainsString('No listing inquiries came in yesterday', $html);
        $this->assertSame('Filipino Homes morning brief — all clear', $mail->envelope()->subject);
    }

    // ── The brief command ───────────────────────────────────────────────────

    public function test_while_the_setting_is_off_no_brief_is_sent_even_in_live_mode(): void
    {
        $this->on(brief: false);

        $this->artisan('reports:send-morning-brief')->expectsOutputToContain('switched off')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_live_sends_each_admin_their_own_brief_one_email_each_muted_or_not(): void
    {
        $this->on();
        $this->makeUser(self::ADMIN, ['email' => null]);
        $this->makeUser(self::AGENT, ['email' => 'an.agent@example.test']);

        $this->artisan('reports:send-morning-brief')->assertExitCode(0);

        Mail::assertSent(AdminMorningBriefMailer::class, self::ADMINS);
        Mail::assertSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->hasTo('boss@example.test') && count($m->to) === 1 && $m->recipientName === 'The Boss');
        Mail::assertSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->hasTo('other.boss@example.test') && count($m->to) === 1);
        Mail::assertNotSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->hasTo('an.agent@example.test'));
    }

    public function test_a_second_run_the_same_day_sends_nothing_again_and_a_failed_send_gives_its_claim_back(): void
    {
        $this->on();

        $this->artisan('reports:send-morning-brief')->assertExitCode(0);
        $this->artisan('reports:send-morning-brief')->expectsOutputToContain('already sent '.self::ADMINS)->assertExitCode(0);
        Mail::assertSent(AdminMorningBriefMailer::class, self::ADMINS);

        Cache::flush();
        $fake = Mail::getFacadeRoot();
        $broken = \Mockery::mock();
        $broken->shouldReceive('to')->andReturnSelf();
        $broken->shouldReceive('send')->andThrow(new \RuntimeException('SMTP down'));
        Mail::swap($broken);
        $this->artisan('reports:send-morning-brief')->assertExitCode(1);

        Mail::swap($fake);
        $this->artisan('reports:send-morning-brief')->assertExitCode(0);
        Mail::assertSent(AdminMorningBriefMailer::class, self::ADMINS * 2);
    }

    public function test_off_reports_and_whitelist_redirects_and_an_unknown_mode_is_refused(): void
    {
        $this->on();

        config(['digests.send_mode' => 'off']);
        $this->artisan('reports:send-morning-brief')->expectsOutputToContain('nothing will be sent')->assertExitCode(0);
        Mail::assertNothingSent();

        config(['digests.send_mode' => 'whitelist', 'digests.test_recipients' => []]);
        $this->artisan('reports:send-morning-brief')->assertExitCode(1);

        config(['digests.test_recipients' => ['tester@example.test']]);
        $this->artisan('reports:send-morning-brief')->assertExitCode(0);
        Mail::assertSent(AdminMorningBriefMailer::class, self::ADMINS);
        Mail::assertSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->hasTo('tester@example.test') && str_starts_with($m->subjectPrefix, '[TEST for boss@example.test] '));
        Mail::assertNotSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->hasTo('boss@example.test'));

        config(['digests.send_mode' => 'sometimes']);
        $this->artisan('reports:send-morning-brief')->assertExitCode(1);
    }

    public function test_a_sample_goes_to_the_one_address_with_that_admins_own_count_whatever_the_setting_and_the_mode(): void
    {
        $this->on(brief: false);
        config(['digests.send_mode' => 'off']);
        DB::table('inquiries')->insert(['name' => 'Visitor', 'email' => 'visitor@example.test', 'message' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('reports:send-morning-brief', ['email' => 'boss@example.test'])->assertExitCode(0);

        Mail::assertSent(AdminMorningBriefMailer::class, 1);
        Mail::assertSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->hasTo('boss@example.test') && $m->subjectPrefix === '[SAMPLE] ' && $m->recipientName === 'The Boss' && collect($m->brief['waiting'])->firstWhere('key', 'contact_inbox_unread')['count'] === 1);
    }

    // ── The alerts ──────────────────────────────────────────────────────────

    public function test_alerts_do_nothing_while_they_are_off(): void
    {
        $this->on(alerts: false);
        $this->stuckJob(10);

        $this->artisan('alerts:check')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_nothing_wrong_nothing_sent(): void
    {
        $this->on();

        $this->artisan('alerts:check')->expectsOutputToContain('Nothing to alert about')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_a_stopped_queue_is_mailed_once_to_the_admins_behind_the_shared_inbox_and_not_again_for_six_hours(): void
    {
        $this->on();
        $this->stuckJob(10);

        $this->artisan('alerts:check')->assertExitCode(0);

        Mail::assertSent(AdminAlertMailer::class, 1);
        Mail::assertSent(AdminAlertMailer::class, function (AdminAlertMailer $m): bool {
            return $m->hasTo('info@filipinohomes.com')
                && count($m->to) === 1
                && $m->hasBcc('boss@example.test') && $m->hasBcc('other.boss@example.test')
                && $m->title === 'The queue has stopped'
                && $m->subjectPrefix === ''
                && str_contains($m->render(), 'The queue has stopped');
        });

        $this->artisan('alerts:check')->assertExitCode(0);
        Mail::assertSent(AdminAlertMailer::class, 1);

        Carbon::setTestNow(now()->addHours(7));
        $this->stuckJob(10);
        $this->artisan('alerts:check')->assertExitCode(0);
        Mail::assertSent(AdminAlertMailer::class, 2);
    }

    public function test_email_on_its_second_account_is_mailed(): void
    {
        $this->on();
        config(['mail.default' => 'failover', 'mail.mailers.failover' => ['transport' => 'fh_failover', 'mailers' => ['smtp', 'second']], 'mail.mailers.second' => ['transport' => 'smtp', 'host' => 'second.example.test', 'username' => 'second@example.test', 'label' => 'Second Mail']]);
        $first = 'smtp.example.test - sender@example.test';
        $second = 'second.example.test - second@example.test';
        $this->mail('mailer_sent', ['smtp' => $second, 'failed_over' => [['smtp' => $first, 'reply' => '451 4.7.1 Ratelimit exceeded']]], now()->subMinutes(5)->toDateTimeString());

        $this->artisan('alerts:check')->assertExitCode(0);

        Mail::assertSent(AdminAlertMailer::class, fn (AdminAlertMailer $m) => $m->title === 'Email is running on its second account');
    }

    public function test_alerts_in_whitelist_go_to_the_test_addresses_and_off_only_reports(): void
    {
        $this->on();
        $this->stuckJob(10);

        config(['digests.send_mode' => 'off']);
        $this->artisan('alerts:check')->expectsOutputToContain('Would alert '.self::ADMINS.' admin(s): The queue has stopped')->assertExitCode(0);
        Mail::assertNothingSent();

        config(['digests.send_mode' => 'whitelist', 'digests.test_recipients' => ['tester@example.test']]);
        $this->artisan('alerts:check')->assertExitCode(0);
        Mail::assertSent(AdminAlertMailer::class, fn (AdminAlertMailer $m) => $m->hasTo('tester@example.test') && $m->subjectPrefix === '[TEST] ' && ! $m->hasBcc('boss@example.test'));
    }

    public function test_a_failed_alert_gives_its_claim_back(): void
    {
        $this->on();
        $this->stuckJob(10);

        $fake = Mail::getFacadeRoot();
        $broken = \Mockery::mock();
        $broken->shouldReceive('to')->andReturnSelf();
        $broken->shouldReceive('bcc')->andReturnSelf();
        $broken->shouldReceive('send')->andThrow(new \RuntimeException('SMTP down'));
        Mail::swap($broken);
        $this->artisan('alerts:check')->assertExitCode(1);

        Mail::swap($fake);
        $this->artisan('alerts:check')->assertExitCode(0);
        Mail::assertSent(AdminAlertMailer::class, 1);
    }

    // ── The settings ────────────────────────────────────────────────────────

    public function test_the_settings_start_off_at_seven_and_a_bad_time_falls_back(): void
    {
        $settings = app(MorningBriefSettings::class);

        $this->assertSame(['enabled' => false, 'alerts_enabled' => false, 'send_time' => '07:00'], $settings->settings());

        $this->assertSame('06:30', $settings->save(['enabled' => true, 'alerts_enabled' => true, 'send_time' => '06:30'])['send_time']);
        $this->assertSame('06:30', MorningBriefSettings::sendTime());

        Setting::set(MorningBriefSettings::KEY, json_encode(['send_time' => '99:99']));
        $this->assertSame('07:00', MorningBriefSettings::sendTime());

        Schema::drop('settings');
        $this->assertSame('07:00', MorningBriefSettings::sendTime(), 'no settings table: artisan still starts');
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
        $this->getJson('/api/admin/morning-brief/settings')->assertUnauthorized();

        foreach ([$this->id['u1'], $this->makeUser(self::SECRETARY), $this->makeUser(self::CLIENT)] as $userId) {
            $this->as($userId);
            $this->getJson('/api/admin/morning-brief/settings')->assertForbidden();
            $this->putJson('/api/admin/morning-brief/settings', ['enabled' => true, 'alerts_enabled' => true, 'send_time' => '07:00'])->assertForbidden();
            $this->postJson('/api/admin/morning-brief/test')->assertForbidden();
        }

        $this->assertNull(Setting::get(MorningBriefSettings::KEY));
    }

    public function test_the_admin_reads_and_saves_the_settings_and_a_bad_one_is_refused(): void
    {
        $this->as($this->id['admin']);

        $this->getJson('/api/admin/morning-brief/settings')->assertOk()->assertExactJson(['enabled' => false, 'alerts_enabled' => false, 'send_time' => '07:00', 'send_mode' => 'live']);

        $this->putJson('/api/admin/morning-brief/settings', ['enabled' => true, 'alerts_enabled' => false, 'send_time' => '06:45'])
            ->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('alerts_enabled', false)->assertJsonPath('send_time', '06:45');

        foreach ([['enabled' => true, 'alerts_enabled' => true, 'send_time' => '6:45'], ['enabled' => 'maybe', 'alerts_enabled' => true, 'send_time' => '06:45'], ['enabled' => true, 'send_time' => '06:45']] as $body) {
            $this->putJson('/api/admin/morning-brief/settings', $body)->assertStatus(422);
        }

        $this->assertSame('06:45', MorningBriefSettings::sendTime());
    }

    public function test_the_test_button_sends_a_sample_to_the_calling_admin_only(): void
    {
        $this->as($this->id['admin']);

        $this->postJson('/api/admin/morning-brief/test', ['email' => 'someone.else@example.test'])->assertOk()->assertJsonPath('message', 'A sample was sent to boss@example.test.');

        Mail::assertSent(AdminMorningBriefMailer::class, 1);
        Mail::assertSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->hasTo('boss@example.test') && ! $m->hasTo('someone.else@example.test'));
    }

    public function test_the_seeded_staff_mailbox_is_left_out_of_the_alerts_bcc_so_it_cannot_fail_the_whole_alert(): void
    {
        $this->on();
        $this->makeUser(self::ADMIN, ['email' => 'staff.admin@filipinohomes.com']);
        $this->stuckJob(10);

        $this->artisan('alerts:check')->assertExitCode(0);

        Mail::assertSent(AdminAlertMailer::class, fn (AdminAlertMailer $m) => $m->hasBcc('boss@example.test') && ! $m->hasBcc('staff.admin@filipinohomes.com'));
    }

    public function test_a_whitelist_alert_does_not_use_up_the_live_claim(): void
    {
        $this->on();
        $this->stuckJob(10);

        config(['digests.send_mode' => 'whitelist', 'digests.test_recipients' => ['tester@example.test']]);
        $this->artisan('alerts:check')->assertExitCode(0);
        Mail::assertSent(AdminAlertMailer::class, 1);

        config(['digests.send_mode' => 'live']);
        $this->artisan('alerts:check')->assertExitCode(0);
        Mail::assertSent(AdminAlertMailer::class, 2);
    }

    public function test_changes_to_the_brief_settings_are_in_system_logs(): void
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
        $this->as($this->id['admin']);

        $this->putJson('/api/admin/morning-brief/settings', ['enabled' => true, 'alerts_enabled' => true, 'send_time' => '06:30'])->assertOk();
        $this->putJson('/api/admin/morning-brief/settings', ['enabled' => true, 'alerts_enabled' => true, 'send_time' => '06:30'])->assertOk();

        $rows = DB::table('audits')->where('source', 'morning_brief_settings')->get();

        $this->assertCount(1, $rows);
        $this->assertSame('Morning brief and alerts: sending turned on; urgent alerts turned on; time changed from 07:00 to 06:30 Manila time.', $rows[0]->description);
    }

    public function test_a_failed_test_send_does_not_pass_the_mail_servers_words_to_the_browser(): void
    {
        $this->as($this->id['admin']);
        $broken = \Mockery::mock();
        $broken->shouldReceive('to')->andReturnSelf();
        $broken->shouldReceive('send')->andThrow(new \RuntimeException('535 5.7.8 Authentication failed for sender@secret-account.example.test'));
        Mail::swap($broken);

        $response = $this->postJson('/api/admin/morning-brief/test')->assertStatus(500);

        $this->assertSame('Send failed — check the server logs.', $response->json('message'));
        $this->assertStringNotContainsString('secret-account', $response->getContent());
    }

    public function test_a_brief_with_a_part_that_could_not_be_read_is_never_all_clear_and_says_so(): void
    {
        Schema::drop('reactivation_requests');
        // Nothing else waiting: no pending inquiries, nothing to audit, nothing in the inbox.
        DB::table('chats')->delete();
        DB::table('conversations')->delete();
        DB::table('listings')->delete();

        $briefs = app(MorningBrief::class);
        $brief = $briefs->forAdmin($this->id['admin'], $briefs->shared());

        $this->assertContains('Agents asking to be reactivated', $brief['could_not_read']);
        $this->assertFalse($brief['all_clear']);

        $mail = new AdminMorningBriefMailer($brief, 'Boss');
        $html = $mail->render();

        $this->assertStringContainsString('Could not be read just now', $html);
        $this->assertStringContainsString('does not mean they are zero', $html);
        $this->assertStringNotContainsString('All clear', $html);
        $this->assertStringContainsString('1 thing to look at', $mail->envelope()->subject);
    }

    public function test_yesterdays_inquiries_failing_to_load_costs_nobody_their_brief(): void
    {
        $this->on();
        Schema::drop('chats');

        $this->artisan('reports:send-morning-brief')->assertExitCode(0);

        Mail::assertSent(AdminMorningBriefMailer::class, self::ADMINS);
        Mail::assertSent(AdminMorningBriefMailer::class, fn (AdminMorningBriefMailer $m) => $m->brief['inquiries'] === null && ! $m->brief['all_clear'] && str_contains($m->render(), "Yesterday's inquiries could not be read just now"));
    }

    public function test_when_some_sends_fail_the_run_says_so_with_its_exit_code(): void
    {
        $this->on();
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

        $this->artisan('reports:send-morning-brief')->expectsOutputToContain('failed 1')->assertExitCode(1);

        Mail::swap($fake);
        $this->artisan('reports:send-morning-brief')->assertExitCode(0);
        Mail::assertSent(AdminMorningBriefMailer::class, 1);
    }
}
