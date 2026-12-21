<?php

namespace Tests\Feature;

use App\Mail\MessageNotificationMailer;
use App\Models\Conversation;
use App\Models\Setting;
use App\Models\User;
use App\Services\Chat\MessagePoster;
use App\Services\Inquiry\DesignatedAgent;
use App\Services\Inquiry\InquiryAutoApprovalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    // ── An inactive agent's inquiry goes to the Designated Agent, and its buyer sees Filipinohomes ────────────

    /** Ana has never logged in (inactive); Otto, active, is the Designated Agent for every city. */
    private function ottoIsTheDesignatedAgent(): void
    {
        DB::table('users')->where('id', $this->id['otherU'])->update(['last_online_at' => now()->subHour()]);
        Setting::set(DesignatedAgent::SETTINGS_KEY, json_encode([...DesignatedAgent::DEFAULTS, 'other_cities_user_id' => $this->id['otherU'], 'exclude_team_members' => false]));
    }

    public function test_a_clients_inquiry_for_an_inactive_agent_goes_to_the_designated_agent_and_the_client_sees_filipinohomes(): void
    {
        $this->ottoIsTheDesignatedAgent();

        $sent = $this->inquire()->assertCreated();

        // Otto has it: the conversation, the chat (Ana is out of it) and the email.
        $conversation = $this->conversation();
        $this->assertSame($this->id['otherU'], (int) $conversation->agent_user_id);
        $members = DB::table('conversation_users')->where('conversation_id', $conversation->id)->pluck('user_id')->all();
        $this->assertContains($this->id['otherU'], $members);
        $this->assertNotContains($this->id['agentU'], $members);
        Mail::assertSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('otto@agent.test'));
        Mail::assertNotSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('ana@agent.test'));

        // His "Referred by Boss Ton" lists it; his own inquiries don't.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['otherU']));
        $this->getJson('/api/chats?scope=referred')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.active_conversation.agent_user.name', User::query()->findOrFail($this->id['otherU'])->name)
            ->assertJsonPath('data.0.active_conversation.contact_filipinohomes', false);
        $this->getJson('/api/chats?scope=mine')->assertOk()->assertJsonCount(0, 'data');

        // The client is answered by Filipinohomes: no agent's name anywhere in what they are sent.
        $sent->assertJsonPath('data.active_conversation.contact_filipinohomes', true)
            ->assertJsonPath('data.active_conversation.agent_user.name', 'Filipinohomes')
            ->assertJsonPath('data.active_conversation.agent_user.mobile_no', '(+63) 977-815-0888');
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['client']));
        $this->app->forgetScopedInstances();
        $list = $this->getJson('/api/chats')->assertOk()->assertJsonPath('data.0.active_conversation.agent_user.name', 'Filipinohomes');
        $this->assertStringNotContainsString('Otto', $list->getContent());
        $this->assertStringNotContainsString('Ana', $list->getContent());
    }

    public function test_while_it_waits_for_approval_the_client_already_sees_filipinohomes(): void
    {
        $this->ottoIsTheDesignatedAgent();
        $this->approver(['enabled' => false]);

        // Not approved, so not forwarded yet: still Ana's in the database, Filipinohomes to the client.
        $sent = $this->inquire()->assertCreated();
        $this->assertSame('pending', $this->conversation()->status);
        $this->assertSame($this->id['agentU'], (int) $this->conversation()->agent_user_id);
        $sent->assertJsonPath('data.active_conversation.contact_filipinohomes', true)
            ->assertJsonPath('data.active_conversation.agent_user.name', 'Filipinohomes');
        $this->assertStringNotContainsString('Ana', $sent->getContent());

        // The admin reviewing it reads the real agent.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['admin']));
        $this->app->forgetScopedInstances();
        $this->getJson('/api/chats')->assertOk()
            ->assertJsonPath('data.0.active_conversation.contact_filipinohomes', false)
            ->assertJsonPath('data.0.active_conversation.agent_user.name', 'Ana Agent');

        // A listing whose agent is active is left as it is.
        DB::table('users')->where('id', $this->id['agentU'])->update(['last_online_at' => now()]);
        $this->app->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['client']));
        $this->getJson('/api/chats')->assertOk()->assertJsonPath('data.0.active_conversation.agent_user.name', 'Ana Agent');
    }

    public function test_an_admins_own_inquiry_for_an_inactive_agent_goes_to_the_designated_agent_too(): void
    {
        $this->ottoIsTheDesignatedAgent();

        // An admin's inquiry is approved as it is sent, without the accept: the rule runs there as well.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['admin']));
        $sent = $this->postJson('/api/chats', [
            'type' => 'listing', 'type_id' => $this->id['listing'], 'target_user_id' => $this->id['agentU'], 'message' => 'Is it available?',
        ])->assertCreated();

        $conversation = $this->conversation();
        $this->assertSame('accepted', $conversation->status);
        $this->assertSame($this->id['otherU'], (int) $conversation->agent_user_id);
        $members = DB::table('conversation_users')->where('conversation_id', $conversation->id)->pluck('user_id')->all();
        $this->assertContains($this->id['otherU'], $members);
        $this->assertNotContains($this->id['agentU'], $members);
        Mail::assertSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('otto@agent.test'));
        Mail::assertNotSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('ana@agent.test'));
        $sent->assertJsonPath('data.active_conversation.agent_user.name', 'Filipinohomes');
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

    public function test_the_agent_is_texted_as_well_once_sms_is_switched_on_and_the_text_holds_nothing_of_the_client(): void
    {
        (require database_path('migrations/2026_12_14_000001_create_inquiry_sms_table.php'))->up();
        DB::table('agents')->where('id', $this->id['agent'])->update(['mobile_no' => '0918 555 0000']);
        Http::fake(['api.semaphore.co/*' => Http::response([['message_id' => 1, 'recipient' => '639185550000', 'status' => 'Pending', 'network' => 'Smart']])]);

        // As it ships (INQUIRY_SMS_SEND_MODE=off): approved and emailed as before, and no text.
        $this->inquire()->assertCreated();
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('inquiry_sms')->count());

        // Switched on: the next inquiry is one text to the agent's phone, sent after the response.
        config(['sms.semaphore.key' => 'test-key', 'sms.inquiry.send_mode' => 'live']);
        $second = $this->makeListing($this->id['agent'], ['name' => 'House in Talamban']);
        $this->id['listing'] = $second;
        $this->inquire()->assertCreated();

        Http::assertSentCount(1);
        Http::assertSent(fn (GatewayRequest $request) => $request['number'] === '639185550000');
        $text = DB::table('inquiry_sms')->sole();
        $this->assertSame(['sent', $this->id['agentU'], $second, (int) $this->conversation()->id], [$text->status, (int) $text->agent_user_id, (int) $text->listing_id, (int) $text->conversation_id]);
        $this->assertSame(implode("\n", [
            'New inquiry on your Listing in Filipinohomes',
            '(House in Talamban)',
            '',
            'Property code: '.DB::table('listings')->where('id', $second)->value('code'),
            'Inquiry number: '.$this->conversation()->chat_id,
            '',
            'Please reply within 24 hours on your dashboard.',
        ]), $text->body);
        foreach (['Carlos', 'carlos@client.test', '09171234567', '0917 123 4567', 'Is the unit still available', 'http', 'filipinohomes.com'] as $never) {
            $this->assertStringNotContainsString($never, $text->body, 'nothing of the client, and no web address, in the agent\'s text');
        }
    }

    public function test_a_direct_inquiry_texts_the_agent_too_saying_where_it_came_from(): void
    {
        (require database_path('migrations/2026_12_14_000001_create_inquiry_sms_table.php'))->up();
        DB::table('agents')->where('id', $this->id['agent'])->update(['mobile_no' => '0918 555 0000']);
        Http::fake(['api.semaphore.co/*' => Http::response([['message_id' => 1, 'recipient' => '639185550000', 'status' => 'Pending', 'network' => 'Smart']])]);
        config(['sms.semaphore.key' => 'test-key', 'sms.inquiry.send_mode' => 'live']);

        // "Message Me" on a page made in the Website Builder: nobody reviews it, so the agent is texted as it is sent.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id['client']));
        $this->postJson('/api/chats', [
            'type' => 'agent', 'type_id' => $this->id['agentU'], 'target_user_id' => $this->id['agentU'],
            'message' => 'Hello, do you have a condo near IT Park? Call me on 0917 123 4567.', 'source' => 'agent_page',
        ])->assertCreated();

        Http::assertSentCount(1);
        $text = DB::table('inquiry_sms')->sole();
        $chat = DB::table('chats')->orderByDesc('id')->first();
        $this->assertSame(['agent', 'sent', $this->id['agentU'], null], [$chat->type, $text->status, (int) $text->agent_user_id, $text->listing_id]);
        $this->assertSame("New direct inquiry from your Website Builder page in Filipinohomes\n\nInquiry number: {$chat->id}\n\nPlease reply within 24 hours on your dashboard.", $text->body);
        foreach (['Carlos', 'carlos@client.test', '0917 123 4567', 'condo near IT Park', 'http'] as $never) {
            $this->assertStringNotContainsString($never, $text->body, 'nothing of the client, and no web address, in the agent\'s text');
        }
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

    // ── Inquiring again on a listing whose old inquiry was removed ──────────

    /** The live table holds one chat for a client and a listing, removed or not: a second row is refused by the database. */
    private function oneChatPerClientAndListing(): void
    {
        Schema::table('chats', fn (Blueprint $table) => $table->unique(['type', 'type_id', 'user_id']));
    }

    public function test_a_client_can_inquire_again_after_the_old_inquiry_was_cleared_out(): void
    {
        $this->oneChatPerClientAndListing();
        $this->inquire(message: 'First time')->assertCreated();
        $chatId = (int) DB::table('chats')->value('id');
        // What inquiries:prune-unanswered leaves behind: the chat and its conversation, both marked deleted.
        DB::table('conversations')->update(['deleted_at' => now()]);
        DB::table('chats')->update(['deleted_at' => now()]);
        Mail::fake();

        $this->inquire(message: 'Is it still for sale?')->assertOk()->assertJsonPath('data.id', $chatId);

        // The same chat, back, with a new inquiry in it that went through approval like any other.
        $this->assertSame(1, DB::table('chats')->count());
        $this->assertNull(DB::table('chats')->value('deleted_at'));
        $this->assertSame(1, DB::table('conversations')->whereNull('deleted_at')->count());
        $latest = $this->conversation();
        $this->assertNull($latest->deleted_at);
        $this->assertSame('accepted', $latest->status);
        $this->assertSame('Is it still for sale?', DB::table('messages')->where('conversation_id', $latest->id)->value('body'));
        Mail::assertSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('ana@agent.test'));
    }

    public function test_a_chat_someone_deleted_by_hand_comes_back_as_it_was_when_the_client_inquires_again(): void
    {
        $this->oneChatPerClientAndListing();
        $this->inquire(message: 'First time')->assertCreated();
        DB::table('chats')->update(['deleted_at' => now()]); // the chat alone: its conversation was never touched

        $this->inquire(message: 'Hello again')->assertOk();

        $this->assertNull(DB::table('chats')->value('deleted_at'));
        $this->assertSame(1, DB::table('conversations')->count()); // the thread it had, not a second one
    }

    // ── A deleted inquiry in the inbox: the admin's "Deleted" tab ────────────

    private function actAs(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    /** Sent, approved, then cleared out the way inquiries:prune-unanswered leaves it: the chat and its conversation. */
    private function clearedOutInquiry(): array
    {
        $this->inquire(message: 'Is it still for sale?')->assertCreated();
        $chatId = (int) DB::table('chats')->value('id');
        $conversationId = (int) $this->conversation()->id;
        DB::table('conversations')->update(['deleted_at' => now()]);
        DB::table('chats')->update(['deleted_at' => now()]);

        return [$chatId, $conversationId];
    }

    public function test_the_deleted_tab_lists_a_cleared_out_inquiry_with_its_conversation_and_says_it_is_deleted(): void
    {
        [$chatId, $conversationId] = $this->clearedOutInquiry();
        $this->actAs($this->id['admin']);

        $this->getJson('/api/chats?type=listing')->assertOk()->assertJsonCount(0, 'data'); // gone from the inbox itself

        $this->getJson('/api/chats?type=listing&scope=deleted')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $chatId)
            ->assertJsonPath('data.0.user.name', 'Carlos Client')
            ->assertJsonPath('data.0.listing.name', 'Condo in Cebu IT Park')
            ->assertJsonPath('data.0.active_conversation.id', $conversationId)
            ->assertJsonPath('data.0.active_conversation.status', 'accepted')
            ->assertJsonPath('data.0.active_conversation.latest_message.body', 'Is it still for sale?')
            ->assertJsonPath('data.0.active_conversation.unread_count', 0)
            ->assertJsonPath('meta.total', 1);
        $this->assertNotNull($this->getJson('/api/chats?type=listing&scope=deleted')->json('data.0.deleted_at'));

        // Found by its number; and it is an inquiry, so the Messages tab has none.
        $this->getJson('/api/chats?type=listing&scope=deleted&q=%23'.$chatId)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/chats?type=listing&scope=deleted&q=nobody')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/chats?type=agent&scope=deleted')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_only_an_admin_gets_the_deleted_tab_and_only_an_admin_reads_a_deleted_thread(): void
    {
        [, $conversationId] = $this->clearedOutInquiry();
        (require database_path('migrations/2026_03_22_110002_create_message_reactions_table.php'))->up(); // a thread is read with its reactions

        $this->actAs($this->id['admin']);
        $this->getJson('/api/messages?conversation_id='.$conversationId)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'Is it still for sale?');

        foreach ([$this->id['client'], $this->id['agentU']] as $userId) {
            $this->actAs($userId);
            $this->getJson('/api/chats?type=listing&scope=deleted')->assertForbidden();
            $this->getJson('/api/messages?conversation_id='.$conversationId)->assertNotFound();
        }
    }

    public function test_nobody_can_write_in_a_deleted_inquiry_until_it_is_restored(): void
    {
        $this->inquire()->assertCreated();
        $conversationId = (int) $this->conversation()->id;
        DB::table('chats')->update(['deleted_at' => now()]); // by hand: the conversation itself is still there

        foreach ([$this->id['admin'], $this->id['client']] as $userId) {
            $this->actAs($userId);
            $this->postJson('/api/messages', ['conversation_id' => $conversationId, 'body' => 'Hello?'])
                ->assertForbidden()
                ->assertJsonPath('message', 'This inquiry was deleted. Restore it to reply.');
        }
        $this->assertSame(1, DB::table('messages')->count());

        // Restored: nothing stands in the way of a message anymore.
        DB::table('chats')->update(['deleted_at' => null]);
        $this->assertNull(app(MessagePoster::class)->refusal(Conversation::query()->findOrFail($conversationId), $this->id['client']));
    }

    // ── Mark as read, many at once (the inbox's Select mode) ────────────────

    /** Two inquiries from two clients, both waiting for an admin: unread for every admin there is. */
    private function twoUnreadInquiries(): array
    {
        $this->approver(['enabled' => false]);
        $this->inquire(message: 'First')->assertCreated();
        $first = (int) DB::table('chats')->max('id');

        $second = $this->makeUser(self::CLIENT, ['name' => 'Dora Client', 'email' => 'dora@client.test', 'mobile_no' => '09170000001']);
        $this->actAs($second);
        $this->postJson('/api/chats', ['type' => 'listing', 'type_id' => $this->id['listing'], 'target_user_id' => $this->id['agentU'], 'message' => 'Second'])->assertCreated();

        return [$first, (int) DB::table('chats')->max('id')];
    }

    private function unreadInquiries(int $userId): int
    {
        $this->actAs($userId);

        return (int) $this->getJson('/api/chats?unread_only=1')->assertOk()->json('inquiries');
    }

    public function test_an_admin_marks_the_chosen_inquiries_as_read_for_themselves_only(): void
    {
        $otherAdmin = $this->makeUser(self::ADMIN, ['name' => 'Second Boss', 'email' => 'second@admin.test']);
        [$first] = $this->twoUnreadInquiries();
        $this->assertSame(2, $this->unreadInquiries($this->id['admin']));

        $this->actAs($this->id['admin']);
        $this->postJson('/api/chats/mark-read', ['type' => 'listing', 'chat_ids' => [$first]])
            ->assertOk()->assertJson(['marked' => 1]);

        $this->assertSame(1, $this->unreadInquiries($this->id['admin']));
        $this->assertSame(2, $this->unreadInquiries($otherAdmin)); // somebody else's count is theirs
        $this->assertNull(DB::table('conversation_users')->where('user_id', $otherAdmin)->value('last_read_at'));

        // Asked again, there is nothing left to mark in it.
        $this->actAs($this->id['admin']);
        $this->postJson('/api/chats/mark-read', ['type' => 'listing', 'chat_ids' => [$first]])->assertOk()->assertJson(['marked' => 0]);
        $this->assertSame(1, $this->unreadInquiries($this->id['admin'])); // the other inquiry is still unread
    }

    public function test_mark_all_clears_every_unread_inquiry_the_admin_watches_and_leaves_a_deleted_one_alone(): void
    {
        [, $second] = $this->twoUnreadInquiries();
        DB::table('conversations')->where('chat_id', $second)->update(['deleted_at' => now()]);
        DB::table('chats')->where('id', $second)->update(['deleted_at' => now()]);

        $this->actAs($this->id['admin']);
        $this->postJson('/api/chats/mark-read', ['type' => 'listing', 'all' => true])->assertOk()->assertJson(['marked' => 1]);

        $this->assertSame(0, $this->unreadInquiries($this->id['admin']));
        // The deleted one was not touched: restored, it is as unread as it was.
        $secondConversation = (int) DB::table('conversations')->where('chat_id', $second)->value('id');
        $this->assertNull(DB::table('conversation_users')->where('user_id', $this->id['admin'])->where('conversation_id', $secondConversation)->value('last_read_at'));
        $this->assertNotNull(DB::table('conversation_users')->where('user_id', $this->id['admin'])->where('conversation_id', '!=', $secondConversation)->value('last_read_at'));
    }

    public function test_an_agent_can_mark_their_own_inquiry_read_too_and_only_their_own_count_changes(): void
    {
        $this->inquire(message: 'Is it still available?')->assertCreated(); // approved at once: it is with the agent
        $chat = (int) DB::table('chats')->value('id');
        $this->assertSame(1, $this->unreadInquiries($this->id['agentU']));
        $clientReadAt = DB::table('conversation_users')->where('user_id', $this->id['client'])->value('last_read_at');

        $this->actAs($this->id['agentU']);
        $this->postJson('/api/chats/mark-read', ['type' => 'listing', 'chat_ids' => [$chat]])->assertOk()->assertJson(['marked' => 1]);

        $this->assertSame(0, $this->unreadInquiries($this->id['agentU']));
        // Nothing of the client's own row moved.
        $this->assertSame($clientReadAt, DB::table('conversation_users')->where('user_id', $this->id['client'])->value('last_read_at'));
    }

    public function test_mark_as_read_needs_a_kind_and_either_chats_or_all(): void
    {
        $this->actAs($this->id['admin']);

        $this->postJson('/api/chats/mark-read', ['type' => 'listing'])->assertUnprocessable();
        $this->postJson('/api/chats/mark-read', ['chat_ids' => [1]])->assertUnprocessable();
        $this->postJson('/api/chats/mark-read', ['type' => 'project', 'all' => true])->assertUnprocessable();
        $this->postJson('/api/chats/mark-read', ['type' => 'listing', 'chat_ids' => []])->assertUnprocessable();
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
