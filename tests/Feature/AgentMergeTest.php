<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMailer;
use App\Models\User;
use App\Services\LeuterioreRealty\LrApiService;
use App\Services\User\LoginUserService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesAgentConfigTables;
use Tests\TestCase;

/**
 * Two accounts of one person become one. The case that asked for it: A (the Filipino Homes account) holds the listings and
 * inquiries but has never signed in; B was made when the person first signed in with her Leuterio Realty email and holds
 * the team. Afterwards she signs in with that email and lands on A, with everything.
 */
class AgentMergeTest extends TestCase
{
    use CreatesAgentConfigTables;

    private int $admin;

    private int $a;

    private int $aUser;

    private int $b;

    private int $bUser;

    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAgentConfigTables();

        $this->admin = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@fh.test']);
        $this->client = $this->makeUser(self::CLIENT, ['name' => 'Cora Client', 'email' => 'cora@client.test']);

        [$this->a, $this->aUser] = $this->makeAgent(['first_name' => 'Novie', 'last_name' => 'Villaflor', 'mobile_no' => '09453190175', 'bio' => 'Cebu condos'], [
            'name' => 'Novie Villaflor', 'email' => 'bestcondominiums84@gmail.com', 'password' => Hash::make('secret-a'),
        ]);
        [$this->b, $this->bUser] = $this->makeAgent(['first_name' => 'Novie', 'middle_name' => 'S.', 'last_name' => 'Villaflor', 'lr_email' => 'nvnv06@gmail.com', 'whats_app_no' => '09170000001'], [
            'name' => 'Novie S. Villaflor', 'email' => 'nvnv06@gmail.com', 'password' => Hash::make('secret-b'), 'last_online_at' => now()->subDays(4)->toDateTimeString(),
        ]);
        DB::table('users')->where('id', $this->bUser)->update(['google_id' => 'google-b']);

        $this->actAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function preview(): TestResponse
    {
        return $this->getJson("/api/admin/agents/{$this->a}/config/merge-preview?from_agent_id={$this->b}");
    }

    private function merge(array $body = []): TestResponse
    {
        return $this->postJson("/api/admin/agents/{$this->a}/config/merge", $body + ['from_agent_id' => $this->b, 'sign_in_email' => 'from']);
    }

    /** An inquiry (its own chat, a conversation, the client and the agent in the thread) held by $agentUser. */
    private function inquiry(int $agentUser, string $status = 'accepted'): int
    {
        static $listing = 100;
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => ++$listing, 'user_id' => $this->client]);
        $id = DB::table('conversations')->insertGetId(['chat_id' => $chat, 'status' => $status, 'agent_user_id' => $agentUser]);
        DB::table('conversation_users')->insert([['user_id' => $this->client, 'conversation_id' => $id], ['user_id' => $agentUser, 'conversation_id' => $id]]);

        return $id;
    }

    private function loginError(string $email): string
    {
        try {
            (new LoginUserService)->execute(['email' => $email, 'password' => 'secret-a']);
        } catch (\Exception $e) {
            return $e->getMessage();
        }

        return 'signed in';
    }

    public function test_the_person_signs_in_with_her_leuterio_email_and_lands_on_the_account_with_the_listings(): void
    {
        foreach (range(1, 3) as $i) {
            $this->makeListing($this->a);
        }
        $this->inquiry($this->aUser);
        $this->makeTeam('Leuterio Direct', [$this->b]);
        $bThread = $this->inquiry($this->bUser);
        DB::table('messages')->insert(['conversation_id' => $bThread, 'user_id' => $this->bUser, 'body' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);

        $answer = $this->merge()->assertOk()->json('data');

        // The email she uses now finds A, with A's password.
        $login = (new LoginUserService)->execute(['email' => 'nvnv06@gmail.com', 'password' => 'secret-a']);
        $this->assertSame($this->aUser, (int) $login['user']->id);
        $this->assertSame('nvnv06@gmail.com', DB::table('users')->where('id', $this->aUser)->value('email'));
        $this->assertSame('nvnv06@gmail.com', DB::table('agents')->where('id', $this->a)->value('lr_email'));
        $this->assertSame('google-b', DB::table('users')->where('id', $this->aUser)->value('google_id'), 'her Google account now opens A');

        // Everything is on A.
        $this->assertSame(3, DB::table('listings')->where('agent_id', $this->a)->count());
        $this->assertSame([$this->a], DB::table('team_agents')->pluck('agent_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($this->aUser, (int) DB::table('messages')->where('conversation_id', $bThread)->value('user_id'));
        $this->assertSame($this->aUser, (int) DB::table('conversations')->where('id', $bThread)->value('agent_user_id'));
        $this->assertSame(2, DB::table('conversations')->where('agent_user_id', $this->aUser)->count());

        // B is retired: its address is free, it cannot sign in, its agent row is removed.
        $b = DB::table('users')->where('id', $this->bUser)->first();
        $this->assertSame('merged-'.$this->bUser.'@invalid.filipinohomes.com', $b->email);
        $this->assertNull($b->google_id);
        $this->assertFalse(Hash::check('secret-b', $b->password));
        $this->assertNotNull(DB::table('agents')->where('id', $this->b)->value('deleted_at'));
        $this->assertNull(DB::table('agents')->where('id', $this->b)->value('lr_email'));
        $this->assertSame('Email not found', $this->loginError('bestcondominiums84@gmail.com'), 'the old address no longer opens anything');

        // A's blank profile fields took B's; what A had stayed.
        $agent = DB::table('agents')->where('id', $this->a)->first();
        $this->assertSame('09170000001', $agent->whats_app_no);
        $this->assertSame('S.', $agent->middle_name);
        $this->assertSame('Cebu condos', $agent->bio);

        $this->assertArrayNotHasKey('listings', $answer['counts'], 'A\'s own listings are not "moved"');
        $this->assertSame('nvnv06@gmail.com', $answer['after']['email']);
    }

    public function test_a_one_time_code_sent_to_her_leuterio_email_goes_to_the_kept_account_and_never_asks_leuterio_realty(): void
    {
        Mail::fake();
        $this->mock(LrApiService::class, fn ($m) => $m->shouldNotReceive('fetchAgentByEmail'));
        $this->merge()->assertOk();
        $users = DB::table('users')->count();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth-send-otp', ['email' => 'nvnv06@gmail.com'])->assertOk();

        $this->assertSame($users, DB::table('users')->count(), 'no new account was made');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', (string) DB::table('users')->where('id', $this->aUser)->value('verification'));
        Mail::assertSent(LoginOtpMailer::class, fn ($mail) => $mail->hasTo('nvnv06@gmail.com'));
    }

    public function test_the_kept_account_is_as_recently_seen_as_either_was(): void
    {
        DB::table('users')->where('id', $this->aUser)->update(['last_online_at' => null]);

        $this->merge()->assertOk();

        $this->assertSame(now()->subDays(4)->toDateTimeString(), (string) DB::table('users')->where('id', $this->aUser)->value('last_online_at'));
    }

    public function test_the_merge_is_logged_once_on_each_account_with_what_moved(): void
    {
        $this->makeListing($this->a);
        $this->makeListing($this->b);

        $this->merge()->assertOk();

        $rows = $this->configAudits('accounts_merged');
        $this->assertCount(2, $rows);
        $kept = $rows->firstWhere('auditable_id', $this->a);
        $this->assertSame('The Boss', $kept->user_name);
        $this->assertSame(1, json_decode($kept->new_values, true)['moved']['listings']);
        $this->assertSame('nvnv06@gmail.com', json_decode($kept->new_values, true)['email']);
        $this->assertSame('bestcondominiums84@gmail.com', json_decode($kept->old_values, true)['kept']['email']);
        $this->assertSame(json_decode($rows[0]->new_values, true)['batch'], json_decode($rows[1]->new_values, true)['batch']);
    }

    public function test_the_preview_counts_what_will_move_and_changes_nothing(): void
    {
        $this->makeListing($this->b);
        $this->makeListing($this->b);
        $this->inquiry($this->bUser);
        DB::table('device_tokens')->insert(['user_id' => $this->bUser, 'token' => 't', 'created_at' => now(), 'updated_at' => now()]);

        $data = $this->preview()->assertOk()->json('data');

        $this->assertSame(2, $data['counts']['listings']['moved']);
        $this->assertSame(1, $data['counts']['conversations']['moved']);
        $this->assertSame(1, $data['counts']['device_tokens']['moved']);
        $this->assertSame('nvnv06@gmail.com', $data['after']['email']);
        $this->assertSame('Novie Villaflor', $data['keep']['name']);
        $this->assertSame(2, $data['from']['listings']);
        $this->assertContains('The old account signed in within the last 30 days. Check this is the same person.', $data['warnings']);

        $this->assertSame(2, DB::table('listings')->where('agent_id', $this->b)->count());
        $this->assertSame('nvnv06@gmail.com', DB::table('users')->where('id', $this->bUser)->value('email'));
        $this->assertNull(DB::table('agents')->where('id', $this->b)->value('deleted_at'));
        $this->assertCount(0, $this->configAudits());
    }

    public function test_keeping_the_sign_in_email_still_moves_the_leuterio_email_and_says_what_that_means(): void
    {
        $keep = $this->merge(['sign_in_email' => 'keep'])->assertOk()->json('data');

        $this->assertSame('bestcondominiums84@gmail.com', $keep['after']['email']);
        $this->assertSame('bestcondominiums84@gmail.com', DB::table('users')->where('id', $this->aUser)->value('email'));
        $this->assertSame('nvnv06@gmail.com', DB::table('agents')->where('id', $this->a)->value('lr_email'));
        $this->assertTrue((bool) collect($keep['warnings'])->contains(fn ($w) => str_contains($w, 'sign-in email stays')));
    }

    public function test_rows_the_kept_account_already_has_stay_where_they_are(): void
    {
        // Both favourited listing 5; B alone favourited listing 6. Both are on a team and both have a page.
        DB::table('favorites')->insert([
            ['user_id' => $this->aUser, 'listing_id' => 5], ['user_id' => $this->bUser, 'listing_id' => 5], ['user_id' => $this->bUser, 'listing_id' => 6],
        ]);
        $shared = $this->inquiry($this->aUser);
        DB::table('conversation_users')->insert(['user_id' => $this->bUser, 'conversation_id' => $shared]);
        $this->makeTeam('Team One', [$this->a]);
        $this->makeTeam('Team Two', [$this->b]);
        DB::table('page_builder')->insert([['agent_id' => $this->a, 'slug' => 'novie'], ['agent_id' => $this->b, 'slug' => 'novie-b']]);

        $data = $this->merge()->assertOk()->json('data');

        $this->assertSame(['moved' => 1, 'kept' => 1], $data['counts']['favorites']);
        $this->assertSame([5, 6], DB::table('favorites')->where('user_id', $this->aUser)->orderBy('listing_id')->pluck('listing_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['moved' => 0, 'kept' => 1], $data['counts']['page_builder']);
        $this->assertSame([$this->a], DB::table('team_agents')->pluck('agent_id')->map(fn ($v) => (int) $v)->all(), 'the kept account stays on its own team');
        $this->assertTrue((bool) collect($data['warnings'])->contains(fn ($w) => str_contains($w, 'Both accounts are on a team')));
        $this->assertSame(1, DB::table('page_builder')->where('agent_id', $this->a)->count());
    }

    public function test_day_counts_are_added_onto_the_kept_accounts_row(): void
    {
        DB::table('agent_view_days')->insert([
            ['agent_id' => $this->a, 'date' => '2026-12-10', 'surface' => 'profile', 'views' => 5],
            ['agent_id' => $this->b, 'date' => '2026-12-10', 'surface' => 'profile', 'views' => 2],
            ['agent_id' => $this->b, 'date' => '2026-12-11', 'surface' => 'profile', 'views' => 3],
        ]);

        $this->merge()->assertOk();

        $this->assertSame([7, 3], DB::table('agent_view_days')->where('agent_id', $this->a)->orderBy('date')->pluck('views')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table('agent_view_days')->where('agent_id', $this->b)->count());
    }

    public function test_the_old_sessions_and_keys_end_with_the_old_account(): void
    {
        $this->token($this->bUser);
        DB::table('mcp_keys')->insert(['user_id' => $this->bUser, 'name' => 'k', 'prefix' => 'fh_x', 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

        $this->merge()->assertOk();

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->bUser)->count());
        $this->assertNotNull(DB::table('mcp_keys')->where('user_id', $this->bUser)->value('revoked_at'));
    }

    public function test_it_refuses_the_same_account_an_admin_a_secretary_and_a_removed_account(): void
    {
        $this->merge(['from_agent_id' => $this->a])->assertStatus(422);

        [$secretary] = $this->makeAgent(['first_name' => 'Sec'], ['email' => 'sec@fh.test'], self::SECRETARY);
        $this->merge(['from_agent_id' => $secretary])->assertStatus(422)->assertJsonValidationErrors('from_agent_id');

        [$adminAgent] = $this->makeAgent(['first_name' => 'Adm'], ['email' => 'adm@fh.test'], self::ADMIN);
        $this->merge(['from_agent_id' => $adminAgent])->assertStatus(422);

        DB::table('agents')->where('id', $this->b)->update(['deleted_at' => now()]);
        $this->merge()->assertStatus(422);

        $this->assertSame('nvnv06@gmail.com', DB::table('users')->where('id', $this->bUser)->value('email'), 'nothing was changed');
        $this->assertCount(0, $this->configAudits());
    }

    public function test_the_suggestions_offer_same_name_and_same_phone_accounts(): void
    {
        $this->makeAgent(['first_name' => 'Jose', 'last_name' => 'Unrelated'], ['email' => 'j@x.test']);
        [$samePhone] = $this->makeAgent(['first_name' => 'Nov', 'last_name' => 'Different', 'mobile_no' => '+639453190175'], ['email' => 'p@x.test']);

        $ids = collect($this->getJson("/api/admin/agents/{$this->a}/config/merge-suggestions")->assertOk()->json('data'))->pluck('agent_id')->all();

        $this->assertContains($this->b, $ids);
        $this->assertContains($samePhone, $ids);
        $this->assertCount(2, $ids);
    }

    public function test_a_failure_in_the_middle_changes_nothing(): void
    {
        $this->makeListing($this->b);
        // A table that breaks the walk after the listings and the addresses were already written.
        DB::statement('DROP TABLE agent_view_days');
        DB::statement('CREATE TABLE agent_view_days (agent_id integer, date text, surface text)');
        DB::table('agent_view_days')->insert(['agent_id' => $this->b, 'date' => '2026-12-10', 'surface' => 'profile']);

        $this->withoutExceptionHandling();

        try {
            $this->merge();
            $this->fail('the walk should have failed on the missing column');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString('the walk should have failed', $e->getMessage());
        }

        $this->assertSame(1, DB::table('listings')->where('agent_id', $this->b)->count());
        $this->assertSame('nvnv06@gmail.com', DB::table('users')->where('id', $this->bUser)->value('email'));
        $this->assertNull(DB::table('agents')->where('id', $this->b)->value('deleted_at'));
        $this->assertCount(0, $this->configAudits());
        $this->assertInstanceOf(User::class, User::query()->find($this->aUser));
    }
}
