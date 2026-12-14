<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesSiteUpdateTables;
use Tests\TestCase;

/**
 * A team leader sees who in their own team has seen an entry, and nobody else's. Everyone else gets a 404 for the same
 * question, the answer for an entry that is not there.
 */
class SiteUpdatesTeamTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesSiteUpdateTables;

    private int $leader;

    private int $memberA;

    private int $memberB;

    private int $stranger;

    private int $leaderAgent;

    private int $agentA;

    private int $agentB;

    private int $agentStranger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();
        $this->createSiteUpdateTables();

        [$this->leaderAgent, $this->leader] = $this->makeAgent([], ['name' => 'Lea Leader']);
        [$this->agentA, $this->memberA] = $this->makeAgent([], ['name' => 'Ben Member']);
        [$this->agentB, $this->memberB] = $this->makeAgent([], ['name' => 'Cora Member']);
        [$this->agentStranger, $this->stranger] = $this->makeAgent([], ['name' => 'Sam Stranger']);

        $this->makeTeam('Alpha', [$this->leaderAgent, $this->agentA, $this->agentB], $this->leaderAgent);
        $this->makeTeam('Beta', [$this->agentStranger], $this->agentStranger);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    public function test_a_leader_sees_their_own_team_with_not_seen_first(): void
    {
        $id = $this->makeSiteUpdate();
        $this->makeReceipt($id, $this->memberA);
        $this->makeReceipt($id, $this->leader, ['acknowledged_at' => now()->toDateTimeString()]);
        $this->makeReceipt($id, $this->stranger);

        $this->as($this->leader);
        $json = $this->getJson("/api/updates/{$id}/team")->assertOk()->json('data');

        $this->assertSame(['total' => 3, 'seen' => 2, 'got_it' => 1], $json['summary']);
        // The one who has not seen it comes first; the other team's member is nowhere.
        $this->assertSame(['Cora Member', 'Ben Member', 'Lea Leader'], array_column($json['people'], 'name'));
        $this->assertNotContains($this->stranger, array_column($json['people'], 'user_id'));
        // No email addresses in a leader's view.
        $this->assertStringNotContainsString('@', json_encode($json));

        $notSeen = $this->getJson("/api/updates/{$id}/team?state=not_seen")->json('data.people');
        $this->assertSame(['Cora Member'], array_column($notSeen, 'name'));
        $this->assertSame(['Lea Leader'], array_column($this->getJson("/api/updates/{$id}/team?state=got_it")->json('data.people'), 'name'));
        $this->getJson("/api/updates/{$id}/team?state=whatever")->assertStatus(422);
    }

    public function test_the_feed_carries_the_team_counts_for_a_leader_only(): void
    {
        $id = $this->makeSiteUpdate();
        $this->makeReceipt($id, $this->memberA);

        $this->as($this->leader);
        $row = $this->getJson('/api/updates')->assertOk()->assertJsonPath('is_team_leader', true)->json('data.0');
        $this->assertSame(['total' => 3, 'seen' => 1, 'got_it' => 0], $row['team']);

        $this->as($this->memberA);
        $row = $this->getJson('/api/updates')->assertOk()->assertJsonPath('is_team_leader', false)->json('data.0');
        $this->assertArrayNotHasKey('team', $row);
    }

    public function test_a_member_or_a_non_leader_cannot_ask_for_the_team_list(): void
    {
        $id = $this->makeSiteUpdate();

        $this->as($this->memberA);
        $this->getJson("/api/updates/{$id}/team")->assertStatus(404);
        $this->as($this->makeUser(self::ADMIN));
        $this->getJson("/api/updates/{$id}/team")->assertStatus(404);
    }

    public function test_a_leader_cannot_ask_about_an_entry_they_cannot_see(): void
    {
        $draft = $this->makeSiteUpdate(['status' => 'draft']);
        $adminOnly = $this->makeSiteUpdate(['audience' => ['admin']]);

        $this->as($this->leader);
        $this->getJson("/api/updates/{$draft}/team")->assertStatus(404);
        $this->getJson("/api/updates/{$adminOnly}/team")->assertStatus(404);
    }

    public function test_a_leader_of_two_teams_sees_both_and_a_closed_team_is_left_out(): void
    {
        [$a3, $memberC] = $this->makeAgent([], ['name' => 'Dina Second']);
        [$a4, $memberD] = $this->makeAgent([], ['name' => 'Eli Closed']);
        $second = $this->makeTeam('Gamma', [$this->leaderAgent, $a3], $this->leaderAgent);
        $this->makeTeam('Closed', [$this->leaderAgent, $a4], $this->leaderAgent, 'inactive');
        $id = $this->makeSiteUpdate();

        $this->as($this->leader);
        $people = $this->getJson("/api/updates/{$id}/team")->assertOk()->json('data.people');
        $names = array_column($people, 'name');

        $this->assertContains('Dina Second', $names);
        $this->assertContains('Ben Member', $names);
        $this->assertNotContains('Eli Closed', $names);
        // The leader is in two of the teams and counted once.
        $this->assertSame(1, count(array_keys($names, 'Lea Leader')));
        $this->assertNotNull($second);
    }

    public function test_members_who_left_or_are_blocked_are_not_counted(): void
    {
        DB::table('agents')->where('id', $this->agentA)->update(['status' => 'resigned']);
        DB::table('agents')->where('id', $this->agentB)->update(['status' => 'inactive']);
        $id = $this->makeSiteUpdate();

        $this->as($this->leader);
        $this->assertSame(['Lea Leader'], array_column($this->getJson("/api/updates/{$id}/team")->json('data.people'), 'name'));
    }

    public function test_an_entry_for_team_leaders_only_counts_the_leaders_of_the_team(): void
    {
        $id = $this->makeSiteUpdate(['audience' => ['team_leader']]);

        $this->as($this->leader);
        $json = $this->getJson("/api/updates/{$id}/team")->assertOk()->json('data');
        $this->assertSame(['Lea Leader'], array_column($json['people'], 'name'));

        // A plain member does not even see the entry.
        $this->as($this->memberA);
        $this->assertSame([], $this->getJson('/api/updates')->json('data'));
    }

    public function test_an_account_made_after_the_entry_is_not_counted(): void
    {
        DB::table('users')->where('id', $this->memberB)->update(['created_at' => now()->addDay()->toDateTimeString()]);
        $id = $this->makeSiteUpdate();

        $this->as($this->leader);
        $this->assertNotContains('Cora Member', array_column($this->getJson("/api/updates/{$id}/team")->json('data.people'), 'name'));
    }
}
