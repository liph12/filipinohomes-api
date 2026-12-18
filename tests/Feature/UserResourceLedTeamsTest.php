<?php

namespace Tests\Feature;

use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The dashboard header reads "Team Leader" with the team's name, so the user payload names the teams a person leads
 * (`led_teams`), not just their ids.
 */
class UserResourceLedTeamsTest extends TestCase
{
    use CreatesExecutiveReportTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createExecutiveReportTables();
    }

    private function payload(int $userId): array
    {
        $user = User::query()->with('role', 'agent')->findOrFail($userId);

        return (new UserResource($user))->toArray(Request::create('/'));
    }

    public function test_a_leader_of_one_team_gets_its_name(): void
    {
        [$agent, $user] = $this->makeAgent();
        $this->makeTeam('Alpha Team', [$agent], $agent);

        $data = $this->payload($user);

        $this->assertTrue($data['is_team_leader']);
        $this->assertSame([['id' => $data['led_team_ids'][0], 'name' => 'Alpha Team']], $data['led_teams']);
    }

    public function test_a_leader_of_two_teams_gets_both_oldest_first(): void
    {
        [$agent, $user] = $this->makeAgent();
        $first = $this->makeTeam('Alpha Team', [$agent], $agent);
        $second = $this->makeTeam('Bravo Team', [$agent], $agent);

        $this->assertSame(
            [['id' => $first, 'name' => 'Alpha Team'], ['id' => $second, 'name' => 'Bravo Team']],
            $this->payload($user)['led_teams'],
        );
    }

    public function test_a_member_who_does_not_lead_gets_none(): void
    {
        [$leader] = $this->makeAgent();
        [$member, $memberUser] = $this->makeAgent();
        $this->makeTeam('Alpha Team', [$leader, $member], $leader);

        $data = $this->payload($memberUser);

        $this->assertFalse($data['is_team_leader']);
        $this->assertSame([], $data['led_teams']);
    }

    public function test_a_team_that_is_no_longer_active_is_not_named(): void
    {
        [$agent, $user] = $this->makeAgent();
        $this->makeTeam('Closed Team', [$agent], $agent, 'inactive');
        $open = $this->makeTeam('Open Team', [$agent], $agent);

        $this->assertSame([['id' => $open, 'name' => 'Open Team']], $this->payload($user)['led_teams']);
    }

    public function test_leadership_that_ended_is_not_shown(): void
    {
        [$agent, $user] = $this->makeAgent();
        $team = $this->makeTeam('Alpha Team', [$agent], $agent);
        DB::table('team_agents')->where('team_id', $team)->update(['status' => 'inactive']);

        $data = $this->payload($user);

        $this->assertFalse($data['is_team_leader']);
        $this->assertSame([], $data['led_teams']);
    }
}
