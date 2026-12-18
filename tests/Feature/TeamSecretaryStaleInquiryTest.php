<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Inquiry\InquiryExpiry;
use App\Support\TeamSecretaries;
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
 * A team secretary works the stale queue of ONE team: sees only its agents' inquiries, hands them to another active agent of
 * the same team, and may answer the client ("Secretary · Team") without that answer ever counting as the agent's own.
 *
 * Fixture: team Alpha = Ana (active), Ivan (idle 20 days), Tess (active). Dan and Dina are in Davao on no team. Bea is
 * Alpha's secretary. "Now" is fixed.
 */
class TeamSecretaryStaleInquiryTest extends TestCase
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
        TeamSecretaries::forgetReady();
        $this->createExecutiveReportTables();
        (require database_path('migrations/2026_12_12_000001_create_secretary_regions_table.php'))->up();
        (require database_path('migrations/2026_12_12_000002_add_inquiry_reassignments.php'))->up();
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
            // What a message written through the model (MessagePoster) also carries.
            $table->text('attachments')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->string('contact_method')->nullable();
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
        (require database_path('migrations/2026_06_02_071427_create_device_tokens_table.php'))->up();
        foreach (['user_role', 'category', 'client', 'device_platform', 'subject_label', 'description', 'ip_address', 'user_agent', 'url'] as $column) {
            Schema::table('audits', fn (Blueprint $table) => $table->text($column)->nullable());
        }
        // The team secretary tables and the switch.
        (require database_path('migrations/2026_12_18_000001_create_team_secretaries_table.php'))->up();
        (require database_path('migrations/2026_12_18_000002_add_secretary_team_id_to_messages_table.php'))->up();
        TeamSecretaries::setEnabled(true);

        $recent = now()->subHours(3)->toDateTimeString();
        $idle = now()->subDays(20)->toDateTimeString();

        [$this->id['ana'], $this->id['anaU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Ana', 'last_name' => 'Active'], ['last_online_at' => $recent]);
        [$this->id['ivan'], $this->id['ivanU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Ivan', 'last_name' => 'Idle'], ['last_online_at' => $idle, 'email' => 'ivan@example.com']);
        [$this->id['tess'], $this->id['tessU']] = $this->makeAgent(['region' => 'cebu', 'first_name' => 'Tess', 'last_name' => 'Target'], ['last_online_at' => $recent]);
        [$this->id['dan'], $this->id['danU']] = $this->makeAgent(['region' => 'davao', 'first_name' => 'Dan', 'last_name' => 'Davao'], ['last_online_at' => $idle]);
        [$this->id['dina'], $this->id['dinaU']] = $this->makeAgent(['region' => 'davao', 'first_name' => 'Dina', 'last_name' => 'Davao'], ['last_online_at' => $recent]);

        $this->id['team'] = $this->makeTeam('Alpha Team', [$this->id['ana'], $this->id['ivan'], $this->id['tess']], $this->id['ana']);

        // Bea: a team secretary (no agent profile, a seat on Alpha) and a regional secretary for comparison.
        $this->id['bea'] = $this->makeUser(self::SECRETARY, ['name' => 'Bea', 'email' => 'bea@example.com']);
        DB::table('team_secretaries')->insert([
            'team_id' => $this->id['team'], 'name' => 'Bea', 'email' => 'bea@example.com', 'user_id' => $this->id['bea'], 'status' => 'active',
            'live_email' => 'bea@example.com', 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        [, $this->id['regional']] = $this->makeAgent(['region' => 'cebu'], ['name' => 'Rita', 'email' => 'rita@example.com'], self::SECRETARY);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);

        $this->id['listing'] = $this->makeListing($this->id['tess'], ['name' => 'Condo in Cebu']);

        $this->inquiry('i1', 'ivanU', 120);                  // Ivan is idle 20 days: stale, on Alpha
        $this->inquiry('i2', 'anaU', 30 * 60);               // 30 h with no reply: stale, on Alpha
        $this->inquiry('i3', 'anaU', 120);                   // fresh: not stale
        $this->inquiry('i4', 'anaU', 30 * 60, ['agent']);    // answered by the agent: not stale
        $this->inquiry('i5', 'danU', 120);                   // Davao, idle: stale, NOT Alpha
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function inquiry(string $key, string $agentUser, int $approvedMinutesAgo, array $answers = []): void
    {
        $client = $this->makeUser(self::CLIENT, ['name' => "Client {$key}", 'email' => "{$key}@client.test"]);
        $approved = now()->subMinutes($approvedMinutesAgo)->toDateTimeString();
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $this->id['listing'], 'user_id' => $client, 'created_at' => $approved, 'updated_at' => $approved]);
        $conversation = DB::table('conversations')->insertGetId([
            'chat_id' => $chat, 'status' => 'accepted', 'agent_user_id' => $this->id[$agentUser],
            'reviewed_at' => $approved, 'created_at' => $approved, 'updated_at' => $approved,
        ]);
        DB::table('messages')->insert(['conversation_id' => $conversation, 'user_id' => $client, 'body' => "Is it available? {$key}", 'created_at' => $approved, 'updated_at' => $approved]);
        foreach ($answers as $who) {
            DB::table('messages')->insert(['conversation_id' => $conversation, 'user_id' => $this->id[$agentUser], 'body' => 'Yes', 'created_at' => $approved, 'updated_at' => $approved]);
        }
        DB::table('conversation_users')->insert(['user_id' => $this->id[$agentUser], 'conversation_id' => $conversation, 'created_at' => $approved, 'updated_at' => $approved]);

        $this->id[$key] = $conversation;
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    /** Not in her queue (404) or no longer waiting for an answer (409): either way nothing is written. */
    private function assertRefused(\Illuminate\Testing\TestResponse $response): void
    {
        $this->assertContains($response->getStatusCode(), [404, 409]);
    }

    /** @return list<int> */
    private function queue(): array
    {
        return array_column($this->getJson('/api/inquiries/stale')->assertOk()->json('data'), 'conversation_id');
    }

    // ── The queue ───────────────────────────────────────────────────────────

    public function test_the_queue_holds_only_the_stale_inquiries_of_the_team(): void
    {
        $this->as('bea');

        $this->assertEqualsCanonicalizing([$this->id['i1'], $this->id['i2']], $this->queue());
        $this->getJson('/api/inquiries/stale/count')->assertOk()->assertJsonPath('count', 2);
        $this->getJson('/api/inquiries/stale/'.$this->id['i5'])->assertNotFound();
        $this->getJson('/api/inquiries/stale/'.$this->id['i1'])->assertOk()->assertJsonPath('data.can_reply', true);
    }

    public function test_an_agent_who_leaves_the_team_takes_their_inquiries_out_of_the_queue_at_once(): void
    {
        $this->as('bea');
        $this->assertContains($this->id['i1'], $this->queue());

        DB::table('team_agents')->where('agent_id', $this->id['ivan'])->update(['status' => 'inactive']);

        $this->assertSame([$this->id['i2']], $this->queue());
    }

    public function test_the_candidates_are_active_agents_of_the_same_team_only(): void
    {
        $this->as('bea');

        $names = array_column($this->getJson('/api/inquiries/stale/'.$this->id['i1'].'/candidates')->assertOk()->json('data'), 'user_id');

        // Not Ivan (holds it), not Dina (another team), not Dan. Ana and Tess were seen recently.
        $this->assertEqualsCanonicalizing([$this->id['anaU'], $this->id['tessU']], $names);
    }

    public function test_it_can_be_given_to_a_teammate_and_is_logged_as_a_team_secretary_hand_over(): void
    {
        $this->as('bea');

        $this->postJson('/api/inquiries/stale/'.$this->id['i1'].'/reassign', [
            'from_agent_user_id' => $this->id['ivanU'], 'agent_user_id' => $this->id['tessU'],
        ])->assertOk();

        $this->assertSame($this->id['tessU'], (int) DB::table('conversations')->where('id', $this->id['i1'])->value('agent_user_id'));
        $this->assertDatabaseHas('audits', ['event' => 'reassigned', 'source' => 'team_secretary_reassign', 'auditable_id' => $this->id['i1']]);
        $this->assertSame([$this->id['i2']], $this->queue());
    }

    public function test_it_cannot_go_to_an_agent_of_another_team_or_come_from_another_team(): void
    {
        $this->as('bea');

        $this->postJson('/api/inquiries/stale/'.$this->id['i1'].'/reassign', [
            'from_agent_user_id' => $this->id['ivanU'], 'agent_user_id' => $this->id['dinaU'],
        ])->assertStatus(422);

        $this->postJson('/api/inquiries/stale/'.$this->id['i5'].'/reassign', [
            'from_agent_user_id' => $this->id['danU'], 'agent_user_id' => $this->id['tessU'],
        ])->assertNotFound();
    }

    // ── Answering the client ────────────────────────────────────────────────

    public function test_a_reply_is_marked_with_the_team_and_does_not_make_the_secretary_a_participant(): void
    {
        $this->as('bea');

        $this->postJson('/api/inquiries/stale/'.$this->id['i2'].'/reply', ['body' => 'Hi, this is Bea from Alpha Team. Ana will call you today.'])
            ->assertOk()->assertJsonPath('message', 'Message sent.');

        $message = DB::table('messages')->where('conversation_id', $this->id['i2'])->orderByDesc('id')->first();
        $this->assertSame($this->id['bea'], (int) $message->user_id);
        $this->assertSame($this->id['team'], (int) $message->secretary_team_id);
        $this->assertSame(0, DB::table('conversation_users')->where('conversation_id', $this->id['i2'])->where('user_id', $this->id['bea'])->count());

        $last = collect($this->getJson('/api/inquiries/stale/'.$this->id['i2'])->json('data.messages'))->last();
        $this->assertSame('secretary', $last['from']);
        $this->assertSame('Alpha Team', $last['secretary_team']);
    }

    public function test_a_reply_does_not_answer_the_inquiry_so_it_stays_in_the_queue_and_the_agent_stays_locked(): void
    {
        $this->as('bea');
        $this->postJson('/api/inquiries/stale/'.$this->id['i2'].'/reply', ['body' => 'We have your message.'])->assertOk();

        $this->assertContains($this->id['i2'], $this->queue());
        // She can answer again, and can still hand it over.
        $this->postJson('/api/inquiries/stale/'.$this->id['i2'].'/reply', ['body' => 'Still working on it.'])->assertOk();

        // The agent's lock (24 h with no answer from their side) is unchanged by her words.
        $ana = User::query()->findOrFail($this->id['anaU']);
        $this->assertTrue(app(InquiryExpiry::class)->expired(Conversation::query()->findOrFail($this->id['i2']), $ana));

        // Once the agent answers, it leaves the queue for good and she can no longer write in it.
        DB::table('messages')->insert(['conversation_id' => $this->id['i2'], 'user_id' => $this->id['anaU'], 'body' => 'Hello!', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotContains($this->id['i2'], $this->queue());
        $this->assertRefused($this->postJson('/api/inquiries/stale/'.$this->id['i2'].'/reply', ['body' => 'Late.']));
    }

    public function test_the_leader_can_trace_replies_and_hand_overs_in_the_activity_log(): void
    {
        $this->as('bea');
        $this->postJson('/api/inquiries/stale/'.$this->id['i2'].'/reply', ['body' => 'We have your message.'])->assertOk();
        $this->postJson('/api/inquiries/stale/'.$this->id['i1'].'/reassign', ['from_agent_user_id' => $this->id['ivanU'], 'agent_user_id' => $this->id['tessU']])->assertOk();

        $this->as('anaU');
        $rows = $this->getJson('/api/team-secretaries/activity')->assertOk()->json('data');

        $events = array_column($rows, 'event');
        $this->assertContains('replied', $events);
        $this->assertContains('handed_over', $events);
        $this->assertSame(['Bea'], array_values(array_unique(array_column($rows, 'by'))));
        // What she wrote stays in the chat: the log only says that she answered.
        $this->assertStringNotContainsString('We have your message', json_encode($rows));
    }

    public function test_a_reply_is_refused_when_it_is_not_stale_not_theirs_or_not_a_team_secretary(): void
    {
        $this->as('bea');
        $before = DB::table('messages')->count();

        $this->assertRefused($this->postJson('/api/inquiries/stale/'.$this->id['i3'].'/reply', ['body' => 'Hi']));   // fresh: not stale
        $this->assertRefused($this->postJson('/api/inquiries/stale/'.$this->id['i4'].'/reply', ['body' => 'Hi']));   // answered
        $this->postJson('/api/inquiries/stale/'.$this->id['i5'].'/reply', ['body' => 'Hi'])->assertStatus(404);   // another team
        $this->postJson('/api/inquiries/stale/'.$this->id['i1'].'/reply', ['body' => '   '])->assertStatus(422);

        foreach (['regional', 'admin', 'anaU'] as $who) {
            $this->as($who);
            $this->postJson('/api/inquiries/stale/'.$this->id['i1'].'/reply', ['body' => 'Hi'])->assertForbidden();
        }

        $this->assertSame($before, DB::table('messages')->count());
    }

    public function test_after_a_hand_over_the_secretary_can_no_longer_write_in_that_inquiry(): void
    {
        $this->as('bea');
        $this->postJson('/api/inquiries/stale/'.$this->id['i1'].'/reassign', ['from_agent_user_id' => $this->id['ivanU'], 'agent_user_id' => $this->id['tessU']])->assertOk();

        $this->assertRefused($this->postJson('/api/inquiries/stale/'.$this->id['i1'].'/reply', ['body' => 'Hi']));
        $this->postJson('/api/messages', ['conversation_id' => $this->id['i1'], 'body' => 'Hi'])->assertForbidden();
    }

    public function test_the_general_message_endpoint_stays_closed_for_inquiry_conversations(): void
    {
        $this->as('bea');

        $this->postJson('/api/messages', ['conversation_id' => $this->id['i2'], 'body' => 'Hi'])->assertForbidden();
    }

    // ── Switched off / removed ──────────────────────────────────────────────

    public function test_the_queue_closes_when_the_switch_goes_off_or_the_seat_is_removed(): void
    {
        $this->as('bea');
        $this->getJson('/api/inquiries/stale')->assertOk();

        TeamSecretaries::setEnabled(false);
        $this->as('bea');
        $this->getJson('/api/inquiries/stale')->assertForbidden();

        TeamSecretaries::setEnabled(true);
        DB::table('team_secretaries')->update(['status' => 'removed', 'live_email' => null]);
        $this->as('bea');
        $this->getJson('/api/inquiries/stale')->assertForbidden();
    }

    public function test_a_regional_secretary_keeps_her_own_queue_untouched(): void
    {
        $this->as('regional');

        // Cebu: Ana's i2, Ivan's i1 (Alpha's agents are in Cebu); not Davao's i5.
        $ids = $this->queue();
        $this->assertContains($this->id['i1'], $ids);
        $this->assertNotContains($this->id['i5'], $ids);
    }

    public function test_team_activity_is_numbers_only(): void
    {
        $this->as('bea');

        $response = $this->getJson('/api/team-secretary/activity')->assertOk();

        $response->assertJsonPath('team.name', 'Alpha Team')->assertJsonPath('totals.agents', 3)
            ->assertJsonPath('totals.open_inquiries', 4)->assertJsonPath('totals.stale', 2);
        $this->assertStringNotContainsString('client.test', $response->getContent());
        $this->assertStringNotContainsString('Is it available', $response->getContent());

        $this->as('regional');
        $this->getJson('/api/team-secretary/activity')->assertForbidden();
    }
}
