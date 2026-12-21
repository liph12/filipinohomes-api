<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Admin → System → Deleted Inquiries (GET /admin/inquiries/deleted): every soft-deleted listing inquiry, whether the
 * clean-up of old unanswered ones removed it or someone deleted the chat by hand, newest deletion first. An admin can
 * bring one back (POST /admin/inquiries/deleted/{chat}/restore). Admins only.
 */
class DeletedInquiriesTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private int $agentU;

    private int $admin;

    private int $listing;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00', 'Asia/Manila'));
        $this->createExecutiveReportTables();
        Schema::table('users', fn (Blueprint $table) => $table->string('mobile_no')->nullable());
        // What a line in System Logs holds beyond the shared test table.
        foreach (['user_role', 'category', 'subject_label', 'description', 'ip_address', 'user_agent', 'url'] as $column) {
            Schema::table('audits', fn (Blueprint $table) => $table->text($column)->nullable());
        }

        [$agent, $this->agentU] = $this->makeAgent(['first_name' => 'Ana', 'last_name' => 'Agent'], ['name' => 'Ana Agent']);
        $this->admin = $this->makeUser(self::ADMIN);
        $this->listing = $this->makeListing($agent, ['name' => 'Condo in Cebu IT Park']);
        DB::table('listings')->where('id', $this->listing)->update(['code' => 'CEB-1001']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function inquiry(string $sent, string $clientName, array $replies = [], string $message = 'Is it still available?'): int
    {
        $client = $this->makeUser(self::CLIENT, ['name' => $clientName, 'mobile_no' => '09171234567']);

        return $this->makeInquiry($this->listing, $client, $sent, ['agent_user_id' => $this->agentU], [[$client, $sent, $message], ...$replies]);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    public function test_it_lists_what_the_clean_up_removed_and_what_was_deleted_by_hand_newest_first(): void
    {
        $cleanedUp = $this->inquiry('2026-08-10 09:00', 'Carlos Client', message: 'How much is the down payment?');
        $byHand = $this->inquiry('2026-12-01 09:00', 'Dina Deleted', [[$this->agentU, '2026-12-01 10:00', 'Yes, it is.']]);
        $live = $this->inquiry('2026-12-10 09:00', 'Lia Live');
        // A deleted direct message is not an inquiry.
        $direct = $this->makeDirectMessage($this->agentU, $this->makeUser(self::CLIENT), '2026-07-01 09:00');
        DB::table('chats')->where('id', $direct)->update(['deleted_at' => $this->utc('2026-12-05 09:00')]);

        $this->artisan('inquiries:prune-unanswered --force')->assertSuccessful(); // now: 21 Dec, 10:00
        DB::table('chats')->where('id', $byHand)->update(['deleted_at' => $this->utc('2026-12-20 15:00')]);

        $this->as($this->admin);
        $list = $this->getJson('/api/admin/inquiries/deleted')->assertOk()->assertJsonPath('meta.total', 2);

        $this->assertSame([$cleanedUp, $byHand], collect($list->json('data'))->pluck('chat_id')->all());
        $list->assertJsonPath('data.0.reason', 'cleanup')
            ->assertJsonPath('data.0.answered', false)
            ->assertJsonPath('data.0.status', 'accepted')
            ->assertJsonPath('data.0.client.name', 'Carlos Client')
            ->assertJsonPath('data.0.client.mobile', '09171234567')
            ->assertJsonPath('data.0.agent.name', 'Ana Agent')
            ->assertJsonPath('data.0.listing.name', 'Condo in Cebu IT Park')
            ->assertJsonPath('data.0.listing.code', 'CEB-1001')
            ->assertJsonPath('data.0.message', 'How much is the down payment?')
            ->assertJsonPath('data.0.sent_at', '2026-08-10T01:00:00+00:00')
            ->assertJsonPath('data.0.deleted_at', '2026-12-21T02:00:00+00:00')
            ->assertJsonPath('data.1.reason', 'manual')
            ->assertJsonPath('data.1.answered', true);
        $this->assertNotContains($live, collect($list->json('data'))->pluck('chat_id')->all());
    }

    public function test_search_finds_one_by_its_number_its_client_or_its_listing(): void
    {
        $carlos = $this->inquiry('2026-08-10 09:00', 'Carlos Client');
        $dina = $this->inquiry('2026-08-11 09:00', 'Dina Deleted');
        DB::table('chats')->update(['deleted_at' => now()]);
        $this->as($this->admin);

        $this->assertSame([$dina], collect($this->getJson('/api/admin/inquiries/deleted?q=dina')->assertOk()->json('data'))->pluck('chat_id')->all());
        $this->assertSame([$carlos], collect($this->getJson('/api/admin/inquiries/deleted?q=%23'.$carlos)->assertOk()->json('data'))->pluck('chat_id')->all());
        $this->getJson('/api/admin/inquiries/deleted?q=CEB-1001')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/admin/inquiries/deleted?q=nobody')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_an_inquiry_leaves_the_list_once_it_is_back(): void
    {
        $chat = $this->inquiry('2026-08-10 09:00', 'Carlos Client');
        DB::table('chats')->update(['deleted_at' => now()]);
        $this->as($this->admin);
        $this->getJson('/api/admin/inquiries/deleted')->assertOk()->assertJsonPath('meta.total', 1);

        DB::table('chats')->where('id', $chat)->update(['deleted_at' => null]);

        $this->getJson('/api/admin/inquiries/deleted')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_only_an_admin_may_read_it(): void
    {
        $this->inquiry('2026-08-10 09:00', 'Carlos Client');
        DB::table('chats')->update(['deleted_at' => now()]);

        $this->as($this->agentU);
        $this->getJson('/api/admin/inquiries/deleted')->assertForbidden();

        $this->as($this->makeUser(self::EDITOR));
        $this->getJson('/api/admin/inquiries/deleted')->assertForbidden();

        $this->as($this->makeUser(self::CLIENT));
        $this->getJson('/api/admin/inquiries/deleted')->assertForbidden();
    }

    // ── Restore ─────────────────────────────────────────────────────────────

    public function test_restoring_one_the_clean_up_removed_brings_back_the_chat_and_its_conversation(): void
    {
        $chat = $this->inquiry('2026-08-10 09:00', 'Carlos Client');
        $other = $this->inquiry('2026-08-11 09:00', 'Dina Deleted');
        $this->artisan('inquiries:prune-unanswered --force')->assertSuccessful();
        $updatedAt = DB::table('chats')->where('id', $chat)->value('updated_at');
        $this->as($this->admin);

        $this->postJson("/api/admin/inquiries/deleted/{$chat}/restore")
            ->assertOk()
            ->assertJsonPath('chat_id', $chat)
            ->assertJsonPath('conversations', 1);

        $this->assertNull(DB::table('chats')->where('id', $chat)->value('deleted_at'));
        $this->assertNull(DB::table('conversations')->where('chat_id', $chat)->value('deleted_at'));
        // Back where it was in an inbox, not posing as something new.
        $this->assertSame($updatedAt, DB::table('chats')->where('id', $chat)->value('updated_at'));
        // The other one is untouched, and is all that is left on the list.
        $this->assertNotNull(DB::table('chats')->where('id', $other)->value('deleted_at'));
        $this->assertNotNull(DB::table('conversations')->where('chat_id', $other)->value('deleted_at'));
        $this->assertSame([$other], collect($this->getJson('/api/admin/inquiries/deleted')->assertOk()->json('data'))->pluck('chat_id')->all());

        // One line in System Logs, with who did it.
        $log = DB::table('audits')->where('event', 'restored')->get();
        $this->assertCount(1, $log);
        $this->assertSame($this->admin, (int) $log[0]->user_id);
        $this->assertSame('inquiries', $log[0]->category);
        $this->assertSame($chat, (int) $log[0]->auditable_id);
        $this->assertStringContainsString("restored deleted inquiry #{$chat} on Condo in Cebu IT Park", $log[0]->description);
    }

    public function test_restoring_a_chat_deleted_by_hand_brings_it_back_and_a_conversation_deleted_on_its_own_stays_deleted(): void
    {
        $chat = $this->inquiry('2026-12-01 09:00', 'Dina Deleted');
        // An older conversation of the same chat, deleted at another moment for its own reason.
        $earlier = DB::table('conversations')->insertGetId([
            'chat_id' => $chat, 'status' => 'rejected', 'deleted_at' => $this->utc('2026-12-02 09:00'),
            'created_at' => $this->utc('2026-11-30 09:00'), 'updated_at' => $this->utc('2026-11-30 09:00'),
        ]);
        DB::table('chats')->where('id', $chat)->update(['deleted_at' => $this->utc('2026-12-20 15:00')]);
        $this->as($this->admin);

        $this->postJson("/api/admin/inquiries/deleted/{$chat}/restore")->assertOk()->assertJsonPath('conversations', 0);

        $this->assertNull(DB::table('chats')->where('id', $chat)->value('deleted_at'));
        $this->assertNotNull(DB::table('conversations')->where('id', $earlier)->value('deleted_at'));
        $this->assertSame(1, DB::table('conversations')->where('chat_id', $chat)->whereNull('deleted_at')->count());
    }

    public function test_what_is_not_on_the_list_cannot_be_restored(): void
    {
        $live = $this->inquiry('2026-12-10 09:00', 'Lia Live');
        $direct = $this->makeDirectMessage($this->agentU, $this->makeUser(self::CLIENT), '2026-07-01 09:00');
        DB::table('chats')->where('id', $direct)->update(['deleted_at' => now()]);
        $this->as($this->admin);

        $this->postJson("/api/admin/inquiries/deleted/{$live}/restore")->assertNotFound();
        $this->postJson("/api/admin/inquiries/deleted/{$direct}/restore")->assertNotFound(); // a direct message, not an inquiry
        $this->postJson('/api/admin/inquiries/deleted/999999/restore')->assertNotFound();

        $this->assertNotNull(DB::table('chats')->where('id', $direct)->value('deleted_at'));
        $this->assertSame(0, DB::table('audits')->where('event', 'restored')->count());
    }

    public function test_only_an_admin_may_restore(): void
    {
        $chat = $this->inquiry('2026-08-10 09:00', 'Carlos Client');
        DB::table('chats')->update(['deleted_at' => now()]);

        foreach ([$this->agentU, $this->makeUser(self::EDITOR), $this->makeUser(self::CLIENT)] as $userId) {
            $this->as($userId);
            $this->postJson("/api/admin/inquiries/deleted/{$chat}/restore")->assertForbidden();
        }

        $this->assertNotNull(DB::table('chats')->where('id', $chat)->value('deleted_at'));
    }
}
