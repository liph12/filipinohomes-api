<?php

namespace Tests\Feature;

use App\Mail\InquiryReassignedMailer;
use App\Models\User;
use App\Services\Inquiry\StaleInquiryService;
use App\Services\Inquiry\UnansweredInquiryService;
use App\Support\ContactNote;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * "Contacted client": a note in the chat saying the agent reached the client by phone, WhatsApp, text, email or in person.
 * It is a normal message from our side, so it counts as a reply everywhere, and the client sees it in their own chat.
 *
 * Fixture: an agent (Ana) who holds an accepted listing inquiry from a client, an admin, a second agent who is not in the chat,
 * a team leader of Ana's team.
 */
class ContactedClientTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-10 06:00:00', 'UTC'));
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
        Schema::create('message_reactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('message_id');
            $table->unsignedBigInteger('user_id');
            $table->string('emoji');
            $table->timestamps();
        });
        Schema::create('blocked_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('blocked_user_id');
            $table->unsignedBigInteger('agent_user_id')->nullable();
            $table->string('scope')->default('per_agent');
            $table->timestamps();
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('reply_to_id')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->json('attachments')->nullable();
        });
        (require database_path('migrations/2026_11_11_000002_create_inquiry_ai_replies.php'))->up();
        (require database_path('migrations/2026_12_12_000002_add_inquiry_reassignments.php'))->up();   // conversations.reassigned_at
        (require database_path('migrations/2026_12_13_000004_add_contact_method_to_messages.php'))->up();

        [$this->id['ana'], $this->id['anaU']] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Agent'], ['name' => 'Ana Agent', 'last_online_at' => now()->subHour()->toDateTimeString()]);
        [$this->id['other'], $this->id['otherU']] = $this->makeAgent(['first_name' => 'Olga', 'last_name' => 'Other'], ['name' => 'Olga Other']);
        [$this->id['lead'], $this->id['leadU']] = $this->makeAgent(['first_name' => 'Lia', 'last_name' => 'Leader'], ['name' => 'Lia Leader']);
        $this->makeTeam('Alpha', [$this->id['lead'], $this->id['ana']], leader: $this->id['lead']);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
        $this->id['client'] = $this->makeUser(self::CLIENT, ['name' => 'Cora Client', 'email' => 'cora@client.test']);

        $this->id['listing'] = $this->makeListing($this->id['ana'], ['name' => 'Condo in Cebu']);
        $this->id['chat'] = $this->inquiry('i1', 120);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An accepted listing inquiry held by Ana, approved $minutesAgo minutes ago, with the client and Ana in the chat. */
    private function inquiry(string $key, int $minutesAgo, string $status = 'accepted', ?int $agentUser = null): int
    {
        $agentUser ??= $this->id['anaU'];
        $at = now()->subMinutes($minutesAgo)->toDateTimeString();
        $client = $this->makeUser(self::CLIENT, ['name' => "Client {$key}"]);
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $this->id['listing'], 'user_id' => $client, 'created_at' => $at, 'updated_at' => $at]);
        $conversation = DB::table('conversations')->insertGetId([
            'chat_id' => $chat, 'status' => $status, 'agent_user_id' => $agentUser,
            'reviewed_at' => $status === 'accepted' ? $at : null, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('messages')->insert(['conversation_id' => $conversation, 'user_id' => $client, 'body' => 'Is it available?', 'created_at' => $at, 'updated_at' => $at]);

        foreach ([$client, $agentUser] as $user) {
            DB::table('conversation_users')->insert(['user_id' => $user, 'conversation_id' => $conversation, 'created_at' => $at, 'updated_at' => $at]);
        }

        $this->id[$key] = $conversation;
        $this->id[$key.'Client'] = $client;

        return $chat;
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    private function contact(string $conversation = 'i1', string $method = 'call'): TestResponse
    {
        return $this->postJson("/api/conversations/{$this->id[$conversation]}/contacted", ['method' => $method]);
    }

    private function notes(?string $conversation = null): int
    {
        return DB::table('messages')->whereNotNull('contact_method')
            ->when($conversation !== null, fn ($q) => $q->where('conversation_id', $this->id[$conversation]))->count();
    }

    // ── Leaving the note ────────────────────────────────────────────────────

    public function test_the_agent_leaves_a_note_that_is_a_normal_message_from_our_side_and_nobody_is_pinged(): void
    {
        Bus::fake();
        $this->as('anaU');

        $response = $this->contact('i1', 'whatsapp')->assertCreated();

        $response->assertJsonPath('data.contact_method', 'whatsapp')
            ->assertJsonPath('data.body', 'Reached out on WhatsApp.')
            ->assertJsonPath('data.automated', false);

        $row = DB::table('messages')->whereNotNull('contact_method')->first();
        $this->assertSame($this->id['anaU'], (int) $row->user_id);
        $this->assertSame($this->id['i1'], (int) $row->conversation_id);
        $this->assertSame('text', $row->type);
        $this->assertSame('active', $row->status);
        $this->assertSame(0, (int) $row->automated);

        // The agent stays in the chat, and no push job and no e-mail went out.
        $this->assertTrue(DB::table('conversation_users')->where('conversation_id', $this->id['i1'])->where('user_id', $this->id['anaU'])->exists());
        Bus::assertNothingDispatched();
        Mail::assertNothingSent();
    }

    public function test_every_method_has_its_own_plain_sentence(): void
    {
        $this->as('anaU');
        $expected = [
            'call' => 'Reached out by phone.',
            'whatsapp' => 'Reached out on WhatsApp.',
            'sms' => 'Reached out by text message.',
            'email' => 'Reached out by email.',
            'in_person' => 'Met in person.',
        ];

        foreach (array_keys($expected) as $n => $method) {
            $this->inquiry("m{$n}", 60);
            $this->contact("m{$n}", $method)->assertCreated()->assertJsonPath('data.body', $expected[$method]);
        }

        $this->assertSame($expected, ContactNote::METHODS);
        $this->contact('i1', 'carrier_pigeon')->assertStatus(422);
        $this->postJson("/api/conversations/{$this->id['i1']}/contacted", [])->assertStatus(422);
    }

    public function test_the_team_leader_and_an_admin_can_leave_one_too(): void
    {
        $this->as('leadU');
        $this->contact('i1')->assertCreated();

        $this->inquiry('i2', 60);
        $this->as('admin');
        $this->contact('i2', 'email')->assertCreated();

        $this->assertSame(1, $this->notes('i1'));
        $this->assertSame(1, $this->notes('i2'));
    }

    // ── Who may not ─────────────────────────────────────────────────────────

    public function test_the_client_cannot_say_they_were_contacted(): void
    {
        $this->as('i1Client');
        $this->contact()->assertForbidden();

        $this->assertSame(0, $this->notes());
    }

    public function test_someone_who_is_not_in_the_chat_cannot_leave_a_note(): void
    {
        $this->as('otherU');
        $this->contact()->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->contact()->assertUnauthorized();
        $this->assertSame(0, $this->notes());
    }

    public function test_only_an_accepted_inquiry_can_be_marked(): void
    {
        $this->inquiry('p1', 60, 'pending');
        $this->inquiry('r1', 60, 'rejected');
        $this->inquiry('c1', 60, 'closed');
        $this->as('admin');

        foreach (['p1', 'r1', 'c1'] as $key) {
            $this->contact($key)->assertStatus(422);
        }

        $this->assertSame(0, $this->notes());
    }

    public function test_a_blocked_person_is_refused_as_when_sending_a_message(): void
    {
        DB::table('blocked_users')->insert(['blocked_user_id' => $this->id['leadU'], 'agent_user_id' => $this->id['anaU'], 'scope' => 'per_agent', 'created_at' => now(), 'updated_at' => now()]);

        $this->as('leadU');
        $this->contact()->assertForbidden();
    }

    // ── Limits, from the database ───────────────────────────────────────────

    public function test_one_note_per_conversation_in_ten_minutes(): void
    {
        $this->as('anaU');
        $this->contact()->assertCreated();

        Carbon::setTestNow(now()->addMinutes(9));
        $this->contact()->assertStatus(429);

        Carbon::setTestNow(now()->addMinutes(2));
        $this->contact('i1', 'email')->assertCreated();
        $this->assertSame(2, $this->notes('i1'));
    }

    public function test_ten_notes_an_hour_per_person(): void
    {
        $this->as('anaU');

        foreach (range(1, 10) as $n) {
            $this->inquiry("x{$n}", 60);
            $this->contact("x{$n}")->assertCreated();
        }

        $this->inquiry('x11', 60);
        $this->contact('x11')->assertStatus(429);

        // An hour on, she may again; and someone else was never counted against her.
        Carbon::setTestNow(now()->addMinutes(61));
        $this->contact('x11')->assertCreated();
    }

    public function test_the_limit_is_counted_from_the_database_not_a_cache(): void
    {
        $this->as('anaU');
        $this->contact()->assertCreated();

        Cache::flush();

        $this->contact()->assertStatus(429);
    }

    public function test_without_the_column_it_says_so_and_saves_nothing(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('contact_method'));

        $this->as('anaU');
        $this->contact()->assertStatus(503);

        $this->assertSame(1, DB::table('messages')->count());   // only the client's own first message
    }

    // ── The note stays ──────────────────────────────────────────────────────

    public function test_whoever_left_the_note_cannot_edit_or_unsend_it_but_an_admin_can_remove_it(): void
    {
        $this->as('anaU');
        $id = (int) $this->contact()->assertCreated()->json('data.id');

        $this->patchJson("/api/messages/{$id}", ['body' => 'Spoke to her for an hour.'])->assertForbidden();
        $this->deleteJson("/api/messages/{$id}")->assertForbidden();

        $row = DB::table('messages')->find($id);
        $this->assertSame('Reached out by phone.', $row->body);
        $this->assertSame('active', $row->status);

        // An ordinary message of hers can still be unsent.
        $normal = DB::table('messages')->insertGetId(['conversation_id' => $this->id['i1'], 'user_id' => $this->id['anaU'], 'body' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson("/api/messages/{$normal}")->assertOk();

        $this->as('admin');
        $this->deleteJson("/api/messages/{$id}")->assertOk();
        $this->assertSame('deleted', DB::table('messages')->find($id)->status);
    }

    // ── It counts as a reply ────────────────────────────────────────────────

    public function test_the_inquiry_leaves_the_unanswered_and_stale_lists(): void
    {
        $unanswered = fn () => (int) app(UnansweredInquiryService::class)->queue('all')->count(DB::raw('DISTINCT c.id'));
        $stale = fn () => app(StaleInquiryService::class)->stillOpen(null, $this->id['i1']);

        // Stale because the agent has not been seen for 14 days.
        DB::table('users')->where('id', $this->id['anaU'])->update(['last_online_at' => now()->subDays(20)->toDateTimeString()]);
        $this->assertSame(1, $unanswered());
        $this->assertTrue($stale());

        $this->as('anaU');
        $this->contact()->assertCreated();

        $this->assertSame(0, $unanswered());
        $this->assertFalse($stale());
        Mail::assertNotSent(InquiryReassignedMailer::class);
    }

    public function test_the_agents_own_response_time_starts_and_stops_at_the_note(): void
    {
        $at = now()->addMinutes(30);
        Carbon::setTestNow($at);

        $this->as('anaU');
        $this->contact()->assertCreated();

        // The same rule the hourly response-time job uses: the assigned agent's first live message after approval.
        $first = DB::table('conversations as c')
            ->join('messages as m', function ($join) {
                $join->on('m.conversation_id', '=', 'c.id')
                    ->whereRaw('m.created_at > COALESCE(c.reassigned_at, c.reviewed_at)')
                    ->whereColumn('m.user_id', '=', 'c.agent_user_id')
                    ->whereIn('m.status', ['active', 'updated']);
            })
            ->where('c.id', $this->id['i1'])
            ->min('m.created_at');

        $this->assertSame($at->toDateTimeString(), Carbon::parse($first)->toDateTimeString());
    }

    // ── Chat Statistics ─────────────────────────────────────────────────────

    public function test_chat_statistics_show_who_only_ever_contacted_outside_the_chat(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction(
            'DATE_FORMAT',
            fn ($date, $format) => $date === null ? null : date(strtr((string) $format, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd']), (int) strtotime((string) $date)),
            2,
        );

        // Olga holds two inquiries: one she only marked as contacted, one she answered in the chat.
        $this->inquiry('o1', 60, 'accepted', $this->id['otherU']);
        $this->inquiry('o2', 60, 'accepted', $this->id['otherU']);
        $note = fn (string $conversation, string $method) => DB::table('messages')->insert([
            'conversation_id' => $this->id[$conversation], 'user_id' => $this->id['otherU'], 'body' => ContactNote::bodyFor($method),
            'contact_method' => $method, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $note('o1', 'call');
        DB::table('messages')->insert(['conversation_id' => $this->id['o2'], 'user_id' => $this->id['otherU'], 'body' => 'Hello!', 'created_at' => now(), 'updated_at' => now()]);
        // A note AND a reply: not "only outside the chat".
        $note('o2', 'email');

        $this->as('admin');
        $rows = collect($this->getJson('/api/chats/stats')->assertOk()->json('per_agent'))->keyBy('agent_user_id');

        $this->assertSame(1, $rows[$this->id['otherU']]['contacted_only']);
        $this->assertSame(2, $rows[$this->id['otherU']]['agent_replied']);   // both count as replied
        $this->assertSame(0, $rows[$this->id['anaU']]['contacted_only'] ?? 0);
    }

    public function test_chat_statistics_still_answer_before_the_column_exists(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction(
            'DATE_FORMAT',
            fn ($date, $format) => $date === null ? null : date(strtr((string) $format, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd']), (int) strtotime((string) $date)),
            2,
        );
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('contact_method'));

        $this->as('admin');
        $rows = collect($this->getJson('/api/chats/stats')->assertOk()->json('per_agent'))->keyBy('agent_user_id');

        $this->assertSame(0, $rows[$this->id['anaU']]['contacted_only']);
    }
}
