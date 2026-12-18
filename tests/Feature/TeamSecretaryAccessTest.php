<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMailer;
use App\Models\TeamSecretary;
use App\Models\User;
use App\Services\AuditMailService;
use App\Support\TeamSecretaries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTeamSecretaryTables;
use Tests\Concerns\FakesLrAgentStatus;
use Tests\TestCase;

/**
 * Accepting an invitation, signing in as a team secretary, and what removal, the switch and the allowlist do to it.
 * The promise under test: once a secretary is removed they cannot get back in by any road, and a team secretary reaches
 * only what a team secretary may.
 */
class TeamSecretaryAccessTest extends TestCase
{
    use CreatesTeamSecretaryTables;
    use FakesLrAgentStatus;

    private int $leaderUser;
    private int $teamId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', 'UTC'));
        $this->createTeamSecretaryTables();
        $this->switchTeamSecretaries(true);
        $this->lr([]);

        [$leaderAgent, $this->leaderUser] = $this->makeAgentUser('Ramon', 'ramon@example.com');
        [$memberAgent] = $this->makeAgentUser('Maria', 'maria@example.com');
        $this->teamId = $this->makeTeam('Alpha Team', [$leaderAgent, $memberAgent], $leaderAgent);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The leader invites $email and the link is opened: returns [token for the session, user id, seat id]. */
    private function joined(string $email = 'bea@example.com'): array
    {
        Sanctum::actingAs(User::query()->findOrFail($this->leaderUser));
        $this->postJson('/api/team-secretaries', ['team_id' => $this->teamId, 'name' => 'Bea Santos', 'email' => $email])->assertCreated();
        $link = $this->tokenFromMail();

        $this->app['auth']->forgetGuards();
        $accepted = $this->postJson('/api/team-secretary-invites/accept', ['token' => $link], $this->guestHeaders())->assertOk();

        return [$accepted->json('token'), (int) $accepted->json('user.id'), (int) TeamSecretary::query()->where('email', $email)->latest('id')->value('id')];
    }

    private function remove(int $seatId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($this->leaderUser));
        $this->postJson("/api/team-secretaries/{$seatId}/remove")->assertOk();
        $this->app['auth']->forgetGuards();
    }

    private function bearer(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    // ── Accepting ───────────────────────────────────────────────────────────

    public function test_looking_a_link_up_uses_nothing_up_and_accepting_makes_the_account(): void
    {
        Sanctum::actingAs(User::query()->findOrFail($this->leaderUser));
        $this->postJson('/api/team-secretaries', ['team_id' => $this->teamId, 'name' => 'Bea Santos', 'email' => 'bea@example.com'])->assertCreated();
        $link = $this->tokenFromMail();
        $this->app['auth']->forgetGuards();

        $look = ['token' => $link];
        $this->postJson('/api/team-secretary-invites/lookup', $look, $this->guestHeaders())->assertOk()
            ->assertJsonPath('team_name', 'Alpha Team')->assertJsonPath('inviter_name', 'Ramon')->assertJsonPath('name', 'Bea Santos');
        $this->postJson('/api/team-secretary-invites/lookup', $look, $this->guestHeaders())->assertOk();
        $this->assertSame(0, User::query()->where('email', 'bea@example.com')->count());

        $accepted = $this->postJson('/api/team-secretary-invites/accept', $look, $this->guestHeaders())->assertOk();

        $user = User::query()->where('email', 'bea@example.com')->firstOrFail();
        $this->assertSame(self::ROLE_SECRETARY, (int) $user->role_id);
        $this->assertTrue((bool) $user->role_locked);
        $this->assertSame(0, DB::table('agents')->where('user_id', $user->id)->count(), 'a team secretary has no agent profile');
        $this->assertTrue($user->isTeamSecretary());
        $this->assertSame([], $user->secretaryRegions());
        $this->assertSame('active', TeamSecretary::query()->value('status'));
        $this->assertNull(TeamSecretary::query()->first()->getRawOriginal('token_hash'));

        // The link is spent.
        $this->postJson('/api/team-secretary-invites/accept', $look, $this->guestHeaders())->assertNotFound();
        $this->postJson('/api/team-secretary-invites/lookup', $look, $this->guestHeaders())->assertNotFound();

        // And the token it returned works.
        $this->bearer($accepted->json('token'))->getJson('/api/authenticate')->assertOk()->assertJsonPath('role', 'secretary');
        $this->assertDatabaseHas('audits', ['event' => 'invite_accepted', 'category' => 'team_secretaries']);
    }

    public function test_an_old_invitation_says_expired_and_cannot_be_accepted(): void
    {
        Sanctum::actingAs(User::query()->findOrFail($this->leaderUser));
        $this->postJson('/api/team-secretaries', ['team_id' => $this->teamId, 'name' => 'Bea Santos', 'email' => 'bea@example.com'])->assertCreated();
        $link = $this->tokenFromMail();
        $this->app['auth']->forgetGuards();

        Carbon::setTestNow(now()->addDays(8));

        $this->postJson('/api/team-secretary-invites/lookup', ['token' => $link], $this->guestHeaders())->assertStatus(410);
        $this->postJson('/api/team-secretary-invites/accept', ['token' => $link], $this->guestHeaders())->assertStatus(410);
        $this->assertSame(0, User::query()->where('email', 'bea@example.com')->count());
    }

    public function test_a_client_account_becomes_the_seat_and_goes_back_to_a_client_on_removal(): void
    {
        $clientId = $this->makeUser(self::ROLE_CLIENT, 'Bea Buyer', 'bea@example.com');

        [$token, $userId, $seatId] = $this->joined();

        $this->assertSame($clientId, $userId, 'the existing account is reused');
        $this->assertSame(self::ROLE_SECRETARY, (int) User::find($userId)->role_id);
        $this->assertSame(self::ROLE_CLIENT, (int) TeamSecretary::find($seatId)->previous_role_id);

        $this->remove($seatId);

        $user = User::find($userId);
        $this->assertSame(self::ROLE_CLIENT, (int) $user->role_id);
        $this->assertFalse((bool) $user->role_locked);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $userId)->count());
        $this->bearer($token)->getJson('/api/authenticate')->assertUnauthorized();
    }

    public function test_accepting_is_refused_when_the_email_has_become_an_agent_in_the_meantime(): void
    {
        Sanctum::actingAs(User::query()->findOrFail($this->leaderUser));
        $this->postJson('/api/team-secretaries', ['team_id' => $this->teamId, 'name' => 'Bea Santos', 'email' => 'bea@example.com'])->assertCreated();
        $link = $this->tokenFromMail();
        $this->app['auth']->forgetGuards();

        DB::table('agents')->insert(['user_id' => $this->makeUser(self::ROLE_CLIENT, 'Bea', 'bea@example.com'), 'first_name' => 'Bea', 'last_name' => 'Agent', 'status' => 'active']);

        $this->postJson('/api/team-secretary-invites/accept', ['token' => $link], $this->guestHeaders())->assertStatus(422);
    }

    public function test_accepting_waits_for_the_admin_switch(): void
    {
        Sanctum::actingAs(User::query()->findOrFail($this->leaderUser));
        $this->postJson('/api/team-secretaries', ['team_id' => $this->teamId, 'name' => 'Bea Santos', 'email' => 'bea@example.com'])->assertCreated();
        $link = $this->tokenFromMail();
        $this->app['auth']->forgetGuards();

        $this->switchTeamSecretaries(false);

        $this->postJson('/api/team-secretary-invites/accept', ['token' => $link], $this->guestHeaders())->assertForbidden();
        $this->assertSame(0, User::query()->where('email', 'bea@example.com')->count());
    }

    public function test_the_secret_in_an_invitation_never_reaches_the_mail_log(): void
    {
        $method = new \ReflectionMethod(AuditMailService::class, 'redactSecrets');
        $method->setAccessible(true);

        $body = '<a href="https://filipinohomes.com/invite/team-secretary#AbC_123-xyz">Accept</a> https://filipinohomes.com/invite/team-secretary#AbC_123-xyz';
        $out = $method->invoke(null, $body);

        $this->assertStringNotContainsString('AbC_123-xyz', $out);
        $this->assertStringContainsString('/invite/team-secretary#[removed]', $out);
    }

    // ── Removal: the way back in is shut ────────────────────────────────────

    public function test_after_removal_no_sign_in_road_works_and_the_old_token_is_dead(): void
    {
        [$token, $userId, $seatId] = $this->joined();
        DB::table('users')->where('id', $userId)->update(['password' => bcrypt('secret-pass')]);
        // A sign-in code that was already out when they were removed.
        DB::table('users')->where('id', $userId)->update(['verification' => 'ABC123']);

        $this->remove($seatId);

        $this->bearer($token)->getJson('/api/authenticate')->assertUnauthorized();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $userId)->count());

        $this->flushHeaders();
        $this->postJson('/api/auth-send-otp', ['email' => 'bea@example.com'])->assertForbidden()->assertJsonPath('code', 'team_secretary_removed');
        Mail::assertNotSent(LoginOtpMailer::class);

        // The code that was out is spent at removal ...
        $this->postJson('/api/auth-request-verify-otp', ['email' => 'bea@example.com', 'otp' => 'ABC123'])->assertForbidden();
        // ... and even a code that somehow existed would not sign them in.
        DB::table('users')->where('id', $userId)->update(['verification' => 'ABC123']);
        $this->postJson('/api/auth-request-verify-otp', ['email' => 'bea@example.com', 'otp' => 'ABC123'])->assertForbidden()->assertJsonPath('code', 'team_secretary_removed');
        $this->postJson('/api/login', ['email' => 'bea@example.com', 'password' => 'secret-pass'])->assertForbidden();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $userId)->count());
        $this->assertDatabaseHas('audits', ['event' => 'removed', 'category' => 'team_secretaries']);
    }

    public function test_a_removed_secretary_can_be_invited_again_and_works_again(): void
    {
        [, $userId, $seatId] = $this->joined();
        $this->remove($seatId);

        [$token, $againUser] = $this->joined();

        $this->assertSame($userId, $againUser, 'the same account comes back');
        $this->bearer($token)->getJson('/api/authenticate')->assertOk();
        $this->postJson('/api/auth-send-otp', ['email' => 'bea@example.com'])->assertOk();
    }

    public function test_the_admin_switch_pauses_and_resumes_without_deleting_anything(): void
    {
        [$token] = $this->joined();

        $this->switchTeamSecretaries(false);

        // They may still read who they are (the site explains why), nothing else.
        $this->bearer($token)->getJson('/api/authenticate')->assertOk();
        $this->bearer($token)->getJson('/api/all-listings')->assertForbidden()->assertJsonPath('account_status', 'team_secretary_paused');
        // A fresh request, as a sign-in is: no token, and no user left over from the calls above.
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth-send-otp', ['email' => 'bea@example.com'])->assertForbidden()->assertJsonPath('code', 'team_secretary_paused');

        $this->switchTeamSecretaries(true);

        $this->bearer($token)->getJson('/api/authenticate')->assertOk();
        $this->assertNull(TeamSecretaries::blockOf(User::query()->where('email', 'bea@example.com')->firstOrFail()));
    }

    public function test_a_team_that_is_no_longer_active_pauses_its_secretaries(): void
    {
        [$token] = $this->joined();
        DB::table('teams')->where('id', $this->teamId)->update(['status' => 'inactive']);

        $this->bearer($token)->getJson('/api/all-listings')->assertForbidden()->assertJsonPath('account_status', 'team_secretary_team_inactive');
    }

    // ── What a team secretary may reach ─────────────────────────────────────

    public function test_a_team_secretary_reaches_only_the_allowlist_of_signed_in_routes(): void
    {
        [$token] = $this->joined();

        // Signed-in routes that are not on the list stay closed, whatever their own checks would say.
        $this->bearer($token)->getJson('/api/listings/audit-queue')->assertForbidden()
            ->assertJsonPath('message', 'This is not part of a team secretary account.');
        $this->bearer($token)->getJson('/api/team-secretaries')->assertForbidden()
            ->assertJsonPath('message', 'This is not part of a team secretary account.');
        $this->bearer($token)->getJson('/api/admin/team-secretaries/settings')->assertForbidden();

        // The routes it does list pass this layer (their own checks follow).
        $this->bearer($token)->getJson('/api/authenticate')->assertOk();
    }

    public function test_a_regional_secretary_is_not_held_to_the_team_allowlist(): void
    {
        $regional = $this->makeUser(self::ROLE_SECRETARY, 'Regional', 'regional@example.com');
        DB::table('agents')->insert(['user_id' => $regional, 'first_name' => 'Reg', 'last_name' => 'Ional', 'status' => 'active', 'region' => 'cebu']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::find($regional));

        $this->assertNotSame('This is not part of a team secretary account.', $this->getJson('/api/listings/audit-queue')->json('message'));
        $this->assertFalse(User::find($regional)->isTeamSecretary());
    }

    public function test_an_admin_cannot_change_the_role_of_an_active_team_secretary(): void
    {
        [, $userId] = $this->joined();
        $admin = $this->makeUser(self::ROLE_ADMIN, 'Boss', 'boss@example.com');
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::find($admin));

        $this->patchJson("/api/users/{$userId}", ['role_id' => self::ROLE_CLIENT])->assertStatus(422);
        $this->assertSame(self::ROLE_SECRETARY, (int) User::find($userId)->role_id);
    }

    public function test_a_team_secretary_has_no_regions_even_with_an_agent_profile_and_region_rows(): void
    {
        [, $userId] = $this->joined();
        DB::table('agents')->insert(['user_id' => $userId, 'first_name' => 'Bea', 'last_name' => 'S', 'status' => 'active', 'region' => 'cebu']);

        $this->assertSame([], User::find($userId)->secretaryRegions());
        $this->assertFalse(User::find($userId)->coversRegion('cebu'));
    }

    public function test_the_scope_is_the_teams_active_members_and_follows_changes_at_once(): void
    {
        [, $userId] = $this->joined();
        $user = fn () => User::find($userId);

        $scope = $user()->teamSecretaryScope();
        $this->assertSame($this->teamId, $scope->teamId);
        $this->assertCount(2, $scope->agentIds);

        // An agent leaves the team: gone on the very next look.
        DB::table('team_agents')->where('team_id', $this->teamId)->where('is_leader', false)->update(['status' => 'inactive']);
        $this->assertCount(1, $user()->teamSecretaryScope()->agentIds);

        // A removed agent profile drops out too.
        DB::table('agents')->update(['deleted_at' => now()]);
        $this->assertSame([], $user()->teamSecretaryScope()->agentIds);
    }
}
