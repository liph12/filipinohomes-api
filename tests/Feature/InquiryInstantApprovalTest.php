<?php

namespace Tests\Feature;

use App\Mail\MessageNotificationMailer;
use App\Models\User;
use App\Services\Inquiry\InquiryAutoApprovalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * With the Inquiries Approver on, an inquiry is approved the moment the client sends it: the agent has it and the email at
 * once, and no admin is asked. Off, outside its days and hours, with a grace period, or when the inquiry is not addressed to
 * the listing's own agent, it waits for a person (or the 5-minute pass), as before. "Now" is a Monday, 10:00 in Manila.
 */
class InquiryInstantApprovalTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-09 10:00', 'Asia/Manila'));
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();

        Schema::create('conversation_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id');
            $table->timestamp('last_read_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'conversation_id']);
        });
        Schema::create('blocked_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('blocked_user_id');
            $table->unsignedBigInteger('agent_user_id')->nullable();
            $table->string('scope')->default('per_agent');
            $table->timestamps();
        });
        Schema::table('agents', function (Blueprint $table) {
            $table->string('mobile_no')->nullable();
            $table->string('whats_app_no')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('mobile_no')->nullable();
            $table->boolean('admin_emails_muted')->default(false);
            $table->string('inquiry_notify_channel')->nullable();
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('reply_to_id')->nullable();
        });
        Schema::create('user_info', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('country', 64)->nullable();
            $table->string('state', 96)->nullable();
            $table->string('city', 96)->nullable();
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
        });
        Schema::table('chats', function (Blueprint $table) {
            $table->string('origin_country')->nullable();
            $table->string('origin_region')->nullable();
            $table->string('origin_city')->nullable();
        });
        Schema::table('property_attributes', fn (Blueprint $table) => $table->softDeletes());
        (require database_path('migrations/2026_06_02_071427_create_device_tokens_table.php'))->up(); // who gets a push
        foreach (['user_role', 'category', 'client', 'device_platform', 'subject_label', 'description', 'ip_address', 'user_agent', 'url', 'tags'] as $column) {
            Schema::table('audits', fn (Blueprint $table) => $table->text($column)->nullable());
        }
        (require database_path('migrations/2026_12_12_000002_add_inquiry_reassignments.php'))->up();

        [$this->id['agent'], $this->id['agentU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Ana', 'last_name' => 'Agent'], ['name' => 'Ana Agent', 'email' => 'ana@agent.test']);
        [, $this->id['otherU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Otto', 'last_name' => 'Other'], ['email' => 'otto@agent.test']);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@admin.test']);
        $this->id['client'] = $this->makeUser(self::CLIENT, ['name' => 'Carlos Client', 'email' => 'carlos@client.test', 'mobile_no' => '09171234567']);
        $this->id['listing'] = $this->makeListing($this->id['agent'], ['name' => 'Condo in Cebu IT Park']);

        $this->approver(['enabled' => true, 'days' => 'all']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $over */
    private function approver(array $over): void
    {
        app(InquiryAutoApprovalService::class)->saveSettings($over + app(InquiryAutoApprovalService::class)->settings());
    }

    private function inquire(?int $target = null, string $message = 'Is the unit still available? Call me on 0917 123 4567.'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['client']));

        return $this->postJson('/api/chats', [
            'type' => 'listing', 'type_id' => $this->id['listing'], 'target_user_id' => $target ?? $this->id['agentU'], 'message' => $message,
        ]);
    }

    private function conversation(): object
    {
        return DB::table('conversations')->orderByDesc('id')->first();
    }

    // ── Approved the moment it is sent ──────────────────────────────────────

    public function test_an_inquiry_is_approved_when_it_is_sent_and_no_admin_is_asked(): void
    {
        $this->inquire()->assertCreated();

        $conversation = $this->conversation();
        $this->assertSame('accepted', $conversation->status);
        $this->assertNotNull($conversation->reviewed_at);
        $this->assertNull($conversation->reviewed_by); // the approver, not a person
        $this->assertSame($this->id['agentU'], (int) $conversation->agent_user_id);

        // The agent can read it at once; the admin has nothing unread to review.
        $pivot = DB::table('conversation_users')->where('conversation_id', $conversation->id)->get()->keyBy('user_id');
        $this->assertTrue($pivot->has($this->id['agentU']));
        $this->assertNull($pivot[$this->id['agentU']]->last_read_at);
        $this->assertNotNull($pivot[$this->id['admin']]->last_read_at);

        // One email, the agent's, and nothing asking the admins to review it.
        Mail::assertSent(MessageNotificationMailer::class, 1);
        Mail::assertSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('ana@agent.test'));
        Mail::assertNotSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('boss@admin.test'));

    }

    public function test_the_agents_email_names_the_listing_and_nothing_of_the_client(): void
    {
        $this->inquire()->assertCreated();

        Mail::assertSent(MessageNotificationMailer::class, function (MessageNotificationMailer $mail): bool {
            $html = $mail->render();

            $this->assertStringContainsString('Condo in Cebu IT Park', $html);
            $this->assertStringContainsString('You have received an inquiry from a client on the listing you posted.', $html);
            $this->assertStringContainsString('View inquiry', $html);
            $this->assertStringContainsString('/inbox/condo-in-cebu-it-park-', $html);
            $this->assertStringContainsString('target="_blank"', $html);
            $this->assertStringContainsString('Please reply within 24 hours.', $html);

            foreach (['Carlos', 'carlos@client.test', '09171234567', '0917 123 4567', 'Is the unit still available'] as $client) {
                $this->assertStringNotContainsString($client, $html, 'nothing the client wrote or is shows in the agent\'s email');
            }
            $this->assertStringNotContainsString('View Listing', $html);

            return $mail->subject === '[Filipino Homes] New inquiry on your listing — Condo in Cebu IT Park';
        });
    }

    public function test_it_waits_for_a_person_when_the_approver_is_off_closed_or_has_a_grace_period(): void
    {
        foreach ([
            'off' => ['enabled' => false],
            'a weekend-only approver on a Monday' => ['days' => 'weekends'],
            'hours that are over' => ['restrict_hours' => true, 'start_time' => '00:00', 'end_time' => '08:00'],
            'a grace period' => ['delay_minutes' => 15],
        ] as $why => $over) {
            DB::table('conversations')->delete();
            DB::table('chats')->delete();
            Mail::fake();
            $this->approver($over + ['enabled' => true, 'days' => 'all', 'restrict_hours' => false, 'delay_minutes' => 0]);

            $this->inquire()->assertCreated();

            $this->assertSame('pending', $this->conversation()->status, "pending when {$why}");
            // Admins are asked, as before: the submission email goes to them, none to the agent.
            Mail::assertSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('boss@admin.test'));
            Mail::assertNotSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('ana@agent.test'));
            $this->assertNull(DB::table('conversation_users')->where('user_id', $this->id['admin'])->value('last_read_at'), "unread for the admin when {$why}");
        }
    }

    public function test_an_inquiry_not_addressed_to_the_listings_own_agent_is_left_for_a_person(): void
    {
        $this->inquire($this->id['otherU'])->assertCreated();

        $this->assertSame('pending', $this->conversation()->status);
        Mail::assertNotSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('otto@agent.test'));
    }

    public function test_a_second_inquiry_after_a_rejection_is_approved_the_same_way(): void
    {
        $this->approver(['enabled' => false]);
        $this->inquire()->assertCreated();
        DB::table('conversations')->update(['status' => 'rejected']);
        Mail::fake();

        $this->approver(['enabled' => true, 'days' => 'all']);
        $this->inquire(message: 'Hello again')->assertOk();

        $latest = $this->conversation();
        $this->assertSame('accepted', $latest->status);
        $this->assertSame(2, DB::table('conversations')->count());
        Mail::assertSent(MessageNotificationMailer::class, 1);
        Mail::assertSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('ana@agent.test'));
    }

    // ── The 5-minute pass ───────────────────────────────────────────────────

    private function pending(string $createdUtc): int
    {
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $this->id['listing'], 'user_id' => $this->id['client'], 'created_at' => $createdUtc, 'updated_at' => $createdUtc]);

        return DB::table('conversations')->insertGetId(['chat_id' => $chat, 'status' => 'pending', 'agent_user_id' => $this->id['agentU'], 'created_at' => $createdUtc, 'updated_at' => $createdUtc]);
    }

    public function test_the_grace_period_and_the_age_limit_count_in_the_clock_created_at_is_kept_in(): void
    {
        $approval = app(InquiryAutoApprovalService::class);
        $this->approver(['delay_minutes' => 30, 'max_age_hours' => 5]);
        $settings = $approval->settings();

        $ten = $this->pending(now()->subMinutes(10)->toDateTimeString());
        $this->assertSame([], $approval->eligible($settings)->pluck('id')->all(), 'ten minutes old: still inside the grace period');

        $thirtyOne = $this->pending(now()->subMinutes(31)->toDateTimeString());
        $this->assertSame([$thirtyOne], $approval->eligible($settings)->pluck('id')->all());

        $fourHours = $this->pending(now()->subHours(4)->toDateTimeString());
        $sixHours = $this->pending(now()->subHours(6)->toDateTimeString());
        $this->assertEqualsCanonicalizing([$thirtyOne, $fourHours], $approval->eligible($settings)->pluck('id')->all(), 'six hours is past the 5-hour limit, four is not');
        $this->assertSame(2, $approval->eligibleCount($settings));
        $this->assertNotContains($ten, [$sixHours]);
    }

    public function test_the_pass_approves_what_is_due_and_leaves_what_a_moderator_already_decided(): void
    {
        $due = $this->pending(now()->subMinutes(20)->toDateTimeString());
        $taken = $this->pending(now()->subMinutes(20)->toDateTimeString());
        DB::table('conversations')->where('id', $taken)->update(['status' => 'rejected']);
        $this->approver(['delay_minutes' => 5]);

        Artisan::call('inquiries:auto-approve');

        $this->assertSame('accepted', DB::table('conversations')->find($due)->status);
        $this->assertSame('rejected', DB::table('conversations')->find($taken)->status);
        Mail::assertSent(MessageNotificationMailer::class, 1);
    }
}
