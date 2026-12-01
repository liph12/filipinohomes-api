<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * Who may read an agent's numbers and activity. Both carry the agent's sign-in history (addresses and
 * devices) and the clients who wrote to them, so they are for the people who look after that agent: an
 * admin, a secretary for their office region, a team leader for a member of a team they lead, and the
 * agent themself. A guest token, which anyone can ask for, opens neither.
 *
 * The shared fixture (seedExecutiveScenario()): team Alpha is a1 (leader, Cebu) and a2 (Cebu), Bravo is
 * a3 alone (Davao), a4 has no region; u1 and u3 are the users of a1 and a3.
 */
class AgentStatisticsAccessTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();

        // The numbers' monthly charts group with MySQL's DATE_FORMAT, which SQLite does not have.
        DB::connection()->getPdo()->sqliteCreateFunction(
            'DATE_FORMAT',
            fn ($date, $format) => $date === null ? null : date(strtr((string) $format, ['%Y' => 'Y', '%m' => 'm']), (int) strtotime((string) $date)),
            2,
        );

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function statistics(string $agent): TestResponse
    {
        return $this->getJson('/api/agents/'.$this->id[$agent].'/statistics');
    }

    private function activity(string $agent, string $type = 'logins'): TestResponse
    {
        return $this->getJson('/api/agents/'.$this->id[$agent].'/activity?type='.$type);
    }

    public function test_a_guest_token_opens_neither_route(): void
    {
        $this->app['auth']->forgetGuards();

        // Anyone can ask for one at /api/guest-token, so it says nothing about who is asking.
        $payload = json_encode(['exp' => time() + 600]);
        $guest = ['X-Guest-Token' => base64_encode($payload).'.'.hash_hmac('sha256', $payload, 'guest-secret')];

        $this->getJson('/api/agents/'.$this->id['a1'].'/statistics', $guest)->assertUnauthorized();
        $this->getJson('/api/agents/'.$this->id['a1'].'/activity?type=logins', $guest)->assertUnauthorized();
        $this->getJson('/api/agents/'.$this->id['a1'].'/statistics')->assertUnauthorized();
        $this->getJson('/api/agents/'.$this->id['a1'].'/activity?type=logins')->assertUnauthorized();
    }

    public function test_an_admin_reads_any_agent_and_the_answer_keeps_its_shape(): void
    {
        $this->as($this->id['admin']);

        foreach (['a1', 'a3', 'a4'] as $agent) {
            $this->statistics($agent)->assertOk()->assertJsonPath('agent.id', $this->id[$agent]);
            $this->activity($agent)->assertOk();
        }

        $this->statistics('a1')->assertJsonStructure([
            'agent' => ['id', 'full_name'],
            'kpi' => ['total_listings', 'active_listings', 'total_inquiries', 'pending_inquiries'],
            'sold_chart', 'rented_chart', 'leased_chart', 'recent_inquiries', 'login_history', 'login_count', 'login_chart', 'response_metrics',
        ]);

        // A viewer who may read it still gets the route's own validation.
        $this->activity('a1', 'nonsense')->assertStatus(422);
    }

    public function test_an_agent_reads_their_own_and_nobody_elses(): void
    {
        // a3 is on Bravo, alone; u3 is theirs.
        $this->as($this->id['u3']);

        $this->statistics('a3')->assertOk();
        $this->activity('a3')->assertOk();

        foreach (['a1', 'a2', 'a4'] as $other) {
            $this->statistics($other)->assertForbidden();
            $this->activity($other)->assertForbidden();
        }

        // The viewer is turned away before the request is looked at.
        $this->activity('a1', 'nonsense')->assertForbidden();
    }

    public function test_a_team_leader_reads_the_agents_on_the_team_they_lead(): void
    {
        // u1 leads Alpha (a1, a2). a3 is on Bravo, which they do not lead.
        $this->as($this->id['u1']);

        $this->statistics('a1')->assertOk();
        $this->statistics('a2')->assertOk();
        $this->activity('a2')->assertOk();

        $this->statistics('a3')->assertForbidden();
        $this->activity('a3')->assertForbidden();
        $this->statistics('a4')->assertForbidden();
    }

    public function test_a_team_leader_stops_reading_a_member_who_has_left_the_team(): void
    {
        // a2 is also on Charlie, which u1 does not lead.
        DB::table('team_agents')->where('team_id', $this->id['alpha'])->where('agent_id', $this->id['a2'])->update(['status' => 'inactive']);

        $this->as($this->id['u1']);

        $this->statistics('a2')->assertForbidden();
        $this->activity('a2')->assertForbidden();
        $this->statistics('a1')->assertOk();
    }

    public function test_a_secretary_reads_the_agents_of_their_own_region_only(): void
    {
        [, $secretary] = $this->makeAgent(['region' => 'cebu'], [], self::SECRETARY);
        $this->as($secretary);

        // a1 and a2 are in Cebu, a3 in Davao, a4 has no region.
        $this->statistics('a1')->assertOk();
        $this->activity('a2')->assertOk();

        $this->statistics('a3')->assertForbidden();
        $this->activity('a3')->assertForbidden();
        $this->statistics('a4')->assertForbidden();
        $this->activity('a4')->assertForbidden();
    }

    public function test_a_secretary_without_a_region_reads_nobody(): void
    {
        [, $secretary] = $this->makeAgent(['region' => null], [], self::SECRETARY);
        $this->as($secretary);

        $this->statistics('a1')->assertForbidden();
        $this->activity('a1')->assertForbidden();
        $this->statistics('a4')->assertForbidden();
    }

    public function test_a_signed_in_client_reads_nobody(): void
    {
        $this->as($this->makeUser(self::CLIENT));

        $this->statistics('a1')->assertForbidden();
        $this->activity('a1')->assertForbidden();
    }
}
