<?php

namespace Tests\Feature;

use App\Mail\InquiryReassignedMailer;
use App\Mail\MessageNotificationMailer;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Stale inquiries and handing one to another agent. "Now" is fixed. Fixture: a Cebu secretary (Bea) who also covers Bohol,
 * agents in Cebu (active, idle for 20 days, resigned), Davao and Bohol, and one client per inquiry.
 */
class StaleInquiryTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const NOW = '2026-11-10 06:00:00';

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();
        (require database_path('migrations/2026_12_12_000001_create_secretary_regions_table.php'))->up();
        (require database_path('migrations/2026_12_12_000002_add_inquiry_reassignments.php'))->up();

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
        Schema::table('agents', function (Blueprint $table) {
            $table->string('mobile_no')->nullable();
            $table->string('whats_app_no')->nullable();
            $table->unsignedInteger('median_first_response_seconds')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('mobile_no')->nullable();
        });
        Schema::table('property_attributes', fn (Blueprint $table) => $table->softDeletes());
        (require database_path('migrations/2026_06_02_071427_create_device_tokens_table.php'))->up(); // who gets a push
        foreach (['user_role', 'category', 'client', 'device_platform', 'subject_label', 'description', 'ip_address', 'user_agent', 'url'] as $column) {
            Schema::table('audits', fn (Blueprint $table) => $table->text($column)->nullable());
        }

        $recent = now()->subHours(3)->toDateTimeString();
        $idle = now()->subDays(20)->toDateTimeString();

        [$this->id['active'], $this->id['activeU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Ana', 'last_name' => 'Active'], ['last_online_at' => $recent]);
        [$this->id['idle'], $this->id['idleU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Ivan', 'last_name' => 'Idle'], ['last_online_at' => $idle, 'email' => 'ivan@example.com']);
        [$this->id['gone'], $this->id['goneU']] = $this->makeAgent(['region' => 'cebu', 'status' => 'resigned', 'first_name' => 'Rae', 'last_name' => 'Resigned'], ['last_online_at' => $recent]);
        [$this->id['davao'], $this->id['davaoU']] = $this->makeAgent(['region' => 'davao', 'first_name' => 'Dan', 'last_name' => 'Davao'], ['last_online_at' => $idle]);
        [$this->id['davao2'], $this->id['davao2U']] = $this->makeAgent(['region' => 'davao', 'first_name' => 'Dina', 'last_name' => 'Davao'], ['last_online_at' => $recent]);
        [$this->id['bohol'], $this->id['boholU']] = $this->makeAgent(['region' => 'bohol', 'first_name' => 'Bo', 'last_name' => 'Hol'], ['last_online_at' => $recent]);
        [$this->id['target'], $this->id['targetU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Tess', 'last_name' => 'Target'], ['last_online_at' => $recent, 'email' => 'tess@example.com']);

        [, $this->id['sec']] = $this->makeAgent(['region' => 'cebu'], ['name' => 'Bea', 'email' => 'bea@example.com'], self::SECRETARY);
        DB::table('secretary_regions')->insert(['user_id' => $this->id['sec'], 'region' => 'bohol', 'created_at' => now(), 'updated_at' => now()]);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);

        $owner = $this->id['target'];
        $this->id['listing'] = $this->makeListing($owner, ['name' => 'Condo in Cebu']);

        // Each: [key, agent user, minutes since approved, messages (from client, agent, assistant), status]
        $this->inquiry('i1', 'idleU', 120);                                   // agent idle 20 days, approved 2 h ago
        $this->inquiry('i2', 'activeU', 30 * 60);                             // active agent, 30 h with no reply
        $this->inquiry('i3', 'activeU', 120);                                 // fine: 2 h, active agent
        $this->inquiry('i4', 'activeU', 30 * 60, ['agent']);                  // answered
        $this->inquiry('i5', 'davaoU', 120);                                  // Davao agent, idle
        $this->inquiry('i6', 'activeU', 30 * 60, ['assistant']);              // only the assistant answered: still waiting
        $this->inquiry('i7', 'goneU', 120);                                   // resigned agent
        $this->inquiry('i8', 'activeU', 30 * 60, [], 'pending');              // not approved yet
        $this->inquiry('i9', 'boholU', 30 * 60);                              // Bohol: covered through the added region
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** One approved listing inquiry; messages = who answered ('agent' | 'assistant'). */
    private function inquiry(string $key, string $agentUser, int $approvedMinutesAgo, array $answers = [], string $status = 'accepted'): void
    {
        $client = $this->makeUser(self::CLIENT, ['name' => "Client {$key}", 'email' => "{$key}@client.test", 'mobile_no' => '09170000000']);
        $approved = now()->subMinutes($approvedMinutesAgo)->toDateTimeString();
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $this->id['listing'], 'user_id' => $client, 'created_at' => $approved, 'updated_at' => $approved]);
        $conversation = DB::table('conversations')->insertGetId([
            'chat_id' => $chat, 'status' => $status, 'agent_user_id' => $this->id[$agentUser],
            'reviewed_at' => $status === 'accepted' ? $approved : null, 'created_at' => $approved, 'updated_at' => $approved,
        ]);
        DB::table('messages')->insert(['conversation_id' => $conversation, 'user_id' => $client, 'body' => "Is it available? {$key}", 'created_at' => $approved, 'updated_at' => $approved]);

        foreach ($answers as $who) {
            DB::table('messages')->insert([
                'conversation_id' => $conversation, 'user_id' => $who === 'agent' ? $this->id[$agentUser] : $this->id['admin'],
                'body' => 'Yes', 'automated' => $who === 'assistant', 'created_at' => $approved, 'updated_at' => $approved,
            ]);
        }

        if ($status === 'accepted') {
            DB::table('conversation_users')->insert(['user_id' => $this->id[$agentUser], 'conversation_id' => $conversation, 'created_at' => $approved, 'updated_at' => $approved]);
        }

        $this->id[$key] = $conversation;
        $this->id[$key.'Client'] = $client;
        $this->id[$key.'Chat'] = $chat;
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    private function list(array $query = []): TestResponse
    {
        return $this->getJson('/api/inquiries/stale?'.http_build_query($query));
    }

    /** @return list<int> the conversation ids on a list, in order */
    private function ids(TestResponse $response): array
    {
        return array_column($response->json('data'), 'conversation_id');
    }

    private function reassign(string $key, string $from, string $to): TestResponse
    {
        return $this->postJson("/api/inquiries/stale/{$this->id[$key]}/reassign", [
            'from_agent_user_id' => $this->id[$from], 'agent_user_id' => $this->id[$to],
        ]);
    }

    // ── The list ────────────────────────────────────────────────────────────

    public function test_a_secretary_sees_the_stale_inquiries_of_her_regions_with_the_reasons(): void
    {
        $this->as('sec');
        $response = $this->list()->assertOk();

        // Waiting longest first. i3 (fresh, active agent), i4 (answered), i8 (pending approval) are not stale; i5 is Davao's.
        $this->assertEqualsCanonicalizing([$this->id['i1'], $this->id['i2'], $this->id['i6'], $this->id['i7'], $this->id['i9']], $this->ids($response));

        $rows = collect($response->json('data'))->keyBy('conversation_id');
        $this->assertSame(['inactive_agent'], $rows[$this->id['i1']]['reasons']);
        $this->assertSame(['no_reply'], $rows[$this->id['i2']]['reasons']);
        $this->assertSame(['no_reply'], $rows[$this->id['i6']]['reasons']); // the assistant's reply does not count
        $this->assertSame(['agent_unavailable'], $rows[$this->id['i7']]['reasons']);
        $this->assertSame('Ivan Idle', $rows[$this->id['i1']]['agent']['name']);
        $this->assertSame('Cebu', $rows[$this->id['i1']]['agent']['region_label']);

        $response->assertJsonPath('thresholds', ['inactive_days' => 14, 'reply_hours' => 24]);
        $this->assertSame(5, $response->json('counts.stale'));
        $this->assertSame(1, $response->json('counts.inactive_agent'));
        $this->assertSame(3, $response->json('counts.no_reply')); // i2, i6, i9
        $this->assertSame(1, $response->json('counts.agent_unavailable'));
        $this->assertSame(6, $response->json('counts.all_unanswered')); // adds the fresh i3
    }

    public function test_an_agent_asking_about_their_own_listing_is_not_a_lead_to_hand_over(): void
    {
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $this->id['listing'], 'user_id' => $this->id['idleU'], 'created_at' => now()->subDays(3)->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]);
        $self = DB::table('conversations')->insertGetId(['chat_id' => $chat, 'status' => 'accepted', 'agent_user_id' => $this->id['idleU'], 'reviewed_at' => now()->subDays(3)->toDateTimeString(), 'created_at' => now()->subDays(3)->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]);

        $this->as('sec');

        $this->assertNotContains($self, $this->ids($this->list()));
    }

    public function test_a_secretary_can_narrow_to_one_of_her_regions_and_not_to_anyone_elses(): void
    {
        $this->as('sec');

        $this->assertSame([$this->id['i9']], $this->ids($this->list(['region' => 'bohol'])));
        $this->assertCount(4, $this->ids($this->list(['region' => 'cebu'])));
        $this->assertSame([], $this->ids($this->list(['region' => 'davao'])));
    }

    public function test_an_admin_sees_every_region(): void
    {
        $this->as('admin');

        $this->assertContains($this->id['i5'], $this->ids($this->list()->assertOk()));
        $this->assertSame([$this->id['i5']], $this->ids($this->list(['region' => 'davao'])));
    }

    public function test_only_an_admin_or_a_secretary_with_a_region_reads_the_list(): void
    {
        $this->as('activeU');
        $this->list()->assertForbidden();

        $this->as('i1Client');
        $this->list()->assertForbidden();

        [, $noRegion] = $this->makeAgent(['region' => null], [], self::SECRETARY);
        $this->id['noRegion'] = $noRegion;
        $this->as('noRegion');
        $this->list()->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->list()->assertUnauthorized();
    }

    public function test_the_reply_clock_waits_for_the_threshold_to_the_minute(): void
    {
        $this->as('sec');
        DB::table('conversations')->where('id', $this->id['i3'])->update(['reviewed_at' => now()->subHours(24)->addMinute()->toDateTimeString()]);
        $this->assertNotContains($this->id['i3'], $this->ids($this->list()));

        DB::table('conversations')->where('id', $this->id['i3'])->update(['reviewed_at' => now()->subHours(24)->toDateTimeString()]);
        $this->assertContains($this->id['i3'], $this->ids($this->list()));
    }

    public function test_an_agent_seen_within_fourteen_days_is_not_inactive_even_with_a_stale_heartbeat(): void
    {
        $this->as('sec');
        // A sign-in on record 13 days ago clears an old heartbeat; 15 days does not.
        DB::table('login_logs')->insert(['user_id' => $this->id['idleU'], 'logged_in_at' => now()->subDays(13)->toDateTimeString(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotContains($this->id['i1'], $this->ids($this->list()));

        DB::table('login_logs')->truncate();
        DB::table('login_logs')->insert(['user_id' => $this->id['idleU'], 'logged_in_at' => now()->subDays(15)->toDateTimeString(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertContains($this->id['i1'], $this->ids($this->list()));
    }

    // ── One inquiry ─────────────────────────────────────────────────────────

    public function test_the_secretary_reads_the_whole_chat_and_the_clients_contact_but_only_in_her_regions(): void
    {
        $this->as('sec');

        $this->getJson("/api/inquiries/stale/{$this->id['i1']}")
            ->assertOk()
            ->assertJsonPath('data.client_contact.email', 'i1@client.test')
            ->assertJsonPath('data.client_contact.mobile', '09170000000')
            ->assertJsonPath('data.messages.0.from', 'client')
            ->assertJsonPath('data.messages.0.body', 'Is it available? i1')
            ->assertJsonPath('data.can_reassign', true);

        $this->getJson("/api/inquiries/stale/{$this->id['i5']}")->assertNotFound();   // Davao
        $this->getJson("/api/inquiries/stale/{$this->id['i4']}")->assertNotFound();   // answered: not in the list
        $this->getJson("/api/inquiries/stale/{$this->id['i8']}")->assertNotFound();   // not approved
    }

    public function test_the_candidates_are_active_recent_agents_in_her_regions_and_never_the_holder_or_the_client(): void
    {
        $this->as('sec');
        $names = collect($this->getJson("/api/inquiries/stale/{$this->id['i1']}/candidates")->assertOk()->json('data'))->pluck('name')->all();

        // Cebu first (the holder's region), then Bohol (hers by assignment). Not Ivan (the holder, idle), Rae (resigned), nor Davao.
        $this->assertSame(['Ana Active', 'Tess Target', 'Bo Hol'], $this->sortedByRegion($names));
        $this->assertNotContains('Dina Davao', $names);
        $this->assertNotContains('Rae Resigned', $names);
        $this->assertNotContains('Ivan Idle', $names);

        $this->assertSame(['Tess Target'], collect($this->getJson("/api/inquiries/stale/{$this->id['i1']}/candidates?q=tess")->json('data'))->pluck('name')->all());
    }

    /** The list puts the holder's region first; the order inside a region is by last seen, so compare as sets per region. */
    private function sortedByRegion(array $names): array
    {
        $cebu = array_values(array_intersect($names, ['Ana Active', 'Tess Target']));
        sort($cebu);

        return array_merge($cebu, array_values(array_intersect($names, ['Bo Hol'])));
    }

    // ── Handing it over ─────────────────────────────────────────────────────

    public function test_reassigning_moves_the_inquiry_removes_the_old_agent_adds_the_new_one_and_restarts_the_clock(): void
    {
        $this->as('sec');
        $before = DB::table('messages')->count();

        $this->reassign('i1', 'idleU', 'targetU')->assertOk()->assertJsonPath('data.agent.name', 'Tess Target');

        $conversation = DB::table('conversations')->find($this->id['i1']);
        $this->assertSame($this->id['targetU'], (int) $conversation->agent_user_id);
        $this->assertNotNull($conversation->reassigned_at);

        $inChat = DB::table('conversation_users')->where('conversation_id', $this->id['i1'])->pluck('user_id')->all();
        $this->assertContains($this->id['targetU'], $inChat);
        $this->assertNotContains($this->id['idleU'], $inChat);

        // Nothing was written into the chat: the client is not told.
        $this->assertSame($before, DB::table('messages')->count());

        $this->assertDatabaseHas('inquiry_reassignments', [
            'conversation_id' => $this->id['i1'], 'from_agent_user_id' => $this->id['idleU'],
            'to_agent_user_id' => $this->id['targetU'], 'reassigned_by' => $this->id['sec'], 'reason' => 'inactive_agent',
        ]);
        $this->assertDatabaseHas('audits', ['source' => 'secretary_reassign', 'auditable_id' => $this->id['i1'], 'user_id' => $this->id['sec']]);

        // The clock restarted at the hand-over: it is fresh and its new agent is active, so it is no longer stale ...
        $this->assertNotContains($this->id['i1'], $this->ids($this->list()));
        // ... but it is on the "reassigned" list, and she can still open it.
        $this->assertSame([$this->id['i1']], $this->ids($this->list(['filter' => 'reassigned'])));
        $this->getJson("/api/inquiries/stale/{$this->id['i1']}")->assertOk()->assertJsonPath('data.history.0.to', 'Tess Target')->assertJsonPath('data.can_reassign', false);

        // The agent it was taken from is told, with no name of anyone else.
        // The new agent gets the inquiry's email, to the shared inbox with the agent in blind copy, as an approved one does.
        Mail::assertSent(MessageNotificationMailer::class, fn ($m) => $m->hasBcc('tess@example.com') || $m->hasTo('tess@example.com'));

        Mail::assertSent(InquiryReassignedMailer::class, 1);
        Mail::assertSent(InquiryReassignedMailer::class, fn ($m) => $m->hasTo('ivan@example.com') && $m->reasons === ['inactive_agent'] && $m->listingName === 'Condo in Cebu');
        Mail::assertNotSent(InquiryReassignedMailer::class, fn ($m) => $m->hasTo('i1@client.test'));
    }

    public function test_the_new_agent_gets_the_inquiry_and_it_goes_stale_again_if_they_too_leave_it_a_day(): void
    {
        $this->as('sec');
        $this->assertContains($this->id['i2'], $this->ids($this->list())); // 30 hours with no reply

        $this->reassign('i2', 'activeU', 'targetU')->assertOk();

        // The new agent starts with a clean day: it is not stale the moment it is handed over ...
        $this->assertNotContains($this->id['i2'], $this->ids($this->list()));

        // ... and is again once they have had it a day.
        Carbon::setTestNow(now()->addHours(25));
        $row = collect($this->list()->json('data'))->firstWhere('conversation_id', $this->id['i2']);

        $this->assertNotNull($row);
        $this->assertSame('Tess Target', $row['agent']['name']);
        $this->assertSame(1, $row['reassign_count']);
    }

    public function test_a_hand_over_is_refused_when_it_is_not_allowed(): void
    {
        $this->as('sec');

        // Outside her regions, or not stale at all, or answered: not in her list.
        $this->reassign('i5', 'davaoU', 'targetU')->assertNotFound();
        $this->reassign('i4', 'activeU', 'targetU')->assertNotFound();
        $this->reassign('i3', 'activeU', 'targetU')->assertStatus(409);   // in the unanswered set but not stale

        // The screen was out of date: someone else holds it now.
        $this->reassign('i1', 'activeU', 'targetU')->assertStatus(409);

        // Targets that may not take it.
        $this->reassign('i1', 'idleU', 'davao2U')->assertStatus(422);  // another region, not hers
        $this->reassign('i1', 'idleU', 'goneU')->assertStatus(422);    // resigned
        $this->reassign('i1', 'idleU', 'idleU')->assertStatus(422);    // the same agent
        $this->reassign('i1', 'idleU', 'i1Client')->assertStatus(422); // not an agent
        $this->reassign('i1', 'idleU', 'davaoU')->assertStatus(422);   // idle and in another region

        $this->assertSame($this->id['idleU'], (int) DB::table('conversations')->find($this->id['i1'])->agent_user_id);
        $this->assertSame(0, DB::table('inquiry_reassignments')->count());
    }

    public function test_a_second_hand_over_of_the_same_inquiry_is_refused(): void
    {
        $this->as('sec');
        $this->reassign('i1', 'idleU', 'targetU')->assertOk();

        // Another secretary's screen still says Ivan has it.
        $this->reassign('i1', 'idleU', 'activeU')->assertStatus(409);
        $this->assertSame(1, DB::table('inquiry_reassignments')->count());
    }

    public function test_the_admin_can_hand_one_to_an_agent_in_any_region(): void
    {
        $this->as('admin');
        $this->reassign('i5', 'davaoU', 'davao2U')->assertOk();

        $this->assertSame($this->id['davao2U'], (int) DB::table('conversations')->find($this->id['i5'])->agent_user_id);
    }

    public function test_the_taken_agent_cannot_see_it_in_the_chat_anymore(): void
    {
        $this->as('sec');
        $this->reassign('i2', 'activeU', 'targetU')->assertOk();

        // The inbox of an agent shows what they are a participant of: Ana is not, any more.
        $mine = DB::table('conversation_users')->where('user_id', $this->id['activeU'])->pluck('conversation_id')->all();
        $this->assertNotContains($this->id['i2'], $mine);
        $this->assertContains($this->id['i3'], $mine);
    }
}
