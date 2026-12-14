<?php

namespace Tests\Feature;

use App\Jobs\SendMessageNotification;
use App\Models\User;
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
 * What the website's Send does (POST /api/messages): the message, and the housekeeping around it. It is pinned here before
 * the part that sends is shared with the reply an agent sends from inside Claude (App\Services\Chat\MessagePoster), so the
 * two cannot drift apart: one is the other's twin, and the website's must not change.
 *
 * Fixture: an agent (Ana) who holds an accepted listing inquiry from a client, a second agent who is not in it, an admin.
 */
class MessageSendTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Bus::fake();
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
        (require database_path('migrations/2026_12_12_000002_add_inquiry_reassignments.php'))->up();
        (require database_path('migrations/2026_12_13_000004_add_contact_method_to_messages.php'))->up();

        [$this->id['ana'], $this->id['anaU']] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Agent'], ['name' => 'Ana Agent', 'last_online_at' => now()->subHour()->toDateTimeString()]);
        [$this->id['other'], $this->id['otherU']] = $this->makeAgent(['first_name' => 'Olga', 'last_name' => 'Other'], ['name' => 'Olga Other']);
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss']);
        $this->id['client'] = $this->makeUser(self::CLIENT, ['name' => 'Cora Client', 'email' => 'cora@client.test']);

        $this->id['listing'] = $this->makeListing($this->id['ana'], ['name' => 'Condo in Cebu']);
        $this->id['chat'] = $this->inquiry('i1');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An accepted listing inquiry held by Ana, with the client and Ana in the chat. */
    private function inquiry(string $key, string $status = 'accepted'): int
    {
        $at = now()->subMinutes(120)->toDateTimeString();
        $client = $this->id['client'];
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $this->id['listing'], 'user_id' => $client, 'created_at' => $at, 'updated_at' => $at]);
        $conversation = DB::table('conversations')->insertGetId([
            'chat_id' => $chat, 'status' => $status, 'agent_user_id' => $this->id['anaU'],
            'reviewed_at' => $status === 'accepted' ? $at : null, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('messages')->insert(['conversation_id' => $conversation, 'user_id' => $client, 'body' => 'Is it available?', 'created_at' => $at, 'updated_at' => $at]);

        foreach ([$client, $this->id['anaU']] as $user) {
            DB::table('conversation_users')->insert(['user_id' => $user, 'conversation_id' => $conversation, 'created_at' => $at, 'updated_at' => $at]);
        }

        $this->id[$key] = $conversation;

        return $chat;
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    private function send(string $body = 'Hello Cora', string $conversation = 'i1'): TestResponse
    {
        return $this->postJson('/api/messages', ['conversation_id' => $this->id[$conversation], 'body' => $body]);
    }

    private function messages(string $conversation = 'i1'): int
    {
        return DB::table('messages')->where('conversation_id', $this->id[$conversation])->count();
    }

    public function test_the_agents_send_makes_one_message_by_them_and_the_housekeeping_around_it(): void
    {
        $this->as('anaU');
        DB::table('conversation_users')->where('conversation_id', $this->id['i1'])->where('user_id', $this->id['client'])
            ->update(['archived_at' => now()->subDay()->toDateTimeString()]);

        $this->send("  Hello Cora  \n")->assertCreated();

        $message = DB::table('messages')->where('conversation_id', $this->id['i1'])->orderByDesc('id')->first();
        $this->assertSame($this->id['anaU'], (int) $message->user_id);
        $this->assertSame('Hello Cora', $message->body, 'the words are trimmed');
        $this->assertSame('text', $message->type);
        $this->assertNull($message->contact_method);
        $this->assertSame(2, $this->messages());

        // The chat moves to the top, the sender's own read mark moves, and an archived thread comes back to the client's inbox.
        $this->assertSame(now()->toDateTimeString(), (string) DB::table('chats')->where('id', $this->id['chat'])->value('updated_at'));
        $this->assertNotNull(DB::table('conversation_users')->where('conversation_id', $this->id['i1'])->where('user_id', $this->id['anaU'])->value('last_read_at'));
        $this->assertNull(DB::table('conversation_users')->where('conversation_id', $this->id['i1'])->where('user_id', $this->id['client'])->value('archived_at'));

        // The client is told in the usual way (one notification job for this message from this sender).
        Bus::assertDispatched(SendMessageNotification::class, fn (SendMessageNotification $job): bool => $job->conversationId === $this->id['i1']
            && $job->messageId === (int) $message->id && $job->senderId === $this->id['anaU']);
        Bus::assertDispatchedTimes(SendMessageNotification::class, 1);
    }

    public function test_a_trashed_or_purged_thread_stays_as_it_was_when_a_message_arrives(): void
    {
        $this->as('anaU');
        DB::table('conversation_users')->where('conversation_id', $this->id['i1'])->where('user_id', $this->id['client'])
            ->update(['archived_at' => now()->subDay()->toDateTimeString(), 'removed_at' => now()->subHours(5)->toDateTimeString()]);

        $this->send()->assertCreated();

        $this->assertNotNull(DB::table('conversation_users')->where('conversation_id', $this->id['i1'])->where('user_id', $this->id['client'])->value('archived_at'));
    }

    public function test_it_is_refused_in_a_closed_inquiry_to_someone_outside_it_and_with_nothing_to_say(): void
    {
        $this->id['closed_chat'] = $this->inquiry('i2', 'closed');

        $this->as('anaU');
        $this->send('Hello', 'i2')->assertForbidden();
        $this->postJson('/api/messages', ['conversation_id' => $this->id['i1'], 'body' => '   '])->assertStatus(422);

        $this->as('otherU');
        $this->send()->assertForbidden();

        $this->assertSame(1, $this->messages());
        $this->assertSame(0, DB::table('messages')->where('conversation_id', $this->id['i2'])->where('user_id', $this->id['anaU'])->count());
        Bus::assertNotDispatched(SendMessageNotification::class);
    }

    public function test_a_person_the_agent_has_blocked_cannot_send_and_the_message_is_not_kept(): void
    {
        DB::table('blocked_users')->insert(['blocked_user_id' => $this->id['client'], 'agent_user_id' => $this->id['anaU'], 'scope' => 'per_agent', 'created_at' => now(), 'updated_at' => now()]);

        $this->as('client');
        $this->send('Please?')->assertForbidden();

        $this->assertSame(1, $this->messages());
    }
}
