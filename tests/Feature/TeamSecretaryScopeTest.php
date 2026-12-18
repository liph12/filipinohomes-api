<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TeamSecretaries;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * What a team secretary may see outside the stale queue: the team's agents and their numbers, the team's listings
 * (read only), and direct messages with the team's agents. Everything is held to ONE team and read fresh.
 *
 * The shared fixture (seedExecutiveScenario()): team Alpha is a1 (leader) and a2, Bravo is a3 alone, a4 has no team.
 */
class TeamSecretaryScopeTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        TeamSecretaries::forgetReady();
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();

        DB::connection()->getPdo()->sqliteCreateFunction(
            'DATE_FORMAT',
            fn ($date, $format) => $date === null ? null : date(strtr((string) $format, ['%Y' => 'Y', '%m' => 'm']), (int) strtotime((string) $date)),
            2,
        );
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('reply_to_id')->nullable();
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
        });
        Schema::create('blocked_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('blocked_user_id');
            $table->unsignedBigInteger('agent_user_id')->nullable();
            $table->string('scope')->default('per_agent');
            $table->timestamps();
        });
        Schema::create('user_info', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->text('device')->nullable();
            $table->string('country')->default('Unknown');
            $table->string('state')->default('Unknown');
            $table->string('city')->default('Unknown');
            $table->timestamps();
        });
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::table('listings', function (Blueprint $table) {
            $table->boolean('is_featured')->default(false);
            $table->unsignedInteger('clicks')->default(0);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('hide_online_presence')->default(false);
        });
        Schema::table('property_attributes', fn (Blueprint $table) => $table->softDeletes());
        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('reviewed_by')->nullable();
        });
        Schema::table('chats', function (Blueprint $table) {
            foreach (['origin_country', 'origin_region', 'origin_city'] as $column) {
                $table->string($column)->nullable();
            }
        });
        (require database_path('migrations/2026_12_18_000001_create_team_secretaries_table.php'))->up();
        (require database_path('migrations/2026_12_18_000002_add_secretary_team_id_to_messages_table.php'))->up();
        TeamSecretaries::setEnabled(true);

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        $this->id['u2'] = (int) DB::table('agents')->where('id', $this->id['a2'])->value('user_id');
        $this->id['u4'] = (int) DB::table('agents')->where('id', $this->id['a4'])->value('user_id');

        $this->id['bea'] = $this->makeUser(self::SECRETARY, ['name' => 'Bea', 'email' => 'bea@example.com']);
        DB::table('team_secretaries')->insert([
            'team_id' => $this->id['alpha'], 'name' => 'Bea', 'email' => 'bea@example.com', 'user_id' => $this->id['bea'], 'status' => 'active',
            'live_email' => 'bea@example.com', 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function as(string $who): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->id[$who]));
    }

    // ── Agents and their numbers ────────────────────────────────────────────

    public function test_the_agents_list_is_the_team_whatever_the_page_asks_for(): void
    {
        $this->as('bea');

        $payload = json_encode(['exp' => time() + 600]);
        $guest = ['X-Guest-Token' => base64_encode($payload).'.'.hash_hmac('sha256', $payload, 'guest-secret')];
        $ids = fn (array $q) => collect($this->getJson('/api/agents?'.http_build_query($q + ['managed' => 1]), $guest)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->id['a1'], $this->id['a2']], $ids([]));
        $this->assertEqualsCanonicalizing([$this->id['a1'], $this->id['a2']], $ids(['region' => 'davao']));
        $this->assertSame([], $ids(['team_id' => $this->id['bravo']]), 'asking for another team returns nobody, never that team');
    }

    public function test_a_team_agents_numbers_open_but_not_their_sign_in_history(): void
    {
        $this->as('bea');

        $this->getJson('/api/agents/'.$this->id['a1'].'/statistics')->assertOk();
        $this->getJson('/api/agents/'.$this->id['a2'].'/statistics')->assertOk();
        $this->getJson('/api/agents/'.$this->id['a3'].'/statistics')->assertForbidden();
        $this->getJson('/api/agents/'.$this->id['a4'].'/statistics')->assertForbidden();

        $this->getJson('/api/agents/'.$this->id['a1'].'/activity?type=logins')->assertForbidden();
    }

    public function test_an_agent_who_leaves_the_team_closes_their_numbers_at_once(): void
    {
        $this->as('bea');
        $this->getJson('/api/agents/'.$this->id['a2'].'/statistics')->assertOk();

        DB::table('team_agents')->where('agent_id', $this->id['a2'])->where('team_id', $this->id['alpha'])->update(['status' => 'inactive']);

        $this->getJson('/api/agents/'.$this->id['a2'].'/statistics')->assertForbidden();
    }

    // ── Listings: read only ─────────────────────────────────────────────────

    public function test_the_audit_and_verify_surfaces_stay_closed(): void
    {
        $this->as('bea');

        $this->getJson('/api/listings/audit-queue')->assertForbidden();
        $this->patchJson('/api/listings/'.$this->id['L1'].'/verify', ['verification_status' => 'verified'])->assertForbidden();
        $this->assertNotSame('verified', DB::table('listings')->where('id', $this->id['L1'])->value('verification_status'));
    }

    public function test_the_listings_list_is_the_teams_own(): void
    {
        $this->as('bea');

        $response = $this->getJson('/api/all-listings?per_page=100');
        $response->assertOk();

        $listed = collect($response->json('data'))->pluck('id')->all();
        $mine = [$this->id['L1'], $this->id['L2'], $this->id['L3'], $this->id['L8'], $this->id['L9'], $this->id['L10']];

        $this->assertEqualsCanonicalizing($mine, $listed);
        $this->assertNotContains($this->id['L4'], $listed, 'another team\'s listing');
        $this->assertNotContains($this->id['L6'], $listed, 'an agent on no team');
    }

    // ── Direct messages ─────────────────────────────────────────────────────

    public function test_a_team_secretary_may_message_only_an_agent_of_their_team(): void
    {
        $this->as('bea');

        $this->postJson('/api/chats', ['type' => 'agent', 'type_id' => $this->id['u2'], 'target_user_id' => $this->id['u2'], 'message' => 'Hello'])->assertStatus(201);
        $this->postJson('/api/chats', ['type' => 'agent', 'type_id' => $this->id['u3'], 'target_user_id' => $this->id['u3'], 'message' => 'Hello'])->assertForbidden();
        $this->postJson('/api/chats', ['type' => 'listing', 'type_id' => $this->id['L1'], 'target_user_id' => $this->id['u1']])->assertForbidden();
        $this->postJson('/api/chats', ['type' => 'blog', 'type_id' => 1, 'target_user_id' => $this->id['u1']])->assertForbidden();
    }

    public function test_the_people_search_finds_only_the_team(): void
    {
        $this->as('bea');
        DB::table('users')->where('id', $this->id['u3'])->update(['name' => 'Zed Outsider']);
        DB::table('users')->where('id', $this->id['u1'])->update(['name' => 'Zed Teammate']);

        $names = collect($this->getJson('/api/users/search?q=Zed')->assertOk()->json())->pluck('name')->all();

        $this->assertSame(['Zed Teammate'], $names);
    }

    public function test_the_online_list_shows_only_the_team_and_hides_team_secretaries_from_everyone_else(): void
    {
        DB::table('users')->whereIn('id', [$this->id['u1'], $this->id['u3'], $this->id['bea']])->update(['last_online_at' => now(), 'hide_online_presence' => 0]);

        $this->as('bea');
        $ids = collect($this->getJson('/api/online-users')->assertOk()->json('users'))->pluck('id')->all();
        $this->assertSame([$this->id['u1']], $ids);

        $this->as('admin');
        $ids = collect($this->getJson('/api/online-users')->assertOk()->json('users'))->pluck('id')->all();
        $this->assertContains($this->id['u1'], $ids);
        $this->assertContains($this->id['u3'], $ids);
        $this->assertNotContains($this->id['bea'], $ids);
    }

    // ── Things a team secretary is not ──────────────────────────────────────

    public function test_a_team_secretary_cannot_make_an_agent_profile_or_take_regions(): void
    {
        $this->as('bea');
        $this->postJson('/api/agent/profile', ['first_name' => 'Bea', 'last_name' => 'S'])->assertForbidden();

        $this->as('admin');
        $this->putJson('/api/admin/secretaries/'.$this->id['bea'].'/regions', ['regions' => ['cebu']])->assertStatus(422);

        $listed = collect($this->getJson('/api/admin/secretaries')->assertOk()->json('people'))->pluck('user_id')->all();
        $this->assertNotContains($this->id['bea'], $listed);
    }
}
