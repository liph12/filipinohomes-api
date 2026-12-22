<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpKeys;
use App\Models\Setting;
use App\Models\User;
use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\Inquiry\InquiryAutoApprovalService;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpOAuth\OAuthSwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * fh_system_status, the admin's view of how the website is doing: maintenance, whether outgoing messages go out, the
 * automatic approver and the assistant, the queue, and what the AI may do. Behind the "More answers" switch, for admins
 * only. What it must never say is as much the point as what it does: the office's mobile number and WhatsApp that the
 * assistant's settings hold, the SMTP accounts' addresses, and a mail server's reply (which quotes the recipient).
 */
class FhSystemStatusTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const ENDPOINT = '/mcp/filipinohomes';

    private const SITE = 'https://example.test';

    /** @var array<string, int> */
    private array $id = [];

    private string $adminKey;

    private string $leaderKey;

    private string $agentKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('x');

        Carbon::setTestNow(Carbon::parse('2026-11-10 14:00', 'Asia/Manila')->utc());
        config([
            'fhmcp.consent_url' => self::SITE.'/connect/claude',
            'queue.default' => 'database',
            // This server sends through one account, whose username is an address.
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.mailers.smtp.username' => 'sender@example.test',
            'mail.mailers.smtp.label' => 'Example Mail',
            'mail.from.address' => 'from-address@example.test',
        ]);
        $this->createExecutiveReportTables();

        foreach ([
            '2026_11_24_000001_create_mcp_keys_and_calls_tables.php',
            '2026_11_24_000002_add_who_to_mcp_keys_table.php',
            '2026_11_24_000003_let_mcp_keys_be_permanent.php',
            '2026_11_24_000004_create_mcp_oauth_tables.php',
            '2026_11_11_000002_create_inquiry_ai_replies.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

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
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->adminKey = $this->keyFor($this->id['admin']);
        $this->leaderKey = $this->keyFor($this->id['u1']);
        $this->agentKey = $this->keyFor($this->id['u3']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
        $this->app['auth']->forgetGuards();

        $headers = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18'];

        if ($key !== null) {
            $headers['Authorization'] = 'Bearer '.$key;
        }

        return $this->postJson(self::ENDPOINT, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === [] ? [] : ['params' => $params]), $headers);
    }

    /** @return array{rpc_error: string|null, is_error: bool, text: string, data: array<string, mixed>|null} */
    private function tool(?string $key = null): array
    {
        $response = $this->rpc('tools/call', ['name' => 'fh_system_status', 'arguments' => (object) []], $key ?? $this->adminKey);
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
        return collect($this->rpc('tools/list', [], $key)->json('result.tools'))->pluck('name')->all();
    }

    /** @return array<string, mixed> */
    private function answer(): array
    {
        $this->switchTo('admins');
        $answer = $this->tool();

        $this->assertFalse($this->refused($answer), $answer['text']);

        return $answer['data'];
    }

    /** @param  array<string, mixed>  $values */
    private function mail(string $event, array $values, string $at): void
    {
        DB::table('audits')->insert([
            'event' => $event,
            'category' => 'mailer',
            'source' => $values['mailable_class'] ?? null,
            'new_values' => json_encode($values),
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function job(int $readySecondsAgo): void
    {
        $at = now()->getTimestamp() - $readySecondsAgo;
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => $at, 'created_at' => $at]);
    }

    // ── Who is offered it ───────────────────────────────────────────────────

    public function test_with_the_switch_off_it_is_not_listed_and_cannot_be_called_by_anyone(): void
    {
        foreach ([$this->adminKey, $this->leaderKey, $this->agentKey] as $key) {
            $this->assertNotContains('fh_system_status', $this->toolsFor($key));
            $this->assertTrue($this->refused($this->tool($key)));
        }
    }

    public function test_only_an_admin_is_offered_it_whatever_the_switch_says(): void
    {
        foreach (['admins', 'on'] as $mode) {
            $this->switchTo($mode);

            $this->assertContains('fh_system_status', $this->toolsFor($this->adminKey), $mode);
            $this->assertFalse($this->refused($this->tool()), $mode);

            foreach ([$this->leaderKey, $this->agentKey] as $key) {
                $this->assertNotContains('fh_system_status', $this->toolsFor($key), $mode);
                $this->assertTrue($this->refused($this->tool($key)), $mode);
            }
        }
    }

    public function test_it_is_read_only_takes_no_arguments_and_describes_what_it_returns(): void
    {
        $this->switchTo('admins');
        $tool = collect($this->rpc('tools/list', [], $this->adminKey)->json('result.tools'))->firstWhere('name', 'fh_system_status');

        $this->assertNotNull($tool);
        $this->assertSame('Filipino Homes: system status', $tool['title']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertSame([], $tool['inputSchema']['properties'] ?? []);
        $this->assertStringContainsString('Read-only', $tool['description']);
        $this->assertStringNotContainsString('You must', $tool['description']);
    }

    // ── What it says ────────────────────────────────────────────────────────

    public function test_it_answers_in_sections_and_links_to_the_page_where_the_switches_are_moved(): void
    {
        $answer = $this->answer();

        $this->assertSame(['checked_at', 'note', 'maintenance', 'outgoing_messages', 'inquiry_auto_approval', 'assistant', 'queue', 'ai_access', 'sitemaps', 'open'], array_keys($answer));
        $this->assertSame('2026-11-10T14:00:00+08:00', $answer['checked_at']);
        $this->assertSame(self::SITE.'/admin/system-settings', $answer['open']);
    }

    public function test_maintenance_says_which_switches_are_on(): void
    {
        Setting::set('maintenance_mode', 'true');
        Setting::set('maintenance_mode_mobile', 'false');
        Setting::set('force_update_mobile', 'true');
        Setting::set('min_app_version', '2.4.0');
        Setting::set('maintenance_message', 'Back at noon.');

        $this->assertSame([
            'website' => true,
            'app' => false,
            'forced_update' => true,
            'min_app_version' => '2.4.0',
            'message_set' => true,
        ], $this->answer()['maintenance']);
    }

    public function test_outgoing_messages_say_why_they_fail_without_an_address_an_account_or_a_server_reply(): void
    {
        $this->mail('mailer_sent', ['smtp' => 'smtp.example.test - sender@example.test', 'mailable_class' => 'App\\Mail\\InquiryNotice'], now()->subHours(2)->toDateTimeString());
        $this->mail('mailer_failed', ['smtp' => 'smtp.example.test - sender@example.test', 'smtp_response' => '451 4.7.1 Ratelimit exceeded; rejected for victim@example.test', 'mailable_class' => 'App\\Mail\\OtpMailer'], now()->subMinutes(30)->toDateTimeString());
        $this->mail('mailer_sent', ['smtp' => 'smtp.example.test - sender@example.test', 'mailable_class' => 'App\\Mail\\InquiryNotice'], now()->subMinutes(10)->toDateTimeString());

        $answer = $this->answer();
        $mail = $answer['outgoing_messages'];

        $this->assertSame('partial', $mail['status'], 'it failed in the last hour but sending works again');
        $this->assertSame(2, $mail['sent']);
        $this->assertSame(1, $mail['failed']);
        $this->assertSame('limit', $mail['cause']['reason']);
        $this->assertMatchesRegularExpression('/\+08:00$/', $mail['cause']['at'], 'every time is Manila time');
        $this->assertMatchesRegularExpression('/\+08:00$/', $mail['last_sent_at']);
        $this->assertMatchesRegularExpression('/\+08:00$/', $mail['failures_by_reason'][0]['last_at']);
        $this->assertSame('sending limit reached', $mail['cause']['meaning']);
        $this->assertSame('Example Mail', $mail['cause']['account']);
        $this->assertSame('OtpMailer', $mail['cause']['kind']);
        $this->assertSame('Example Mail', $mail['accounts'][0]['account']);
        $this->assertSame([['reason' => 'limit', 'meaning' => 'sending limit reached', 'account' => 'Example Mail', 'count' => 1, 'delivered_anyway' => 0, 'last_at' => $mail['failures_by_reason'][0]['last_at']]], $mail['failures_by_reason']);

        $text = json_encode($answer, JSON_UNESCAPED_SLASHES);

        foreach (['victim@example.test', 'sender@example.test', 'smtp.example.test', 'from-address@example.test', 'Ratelimit exceeded'] as $secret) {
            $this->assertStringNotContainsString($secret, $text, $secret);
        }
    }

    public function test_the_automatic_approver_says_its_rules_what_is_pending_and_its_last_run(): void
    {
        app(InquiryAutoApprovalService::class)->saveSettings(['enabled' => true, 'days' => 'all', 'restrict_hours' => true, 'start_time' => '08:00', 'end_time' => '17:00', 'max_per_run' => 10]);
        app(InquiryAutoApprovalService::class)->recordRun(4, 1);

        $approver = $this->answer()['inquiry_auto_approval'];

        $this->assertTrue($approver['enabled']);
        $this->assertSame('Every day · 08:00–17:00', $approver['summary']);
        $this->assertTrue($approver['window_open_now'], 'it is 2 PM in Manila');
        $this->assertArrayNotHasKey('eligible_now', $approver, 'its window is cut from the wrong clock, so the number is not given');
        $this->assertSame('08:00-17:00', $approver['hours']);
        $this->assertSame(10, $approver['max_per_run']);
        $this->assertIsInt($approver['pending_inquiries']);
        $this->assertSame(['approved' => 4, 'failed' => 1], array_intersect_key($approver['last_run'], ['approved' => 1, 'failed' => 1]));
    }

    public function test_the_assistant_is_copied_field_by_field_so_the_offices_mobile_number_and_whatsapp_stay_out(): void
    {
        app(InquiryAiReplyService::class)->saveSettings(['enabled' => true, 'contact_mobile' => '(+63) 977-815-0888', 'contact_whatsapp' => '+63 917 555 0199', 'daily_cap' => 50]);
        Setting::set(InquiryAiReplyService::LAST_RUN_KEY, json_encode(['ran_at' => now()->toIso8601String(), 'acks' => 3, 'escalations' => 1, 'failed' => 0]));

        $answer = $this->answer();
        $assistant = $answer['assistant'];

        $this->assertTrue($assistant['enabled']);
        $this->assertSame(50, $assistant['daily_cap']);
        $this->assertSame(['first_replies' => 3, 'escalations' => 1, 'failed' => 0], array_intersect_key($assistant['last_run'], ['first_replies' => 1, 'escalations' => 1, 'failed' => 1]));
        $this->assertSame(0, $assistant['sent_today']);

        $text = json_encode($answer, JSON_UNESCAPED_SLASHES);

        foreach (['815', '0888', '977', '555', '0199', 'contact_mobile', 'contact_whatsapp'] as $secret) {
            $this->assertStringNotContainsString($secret, $text, $secret);
        }
    }

    public function test_the_queue_says_whether_it_is_being_worked(): void
    {
        $this->assertSame('empty: nothing is waiting', $this->answer()['queue']['verdict']);
        $this->assertSame(0, $this->answer()['queue']['waiting_at_most']);

        $this->job(120);
        $queue = $this->answer()['queue'];
        $this->assertSame(2, $queue['oldest_ready_job_minutes']);
        $this->assertStringStartsWith('keeping up', $queue['verdict']);

        DB::table('jobs')->delete();
        $this->job(3600);
        $this->job(60);
        $queue = $this->answer()['queue'];
        $this->assertSame(60, $queue['oldest_ready_job_minutes']);
        $this->assertStringStartsWith('behind', $queue['verdict']);
        $this->assertSame(2, $queue['waiting_at_most']);

        DB::table('jobs')->delete();
        $this->job(86400);
        $queue = $this->answer()['queue'];
        $this->assertSame(1440, $queue['oldest_ready_job_minutes']);
        $this->assertStringStartsWith('stalled', $queue['verdict']);
        $this->assertSame(0, $queue['failed_jobs_last_24h']);
    }

    public function test_a_job_a_worker_is_running_is_not_waiting_but_one_held_for_an_hour_is(): void
    {
        $at = now()->getTimestamp() - 7200;
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => now()->getTimestamp() - 600, 'available_at' => $at, 'created_at' => $at]);

        $this->assertSame('empty: nothing is waiting', $this->answer()['queue']['verdict'], 'a long job that a worker holds is not a queue that is behind');

        DB::table('jobs')->update(['reserved_at' => now()->getTimestamp() - 7200]);

        $this->assertSame(120, $this->answer()['queue']['oldest_ready_job_minutes'], 'a hold of two hours is a worker that has gone');
    }

    public function test_a_job_that_is_not_due_yet_is_not_waiting(): void
    {
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp() + 3600, 'created_at' => now()->getTimestamp()]);

        $this->assertSame('empty: nothing is waiting', $this->answer()['queue']['verdict']);
    }

    public function test_a_queue_that_is_not_the_database_is_not_measured(): void
    {
        config(['queue.default' => 'sync']);

        $this->assertSame(['driver' => 'sync', 'measurable' => false], $this->answer()['queue']);
    }

    public function test_what_the_ai_may_do_is_the_switches_and_how_the_last_day_went(): void
    {
        OAuthSwitch::set('admins');
        CapabilitySwitch::set(Capability::Records, 'admins');
        DB::table('mcp_calls')->insert([
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_find', 'outcome' => 'ok', 'created_at' => now()->subHours(2)],
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_find', 'outcome' => 'ok', 'created_at' => now()->subHours(3)],
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_today', 'outcome' => 'denied', 'created_at' => now()->subHours(4)],
            ['user_id' => $this->id['admin'], 'role' => 'admin', 'tool' => 'fh_find', 'outcome' => 'ok', 'created_at' => now()->subDays(3)],
        ]);

        $ai = $this->answer()['ai_access'];

        $this->assertSame('admins', $ai['sign_in']);
        $this->assertSame('off', $ai['chatgpt_sign_in']);
        $this->assertSame('off', $ai['prepared_listings']);
        $this->assertSame(['More answers' => 'admins', 'Leads and inquiries' => 'admins', 'Changes' => 'off', 'Replies sent from the chat' => 'off'], $ai['what_the_ai_can_do']);
        $this->assertSame(['denied' => 1, 'ok' => 2], $ai['calls_last_24h']);
        $this->assertSame([], $ai['connections']);
    }

    public function test_a_part_that_cannot_be_read_says_so_and_the_others_still_answer(): void
    {
        Schema::drop('jobs');
        Schema::drop('failed_jobs');

        $answer = $this->answer();

        $this->assertSame(['unavailable' => true], $answer['queue']);
        $this->assertArrayHasKey('enabled', $answer['assistant']);
        $this->assertArrayHasKey('website', $answer['maintenance']);
    }

    public function test_it_changes_nothing(): void
    {
        $settings = DB::table('settings')->count();
        $audits = DB::table('audits')->count();
        $this->job(120);

        $this->answer();

        $this->assertSame($settings + 1, DB::table('settings')->count(), 'only the switch the test turned on');
        $this->assertSame($audits, DB::table('audits')->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }
}
