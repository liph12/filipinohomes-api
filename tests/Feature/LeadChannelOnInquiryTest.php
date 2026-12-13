<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ChannelMatcher;
use App\Support\LeadChannel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * Where an inquiry came from: the channel the browser reports (or, failing that, the visits log) is saved on the chat. It
 * must never get in the way of the inquiry itself, so a host without the columns, a malformed payload and a second inquiry on
 * the same chat all still go through, and a chat keeps the first channel it was given.
 */
class LeadChannelOnInquiryTest extends TestCase
{
    use CreatesAuthTables;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'admin'],
            ['id' => 2, 'name' => 'agent'],
            ['id' => 3, 'name' => 'client'],
        ]);
        Schema::table('users', fn (Blueprint $t) => $t->string('visitor_id', 64)->nullable());

        // The chats table as it was before this change; the real migration adds the new columns.
        Schema::create('chats', function (Blueprint $t) {
            $t->id();
            $t->string('type');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('type_id');
            $t->string('source')->nullable();
            $t->string('origin_country')->nullable();
            $t->string('origin_region')->nullable();
            $t->string('origin_city')->nullable();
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
            $t->timestamp('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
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
            $t->unsignedBigInteger('reply_to_id')->nullable();
            $t->string('type')->default('text');
            $t->text('body')->nullable();
            $t->json('attachments')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
        });
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->longText('value')->nullable();
            $t->timestamps();
        });
        Schema::create('listings', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('blocked_users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('blocked_user_id');
            $t->unsignedBigInteger('agent_user_id')->nullable();
            $t->string('scope')->default('per_agent');
            $t->timestamps();
        });
        (require database_path('migrations/2026_06_10_000002_create_visits_table.php'))->up();
        (require database_path('migrations/2026_06_14_000001_add_geo_to_visits_table.php'))->up();
        (require database_path('migrations/2026_12_13_000005_add_lead_channel_to_chats.php'))->up();
        LeadChannel::forget();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00', 'Asia/Manila'));

        $this->client = User::forceCreate(['name' => 'Lead Client', 'email' => 'lead@example.com', 'password' => 'x', 'role_id' => 3, 'visitor_id' => 'vid-lead']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        LeadChannel::forget();
        parent::tearDown();
    }

    /** A "Message me" inquiry to a fresh agent (the lead step is the same for every chat type). */
    private function inquire(array $extra = [], ?User $as = null, ?User $agent = null)
    {
        $agent ??= User::forceCreate(['name' => 'Agent '.uniqid(), 'email' => uniqid().'@agents.test', 'password' => 'x', 'role_id' => 2]);
        Sanctum::actingAs($as ?? $this->client);

        return $this->postJson('/api/chats', array_merge([
            'type' => 'agent',
            'type_id' => $agent->id,
            'target_user_id' => $agent->id,
            'message' => 'Is this still available?',
        ], $extra));
    }

    private function chat(): object
    {
        return DB::table('chats')->orderByDesc('id')->first();
    }

    private function touch(array $over = []): array
    {
        return array_merge(['utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null, 'click_id' => null, 'referrer_host' => null, 'landing_path' => '/', 'at' => now()->toIso8601String()], $over);
    }

    // ── From the browser ────────────────────────────────────────────────────

    public function test_the_last_outside_arrival_is_the_channel_and_the_first_is_kept_beside_it(): void
    {
        $response = $this->inquire(['lead' => [
            'visitor_id' => 'vid-lead',
            'first' => $this->touch(['click_id' => 'gclid', 'at' => now()->subDays(9)->toIso8601String()]),
            'last' => $this->touch(['referrer_host' => 'chatgpt.com', 'landing_path' => '/cebu/condo-x?utm_x=1']),
        ]])->assertSuccessful();

        $chat = $this->chat();
        $this->assertSame('chatgpt', $chat->lead_channel);
        $this->assertSame('google', $chat->lead_first_channel);

        $detail = json_decode($chat->lead_detail, true);
        $this->assertSame('browser', $detail['via']);
        $this->assertSame('vid-lead', $detail['visitor_id']);
        $this->assertSame('chatgpt.com', $detail['last']['referrer_host']);
        $this->assertSame('/cebu/condo-x', $detail['last']['landing_path']);   // no query string

        // The same request's answer carries it, without a second read.
        $response->assertJsonPath('data.lead_channel', 'chatgpt')->assertJsonPath('data.lead_channel_label', 'ChatGPT');
        $this->assertArrayNotHasKey('lead_detail', $response->json('data'));
    }

    public function test_a_click_id_a_utm_tag_and_a_referrer_each_read_as_their_channel(): void
    {
        $cases = [
            ['last' => $this->touch(['click_id' => 'gclid']), 'channel' => 'google', 'campaign' => null],
            ['last' => $this->touch(['click_id' => 'fbclid']), 'channel' => 'facebook', 'campaign' => null],
            ['last' => $this->touch(['utm_source' => 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => 'december-sale']), 'channel' => 'facebook', 'campaign' => 'december-sale'],
            ['last' => $this->touch(['utm_source' => 'chatgpt.com']), 'channel' => 'chatgpt', 'campaign' => null],
            ['last' => $this->touch(['referrer_host' => 'l.instagram.com']), 'channel' => 'instagram', 'campaign' => null],
            ['last' => $this->touch(['referrer_host' => 'www.google.com.ph']), 'channel' => 'google', 'campaign' => null],
            ['last' => $this->touch(['referrer_host' => 'some-blog.example']), 'channel' => 'referral', 'campaign' => null],
            ['last' => $this->touch(), 'channel' => 'direct', 'campaign' => null],
        ];

        foreach ($cases as $i => $case) {
            $this->inquire(['lead' => ['last' => $case['last']]])->assertSuccessful();
            $chat = $this->chat();

            $this->assertSame($case['channel'], $chat->lead_channel, "case {$i}");
            $this->assertSame($case['campaign'], $chat->lead_campaign, "case {$i}");
        }
    }

    public function test_a_last_touch_over_thirty_days_old_reads_as_direct_but_the_first_stays(): void
    {
        $this->inquire(['lead' => [
            'first' => $this->touch(['click_id' => 'fbclid', 'at' => now()->subDays(60)->toIso8601String()]),
            'last' => $this->touch(['click_id' => 'fbclid', 'at' => now()->subDays(45)->toIso8601String()]),
        ]])->assertSuccessful();

        $chat = $this->chat();
        $this->assertSame('direct', $chat->lead_channel);
        $this->assertSame('facebook', $chat->lead_first_channel);

        // Thirty days exactly still counts.
        $this->inquire(['lead' => ['last' => $this->touch(['click_id' => 'fbclid', 'at' => now()->subDays(29)->toIso8601String()])]])->assertSuccessful();
        $this->assertSame('facebook', $this->chat()->lead_channel);
    }

    public function test_our_own_site_is_not_an_outside_arrival(): void
    {
        $this->inquire(['lead' => ['last' => $this->touch(['referrer_host' => 'www.filipinohomes.com'])]])->assertSuccessful();

        $this->assertSame('direct', $this->chat()->lead_channel);
    }

    public function test_a_bare_host_reads_right_because_it_is_given_a_scheme_first(): void
    {
        // ChannelMatcher reads the host out of a full address; handed "chatgpt.com" on its own it sees a path and says direct.
        $this->assertSame('direct', ChannelMatcher::resolve(null, null, 'chatgpt.com'));

        $found = LeadChannel::fromPayload(['last' => $this->touch(['referrer_host' => 'chatgpt.com'])]);

        $this->assertSame('chatgpt', $found['channel']);
    }

    public function test_every_value_is_cleaned_before_it_is_kept(): void
    {
        $this->inquire(['lead' => [
            'visitor_id' => 'vid lead; DROP TABLE chats',
            'last' => [
                'referrer_host' => 'https://www.google.com/search?q=secret-search&hl=en',
                'landing_path' => '/listing/abc?token=SECRET123#frag',
                'utm_source' => str_repeat('x', 500),
                'utm_campaign' => "line\nbreak\x00",
                'click_id' => 'not a click id!',
                'at' => now()->toIso8601String(),
            ],
        ]])->assertSuccessful();

        $chat = $this->chat();
        $raw = (string) $chat->lead_detail;

        $this->assertStringNotContainsString('secret-search', $raw);
        $this->assertStringNotContainsString('SECRET123', $raw);
        $this->assertStringNotContainsString('DROP TABLE', $raw);
        $detail = json_decode($raw, true);
        $this->assertSame('www.google.com', $detail['last']['referrer_host']);
        $this->assertSame('/listing/abc', $detail['last']['landing_path']);
        $this->assertSame(128, mb_strlen($detail['last']['utm_source']));
        $this->assertSame('line break', $chat->lead_campaign);
        $this->assertArrayNotHasKey('click_id', $detail['last']);
        $this->assertArrayNotHasKey('visitor_id', $detail);
    }

    public function test_a_malformed_lead_is_ignored_and_the_inquiry_still_goes_through(): void
    {
        foreach ([
            'garbage',
            ['first' => 'x', 'last' => [['nested']], 'visitor_id' => ['a']],
            ['last' => ['utm_source' => ['a', 'b'], 'referrer_host' => ['x'], 'at' => 'not a date']],
            [],
            12345,
        ] as $lead) {
            $this->inquire(['lead' => $lead])->assertSuccessful();
        }

        $this->assertSame(5, DB::table('chats')->count());
        // Nothing usable in any of them, and no visits to ask: not recorded.
        $this->assertSame(0, DB::table('chats')->whereNotNull('lead_channel')->count());
    }

    // ── From the visits log ─────────────────────────────────────────────────

    private function visit(string $channel, string $daysAgo, array $over = []): void
    {
        DB::table('visits')->insert(array_merge([
            'visitor_id' => 'vid-lead',
            'channel' => $channel,
            'utm_source' => null,
            'referrer' => null,
            'landing_path' => '/',
            'created_at' => now()->subDays((int) $daysAgo)->toDateTimeString(),
        ], $over));
    }

    public function test_with_nothing_from_the_browser_the_visits_log_answers(): void
    {
        $this->visit('google', '12');
        $this->visit('direct', '8');
        $this->visit('chatgpt', '2', ['utm_source' => 'chatgpt.com', 'utm_campaign' => 'answer']);

        $this->inquire()->assertSuccessful();

        $chat = $this->chat();
        $this->assertSame('chatgpt', $chat->lead_channel);
        $this->assertSame('google', $chat->lead_first_channel);
        $this->assertSame('answer', $chat->lead_campaign);
        $this->assertSame('visits', json_decode($chat->lead_detail, true)['via']);
    }

    public function test_the_visits_of_the_signed_in_account_count_too(): void
    {
        $this->visit('facebook', '3', ['visitor_id' => 'another-device', 'user_id' => $this->client->id]);

        $this->inquire()->assertSuccessful();

        $this->assertSame('facebook', $this->chat()->lead_channel);
    }

    public function test_visits_from_our_own_pages_say_nothing(): void
    {
        $this->visit('facebook', '10');
        // A new tab opened from one of our pages used to report that page as the referrer, stored as "referral".
        $this->visit('referral', '1', ['referrer' => 'https://filipinohomes.com/cebu/condo-x']);

        $this->inquire()->assertSuccessful();
        $this->assertSame('facebook', $this->chat()->lead_channel);

        // With only such rows (and plain direct ones) there is nothing to say but direct.
        DB::table('visits')->delete();
        DB::table('chats')->delete();
        $this->visit('referral', '1', ['referrer' => 'https://www.filipinohomes.com/']);
        $this->visit('direct', '2');

        $this->inquire()->assertSuccessful();
        $this->assertSame('direct', $this->chat()->lead_channel);
    }

    public function test_a_visit_with_a_click_id_keeps_its_channel_even_with_our_own_referrer(): void
    {
        // fbclid wins over the referrer when the channel is worked out, so the row is a real Facebook arrival.
        $this->visit('facebook', '1', ['referrer' => 'https://filipinohomes.com/']);

        $this->inquire()->assertSuccessful();

        $this->assertSame('facebook', $this->chat()->lead_channel);
    }

    public function test_the_visits_log_ignores_what_happened_after_the_inquiry(): void
    {
        $this->visit('google', '5');
        $this->visit('tiktok', '-2');   // dated in the future relative to "now"

        $found = LeadChannel::fromVisits('vid-lead', null, now());

        $this->assertSame('google', $found['channel']);
    }

    public function test_no_visit_and_no_payload_leaves_the_inquiry_not_recorded(): void
    {
        $this->inquire()->assertSuccessful();

        $this->assertNull($this->chat()->lead_channel);
    }

    // ── A chat keeps its first channel ──────────────────────────────────────

    public function test_a_second_inquiry_on_the_same_chat_keeps_the_original_channel(): void
    {
        $agent = User::forceCreate(['name' => 'Same Agent', 'email' => 'same@agents.test', 'password' => 'x', 'role_id' => 2]);

        $this->inquire(['lead' => ['last' => $this->touch(['click_id' => 'gclid'])]], agent: $agent)->assertSuccessful();
        $this->inquire(['lead' => ['last' => $this->touch(['referrer_host' => 'chatgpt.com'])]], agent: $agent)->assertSuccessful();

        $this->assertSame(1, DB::table('chats')->count());
        $this->assertSame('google', $this->chat()->lead_channel);
    }

    public function test_an_older_chat_with_no_channel_gets_one_when_the_client_writes_again(): void
    {
        $agent = User::forceCreate(['name' => 'Old Chat Agent', 'email' => 'old@agents.test', 'password' => 'x', 'role_id' => 2]);
        $this->inquire(agent: $agent)->assertSuccessful();
        $this->assertNull($this->chat()->lead_channel);

        $this->inquire(['lead' => ['last' => $this->touch(['utm_source' => 'facebook'])]], agent: $agent)->assertSuccessful();

        $this->assertSame('facebook', $this->chat()->lead_channel);
    }

    // ── Before the migration ────────────────────────────────────────────────

    public function test_a_host_without_the_columns_still_takes_the_inquiry(): void
    {
        (require database_path('migrations/2026_12_13_000005_add_lead_channel_to_chats.php'))->down();
        LeadChannel::forget();
        $this->assertFalse(Schema::hasColumn('chats', 'lead_channel'));

        $response = $this->inquire(['lead' => ['last' => $this->touch(['click_id' => 'gclid'])]])->assertSuccessful();

        $this->assertSame(1, DB::table('chats')->count());
        $response->assertJsonPath('data.lead_channel', null)->assertJsonPath('data.lead_channel_label', null);
    }

    public function test_the_migration_adds_and_removes_the_columns_and_can_run_twice(): void
    {
        $migration = require database_path('migrations/2026_12_13_000005_add_lead_channel_to_chats.php');
        $columns = ['lead_channel', 'lead_first_channel', 'lead_campaign', 'lead_detail'];

        $migration->up();   // already there: a second run changes nothing
        foreach ($columns as $c) {
            $this->assertTrue(Schema::hasColumn('chats', $c), $c);
        }

        $migration->down();
        foreach ($columns as $c) {
            $this->assertFalse(Schema::hasColumn('chats', $c), $c);
        }
        $migration->down();   // and a second removal is harmless
    }

    // ── The backfill ────────────────────────────────────────────────────────

    private function oldChat(User $user, string $createdAt): int
    {
        return DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => 1, 'user_id' => $user->id, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    public function test_the_backfill_dry_run_reports_coverage_and_writes_nothing(): void
    {
        $this->visit('google', '20');
        $this->visit('chatgpt', '4', ['utm_source' => 'chatgpt.com']);
        $withVisits = $this->oldChat($this->client, now()->subDay()->toDateTimeString());

        $stranger = User::forceCreate(['name' => 'No Visits', 'email' => 'none@example.com', 'password' => 'x', 'role_id' => 3, 'visitor_id' => 'vid-none']);
        $without = $this->oldChat($stranger, now()->subDay()->toDateTimeString());

        $this->artisan('inquiries:backfill-lead-channel', ['--dry-run' => true])
            ->expectsOutputToContain('looked at 2 inquiries without a channel')
            ->expectsOutputToContain('could be filled: 1')
            ->expectsOutputToContain('no visit on record')
            ->assertSuccessful();

        $this->assertNull(DB::table('chats')->where('id', $withVisits)->value('lead_channel'));
        $this->assertNull(DB::table('chats')->where('id', $without)->value('lead_channel'));
    }

    public function test_the_backfill_fills_from_the_visits_before_each_inquiry_and_leaves_the_rest(): void
    {
        $this->visit('google', '20');
        $this->visit('chatgpt', '4', ['utm_source' => 'chatgpt.com']);
        $this->visit('tiktok', '1', ['utm_source' => 'tiktok']);   // after the first inquiry below, before the second
        $early = $this->oldChat($this->client, now()->subDays(6)->toDateTimeString());
        $late = $this->oldChat($this->client, now()->toDateTimeString());

        $has = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => 2, 'user_id' => $this->client->id, 'lead_channel' => 'email', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('inquiries:backfill-lead-channel')->expectsOutputToContain('filled: 2')->assertSuccessful();

        $this->assertSame('google', DB::table('chats')->where('id', $early)->value('lead_channel'));    // only the Google visit is older than it
        $this->assertSame('tiktok', DB::table('chats')->where('id', $late)->value('lead_channel'));
        $this->assertSame('google', DB::table('chats')->where('id', $late)->value('lead_first_channel'));
        $this->assertSame('email', DB::table('chats')->where('id', $has)->value('lead_channel'));        // already had one: untouched
        $this->assertTrue(json_decode(DB::table('chats')->where('id', $early)->value('lead_detail'), true)['backfilled']);

        // A second run finds nothing left to do for those.
        $this->artisan('inquiries:backfill-lead-channel')->expectsOutputToContain('looked at 0 inquiries')->assertSuccessful();
    }

    public function test_the_backfill_waits_when_the_columns_are_missing(): void
    {
        (require database_path('migrations/2026_12_13_000005_add_lead_channel_to_chats.php'))->down();
        LeadChannel::forget();

        $this->artisan('inquiries:backfill-lead-channel')->expectsOutputToContain('Waiting for a database update')->assertSuccessful();
    }
}
