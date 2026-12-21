<?php

namespace Tests\Feature;

use App\Http\Resources\MessageResource;
use App\Mail\InquiryReassignedMailer;
use App\Mail\MessageNotificationMailer;
use App\Models\Conversation;
use App\Models\Listing;
use App\Models\Message;
use App\Models\Setting;
use App\Models\User;
use App\Services\Inquiry\DesignatedAgent;
use App\Services\Inquiry\FilipinohomesContact;
use App\Services\Inquiry\InquiryAiReplyService;
use App\Services\Inquiry\InquirySmsNotifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * The Designated Agent: a listing inquiry for an inactive agent is forwarded, at approval, to the agent chosen in the
 * assistant's settings, and is left alone in every other case.
 */
class DesignatedAgentTest extends TestCase
{
    use CreatesAuthTables;

    private User $client;

    private User $owner;

    private User $designated;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent'], ['id' => 3, 'name' => 'client']]);
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->longText('value')->nullable();
            $t->timestamps();
        });
        Schema::create('listings', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('property_id')->nullable();
            $t->unsignedBigInteger('category_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('address_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('provinces', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('cities', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('province_id')->nullable();
            $t->timestamps();
        });
        Schema::create('team_agents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('team_id');
            $t->unsignedBigInteger('agent_id');
            $t->boolean('is_leader')->default(false);
            $t->string('status')->default('active');
            $t->timestamps();
        });
        Schema::create('barangays', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('city_id');
            $t->timestamps();
        });
        Schema::create('chats', function (Blueprint $t) {
            $t->id();
            $t->string('type');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('type_id');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('chat_id');
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('agent_user_id')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('conversation_users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('conversation_id');
            $t->timestamp('last_read_at')->nullable();
            $t->timestamp('last_notified_at')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamp('purged_at')->nullable();
            $t->timestamps();
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('user_id');
            $t->text('body')->nullable();
            $t->timestamps();
        });
        (require base_path('database/migrations/2026_12_12_000002_add_inquiry_reassignments.php'))->up();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-18 10:00', 'Asia/Manila'));

        $this->client = User::forceCreate(['name' => 'Maria Santos', 'email' => 'maria@example.com', 'password' => 'x', 'role_id' => 3]);
        $this->owner = $this->agentUser('Juan', 'Dela Cruz', 'juan@example.com', loggedInDaysAgo: 40);
        $this->designated = $this->agentUser('Ana', 'Reyes', 'ana@example.com', loggedInDaysAgo: 1);
        DB::table('categories')->insert([['id' => 1, 'name' => 'For Sale'], ['id' => 2, 'name' => 'For Rent'], ['id' => 3, 'name' => 'Foreclosed'], ['id' => 4, 'name' => 'Assume Balance']]);
        DB::table('provinces')->insert(['id' => 1, 'name' => 'Cebu']);
        DB::table('cities')->insert([['id' => 10, 'name' => 'Talisay City', 'province_id' => 1], ['id' => 11, 'name' => 'Mandaue City', 'province_id' => 1], ['id' => 12, 'name' => 'Lapu-Lapu City', 'province_id' => 1]]);
        DB::table('barangays')->insert([['id' => 100, 'name' => 'Mohon', 'city_id' => 10], ['id' => 110, 'name' => 'Banilad', 'city_id' => 11], ['id' => 120, 'name' => 'Basak', 'city_id' => 12]]);
        DB::table('properties')->insert([['id' => 1, 'address_id' => 100], ['id' => 2, 'address_id' => 110], ['id' => 3, 'address_id' => 120]]);
        // Listing 7 is in Talisay, 8 in Mandaue, 9 in Lapu-Lapu.
        DB::table('listings')->insert([
            ['id' => 7, 'name' => '3BR House in Talisay', 'property_id' => 1, 'category_id' => 1],
            ['id' => 8, 'name' => 'Condo in Mandaue', 'property_id' => 2, 'category_id' => 2],
            ['id' => 9, 'name' => 'Lot in Lapu-Lapu', 'property_id' => 3, 'category_id' => 1],
        ]);

        // Ana covers Talisay; nobody else is set unless a test says so.
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function agentUser(string $first, string $last, string $email, ?int $loggedInDaysAgo, string $status = 'active'): User
    {
        $user = User::forceCreate(['name' => "$first $last", 'email' => $email, 'password' => 'x', 'role_id' => 2]);
        DB::table('agents')->insert(['user_id' => $user->id, 'first_name' => $first, 'last_name' => $last, 'status' => $status]);
        if ($loggedInDaysAgo !== null) {
            DB::table('login_logs')->insert(['user_id' => $user->id, 'logged_in_at' => now()->subDays($loggedInDaysAgo), 'created_at' => now(), 'updated_at' => now()]);
        }

        return $user;
    }

    private function settings(array $overrides): void
    {
        Setting::set(DesignatedAgent::SETTINGS_KEY, json_encode([...DesignatedAgent::DEFAULTS, ...$overrides]));
    }

    private function inquiry(string $type = 'listing', ?User $from = null, int $listingId = 7): Conversation
    {
        $chatId = DB::table('chats')->insertGetId([
            'type' => $type,
            'user_id' => ($from ?? $this->client)->id,
            'type_id' => $type === 'agent' ? $this->owner->id : $listingId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $id = DB::table('conversations')->insertGetId(['chat_id' => $chatId, 'agent_user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);

        return Conversation::findOrFail($id);
    }

    private function forward(Conversation $conversation): ?int
    {
        return app(DesignatedAgent::class)->apply($conversation);
    }

    public function test_an_inactive_agents_inquiry_is_forwarded_to_the_designated_agent(): void
    {
        $conversation = $this->inquiry();

        $this->assertSame($this->designated->id, $this->forward($conversation));

        // The model the approval goes on with names the Designated Agent, and so does the database.
        $this->assertSame($this->designated->id, (int) $conversation->agent_user_id);
        $this->assertSame('Ana Reyes', $conversation->agentUser->name);
        $this->assertSame($this->designated->id, (int) DB::table('conversations')->where('id', $conversation->id)->value('agent_user_id'));
        $this->assertNotNull(DB::table('conversations')->where('id', $conversation->id)->value('reassigned_at'));

        $row = DB::table('inquiry_reassignments')->first();
        $this->assertSame([$this->owner->id, $this->designated->id, null, 'inactive_agent'], [(int) $row->from_agent_user_id, (int) $row->to_agent_user_id, $row->reassigned_by, $row->reason]);

        $audit = DB::table('audits')->where('source', DesignatedAgent::AUDIT_SOURCE)->first();
        $this->assertSame('reassigned', $audit->event);
        $this->assertStringContainsString('Forwarded to the Designated Agent for Talisay City (For Sale): the inquiry on 3BR House in Talisay went to Ana Reyes. Juan Dela Cruz is inactive (no login or activity in 30 days)', $audit->description);

        Mail::assertSent(InquiryReassignedMailer::class, fn ($m) => $m->hasTo('juan@example.com'));
    }

    public function test_the_listing_page_shows_filipinohomes_as_the_contact_when_its_inquiries_would_be_forwarded(): void
    {
        Schema::table('listings', fn (Blueprint $t) => $t->unsignedBigInteger('agent_id')->nullable());
        $ownerAgentId = (int) DB::table('agents')->where('user_id', $this->owner->id)->value('id');
        DB::table('listings')->update(['agent_id' => $ownerAgentId]);
        $forwards = fn (int $id) => app(DesignatedAgent::class)->forwardsListing(Listing::findOrFail($id));

        // Talisay has a Designated Agent and Juan is inactive: Filipinohomes.
        $this->assertTrue($forwards(7));
        // Nobody covers Mandaue: Juan stays the contact.
        $this->assertFalse($forwards(8));

        // Juan active again: Juan.
        DB::table('login_logs')->where('user_id', $this->owner->id)->update(['logged_in_at' => now()->subDays(2)]);
        $this->assertFalse($forwards(7));
    }

    public function test_the_designated_agents_own_inquiry_is_not_forwarded_to_themself(): void
    {
        // An admin who is also the Designated Agent, inquiring as a buyer: it stays with the listing's agent.
        $this->designated->forceFill(['role_id' => 1])->save();

        $this->assertNull($this->forward($this->inquiry(from: $this->designated)));
    }

    public function test_the_buyer_of_a_forwarded_inquiry_sees_filipinohomes_and_everyone_else_the_agent(): void
    {
        $conversation = $this->inquiry();
        $this->forward($conversation);
        DB::table('messages')->insert([
            ['id' => 1, 'conversation_id' => $conversation->id, 'user_id' => $this->client->id, 'body' => 'Is it available?', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'conversation_id' => $conversation->id, 'user_id' => $this->designated->id, 'body' => 'Yes!', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // The buyer answers the agent's message: the message it answers names its sender too.
        Schema::table('messages', fn (Blueprint $t) => $t->unsignedBigInteger('reply_to_id')->nullable());
        DB::table('messages')->insert(['id' => 3, 'conversation_id' => $conversation->id, 'user_id' => $this->client->id, 'body' => 'Great', 'reply_to_id' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $asSeenBy = function (User $viewer) {
            Sanctum::actingAs($viewer);
            $this->app->forgetScopedInstances();

            return MessageResource::collection(Message::with(['user', 'replyTo.user'])->orderBy('id')->get())
                ->response()->getData(true)['data'];
        };

        // The buyer: their own message is theirs, the agent's is from Filipinohomes (same account id, its name and number).
        [$own, $reply, $answer] = $asSeenBy($this->client);
        $this->assertSame('Filipinohomes', $answer['reply_to']['user']['name']);
        $this->assertSame('Ana Reyes', $asSeenBy($this->designated)[2]['reply_to']['user']['name']);
        $this->assertSame('Maria Santos', $own['user']['name']);
        $this->assertSame([$this->designated->id, 'Filipinohomes', '(+63) 977-815-0888', true], [$reply['user']['id'], $reply['user']['name'], $reply['user']['mobile_no'], $reply['user']['is_filipinohomes']]);
        $this->assertStringNotContainsString('Ana', json_encode($reply));

        // The Designated Agent (and anyone else) reads the real names.
        $this->assertSame('Ana Reyes', $asSeenBy($this->designated)[1]['user']['name']);

        $contact = app(FilipinohomesContact::class);
        $this->assertTrue($contact->hidesAgentFrom($conversation->id, $this->client->id));
        $this->assertFalse($contact->hidesAgentFrom($conversation->id, $this->designated->id));
        // The inactive owner too: the chat's listing agent is Filipinohomes for the buyer.
        $this->assertTrue($contact->agentSide($conversation->id, $this->owner->id));

        // An inquiry that was not forwarded is left as it is.
        $kept = $this->inquiry(listingId: 8);
        $this->assertFalse($contact->hidesAgentFrom($kept->id, $this->client->id));
    }

    public function test_a_page_of_listing_cards_is_flagged_at_once_and_only_from_what_is_loaded(): void
    {
        Schema::table('listings', fn (Blueprint $t) => $t->unsignedBigInteger('agent_id')->nullable());
        DB::table('listings')->update(['agent_id' => (int) DB::table('agents')->where('user_id', $this->owner->id)->value('id')]);
        $page = fn () => Listing::with(['agent.user' => fn ($q) => $q->withMax('loginLogs', 'logged_in_at'), 'property.barangay'])->orderBy('id')->get();
        $flags = function () use ($page): array {
            $listings = $page();
            app(DesignatedAgent::class)->flagCards($listings);

            return $listings->mapWithKeys(fn ($l) => [$l->id => (bool) $l->getAttribute('contact_filipinohomes')])->all();
        };

        // Talisay (7) has a Designated Agent and Juan is inactive; nobody covers Mandaue (8) or Lapu-Lapu (9).
        $this->assertSame([7 => true, 8 => false, 9 => false], $flags());
        // The same answers as the listing page's own check.
        foreach ($page() as $listing) {
            $this->assertSame(app(DesignatedAgent::class)->forwardsListing($listing), $flags()[$listing->id]);
        }

        // An owner on a team keeps their cards where teams are excluded (the default).
        DB::table('team_agents')->insert(['team_id' => 1, 'agent_id' => DB::table('agents')->where('user_id', $this->owner->id)->value('id'), 'status' => 'active']);
        $this->assertSame([7 => false, 8 => false, 9 => false], $flags());
        DB::table('team_agents')->delete();

        // Active again: their own name.
        DB::table('login_logs')->where('user_id', $this->owner->id)->update(['logged_in_at' => now()->subDays(2)]);
        $this->assertSame([7 => false, 8 => false, 9 => false], $flags());

        // Cards whose relations were not loaded are left alone (nothing is loaded card by card).
        DB::table('login_logs')->where('user_id', $this->owner->id)->update(['logged_in_at' => now()->subDays(40)]);
        $bare = Listing::orderBy('id')->get();
        app(DesignatedAgent::class)->flagCards($bare);
        $this->assertFalse($bare->contains(fn ($l) => $l->getAttribute('contact_filipinohomes')));
    }

    public function test_a_deactivated_agents_listings_stay_up_under_filipinohomes_and_their_buyers_are_forwarded(): void
    {
        Schema::table('listings', function (Blueprint $t) {
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->string('visibility')->default('public');
        });
        $ownerAgentId = (int) DB::table('agents')->where('user_id', $this->owner->id)->value('id');
        DB::table('listings')->update(['agent_id' => $ownerAgentId]);
        DB::table('listings')->where('id', 9)->update(['visibility' => 'private']);
        $onTheWebsite = fn () => Listing::publiclyListed()->orderBy('id')->pluck('id')->all();

        // Deactivated (away too long): the public listings stay on the website, the private one stays off it.
        DB::table('agents')->where('id', $ownerAgentId)->update(['status' => 'deactivated']);
        $this->assertSame([7, 8], $onTheWebsite());
        // The statuses an admin sets about the person still take everything down.
        foreach (['inactive', 'resigned', 'terminated'] as $status) {
            DB::table('agents')->where('id', $ownerAgentId)->update(['status' => $status]);
            $this->assertSame([], $onTheWebsite(), $status);
        }
        DB::table('agents')->where('id', $ownerAgentId)->update(['status' => 'deactivated']);

        // They signed in yesterday (a locked-out sign-in still counts as seen): deactivated is away all the same, so
        // the buyer on the Talisay listing goes to its Designated Agent.
        DB::table('login_logs')->where('user_id', $this->owner->id)->update(['logged_in_at' => now()->subDay()]);
        $this->owner->forceFill(['last_online_at' => now()->subDay()])->save();
        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));

        // The public sees Filipinohomes on every one of their listings: Talisay (forwarded) and Mandaue (nobody is
        // designated there, so the inquiry stays, but the agent cannot answer by name either).
        $contact = fn (int $id) => app(DesignatedAgent::class)->contactIsFilipinohomes(Listing::findOrFail($id));
        $this->assertTrue($contact(7));
        $this->assertTrue($contact(8));
        $this->assertFalse(app(DesignatedAgent::class)->forwardsListing(Listing::findOrFail(8)));
        $cards = Listing::with(['agent.user', 'property.barangay'])->whereIn('id', [7, 8])->orderBy('id')->get();
        app(DesignatedAgent::class)->flagCards($cards);
        $this->assertSame([true, true], $cards->map(fn ($l) => (bool) $l->getAttribute('contact_filipinohomes'))->all());

        // ... and in the chat of an inquiry that stayed with them.
        $kept = $this->inquiry(listingId: 8);
        $this->assertNull($this->forward($kept));
        $this->assertTrue(app(FilipinohomesContact::class)->hidesAgentFrom($kept->id, $this->client->id));

        // Switched back on, and active: their own name again.
        DB::table('agents')->where('id', $ownerAgentId)->update(['status' => 'active']);
        $this->app->forgetScopedInstances();
        $this->assertFalse($contact(8));
        $this->assertFalse(app(FilipinohomesContact::class)->hidesAgentFrom($kept->id, $this->client->id));
    }

    public function test_the_inactive_agent_leaves_the_chat(): void
    {
        $conversation = $this->inquiry();
        DB::table('conversation_users')->insert(['conversation_id' => $conversation->id, 'user_id' => $this->owner->id]);

        $this->forward($conversation);

        $this->assertFalse(DB::table('conversation_users')->where('user_id', $this->owner->id)->exists());
    }

    public function test_an_active_agent_keeps_their_inquiry(): void
    {
        DB::table('login_logs')->where('user_id', $this->owner->id)->update(['logged_in_at' => now()->subDays(2)]);
        $conversation = $this->inquiry();

        $this->assertNull($this->forward($conversation));
        $this->assertSame($this->owner->id, (int) $conversation->fresh()->agent_user_id);
        $this->assertSame(0, DB::table('inquiry_reassignments')->count());
        Mail::assertNothingSent();
    }

    public function test_recent_activity_without_a_login_still_counts_as_active(): void
    {
        $this->owner->forceFill(['last_online_at' => now()->subDays(3)])->save();

        $this->assertNull($this->forward($this->inquiry()));
    }

    public function test_an_agent_who_never_logged_in_is_inactive(): void
    {
        DB::table('login_logs')->where('user_id', $this->owner->id)->delete();

        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));
    }

    public function test_the_inactive_days_are_its_own_not_the_assistants(): void
    {
        // The assistant's own days do not count here.
        Setting::set(InquiryAiReplyService::SETTINGS_KEY, json_encode([...InquiryAiReplyService::DEFAULTS, 'inactive_agent_days' => 60]));
        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));

        // This page's days do: 60 days, and 40 days without a login is not inactive.
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]], 'inactive_days' => 60]);
        $this->assertNull($this->forward($this->inquiry()));
    }

    public function test_nothing_is_forwarded_without_a_designated_agent(): void
    {
        $this->settings(['agents' => [], 'other_cities_user_id' => null]);

        $this->assertNull($this->forward($this->inquiry()));
    }

    public function test_a_designated_agent_who_cannot_take_inquiries_is_skipped(): void
    {
        // Inactive themself.
        DB::table('login_logs')->where('user_id', $this->designated->id)->update(['logged_in_at' => now()->subDays(45)]);
        $this->assertNull($this->forward($this->inquiry()));

        // Active, but their agent account is not.
        DB::table('login_logs')->where('user_id', $this->designated->id)->update(['logged_in_at' => now()->subDay()]);
        DB::table('agents')->where('user_id', $this->designated->id)->update(['status' => 'deactivated']);
        $this->assertNull($this->forward($this->inquiry()));
    }

    public function test_direct_messages_and_agent_to_agent_inquiries_stay(): void
    {
        $this->assertNull($this->forward($this->inquiry('agent')));

        $otherAgent = $this->agentUser('Pedro', 'Cruz', 'pedro@example.com', loggedInDaysAgo: 1);
        $this->assertNull($this->forward($this->inquiry('listing', $otherAgent)));

        $this->assertSame(0, DB::table('inquiry_reassignments')->count());
    }

    public function test_each_city_goes_to_its_own_designated_agent(): void
    {
        $ben = $this->agentUser('Ben', 'Santos', 'ben@example.com', loggedInDaysAgo: 1);
        $this->settings(['agents' => [
            ['user_id' => $this->designated->id, 'city_ids' => [10]],
            ['user_id' => $ben->id, 'city_ids' => [11]],
        ]]);

        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));
        $this->assertSame($ben->id, $this->forward($this->inquiry(listingId: 8)));
    }

    public function test_a_city_nobody_covers_goes_to_the_all_other_cities_agent_or_stays(): void
    {
        // Lapu-Lapu is nobody's: without an all-other-cities agent it stays with its owner.
        $this->assertNull($this->forward($this->inquiry(listingId: 9)));

        $carla = $this->agentUser('Carla', 'Lim', 'carla@example.com', loggedInDaysAgo: 1);
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]], 'other_cities_user_id' => $carla->id]);

        $this->assertSame($carla->id, $this->forward($this->inquiry(listingId: 9)));
        $this->assertStringContainsString('Forwarded to the Designated Agent for all other cities', DB::table('audits')->where('source', DesignatedAgent::AUDIT_SOURCE)->value('description'));
    }

    public function test_when_the_city_agent_cannot_take_it_the_all_other_cities_agent_does(): void
    {
        $carla = $this->agentUser('Carla', 'Lim', 'carla@example.com', loggedInDaysAgo: 1);
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]], 'other_cities_user_id' => $carla->id]);
        DB::table('agents')->where('user_id', $this->designated->id)->update(['status' => 'deactivated']);

        $this->assertSame($carla->id, $this->forward($this->inquiry()));
    }

    public function test_a_province_only_fills_the_picker_the_ticked_cities_decide(): void
    {
        $ben = $this->agentUser('Ben', 'Santos', 'ben@example.com', loggedInDaysAgo: 1);
        // Both picked Cebu: Ana ticked Talisay, Ben Mandaue. Nobody ticked Lapu-Lapu.
        $this->settings(['agents' => [
            ['user_id' => $this->designated->id, 'city_ids' => [10], 'province_ids' => [1]],
            ['user_id' => $ben->id, 'city_ids' => [11], 'province_ids' => [1]],
        ]]);

        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));
        $this->assertSame($ben->id, $this->forward($this->inquiry(listingId: 8)));
        $this->assertNull($this->forward($this->inquiry(listingId: 9)));
    }

    public function test_provinces_are_saved_and_shown_and_cities_are_still_required(): void
    {
        DB::table('provinces')->insert(['id' => 2, 'name' => 'Bohol']);
        $ben = $this->agentUser('Ben', 'Santos', 'ben@example.com', loggedInDaysAgo: 1);
        Sanctum::actingAs(User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x', 'role_id' => 1]));

        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [
                ['user_id' => $this->designated->id, 'province_ids' => [1], 'city_ids' => [10]],
                ['user_id' => $ben->id, 'province_ids' => [1, 2], 'city_ids' => [11, 12]],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('agents.0.provinces.0.name', 'Cebu')
            ->assertJsonPath('agents.1.provinces.1.name', 'Bohol')
            ->assertJsonPath('agents.1.cities.0.province', 'Cebu');

        // A province with every city unticked is not enough.
        $this->putJson('/api/admin/inquiries/designated-agent', ['agents' => [['user_id' => $ben->id, 'province_ids' => [2], 'city_ids' => []]]])
            ->assertStatus(422)->assertJsonPath('message', 'Pick at least one city (or a province), or All cities, for each Designated Agent.');

        $this->putJson('/api/admin/inquiries/designated-agent', ['agents' => [['user_id' => $ben->id, 'province_ids' => [999], 'city_ids' => [10]]]])->assertStatus(422);
    }

    public function test_one_city_can_be_split_by_listing_category(): void
    {
        $ben = $this->agentUser('Ben', 'Santos', 'ben@example.com', loggedInDaysAgo: 1);
        // Talisay: Ana takes For Sale, Ben For Rent. Nobody takes its Foreclosed listings.
        $this->settings(['agents' => [
            ['user_id' => $this->designated->id, 'city_ids' => [10], 'category_ids' => [1]],
            ['user_id' => $ben->id, 'city_ids' => [10], 'category_ids' => [2]],
        ]]);

        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));
        $this->assertStringContainsString('Forwarded to the Designated Agent for Talisay City (For Sale)', DB::table('audits')->where('source', DesignatedAgent::AUDIT_SOURCE)->value('description'));

        DB::table('listings')->where('id', 7)->update(['category_id' => 2]);
        $this->assertSame($ben->id, $this->forward($this->inquiry()));

        DB::table('listings')->where('id', 7)->update(['category_id' => 3]);
        $this->assertNull($this->forward($this->inquiry()));
    }

    public function test_the_all_other_cities_agent_can_take_only_some_categories(): void
    {
        $carla = $this->agentUser('Carla', 'Lim', 'carla@example.com', loggedInDaysAgo: 1);
        $this->settings(['agents' => [], 'other_cities_user_id' => $carla->id, 'other_cities_category_ids' => [2]]);

        // Lapu-Lapu's listing is For Sale: Carla takes only For Rent, so it stays.
        $this->assertNull($this->forward($this->inquiry(listingId: 9)));
        // Mandaue's is For Rent: hers.
        $this->assertSame($carla->id, $this->forward($this->inquiry(listingId: 8)));
    }

    public function test_categories_are_saved_and_a_city_is_refused_only_when_categories_overlap(): void
    {
        $ben = $this->agentUser('Ben', 'Santos', 'ben@example.com', loggedInDaysAgo: 1);
        $carla = $this->agentUser('Carla', 'Lim', 'carla@example.com', loggedInDaysAgo: 1);
        Sanctum::actingAs(User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x', 'role_id' => 1]));

        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [
                ['user_id' => $this->designated->id, 'city_ids' => [10], 'category_ids' => [1, 4]],
                ['user_id' => $ben->id, 'city_ids' => [10], 'category_ids' => [2]],
                ['user_id' => $carla->id, 'all_cities' => true, 'category_ids' => [3]],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('categories.3.name', 'Assume Balance')
            ->assertJsonPath('agents.0.categories.1.name', 'Assume Balance')
            ->assertJsonPath('agents.1.categories.0.name', 'For Rent')
            ->assertJsonPath('other_cities.categories.0.name', 'Foreclosed');

        // Ben's For Rent and For Sale meet Ana's For Sale in Talisay.
        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [
                ['user_id' => $this->designated->id, 'city_ids' => [10], 'category_ids' => [1]],
                ['user_id' => $ben->id, 'city_ids' => [10], 'category_ids' => [1, 2]],
            ],
        ])->assertStatus(422)->assertJsonPath('message', 'Talisay City is given to two agents for the same category. Each city can have one Designated Agent per category.');

        // No category is every category: it meets any other.
        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [
                ['user_id' => $this->designated->id, 'city_ids' => [10]],
                ['user_id' => $ben->id, 'city_ids' => [10], 'category_ids' => [2]],
            ],
        ])->assertStatus(422);
    }

    public function test_each_agent_can_have_their_own_inactive_days_and_team_rule(): void
    {
        $ben = $this->agentUser('Ben', 'Santos', 'ben@example.com', loggedInDaysAgo: 1);
        // Juan last logged in 40 days ago. The page says 30 days; Ben's own rule for Mandaue says 60.
        $this->settings(['agents' => [
            ['user_id' => $this->designated->id, 'city_ids' => [10]],
            ['user_id' => $ben->id, 'city_ids' => [11], 'inactive_days' => 60],
        ]]);

        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));
        $this->assertNull($this->forward($this->inquiry(listingId: 8)));

        // Juan on a team. The page excludes team members (the default); Ana's own rule includes them.
        $agentId = (int) DB::table('agents')->where('user_id', $this->owner->id)->value('id');
        DB::table('team_agents')->insert(['team_id' => 1, 'agent_id' => $agentId, 'status' => 'active']);
        $this->settings(['agents' => [
            ['user_id' => $this->designated->id, 'city_ids' => [10], 'exclude_team_members' => false],
            ['user_id' => $ben->id, 'city_ids' => [11]],
        ]]);

        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));
        $this->assertNull($this->forward($this->inquiry(listingId: 8)));
    }

    public function test_a_rows_own_rule_is_saved_and_left_out_means_the_pages(): void
    {
        $carla = $this->agentUser('Carla', 'Lim', 'carla@example.com', loggedInDaysAgo: 1);
        Sanctum::actingAs(User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x', 'role_id' => 1]));

        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [
                ['user_id' => $this->designated->id, 'city_ids' => [10], 'inactive_days' => 90, 'exclude_team_members' => false],
                ['user_id' => $carla->id, 'all_cities' => true, 'inactive_days' => 45],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('agents.0.inactive_days', 90)
            ->assertJsonPath('agents.0.exclude_team_members', false)
            ->assertJsonPath('other_cities.inactive_days', 45)
            ->assertJsonPath('other_cities.exclude_team_members', null)
            ->assertJsonPath('inactive_days', 30);

        $this->putJson('/api/admin/inquiries/designated-agent', ['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]]])
            ->assertOk()
            ->assertJsonPath('agents.0.inactive_days', null)
            ->assertJsonPath('agents.0.exclude_team_members', null);
    }

    public function test_an_owner_on_a_team_keeps_their_inquiries_when_teams_are_excluded(): void
    {
        $agentId = (int) DB::table('agents')->where('user_id', $this->owner->id)->value('id');
        DB::table('team_agents')->insert(['team_id' => 1, 'agent_id' => $agentId, 'status' => 'active']);

        // On (the default): kept with the owner.
        $this->assertNull($this->forward($this->inquiry()));

        // Off: forwarded like anyone else's.
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]], 'exclude_team_members' => false]);
        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));

        // Back on: a membership that is no longer active does not count.
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]], 'exclude_team_members' => true]);

        DB::table('team_agents')->update(['status' => 'inactive']);
        $this->assertSame($this->designated->id, $this->forward($this->inquiry()));
    }

    public function test_a_city_given_to_two_agents_is_refused(): void
    {
        $ben = $this->agentUser('Ben', 'Santos', 'ben@example.com', loggedInDaysAgo: 1);
        Sanctum::actingAs(User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x', 'role_id' => 1]));

        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [['user_id' => $this->designated->id, 'city_ids' => [10, 11]], ['user_id' => $ben->id, 'city_ids' => [11]]],
        ])->assertStatus(422)->assertJsonPath('message', 'Mandaue City is given to two agents for the same category. Each city can have one Designated Agent per category.');
    }

    public function test_the_page_saves_its_own_settings_and_leaves_the_assistants_alone(): void
    {
        Setting::set(InquiryAiReplyService::SETTINGS_KEY, json_encode([...InquiryAiReplyService::DEFAULTS, 'enabled' => true, 'inactive_agent_days' => 30]));
        $this->settings(['agents' => []]);
        $carla = $this->agentUser('Carla', 'Lim', 'carla@example.com', loggedInDaysAgo: 1);
        Sanctum::actingAs(User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x', 'role_id' => 1]));

        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [['user_id' => $this->designated->id, 'city_ids' => [10, 11]], ['user_id' => $carla->id, 'all_cities' => true]],
            'inactive_days' => 20,
            'exclude_team_members' => true,
        ])
            ->assertOk()
            ->assertJsonPath('agents.0.name', 'Ana Reyes')
            ->assertJsonPath('agents.0.available', true)
            ->assertJsonPath('agents.0.cities.0.label', 'Talisay City, Cebu')
            ->assertJsonPath('agents.0.cities.1.label', 'Mandaue City, Cebu')
            ->assertJsonPath('other_cities.name', 'Carla Lim')
            ->assertJsonPath('inactive_days', 20)
            ->assertJsonPath('exclude_team_members', true);

        $assistant = app(InquiryAiReplyService::class)->settings();
        $this->assertTrue($assistant['enabled']);
        $this->assertSame(30, $assistant['inactive_agent_days']);

        // Not an agent: refused. An agent with no cities and not All cities: refused. Two with All cities: refused.
        $this->putJson('/api/admin/inquiries/designated-agent', ['agents' => [['user_id' => $this->client->id, 'all_cities' => true]]])->assertStatus(422);
        $this->putJson('/api/admin/inquiries/designated-agent', ['agents' => [['user_id' => $carla->id, 'city_ids' => []]]])->assertStatus(422);
        $this->putJson('/api/admin/inquiries/designated-agent', ['agents' => [['user_id' => $carla->id, 'all_cities' => true], ['user_id' => $this->designated->id, 'all_cities' => true]]])
            ->assertStatus(422)->assertJsonPath('message', 'Only one agent can have All cities.');

        // Cleared.
        $this->putJson('/api/admin/inquiries/designated-agent', ['agents' => []])
            ->assertOk()
            ->assertJsonPath('agents', [])
            ->assertJsonPath('other_cities', null)
            ->assertJsonPath('inactive_days', 20);
    }

    public function test_the_page_lists_forwarded_inquiries_and_whether_they_were_answered(): void
    {
        $conversation = $this->inquiry();
        $this->forward($conversation);
        Carbon::setTestNow(now()->addHour());
        DB::table('messages')->insert(['conversation_id' => $conversation->id, 'user_id' => $this->designated->id, 'body' => 'Hi!', 'created_at' => now(), 'updated_at' => now()]);

        Sanctum::actingAs(User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x', 'role_id' => 1]));

        $this->getJson('/api/admin/inquiries/designated-agent')
            ->assertOk()
            ->assertJsonPath('totals.all', 1)
            ->assertJsonPath('forwarded.0.listing', '3BR House in Talisay')
            ->assertJsonPath('forwarded.0.city', 'Talisay City')
            ->assertJsonPath('forwarded.0.province', 'Cebu')
            ->assertJsonPath('forwarded.0.category', 'For Sale')
            ->assertJsonPath('forwarded.0.client', 'Maria Santos')
            ->assertJsonPath('forwarded.0.from_agent', 'Juan Dela Cruz')
            ->assertJsonPath('forwarded.0.to_agent', 'Ana Reyes')
            ->assertJsonPath('forwarded.0.replied', true);
    }

    public function test_the_designated_agent_is_told_whose_buyer_this_is(): void
    {
        // The note, with their first name; the page can change it, and a blank note is none.
        $this->assertSame('Dear Ana, a buyer is referred to you by Anthony Leuterio.', app(DesignatedAgent::class)->noteFor($this->designated->id));
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]], 'agent_note' => 'Hi {agent}, a buyer from Sir Anthony.']);
        $this->assertSame('Hi Ana, a buyer from Sir Anthony.', app(DesignatedAgent::class)->noteFor($this->designated->id));
        $this->settings(['agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]], 'agent_note' => '  ']);
        $this->assertNull(app(DesignatedAgent::class)->noteFor($this->designated->id));

        // The email: referred to them, not "your listing", opening with the note.
        $mail = new MessageNotificationMailer(
            sender: $this->client, receiver: $this->designated, message: '', slug: '3br-house-in-talisay-5',
            roleName: 'agent', listing: null, agentUserId: $this->designated->id, showListingOwner: false,
            perspective: 'agent', referred: true, referralNote: 'Dear Ana, this is a buyer from Anthony Leuterio.',
        );
        $html = $mail->render();
        $this->assertStringContainsString('A buyer referred to you', $html);
        $this->assertStringContainsString('Dear Ana, this is a buyer from Anthony Leuterio.', $html);
        $this->assertStringNotContainsString('New inquiry on your listing', $html);

        // The text: the note first, and not "your Listing".
        $text = app(InquirySmsNotifier::class)->text(null, 5, 'Dear Ana, this is a buyer from Anthony Leuterio.', true);
        $this->assertStringStartsWith('Dear Ana, this is a buyer from Anthony Leuterio.', $text);
        $this->assertStringContainsString('A buyer referred to you in Filipinohomes', $text);
        $this->assertStringNotContainsString('your Listing', $text);
    }

    public function test_the_note_is_saved_from_the_page(): void
    {
        Sanctum::actingAs(User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x', 'role_id' => 1]));

        $this->getJson('/api/admin/inquiries/designated-agent')->assertJsonPath('agent_note', DesignatedAgent::DEFAULT_NOTE);
        $this->putJson('/api/admin/inquiries/designated-agent', [
            'agents' => [['user_id' => $this->designated->id, 'city_ids' => [10]]],
            'agent_note' => 'Hi {agent}, a buyer from Sir Anthony.',
        ])->assertOk()->assertJsonPath('agent_note', 'Hi {agent}, a buyer from Sir Anthony.');
    }

    public function test_only_admins_open_the_page(): void
    {
        Sanctum::actingAs($this->designated);

        $this->getJson('/api/admin/inquiries/designated-agent')->assertForbidden();
    }
}
