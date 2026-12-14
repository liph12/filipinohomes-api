<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentController;
use App\Models\Agent;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * The people lists search word by word: every typed word must be somewhere in
 * the person's names or contact details, in any order. "anthony leuterio" has
 * to find Anthony Gerard Orais Leuterio — a single LIKE on the whole phrase
 * found nobody. Agents Management also lists admins who list properties.
 */
class PeopleWordSearchTest extends TestCase
{
    use CreatesAuthTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createAuthTables();
        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'admin'],
            ['id' => 2, 'name' => 'agent'],
            ['id' => 3, 'name' => 'client'],
        ]);

        Schema::table('agents', function (Blueprint $table) {
            $table->string('address')->nullable();
        });
        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('property_id')->nullable();
            $table->string('visibility')->default('public');
            $table->string('verification_status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_user_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('team_agents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('agent_id');
            $table->boolean('is_leader')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });
    }

    private function person(string $role, string $name, string $email, array $agent = []): Agent
    {
        $user = User::forceCreate([
            'name'     => $name,
            'email'    => $email,
            'password' => 'secret',
            'role_id'  => DB::table('roles')->where('name', $role)->value('id'),
        ]);

        return Agent::forceCreate(array_merge([
            'user_id'    => $user->id,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'status'     => 'active',
        ], $agent));
    }

    private function listing(Agent $agent, string $visibility = 'public'): void
    {
        DB::table('listings')->insert([
            'agent_id'   => $agent->id,
            'visibility' => $visibility,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The boss: an admin who lists properties, with a middle name the account name leaves out. */
    private function anthonyAdmin(): Agent
    {
        $admin = $this->person('admin', 'Anthony Gerard Leuterio', 'mindworth@gmail.com', [
            'first_name'  => 'Anthony Gerard',
            'middle_name' => 'Orais',
            'last_name'   => 'Leuterio',
            'address'     => '133 Aznar Road, Cebu City',
        ]);
        $this->listing($admin);

        return $admin;
    }

    private function ids(array $query): array
    {
        return app(AgentController::class)->index(Request::create('/api/agents', 'GET', $query))
            ->collection->pluck('id')->sort()->values()->all();
    }

    // ── Public /agents directory ───────────────────────────────────────────

    public function test_every_word_is_matched_in_any_order_across_the_name_parts(): void
    {
        $admin = $this->anthonyAdmin();
        $other = $this->person('agent', 'Anthony Cruz', 'cruz@example.com', ['first_name' => 'Anthony', 'last_name' => 'Cruz']);

        $this->assertSame([$admin->id], $this->ids(['public' => 1, 'search' => 'anthony leuterio']));
        $this->assertSame([$admin->id], $this->ids(['public' => 1, 'search' => 'Leuterio   Anthony']));
        $this->assertSame([$admin->id], $this->ids(['public' => 1, 'search' => 'anthony orais']));
        $this->assertSame([$admin->id], $this->ids(['public' => 1, 'search' => 'mindworth']));
        // One word still finds everyone who has it.
        $this->assertSame([$admin->id, $other->id], $this->ids(['public' => 1, 'search' => 'anthony']));
        // A word can come from the address, too.
        $this->assertSame([$admin->id], $this->ids(['public' => 1, 'search' => 'anthony cebu']));
    }

    public function test_a_word_that_matches_nothing_rules_the_person_out(): void
    {
        $this->anthonyAdmin();

        $this->assertSame([], $this->ids(['public' => 1, 'search' => 'anthony santos']));
    }

    public function test_like_characters_are_ordinary_text(): void
    {
        $this->anthonyAdmin();
        $this->person('agent', 'Maria Santos', 'maria@example.com', ['first_name' => 'Maria', 'last_name' => 'Santos']);

        $this->assertSame([], $this->ids(['public' => 1, 'search' => '%']));
        $this->assertSame([], $this->ids(['public' => 1, 'search' => '_']));
    }

    // ── Agents & Teams (managed=1) ─────────────────────────────────────────

    public function test_agents_management_lists_admins_who_have_listings(): void
    {
        $agent = $this->person('agent', 'Plain Agent', 'agent@example.com');
        $withListing = $this->anthonyAdmin();
        $privateOnly = $this->person('admin', 'Private Admin', 'private@example.com');
        $this->listing($privateOnly, 'private');
        $noListings = $this->person('admin', 'Empty Admin', 'empty@example.com');

        $this->assertSame(
            [$agent->id, $withListing->id, $privateOnly->id],
            $this->ids(['managed' => 1]),
        );
        $this->assertNotContains($noListings->id, $this->ids(['managed' => 1]));
        $this->assertSame([$withListing->id], $this->ids(['managed' => 1, 'search' => 'anthony leuterio']));

        // The Shield toggle still means "admins only", listings or not.
        $this->assertSame(
            [$withListing->id, $privateOnly->id, $noListings->id],
            $this->ids(['managed' => 1, 'include_admins' => 1]),
        );
        // Callers without managed=1 (Top Agents, Leaderboard) keep agents only.
        $this->assertSame([$agent->id], $this->ids([]));
    }

    // ── System Users ───────────────────────────────────────────────────────

    public function test_system_users_search_matches_every_word_and_flags_admins_who_list(): void
    {
        $admin = $this->anthonyAdmin();
        $this->listing($admin);
        $agent = $this->person('agent', 'Anthony Leuterio', '_mindworth@gmail.com', [
            'first_name' => 'Anthony',
            'last_name'  => 'Leuterio',
        ]);
        $this->person('agent', 'Anthony Cruz', 'cruz@example.com');
        $boss = User::forceCreate([
            'name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => 'secret', 'role_id' => 1,
        ]);
        Sanctum::actingAs($boss);

        $emails = fn (string $search) => collect(
            $this->getJson('/api/user/settings?per_page=50&search='.urlencode($search))->assertOk()->json('data')
        )->pluck('email')->sort()->values()->all();

        $this->assertSame(['_mindworth@gmail.com', 'mindworth@gmail.com'], $emails('anthony leuterio'));
        $this->assertSame(['_mindworth@gmail.com', 'mindworth@gmail.com'], $emails('leuterio anthony'));
        $this->assertSame(['_mindworth@gmail.com', 'mindworth@gmail.com'], $emails('mindworth'));
        // The agent profile's middle name is searchable, though the account name leaves it out.
        $this->assertSame(['mindworth@gmail.com'], $emails('orais'));

        $rows = collect($this->getJson('/api/user/settings?per_page=50&search=leuterio')->json('data'))->keyBy('email');
        $this->assertSame($admin->id, $rows['mindworth@gmail.com']['agent_id']);
        $this->assertSame(2, $rows['mindworth@gmail.com']['agent_listings_count']);
        $this->assertSame($agent->id, $rows['_mindworth@gmail.com']['agent_id']);
        $this->assertSame(0, $rows['_mindworth@gmail.com']['agent_listings_count']);
    }

    public function test_system_users_can_be_filtered_to_team_leaders(): void
    {
        // Team leader is not a role: an agent who leads an active team.
        Schema::table('teams', fn (Blueprint $table) => $table->string('status')->default('active'));
        $lead = $this->person('agent', 'Lea Leader', 'lea@example.com');
        $member = $this->person('agent', 'Ben Member', 'ben@example.com');
        $closed = $this->person('agent', 'Cy Closed', 'cy@example.com');
        $alpha = DB::table('teams')->insertGetId(['name' => 'Alpha', 'status' => 'active']);
        $gone = DB::table('teams')->insertGetId(['name' => 'Gone', 'status' => 'inactive']);
        DB::table('team_agents')->insert([
            ['team_id' => $alpha, 'agent_id' => $lead->id, 'is_leader' => 1, 'status' => 'active'],
            ['team_id' => $alpha, 'agent_id' => $member->id, 'is_leader' => 0, 'status' => 'active'],
            ['team_id' => $gone, 'agent_id' => $closed->id, 'is_leader' => 1, 'status' => 'active'],
        ]);
        Sanctum::actingAs(User::forceCreate(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => 'secret', 'role_id' => 1]));

        $emails = collect($this->getJson('/api/user/settings?per_page=50&role=team_leader')->assertOk()->json('data'))->pluck('email')->all();

        $this->assertSame(['lea@example.com'], $emails);
    }
}

