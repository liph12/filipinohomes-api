<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Who may change teams and who is on them. A team's leader decides who sees the
 * team's numbers, listings and inquiries, so creating, renaming and deleting
 * teams and adding, moving or removing members (and naming the leader) is for
 * admins, like the pages that do it. Reading stays open to a signed-in agent.
 *
 * The shared fixture (seedExecutiveScenario()): team Alpha is a1 (leader) and
 * a2, Bravo is a3 alone, Charlie is a2 alone.
 */
class TeamWritesAdminOnlyTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->createExecutiveReportTables();

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function leaderOf(int $team): ?int
    {
        $agent = DB::table('team_agents')->where('team_id', $team)->where('is_leader', true)->value('agent_id');

        return $agent === null ? null : (int) $agent;
    }

    private function rowOf(int $agent, int $team): int
    {
        return (int) DB::table('team_agents')->where('team_id', $team)->where('agent_id', $agent)->value('id');
    }

    public function test_an_agent_cannot_change_who_is_on_a_team_or_who_leads_it(): void
    {
        $bravoRow = $this->rowOf($this->id['a3'], $this->id['bravo']);
        $leaderRow = $this->rowOf($this->id['a1'], $this->id['alpha']);

        // a3 is a plain agent on Bravo. None of these works, and the leader of Alpha is still a1.
        $this->as($this->id['u3']);
        $this->postJson('/api/team-agents', ['team_id' => $this->id['alpha'], 'agent_id' => $this->id['a3'], 'is_leader' => true])->assertForbidden();
        $this->patchJson('/api/team-agents/'.$bravoRow, ['team_id' => $this->id['alpha'], 'is_leader' => true])->assertForbidden();
        $this->deleteJson('/api/team-agents/'.$leaderRow)->assertForbidden();

        $this->assertSame($this->id['a1'], $this->leaderOf($this->id['alpha']));
        $this->assertSame($this->id['bravo'], (int) DB::table('team_agents')->where('id', $bravoRow)->value('team_id'));
        $this->assertSame(0, DB::table('team_agents')->where('agent_id', $this->id['a3'])->where('team_id', $this->id['alpha'])->count());
        $this->assertTrue(DB::table('team_agents')->where('id', $leaderRow)->exists());
    }

    public function test_an_agent_cannot_create_rename_or_delete_a_team(): void
    {
        $name = (string) DB::table('teams')->where('id', $this->id['alpha'])->value('name');
        $teams = DB::table('teams')->count();

        $this->as($this->id['u3']);
        $this->postJson('/api/teams', ['name' => 'Mine'])->assertForbidden();
        $this->patchJson('/api/teams/'.$this->id['alpha'], ['name' => 'Renamed'])->assertForbidden();
        $this->deleteJson('/api/teams/'.$this->id['alpha'])->assertForbidden();

        $this->assertSame($teams, DB::table('teams')->count());
        $this->assertSame($name, (string) DB::table('teams')->where('id', $this->id['alpha'])->value('name'));
    }

    public function test_a_team_leader_is_not_an_admin_either(): void
    {
        // a1 leads Alpha. Leading a team is not a say over who is on it.
        $this->as($this->id['u1']);
        $this->postJson('/api/team-agents', ['team_id' => $this->id['alpha'], 'agent_id' => $this->id['a3']])->assertForbidden();
        $this->deleteJson('/api/team-agents/'.$this->rowOf($this->id['a2'], $this->id['alpha']))->assertForbidden();

        $this->assertSame(2, DB::table('team_agents')->where('team_id', $this->id['alpha'])->count());
    }

    public function test_an_admin_can_still_do_all_of_it(): void
    {
        $this->as($this->id['admin']);

        $created = $this->postJson('/api/teams', ['name' => 'Delta'])->assertSuccessful()->json('data.id');
        $this->assertNotNull($created);
        $this->patchJson('/api/teams/'.$created, ['name' => 'Delta Force'])->assertSuccessful();
        $this->assertSame('Delta Force', DB::table('teams')->where('id', $created)->value('name'));

        $this->postJson('/api/team-agents', ['team_id' => $created, 'agent_id' => $this->id['a3'], 'is_leader' => true])->assertSuccessful();
        $this->assertSame($this->id['a3'], $this->leaderOf($created));

        $row = $this->rowOf($this->id['a3'], $created);
        $this->patchJson('/api/team-agents/'.$row, ['is_leader' => false])->assertSuccessful();
        $this->assertNull($this->leaderOf($created));

        $this->deleteJson('/api/team-agents/'.$row)->assertSuccessful();
        $this->deleteJson('/api/teams/'.$created)->assertSuccessful();
        $this->assertFalse(DB::table('teams')->where('id', $created)->exists());
    }

    public function test_reading_teams_stays_open_to_a_signed_in_agent(): void
    {
        $this->as($this->id['u3']);

        $this->getJson('/api/teams')->assertOk();
        $this->getJson('/api/teams/'.$this->id['alpha'])->assertOk();
        $this->getJson('/api/team-agents')->assertOk();
        $this->getJson('/api/team-agents/'.$this->rowOf($this->id['a1'], $this->id['alpha']))->assertOk();
    }

    public function test_nobody_signed_out_can_reach_any_of_it(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/teams')->assertUnauthorized();
        $this->postJson('/api/team-agents', ['team_id' => $this->id['alpha'], 'agent_id' => $this->id['a3']])->assertUnauthorized();
    }

    // ── an admin's hand-made choice is held against the Leuterio Realty sync ──

    private function stamped(int $agent): ?string
    {
        $value = DB::table('agents')->where('id', $agent)->value('team_admin_set_at');

        return $value === null ? null : (string) $value;
    }

    public function test_an_admins_team_change_stamps_the_agents_concerned_and_a_refused_one_does_not(): void
    {
        (require database_path('migrations/2026_12_13_000006_add_lr_team_to_agents_and_teams.php'))->up();

        // A plain agent trying is refused and stamps nobody.
        $this->as($this->id['u3']);
        $this->postJson('/api/team-agents', ['team_id' => $this->id['alpha'], 'agent_id' => $this->id['a3']])->assertForbidden();
        $this->assertNull($this->stamped($this->id['a3']));

        $this->as($this->id['admin']);

        // Adding a member.
        $row = (int) $this->postJson('/api/team-agents', ['team_id' => $this->id['charlie'], 'agent_id' => $this->id['a3']])->assertSuccessful()->json('data.id');
        $this->assertNotNull($this->stamped($this->id['a3']));
        $this->assertNull($this->stamped($this->id['a1']), 'only the agent concerned');

        // Changing one: the leader flag.
        DB::table('agents')->update(['team_admin_set_at' => null]);
        $leaderRow = $this->rowOf($this->id['a1'], $this->id['alpha']);
        $this->patchJson('/api/team-agents/'.$leaderRow, ['is_leader' => false])->assertSuccessful();
        $this->assertNotNull($this->stamped($this->id['a1']));

        // Handing the row to another agent holds both.
        DB::table('agents')->update(['team_admin_set_at' => null]);
        $this->patchJson('/api/team-agents/'.$row, ['agent_id' => $this->id['a4']])->assertSuccessful();
        $this->assertNotNull($this->stamped($this->id['a3']));
        $this->assertNotNull($this->stamped($this->id['a4']));

        // Removing someone: the row is gone, the choice is remembered on the agent.
        DB::table('agents')->update(['team_admin_set_at' => null]);
        $this->deleteJson('/api/team-agents/'.$row)->assertSuccessful();
        $this->assertNotNull($this->stamped($this->id['a4']));
        $this->assertNull($this->stamped($this->id['a1']));
    }

    public function test_the_stamp_does_not_touch_updated_at_and_writes_no_audit_row(): void
    {
        (require database_path('migrations/2026_12_13_000006_add_lr_team_to_agents_and_teams.php'))->up();
        $before = DB::table('agents')->where('id', $this->id['a3'])->value('updated_at');

        $this->as($this->id['admin']);
        $this->postJson('/api/team-agents', ['team_id' => $this->id['charlie'], 'agent_id' => $this->id['a3']])->assertSuccessful();

        $this->assertSame($before, DB::table('agents')->where('id', $this->id['a3'])->value('updated_at'), 'agent pages and sitemaps read updated_at');
        $this->assertSame(0, DB::table('audits')->where('auditable_type', Agent::class)->count(), 'the stamp is not an agent edit');
    }
}
