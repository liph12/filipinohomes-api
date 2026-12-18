<?php

namespace Tests\Feature;

use App\Mail\TeamSecretaryInviteMailer;
use App\Models\TeamSecretary;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTeamSecretaryTables;
use Tests\Concerns\FakesLrAgentStatus;
use Tests\TestCase;

/**
 * A team leader adds a secretary to their own team: who may, who may not be added, and what resend, cancel and an
 * expired link do. The invitation link is the only place its secret exists.
 */
class TeamSecretaryInviteTest extends TestCase
{
    use CreatesTeamSecretaryTables;
    use FakesLrAgentStatus;

    private int $leaderUser;
    private int $teamId;
    private int $memberAgent;
    private int $memberUser;

    /** @var array<string, mixed> what the fake Leuterio Realty answers per address (nothing = unknown) */
    private array $lrAnswers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', 'UTC'));
        $this->createTeamSecretaryTables();
        $this->switchTeamSecretaries(true);
        Http::preventStrayRequests();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $email = $this->askedAbout($request);
            $answer = $this->lrAnswers[$email] ?? $this->lrMiss();

            return $answer instanceof \Closure ? $answer($email) : $answer;
        });

        [$leaderAgent, $this->leaderUser] = $this->makeAgentUser('Ramon', 'ramon@example.com');
        [$this->memberAgent, $this->memberUser] = $this->makeAgentUser('Maria', 'maria@example.com');
        $this->teamId = $this->makeTeam('Alpha Team', [$leaderAgent, $this->memberAgent], $leaderAgent);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(int $userId): static
    {
        Sanctum::actingAs(User::query()->findOrFail($userId));

        return $this;
    }

    private function invite(array $over = [], ?int $by = null)
    {
        return $this->as($by ?? $this->leaderUser)->postJson('/api/team-secretaries', $over + [
            'team_id' => $this->teamId, 'name' => 'Bea Santos', 'email' => 'Bea@Example.com',
        ]);
    }

    public function test_a_leader_invites_and_only_the_hash_of_the_link_is_stored(): void
    {
        $this->invite()->assertCreated()->assertJsonPath('seat.status', 'invited')->assertJsonPath('mail_sent', true);

        $token = $this->tokenFromMail();
        $seat = TeamSecretary::query()->firstOrFail();

        $this->assertSame('bea@example.com', $seat->email);
        $this->assertSame('bea@example.com', $seat->live_email);
        $this->assertSame(hash('sha256', $token), $seat->getRawOriginal('token_hash'));
        $this->assertStringNotContainsString($token, json_encode($seat->getAttributes()));
        $this->assertTrue($seat->token_expires_at->equalTo(now()->addDays(7)));
        Mail::assertSent(TeamSecretaryInviteMailer::class, fn ($m) => $m->hasTo('bea@example.com'));
        $this->assertDatabaseHas('audits', ['event' => 'invited', 'category' => 'team_secretaries']);
    }

    public function test_it_is_off_until_an_admin_switches_it_on(): void
    {
        $this->switchTeamSecretaries(false);

        $this->invite()->assertNotFound();
        $this->assertSame(0, TeamSecretary::query()->count());
    }

    public function test_a_server_without_the_table_answers_not_set_up(): void
    {
        \Illuminate\Support\Facades\Schema::drop('team_secretaries');
        \App\Support\TeamSecretaries::forgetReady();

        $this->as($this->leaderUser)->getJson('/api/team-secretaries')->assertNotFound();
        $this->invite()->assertNotFound();
    }

    public function test_only_the_leader_of_that_team_may_invite(): void
    {
        $this->invite([], $this->memberUser)->assertForbidden();

        [$otherAgent, $otherUser] = $this->makeAgentUser('Olga', 'olga@example.com');
        $this->makeTeam('Bravo Team', [$otherAgent], $otherAgent);
        $this->invite([], $otherUser)->assertForbidden();

        $this->assertSame(0, TeamSecretary::query()->count());
    }

    public function test_an_inactive_team_cannot_take_new_secretaries(): void
    {
        DB::table('teams')->where('id', $this->teamId)->update(['status' => 'inactive']);

        $this->invite()->assertForbidden();
    }

    public function test_emails_that_cannot_be_added_are_refused(): void
    {
        $this->makeUser(self::ROLE_ADMIN, 'Boss', 'boss@example.com');
        $this->makeUser(self::ROLE_EDITOR, 'Ed', 'ed@example.com');
        $this->makeUser(self::ROLE_SECRETARY, 'Regional', 'regional@example.com');
        DB::table('agents')->where('id', $this->memberAgent)->update(['lr_email' => 'work@lr.example.com']);
        $trashed = $this->makeUser(self::ROLE_CLIENT, 'Gone', 'gone@example.com');
        DB::table('agents')->insert(['user_id' => $trashed, 'first_name' => 'Gone', 'last_name' => 'Agent', 'status' => 'active', 'deleted_at' => now()]);

        foreach (['maria@example.com', 'boss@example.com', 'ed@example.com', 'regional@example.com', 'work@lr.example.com', 'gone@example.com', 'ramon@example.com'] as $email) {
            $this->invite(['email' => $email])->assertStatus(422);
        }

        $this->assertSame(0, TeamSecretary::query()->count());
    }

    public function test_someone_leuterio_realty_knows_cannot_be_added_but_a_failed_lookup_does_not_block(): void
    {
        $this->lrAnswers['lrperson@example.com'] = $this->lrHit('active');
        $this->invite(['email' => 'lrperson@example.com'])->assertStatus(422);

        $this->lrAnswers['fine@example.com'] = Http::response('down', 500);
        $this->invite(['email' => 'fine@example.com'])->assertCreated();
    }

    public function test_a_client_account_may_be_invited(): void
    {
        $this->makeUser(self::ROLE_CLIENT, 'Buyer', 'bea@example.com');

        $this->invite()->assertCreated();
    }

    public function test_one_email_holds_one_live_seat_and_the_refusal_does_not_name_the_other_team(): void
    {
        $this->invite()->assertCreated();

        [$otherAgent, $otherUser] = $this->makeAgentUser('Olga', 'olga@example.com');
        $other = $this->makeTeam('Bravo Team', [$otherAgent], $otherAgent);

        $response = $this->invite(['team_id' => $other], $otherUser)->assertStatus(422);
        $this->assertStringNotContainsString('Alpha', $response->getContent());
        $this->assertSame(1, TeamSecretary::query()->count());
    }

    public function test_a_resend_makes_a_new_link_and_the_old_one_dies(): void
    {
        $this->invite()->assertCreated();
        $first = $this->tokenFromMail();
        $id = TeamSecretary::query()->value('id');

        $this->as($this->leaderUser)->postJson("/api/team-secretaries/{$id}/resend")->assertStatus(429);

        Carbon::setTestNow(now()->addMinutes(2));
        $this->as($this->leaderUser)->postJson("/api/team-secretaries/{$id}/resend")->assertOk();
        $second = $this->tokenFromMail();

        $this->assertNotSame($first, $second);
        $this->postJson('/api/team-secretary-invites/lookup', ['token' => $first], $this->guestHeaders())->assertNotFound();
        $this->postJson('/api/team-secretary-invites/lookup', ['token' => $second], $this->guestHeaders())->assertOk();
        $this->assertSame(2, TeamSecretary::query()->value('send_count'));
    }

    public function test_a_cancelled_invitation_cannot_be_opened_and_the_email_can_be_invited_again(): void
    {
        $this->invite()->assertCreated();
        $token = $this->tokenFromMail();
        $id = TeamSecretary::query()->value('id');

        $this->as($this->leaderUser)->postJson("/api/team-secretaries/{$id}/cancel")->assertOk()->assertJsonPath('seat.status', 'cancelled');

        $this->postJson('/api/team-secretary-invites/lookup', ['token' => $token], $this->guestHeaders())->assertNotFound();
        $this->invite()->assertCreated();
    }

    public function test_an_expired_invitation_frees_the_email_for_another_team(): void
    {
        $this->invite()->assertCreated();
        Carbon::setTestNow(now()->addDays(8));

        [$otherAgent, $otherUser] = $this->makeAgentUser('Olga', 'olga@example.com');
        $other = $this->makeTeam('Bravo Team', [$otherAgent], $otherAgent);

        $this->invite(['team_id' => $other], $otherUser)->assertCreated();
        $this->assertSame('expired', TeamSecretary::query()->orderBy('id')->value('status'));
    }

    public function test_the_list_shows_only_the_teams_this_leader_leads_and_hides_cancelled(): void
    {
        $this->invite()->assertCreated();
        $this->invite(['email' => 'gone@example.com', 'name' => 'Gone'])->assertCreated();
        $goneId = TeamSecretary::query()->where('email', 'gone@example.com')->value('id');
        $this->as($this->leaderUser)->postJson("/api/team-secretaries/{$goneId}/cancel")->assertOk();

        [$otherAgent, $otherUser] = $this->makeAgentUser('Olga', 'olga@example.com');
        $other = $this->makeTeam('Bravo Team', [$otherAgent], $otherAgent);
        $this->invite(['team_id' => $other, 'email' => 'theirs@example.com'], $otherUser)->assertCreated();

        $rows = $this->as($this->leaderUser)->getJson('/api/team-secretaries')->assertOk()->json('data');

        $this->assertSame(['bea@example.com'], array_column($rows, 'email'));
        $this->assertSame([['id' => $this->teamId, 'name' => 'Alpha Team']], $this->as($this->leaderUser)->getJson('/api/team-secretaries')->json('teams'));
    }

    public function test_the_leader_traces_what_happened_to_their_teams_secretaries_and_no_one_elses(): void
    {
        $this->invite()->assertCreated();
        $id = TeamSecretary::query()->value('id');
        $this->as($this->leaderUser)->postJson("/api/team-secretaries/{$id}/cancel")->assertOk();

        [$otherAgent, $otherUser] = $this->makeAgentUser('Olga', 'olga@example.com');
        $other = $this->makeTeam('Bravo Team', [$otherAgent], $otherAgent);
        $this->invite(['team_id' => $other, 'email' => 'theirs@example.com', 'name' => 'Theirs'], $otherUser)->assertCreated();

        $mine = $this->as($this->leaderUser)->getJson('/api/team-secretaries/activity')->assertOk()->json('data');
        $this->assertSame(['invite_cancelled', 'invited'], array_column($mine, 'event'));
        $this->assertSame(['Bea Santos', 'Bea Santos'], array_column($mine, 'secretary'));
        $this->assertSame(['Ramon', 'Ramon'], array_column($mine, 'by'));
        $this->assertStringNotContainsString('Theirs', json_encode($mine));

        $this->as($this->memberUser)->getJson('/api/team-secretaries/activity')->assertForbidden();
    }

    public function test_an_admin_adds_a_secretary_to_any_active_team_even_one_with_no_leader(): void
    {
        $admin = $this->makeUser(self::ROLE_ADMIN, 'The Boss', 'boss@example.com');
        $leaderless = $this->makeTeam('CEO Team', []);

        $teams = $this->as($admin)->getJson('/api/admin/team-secretaries/teams')->assertOk()->json('data');
        $row = collect($teams)->firstWhere('id', $leaderless);
        $this->assertSame('CEO Team', $row['name']);
        $this->assertNull($row['leader']);
        $this->assertSame('Ramon Test', collect($teams)->firstWhere('id', $this->teamId)['leader']);
        $this->assertCount(1, $this->as($admin)->getJson('/api/admin/team-secretaries/teams?q=CEO')->json('data'));

        $this->as($admin)->postJson('/api/team-secretaries', ['team_id' => $leaderless, 'name' => 'Cee Secretary', 'email' => 'cee@example.com'])
            ->assertCreated()->assertJsonPath('seat.team_name', 'CEO Team');

        $all = $this->as($admin)->getJson('/api/team-secretaries')->assertOk()->json('data');
        $this->assertSame(['cee@example.com'], array_column($all, 'email'));
        $this->assertSame(1, collect($this->as($admin)->getJson('/api/admin/team-secretaries/teams')->json('data'))->firstWhere('id', $leaderless)['secretaries']);

        $this->as($this->leaderUser)->getJson('/api/admin/team-secretaries/teams')->assertForbidden();
    }

    public function test_a_member_who_does_not_lead_cannot_open_the_list_or_act_on_a_seat(): void
    {
        $this->invite()->assertCreated();
        $id = TeamSecretary::query()->value('id');

        $this->as($this->memberUser)->getJson('/api/team-secretaries')->assertForbidden();
        $this->as($this->memberUser)->postJson("/api/team-secretaries/{$id}/cancel")->assertNotFound();
    }
}
