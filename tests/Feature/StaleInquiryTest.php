<?php

namespace Tests\Feature;

use App\Exceptions\InquiryReassignmentException;
use App\Mail\InquiriesAssignedMailer;
use App\Mail\InquiryReassignedMailer;
use App\Mail\MessageNotificationMailer;
use App\Models\Conversation;
use App\Models\Setting;
use App\Models\User;
use App\Services\Inquiry\DesignatedAgent;
use App\Services\Inquiry\InquiryExpiry;
use App\Services\Inquiry\InquiryReassignmentService;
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
        // What the chat and message endpoints read and write besides the inquiry itself.
        Schema::create('blocked_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('blocked_user_id');
            $table->unsignedBigInteger('agent_user_id')->nullable();
            $table->string('scope')->default('per_agent');
            $table->timestamps();
        });
        Schema::create('message_reactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('message_id');
            $table->unsignedBigInteger('user_id');
            $table->string('emoji');
            $table->timestamps();
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('reply_to_id')->nullable();
        });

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
            $table->unsignedInteger('response_sample_size')->default(0);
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

        $response->assertJsonPath('thresholds', ['inactive_days' => 14, 'reply_hours' => 24, 'recent_days' => 30]);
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

    public function test_an_inquiry_the_agent_marked_as_contacted_is_no_longer_stale(): void
    {
        // The tables the "Contacted client" endpoint writes to.
        (require database_path('migrations/2026_12_13_000004_add_contact_method_to_messages.php'))->up();

        $this->as('sec');
        $this->assertContains($this->id['i2'], $this->ids($this->list()));   // 30 hours with no reply

        // Ana phoned the client while it was still hers (23 hours in; after 24 it is locked to her): the note is a message
        // from our side, so the wait is answered.
        $this->as('activeU');
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->subHours(7));
        $this->postJson("/api/conversations/{$this->id['i2']}/contacted", ['method' => 'call'])->assertCreated();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));

        $this->as('sec');
        $this->assertNotContains($this->id['i2'], $this->ids($this->list()));
        $this->assertSame(2, $this->list(['filter' => 'no_reply'])->json('counts.no_reply'));   // i6 and i9 are left (it was 3 with i2)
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

    // ── Teams, age, sort, groups ────────────────────────────────────────────

    private function teams(array $json): array
    {
        return collect($json['teams']['teams'])->pluck('count', 'name')->all();
    }

    public function test_an_agent_is_counted_filtered_and_labelled_under_one_active_team(): void
    {
        $alpha = $this->makeTeam('Alpha', [$this->id['active'], $this->id['target']]);
        $beta = $this->makeTeam('Beta', [$this->id['active']]);                       // a second team for the same agent: lowest id wins
        $gamma = $this->makeTeam('Gamma', [$this->id['idle']], status: 'inactive');   // an inactive team is no team

        $this->as('sec');
        $json = $this->list()->assertOk()->json();

        // Ana (i2, i6) are Alpha's; Ivan (inactive Gamma), the resigned agent and Bohol's are no team.
        $this->assertSame(['Alpha' => 2], $this->teams($json));
        $this->assertSame(3, $json['teams']['no_team']);
        $this->assertSame(5, $json['teams']['total']);
        $this->assertSame($json['counts']['stale'], $json['teams']['total']);

        $this->assertEqualsCanonicalizing([$this->id['i2'], $this->id['i6']], $this->ids($this->list(['team' => $alpha])));
        $this->assertEqualsCanonicalizing([$this->id['i1'], $this->id['i7'], $this->id['i9']], $this->ids($this->list(['team' => 'none'])));
        $this->assertSame([], $this->ids($this->list(['team' => $beta])));   // she is Alpha's, not Beta's
        $this->assertSame([], $this->ids($this->list(['team' => $gamma])));

        $row = collect($this->list()->json('data'))->firstWhere('conversation_id', $this->id['i2']);
        $this->assertSame('Alpha', $row['agent']['team']);

        // The strip ignores the team that is picked, so it stays a menu; the tabs follow it.
        $picked = $this->list(['team' => $alpha])->json();
        $this->assertSame(['Alpha' => 2], $this->teams($picked));
        $this->assertSame(2, $picked['counts']['stale']);
    }

    public function test_the_age_buttons_split_at_thirty_days_and_a_hand_over_list_has_no_age(): void
    {
        DB::table('conversations')->where('id', $this->id['i2'])->update(['reviewed_at' => now()->subDays(40)->toDateTimeString()]);
        $this->as('sec');

        $this->assertNotContains($this->id['i2'], $this->ids($this->list(['age' => 'recent'])));
        $this->assertSame([$this->id['i2']], $this->ids($this->list(['age' => 'older'])));
        $this->assertContains($this->id['i2'], $this->ids($this->list(['age' => 'all'])));

        $json = $this->list(['age' => 'recent'])->json();
        $this->assertSame(['recent' => 4, 'older' => 1, 'all' => 5], $json['ages']);
        $this->assertSame(5, $json['summary']['waiting']);
        $this->assertSame(4, $json['summary']['recent']);
        $this->assertSame(4, $json['summary']['agents']);   // Ivan, Ana, Rae and Bo hold the five
    }

    public function test_an_inquiry_that_has_waited_exactly_thirty_days_is_older(): void
    {
        $this->as('sec');

        DB::table('conversations')->where('id', $this->id['i2'])->update(['reviewed_at' => now()->subDays(30)->toDateTimeString()]);
        $this->assertNotContains($this->id['i2'], $this->ids($this->list(['age' => 'recent'])));
        $this->assertContains($this->id['i2'], $this->ids($this->list(['age' => 'older'])));

        DB::table('conversations')->where('id', $this->id['i2'])->update(['reviewed_at' => now()->subDays(30)->addMinute()->toDateTimeString()]);
        $this->assertContains($this->id['i2'], $this->ids($this->list(['age' => 'recent'])));
    }

    public function test_it_sorts_newest_first_by_default_and_oldest_first_on_request(): void
    {
        $this->as('sec');

        $newest = $this->ids($this->list());
        $this->assertEqualsCanonicalizing([$this->id['i1'], $this->id['i7']], array_slice($newest, 0, 2));   // 2 hours
        $this->assertEqualsCanonicalizing([$this->id['i2'], $this->id['i6'], $this->id['i9']], array_slice($newest, 2));  // 30 hours

        $oldest = $this->ids($this->list(['sort' => 'oldest']));
        $this->assertEqualsCanonicalizing([$this->id['i2'], $this->id['i6'], $this->id['i9']], array_slice($oldest, 0, 3));
    }

    public function test_the_table_sorts_by_any_column_both_ways(): void
    {
        $this->as('sec');

        foreach (['client' => fn ($r) => $r['client']['name'], 'agent' => fn ($r) => $r['agent']['name'], 'listing' => fn ($r) => $r['listing']['name']] as $by => $pick) {
            $asc = array_map($pick, $this->list(['sort_by' => $by, 'dir' => 'asc'])->assertOk()->json('data'));
            $desc = array_map($pick, $this->list(['sort_by' => $by, 'dir' => 'desc'])->assertOk()->json('data'));
            $sorted = $asc;
            usort($sorted, fn ($a, $b) => strcasecmp((string) $a, (string) $b));
            $this->assertSame($sorted, $asc, "{$by} A-Z");
            $this->assertSame(array_reverse($sorted), $desc, "{$by} Z-A");
        }

        // Waiting, highest first = the longest wait first.
        $waits = array_column($this->list(['sort_by' => 'waiting', 'dir' => 'desc'])->json('data'), 'waiting_minutes');
        $this->assertSame($waits, collect($waits)->sortDesc()->values()->all());

        $this->list(['sort_by' => 'reason', 'dir' => 'desc'])->assertOk();
        $this->list(['filter' => 'reassigned', 'sort_by' => 'status', 'dir' => 'asc'])->assertOk();
        $this->list(['sort_by' => 'phone'])->assertStatus(422);
    }

    public function test_agent_away_is_not_seen_or_cannot_sign_in_and_nothing_else(): void
    {
        $this->as('sec');
        $json = $this->list(['filter' => 'agent_away'])->json();

        $this->assertEqualsCanonicalizing([$this->id['i1'], $this->id['i7']], array_column($json['data'], 'conversation_id'));
        $this->assertSame(2, $json['counts']['agent_away']);
    }

    public function test_the_reassigned_tab_says_whether_the_new_agent_has_replied(): void
    {
        $this->as('sec');
        $this->reassign('i2', 'activeU', 'targetU')->assertOk();

        $row = fn () => collect($this->list(['filter' => 'reassigned'])->json('data'))->firstWhere('conversation_id', $this->id['i2']);
        $this->assertFalse($row()['answered']);

        DB::table('messages')->insert(['conversation_id' => $this->id['i2'], 'user_id' => $this->id['targetU'], 'body' => 'Yes', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($row()['answered']);
    }

    public function test_the_list_can_be_grouped_by_agent_with_the_newest_rows_and_the_rest_on_request(): void
    {
        foreach (range(1, 6) as $n) {
            $this->inquiry("x{$n}", 'activeU', 30 * 60 + $n);
        }

        $this->as('sec');
        $json = $this->getJson('/api/inquiries/stale/agents?'.http_build_query(['age' => 'all']))->assertOk()->json();

        // Ana holds 2 + 6, Ivan 1, Rae 1, Bo 1: four agents, one card each.
        $groups = collect($json['data'])->keyBy(fn ($g) => $g['agent']['user_id']);
        $this->assertCount(4, $groups);
        $ana = $groups[$this->id['activeU']];
        $this->assertSame(8, $ana['total']);
        $this->assertCount(5, $ana['rows']);
        $this->assertTrue($ana['has_more']);
        $this->assertSame('Ana Active', $ana['agent']['name']);
        $this->assertFalse($groups[$this->id['idleU']]['has_more']);
        $this->assertSame(4, $json['meta']['total']);
        $this->assertArrayHasKey('counts', $json);
        $this->assertArrayHasKey('teams', $json);

        // The rest of her pile is the same list, narrowed to her.
        $all = $this->list(['agent' => $this->id['activeU']])->json('data');
        $this->assertCount(8, $all);
    }

    public function test_the_groups_follow_the_same_scope_as_the_list(): void
    {
        $this->as('sec');
        $users = collect($this->getJson('/api/inquiries/stale/agents')->json('data'))->pluck('agent.user_id')->all();

        $this->assertNotContains($this->id['davaoU'], $users);   // Davao is not hers
        $this->assertContains($this->id['boholU'], $users);      // Bohol is, by assignment

        $this->as('activeU');
        $this->getJson('/api/inquiries/stale/agents')->assertForbidden();
    }

    public function test_candidates_put_the_same_team_first_and_suggest_the_first(): void
    {
        $this->makeTeam('Alpha', [$this->id['active'], $this->id['target']]);
        $this->inquiry('w1', 'targetU', 120);   // Tess already has one waiting
        // Ned is in the same region with nothing waiting but is not on Ana's team: Tess still comes first.
        $this->makeAgent(['region' => 'cebu', 'first_name' => 'Ned', 'last_name' => 'Nobody'], ['last_online_at' => now()->subHour()->toDateTimeString()]);

        $this->as('sec');
        $people = $this->getJson("/api/inquiries/stale/{$this->id['i2']}/candidates")->assertOk()->json('data');

        $this->assertSame('Tess Target', $people[0]['name']);
        $this->assertTrue($people[0]['same_team']);
        $this->assertTrue($people[0]['suggested']);
        $this->assertSame(1, $people[0]['waiting']);
        $this->assertSame('Alpha', $people[0]['team']);
        $this->assertFalse($people[1]['suggested'] ?? false);
        $this->assertContains('Ned Nobody', array_column($people, 'name'));
    }

    public function test_among_equals_the_quicker_repliers_come_first_and_an_agent_with_no_usable_figure_comes_after(): void
    {
        // Same region, nothing waiting on any of them, no team: only the reply figures and last-seen time differ. Slow Sam was
        // seen most recently, so last-seen alone would put him first.
        $at = fn (int $hours) => ['last_online_at' => now()->subHours($hours)->toDateTimeString()];
        $this->makeAgent(['region' => 'cebu', 'first_name' => 'Fast', 'last_name' => 'Faith', 'median_first_response_seconds' => 300, 'response_sample_size' => 8], $at(5));
        $this->makeAgent(['region' => 'cebu', 'first_name' => 'Slow', 'last_name' => 'Sam', 'median_first_response_seconds' => 3600, 'response_sample_size' => 8], $at(1));
        // A very quick median over a single inquiry is not a figure (the public badge needs three).
        $this->makeAgent(['region' => 'cebu', 'first_name' => 'Small', 'last_name' => 'Stan', 'median_first_response_seconds' => 60, 'response_sample_size' => 1], $at(2));
        $this->makeAgent(['region' => 'cebu', 'first_name' => 'Unknown', 'last_name' => 'Una'], $at(4));

        $this->as('sec');
        $names = array_column($this->getJson("/api/inquiries/stale/{$this->id['i2']}/candidates")->assertOk()->json('data'), 'name');
        $cebu = array_values(array_filter($names, fn ($n) => $n !== 'Bo Hol'));

        // Measured first, fastest first; then the rest by last seen: Stan (2 h), Tess (3 h), Una (4 h).
        $this->assertSame(['Fast Faith', 'Slow Sam', 'Small Stan', 'Tess Target', 'Unknown Una'], $cebu);
        // The secretary's other region still comes after the holder's, whatever the figures.
        $this->assertSame('Bo Hol', end($names));
    }

    // ── Several at once ─────────────────────────────────────────────────────

    private function bulk(array $items, string $to): TestResponse
    {
        return $this->postJson('/api/inquiries/stale/reassign-bulk', [
            'agent_user_id' => $this->id[$to],
            'items' => array_map(fn (array $i) => ['conversation_id' => $this->id[$i[0]], 'from_agent_user_id' => $this->id[$i[1]]], $items),
        ]);
    }

    public function test_a_batch_moves_what_it_can_skips_the_rest_and_tells_each_person_once(): void
    {
        DB::table('users')->where('id', $this->id['activeU'])->update(['email' => 'ana@example.com']);
        $this->as('sec');
        $before = DB::table('messages')->count();

        $response = $this->bulk([['i1', 'idleU'], ['i2', 'activeU'], ['i6', 'activeU'], ['i4', 'activeU'], ['i5', 'davaoU'], ['i1', 'idleU']], 'targetU')->assertOk();

        $this->assertEqualsCanonicalizing([$this->id['i1'], $this->id['i2'], $this->id['i6']], $response->json('moved'));
        $this->assertEqualsCanonicalizing([$this->id['i4'], $this->id['i5']], array_column($response->json('skipped'), 'conversation_id'));
        $response->assertJsonPath('message', '3 moved, 2 skipped.');

        foreach (['i1', 'i2', 'i6'] as $k) {
            $this->assertSame($this->id['targetU'], (int) DB::table('conversations')->find($this->id[$k])->agent_user_id);
        }
        $this->assertSame($this->id['davaoU'], (int) DB::table('conversations')->find($this->id['i5'])->agent_user_id);
        $this->assertSame(3, DB::table('inquiry_reassignments')->count());
        $this->assertSame($before, DB::table('messages')->count());   // nothing in any chat

        // One email to the new agent, one to each agent something was taken from (Ana had two, Ivan one), no per-inquiry mail.
        Mail::assertSent(InquiriesAssignedMailer::class, 1);
        Mail::assertSent(InquiriesAssignedMailer::class, fn ($m) => $m->hasTo('tess@example.com') && $m->count === 3);
        Mail::assertSent(InquiryReassignedMailer::class, 2);
        Mail::assertSent(InquiryReassignedMailer::class, fn ($m) => $m->hasTo('ana@example.com') && $m->count === 2);
        Mail::assertSent(InquiryReassignedMailer::class, fn ($m) => $m->hasTo('ivan@example.com') && $m->count === 1);
        Mail::assertNotSent(MessageNotificationMailer::class);
    }

    public function test_a_hand_over_is_logged_as_reassigned_with_who_from_whom_to_whom_why_and_where_from(): void
    {
        $this->as('sec');
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Macintosh) Chrome/131.0'])->postJson("/api/inquiries/stale/{$this->id['i1']}/reassign", [
            'from_agent_user_id' => $this->id['idleU'], 'agent_user_id' => $this->id['targetU'],
        ])->assertOk();

        $audit = DB::table('audits')->where('source', 'secretary_reassign')->where('auditable_id', $this->id['i1'])->sole();

        $this->assertSame('reassigned', $audit->event);
        $this->assertSame('inquiries', $audit->category);
        $this->assertSame($this->id['sec'], (int) $audit->user_id);
        $this->assertSame('127.0.0.1', $audit->ip_address);
        $this->assertSame('Mozilla/5.0 (Macintosh) Chrome/131.0', $audit->user_agent);
        $this->assertStringContainsString('/inquiries/stale/'.$this->id['i1'].'/reassign', (string) $audit->url);

        $old = json_decode((string) $audit->old_values, true);
        $new = json_decode((string) $audit->new_values, true);
        $this->assertSame(['agent' => 'Ivan Idle', 'agent_user_id' => $this->id['idleU']], $old);
        $this->assertSame('Tess Target', $new['agent']);
        $this->assertSame($this->id['targetU'], $new['agent_user_id']);
        $this->assertSame('inactive agent', $new['reasons']);
        $this->assertArrayNotHasKey('batch', $new, 'a single hand-over is not part of a bulk action');
        $this->assertStringNotContainsString('bulk action', (string) $audit->description);
        $this->assertStringContainsString('from Ivan Idle to Tess Target', (string) $audit->description);
    }

    public function test_every_inquiry_of_a_bulk_move_shares_one_batch_id_that_can_be_searched_for(): void
    {
        $this->as('sec');
        $this->bulk([['i1', 'idleU'], ['i2', 'activeU']], 'targetU')->assertOk();

        $audits = DB::table('audits')->where('source', 'secretary_reassign')->orderBy('id')->get();
        $this->assertCount(2, $audits);

        $batches = $audits->map(fn ($a) => json_decode((string) $a->new_values, true)['batch'] ?? null)->unique()->values()->all();
        $this->assertCount(1, $batches, 'one id for the whole action');
        $this->assertNotNull($batches[0]);

        $code = InquiryReassignmentService::batchCode($batches[0]);
        $this->assertSame(6, strlen($code));

        foreach ($audits as $audit) {
            $this->assertStringContainsString(' · bulk action '.$code, (string) $audit->description);
        }
    }

    public function test_a_batch_is_capped_and_needs_an_agent_it_may_give_them_to(): void
    {
        $this->as('sec');

        $too = array_map(fn ($n) => ['i1', 'idleU'], range(1, 26));
        $this->bulk($too, 'targetU')->assertStatus(422);
        $this->bulk([], 'targetU')->assertStatus(422);

        // Davao's agent is not in her regions: every one is skipped, nothing moves.
        $none = $this->bulk([['i1', 'idleU']], 'davao2U')->assertOk();
        $this->assertSame([], $none->json('moved'));
        $this->assertSame('Nothing was moved.', $none->json('message'));
        $this->assertSame(0, DB::table('inquiry_reassignments')->count());
        Mail::assertNothingSent();

        $this->as('activeU');
        $this->bulk([['i1', 'idleU']], 'targetU')->assertForbidden();

        // The service holds the cap on its own, whoever calls it.
        $this->expectException(InquiryReassignmentException::class);
        app(InquiryReassignmentService::class)->reassignMany(User::query()->findOrFail($this->id['sec']), array_map(fn ($n) => ['conversation_id' => $this->id['i1'], 'from_agent_user_id' => $this->id['idleU']], range(1, 26)), $this->id['targetU']);

    }

    // ── The menu badge ──────────────────────────────────────────────────────

    public function test_the_badge_counts_what_the_page_opens_on_and_follows_the_secretarys_regions(): void
    {
        $this->as('sec');
        $opening = $this->list()->json('summary.recent');
        $this->getJson('/api/inquiries/stale/count')->assertOk()->assertJsonPath('count', $opening);
        $this->assertSame(5, $opening); // i1, i2, i6, i7, i9: Davao's i5 is not hers

        $this->as('admin');
        $this->getJson('/api/inquiries/stale/count')->assertOk()->assertJsonPath('count', 6);

        $this->as('sec');
        $this->reassign('i2', 'activeU', 'targetU')->assertOk();
        $this->getJson('/api/inquiries/stale/count')->assertOk()->assertJsonPath('count', 4);

        $this->as('activeU');
        $this->getJson('/api/inquiries/stale/count')->assertForbidden();
    }

    // ── The 24-hour lock ────────────────────────────────────────────────────

    public function test_the_agent_an_inquiry_waited_on_for_a_day_can_no_longer_open_or_answer_it(): void
    {
        $this->as('activeU');

        // i2 (30 h, no reply) and i6 (only the assistant replied) are theirs no more; i3 (2 h) and i4 (answered) still are.
        foreach (['i2', 'i6'] as $key) {
            $this->getJson("/api/chats/{$this->id[$key.'Chat']}")->assertStatus(410)->assertJsonPath('message', InquiryExpiry::MESSAGE);
            $this->getJson("/api/messages?conversation_id={$this->id[$key]}")->assertStatus(410)->assertJsonPath('message', InquiryExpiry::MESSAGE);
            $this->postJson('/api/messages', ['conversation_id' => $this->id[$key], 'body' => 'Hello'])->assertStatus(410);
            $this->postJson("/api/conversations/{$this->id[$key]}/mark-read")->assertStatus(410);
        }
        $this->assertSame(0, DB::table('messages')->where('body', 'Hello')->count());

        foreach (['i3', 'i4'] as $key) {
            $this->getJson("/api/chats/{$this->id[$key.'Chat']}")->assertOk();
            $this->getJson("/api/messages?conversation_id={$this->id[$key]}")->assertOk();
        }

        // Everyone else keeps their access: the admin, and the client who wrote.
        $this->as('admin');
        $this->getJson("/api/chats/{$this->id['i2Chat']}")->assertOk();
        $this->getJson("/api/messages?conversation_id={$this->id['i2']}")->assertOk();
        $this->as('i2Client');
        $this->getJson("/api/chats/{$this->id['i2Chat']}")->assertOk();
    }

    public function test_the_lock_follows_the_same_day_as_the_stale_list(): void
    {
        $this->as('sec');
        $late = $this->ids($this->list(['filter' => 'no_reply']));

        $expired = [];
        $service = app(InquiryExpiry::class);
        foreach (['i1', 'i2', 'i3', 'i4', 'i6', 'i7', 'i9'] as $key) {
            $conversation = Conversation::query()->findOrFail($this->id[$key]);
            $agent = User::query()->findOrFail($conversation->agent_user_id);
            if ($service->expired($conversation, $agent)) {
                $expired[] = $this->id[$key];
            }
        }

        $this->assertEqualsCanonicalizing($late, $expired);
    }

    public function test_a_reply_from_anyone_on_our_side_answers_it_for_good_and_a_hand_over_restarts_the_clock(): void
    {
        $this->as('activeU');
        $this->getJson("/api/chats/{$this->id['i2Chat']}")->assertStatus(410);

        // A team leader or an admin who answered it: it is answered, so it never locks.
        DB::table('messages')->insert(['conversation_id' => $this->id['i2'], 'user_id' => $this->id['admin'], 'body' => 'Following up', 'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()]);
        $this->getJson("/api/chats/{$this->id['i2Chat']}")->assertOk();

        // i6 handed to another agent: the clock restarts for the new one, and the old one gets the same "no longer available" message.
        $this->as('sec');
        $this->reassign('i6', 'activeU', 'targetU')->assertOk();

        $this->as('targetU');
        $this->getJson("/api/chats/{$this->id['i6Chat']}")->assertOk();
        $this->getJson("/api/messages?conversation_id={$this->id['i6']}")->assertOk();

        $this->as('activeU');
        $this->getJson("/api/chats/{$this->id['i6Chat']}")->assertStatus(410)->assertJsonPath('message', InquiryExpiry::MESSAGE);
        $this->getJson("/api/messages?conversation_id={$this->id['i6']}")->assertStatus(410)->assertJsonPath('message', InquiryExpiry::MESSAGE);

        // Not theirs and never was: the usual refusal.
        $this->getJson("/api/chats/{$this->id['i5Chat']}")->assertForbidden();
    }

    public function test_an_inquiry_the_designated_agent_forwarded_shows_under_referred_and_not_my_inquiries(): void
    {
        // i3 came to Ana from the Designated Agent (Ivan was inactive): "Referred by Boss Ton". i4 is her own.
        DB::table('inquiry_reassignments')->insert([
            'conversation_id' => $this->id['i3'], 'from_agent_user_id' => $this->id['idleU'], 'to_agent_user_id' => $this->id['activeU'],
            'reassigned_by' => null, 'reason' => DesignatedAgent::REASON, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->as('activeU');
        $chats = fn (string $scope) => collect($this->getJson("/api/chats?type=listing&per_page=50&scope={$scope}")->assertOk()->json('data'))->pluck('id');

        // Not a Designated Agent (yet): nothing apart, the inquiry is in My Inquiries, and no sidebar item.
        $this->assertSame([], $chats('referred')->all());
        $this->assertTrue($chats('mine')->contains($this->id['i3Chat']));
        $this->getJson('/api/chats?unread_only=1')->assertJsonPath('is_designated_agent', false)->assertJsonPath('inquiries_mine', 2);

        // Ana is on the Designated Agent page.
        Setting::set(DesignatedAgent::SETTINGS_KEY, json_encode([
            ...DesignatedAgent::DEFAULTS, 'agents' => [['user_id' => $this->id['activeU'], 'city_ids' => [1]]],
        ]));
        $this->assertSame([$this->id['i3Chat']], $chats('referred')->all());
        $this->assertFalse($chats('mine')->contains($this->id['i3Chat']));
        $this->assertTrue($chats('mine')->contains($this->id['i4Chat']));

        // The badges split the same way: one unread each.
        $this->getJson('/api/chats?unread_only=1')->assertOk()
            ->assertJsonPath('inquiries', 2)
            ->assertJsonPath('inquiries_mine', 1)
            ->assertJsonPath('inquiries_referred', 1)
            ->assertJsonPath('referred_total', 1)
            ->assertJsonPath('is_designated_agent', true);

        // A hand-over by a secretary (reassigned_by set) is not Boss Ton's referral: it stays in My Inquiries.
        DB::table('inquiry_reassignments')->update(['reassigned_by' => $this->id['sec']]);
        $this->assertSame([], $chats('referred')->all());
        $this->assertTrue($chats('mine')->contains($this->id['i3Chat']));
    }

    public function test_the_inbox_marks_expired_inquiries_and_does_not_count_them_as_unread(): void
    {
        $this->as('activeU');

        $rows = collect($this->getJson('/api/chats?type=listing&per_page=50')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$this->id['i2Chat']]['is_expired_for_me']);
        $this->assertTrue($rows[$this->id['i6Chat']]['is_expired_for_me']);
        $this->assertFalse($rows[$this->id['i3Chat']]['is_expired_for_me']);
        $this->assertFalse($rows[$this->id['i4Chat']]['is_expired_for_me']);

        // An expired row holds nothing of the client or of what they wrote; a live one still does.
        $expired = json_encode($rows[$this->id['i2Chat']]);
        foreach (['i2@client.test', 'Client i2', 'Is it available? i2', '09170000000'] as $client) {
            $this->assertStringNotContainsString($client, $expired);
        }
        $live = json_encode($rows[$this->id['i3Chat']]);
        $this->assertStringContainsString('i3@client.test', $live);
        $this->assertStringContainsString('Is it available? i3', $live);
        $this->assertSame(0, $rows[$this->id['i2Chat']]['active_conversation']['unread_count']);

        // Ana's unread: i3 and i4 (the client's first message each). i2 and i6 are expired and do not count.
        $this->getJson('/api/chats?unread_only=1')->assertOk()->assertJsonPath('inquiries', 2)->assertJsonPath('inquiries_mine', 2);

        $this->as('admin');
        $this->assertFalse(collect($this->getJson('/api/chats?type=listing&per_page=50')->json('data'))->firstWhere('id', $this->id['i2Chat'])['is_expired_for_me']);
    }

    public function test_the_inbox_search_finds_an_inquiry_by_its_number(): void
    {
        $this->as('admin');
        $number = $this->id['i3Chat'];
        $found = fn (string $q) => collect($this->getJson('/api/chats?type=listing&per_page=50&q='.urlencode($q))->assertOk()->json('data'))->pluck('id')->all();

        // The number the assistant gives the client and the agent's text gives the agent, with or without the "#".
        // (Typed bare it is also looked for in the names, as any search is: "3" is in "3BR House" too.)
        $this->assertContains($number, $found((string) $number));
        $this->assertSame([$number], $found('#'.$number));
        $this->assertSame([$number], $found('# '.$number));
        // A number nobody has: nothing, and not everything.
        $this->assertSame([], $found('99999999'));
        // A name is still found by its name.
        $this->assertContains($number, $found('Client i3'));
    }
}
