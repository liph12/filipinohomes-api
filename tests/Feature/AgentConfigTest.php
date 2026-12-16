<?php

namespace Tests\Feature;

use App\Mail\LoginOtpMailer;
use App\Services\LeuterioreRealty\LrApiService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Tests\Concerns\CreatesAgentConfigTables;
use Tests\TestCase;

/**
 * The admin Configure panel for one agent: who may use it, and each change (profile, sign-in email, Leuterio Realty email, region,
 * moving listings and inquiries, signing out, a sign-in code) with what it writes and the one System Logs row it leaves.
 */
class AgentConfigTest extends TestCase
{
    use CreatesAgentConfigTables;

    private int $admin;

    private int $agent;

    private int $agentUser;

    private int $other;

    private int $otherUser;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->createAgentConfigTables();

        $this->admin = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@fh.test']);
        [$this->agent, $this->agentUser] = $this->makeAgent(['first_name' => 'Novie', 'last_name' => 'Villaflor', 'mobile_no' => '09453190175'], ['name' => 'Novie Villaflor', 'email' => 'old@gmail.com']);
        [$this->other, $this->otherUser] = $this->makeAgent(['first_name' => 'Olga', 'last_name' => 'Other'], ['name' => 'Olga Other', 'email' => 'olga@gmail.com']);
        $this->actAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(string $path = '', ?int $agent = null): string
    {
        return '/api/admin/agents/'.($agent ?? $this->agent).'/config'.$path;
    }

    public function test_only_an_admin_may_use_it(): void
    {
        foreach ([self::AGENT, self::SECRETARY] as $role) {
            $this->actAs($this->makeUser($role));
            $this->getJson($this->url())->assertForbidden();
            $this->patchJson($this->url('/email'), ['email' => 'x@y.test'])->assertForbidden();
            $this->postJson($this->url('/merge'), ['from_agent_id' => $this->other, 'sign_in_email' => 'from'])->assertForbidden();
        }

        $this->assertSame('old@gmail.com', DB::table('users')->where('id', $this->agentUser)->value('email'));
    }

    public function test_the_overview_holds_what_the_panel_shows(): void
    {
        $this->makeListing($this->agent);
        $this->makeTeam('Leuterio Direct', [$this->agent]);
        DB::table('users')->where('id', $this->agentUser)->update(['google_id' => 'g-1']);
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => 1, 'user_id' => $this->otherUser]);
        DB::table('conversations')->insert(['chat_id' => $chat, 'status' => 'accepted', 'agent_user_id' => $this->agentUser]);

        $data = $this->getJson($this->url())->assertOk()->json('data');

        $this->assertSame('Novie Villaflor', $data['name']);
        $this->assertSame('old@gmail.com', $data['sign_in_email']);
        $this->assertTrue($data['google_linked']);
        $this->assertArrayNotHasKey('google_id', $data);
        $this->assertSame('Leuterio Direct', $data['team']['name']);
        $this->assertSame(1, $data['counts']['listings']);
        $this->assertSame(1, $data['counts']['open_inquiries']);
        $this->assertSame('cebu', $data['region']);
    }

    public function test_a_profile_edit_changes_only_what_was_sent_and_is_logged_once(): void
    {
        $this->patchJson($this->url('/profile'), ['mobile_no' => '09170000000', 'bio' => 'Cebu condos', 'last_name' => 'Villaflor'])
            ->assertOk()->assertJsonPath('changed.mobile_no.to', '09170000000')->assertJsonMissingPath('changed.last_name');

        $agent = DB::table('agents')->where('id', $this->agent)->first();
        $this->assertSame('09170000000', $agent->mobile_no);
        $this->assertSame('Novie', $agent->first_name, 'a field that was not sent is left alone');
        $this->assertNotNull($agent->profile_updated_at);

        $rows = $this->configAudits('agent_profile_edited');
        $this->assertCount(1, $rows);
        $this->assertSame('agents', $rows[0]->category);
        $this->assertSame('The Boss', $rows[0]->user_name);
        $this->assertStringContainsString('mobile no, bio', $rows[0]->description);
        $this->assertSame(['mobile_no' => '09453190175', 'bio' => null], json_decode($rows[0]->old_values, true));
        $this->assertSame(0, DB::table('audits')->where('source', '!=', 'admin_agent_config')->count(), 'no second, generic row');

        // Nothing changed: nothing is logged.
        $this->patchJson($this->url('/profile'), ['mobile_no' => '09170000000'])->assertOk();
        $this->assertCount(1, $this->configAudits());
    }

    public function test_a_profile_edit_follows_the_agents_own_rules(): void
    {
        $this->patchJson($this->url('/profile'), ['gender' => 'robot', 'avatar' => 'not a url', 'mobile_no' => str_repeat('1', 30)])
            ->assertStatus(422)->assertJsonValidationErrors(['gender', 'avatar', 'mobile_no']);
        $this->patchJson($this->url('/profile'), ['first_name' => ''])->assertStatus(422)->assertJsonValidationErrors('first_name');
    }

    public function test_the_sign_in_email_changes_the_google_link_goes_and_the_audit_says_from_to(): void
    {
        DB::table('users')->where('id', $this->agentUser)->update(['google_id' => 'g-1']);
        $this->token($this->agentUser);

        $this->patchJson($this->url('/email'), ['email' => '  NVNV06@Gmail.com ', 'sign_out' => true])->assertOk()->assertJsonPath('old_email', 'old@gmail.com');

        $user = DB::table('users')->where('id', $this->agentUser)->first();
        $this->assertSame('nvnv06@gmail.com', $user->email);
        $this->assertNull($user->google_id);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->agentUser)->count());

        $row = $this->configAudits('email_changed')->first();
        $this->assertSame(['email' => 'old@gmail.com'], json_decode($row->old_values, true));
        $this->assertSame('nvnv06@gmail.com', json_decode($row->new_values, true)['email']);
    }

    public function test_an_address_someone_else_holds_is_refused_and_nothing_changes(): void
    {
        DB::table('agents')->where('id', $this->other)->update(['lr_email' => 'lr@olga.test']);

        // Another agent holds it: the answer names them and carries their id for the panel's "Merge" shortcut.
        $this->patchJson($this->url('/email'), ['email' => 'olga@gmail.com'])->assertStatus(422)->assertJsonValidationErrors('email')
            ->assertJsonPath('errors.merge_with.0', (string) $this->other)
            ->assertJsonPath('errors.email.0', 'This address is already used by another account: Olga Other. If this is the same person, merge the two accounts instead.');
        $this->patchJson($this->url('/email'), ['email' => 'lr@olga.test'])->assertStatus(422)->assertJsonValidationErrors('email')->assertJsonPath('errors.merge_with.0', (string) $this->other);

        // A client (not an agent) holds it: refused, but there is nothing to merge.
        $this->makeUser(self::CLIENT, ['name' => 'Cora', 'email' => 'cora@client.test']);
        $this->patchJson($this->url('/email'), ['email' => 'cora@client.test'])->assertStatus(422)->assertJsonMissingPath('errors.merge_with')
            ->assertJsonPath('errors.email.0', 'This address is already used by another account.');
        $this->patchJson($this->url('/email'), ['email' => 'old@gmail.com'])->assertStatus(422);
        $this->patchJson($this->url('/email'), ['email' => 'nonsense'])->assertStatus(422);

        $this->assertSame('old@gmail.com', DB::table('users')->where('id', $this->agentUser)->value('email'));
        $this->assertCount(0, $this->configAudits());
    }

    public function test_the_leuterio_email_is_asked_about_first_and_linked_only_when_confirmed_and_known(): void
    {
        $this->mock(LrApiService::class, function (MockInterface $m) {
            $m->shouldReceive('lookupAgentStatus')->with('nvnv06@gmail.com')->andReturn(['result' => LrApiService::LOOKUP_FOUND, 'name' => 'Novie Villaflor', 'status' => 'active', 'team' => 'Leuterio Direct']);
            $m->shouldReceive('lookupAgentStatus')->with('nobody@gmail.com')->andReturn(['result' => LrApiService::LOOKUP_NOT_FOUND]);
        });
        DB::table('agents')->where('id', $this->agent)->update(['lr_employment_status' => 'active', 'lr_employment_lookup' => 'old@gmail.com']);

        $this->patchJson($this->url('/lr-email'), ['lr_email' => 'nvnv06@gmail.com'])->assertOk()->assertJsonPath('found', true)->assertJsonPath('team', 'Leuterio Direct');
        $this->assertNull(DB::table('agents')->where('id', $this->agent)->value('lr_email'), 'asking links nothing');

        $this->patchJson($this->url('/lr-email'), ['lr_email' => 'nobody@gmail.com', 'confirm' => true])->assertStatus(422);

        $this->patchJson($this->url('/lr-email'), ['lr_email' => 'nvnv06@gmail.com', 'confirm' => true])->assertOk()->assertJsonPath('linked', true);
        $agent = DB::table('agents')->where('id', $this->agent)->first();
        $this->assertSame('nvnv06@gmail.com', $agent->lr_email);
        $this->assertNull($agent->lr_employment_status, 'LR is asked again about the new address');
        $this->assertCount(1, $this->configAudits('lr_email_changed'));

        // Unlinking.
        $this->patchJson($this->url('/lr-email'), ['lr_email' => null, 'confirm' => true])->assertOk()->assertJsonPath('linked', false);
        $this->assertNull(DB::table('agents')->where('id', $this->agent)->value('lr_email'));
    }

    public function test_a_leuterio_email_another_agent_holds_cannot_be_linked(): void
    {
        DB::table('agents')->where('id', $this->other)->update(['lr_email' => 'taken@lr.test']);
        $this->mock(LrApiService::class, fn (MockInterface $m) => $m->shouldNotReceive('lookupAgentStatus'));

        $this->patchJson($this->url('/lr-email'), ['lr_email' => 'taken@lr.test', 'confirm' => true])->assertStatus(422)->assertJsonValidationErrors('lr_email');
    }

    public function test_the_region_is_one_of_the_office_regions_and_logged(): void
    {
        $this->patchJson($this->url('/region'), ['region' => 'moon'])->assertStatus(422);
        $this->patchJson($this->url('/region'), ['region' => 'davao'])->assertOk()->assertJsonPath('data.region', 'davao');

        $this->assertSame('davao', DB::table('agents')->where('id', $this->agent)->value('region'));
        $this->assertSame(['region' => 'cebu'], json_decode($this->configAudits('region_changed')->first()->old_values, true));
    }

    public function test_every_listing_moves_to_another_active_agent_and_keeps_its_address(): void
    {
        $a = $this->makeListing($this->agent);
        $b = $this->makeListing($this->agent);
        $this->makeListing($this->other);
        $slugs = DB::table('listings')->whereIn('id', [$a, $b])->orderBy('id')->pluck('slug')->all();

        $this->getJson($this->url('/transfer'))->assertOk()->assertJsonPath('listings.listings', 2);
        $this->postJson($this->url('/transfer-listings'), ['to_agent_id' => $this->other])->assertOk()->assertJsonPath('moved.listings', 2);

        $this->assertSame(0, DB::table('listings')->where('agent_id', $this->agent)->count());
        $this->assertSame(3, DB::table('listings')->where('agent_id', $this->other)->count());
        $this->assertSame($slugs, DB::table('listings')->whereIn('id', [$a, $b])->orderBy('id')->pluck('slug')->all());

        $row = $this->configAudits('listings_transferred')->first();
        $this->assertStringContainsString('moved 2 listings to Olga Other', $row->description);
        $this->assertStringContainsString('action ', $row->description);
    }

    public function test_listings_cannot_go_to_themselves_or_to_an_agent_who_is_not_active(): void
    {
        $this->makeListing($this->agent);

        $this->postJson($this->url('/transfer-listings'), ['to_agent_id' => $this->agent])->assertStatus(422);
        DB::table('agents')->where('id', $this->other)->update(['status' => 'resigned']);
        $this->postJson($this->url('/transfer-listings'), ['to_agent_id' => $this->other])->assertStatus(422)->assertJsonValidationErrors('to_agent_id');
        DB::table('agents')->where('id', $this->other)->update(['status' => 'active', 'deleted_at' => now()]);
        $this->postJson($this->url('/transfer-listings'), ['to_agent_id' => $this->other])->assertStatus(422);

        $this->assertSame(1, DB::table('listings')->where('agent_id', $this->agent)->count());
        $this->assertCount(0, $this->configAudits());
    }

    public function test_open_inquiries_move_with_their_thread_and_closed_ones_stay(): void
    {
        $client = $this->makeUser(self::CLIENT, ['name' => 'Cora']);
        $open = $this->conversation($client, 'accepted', $this->agentUser);
        $closed = $this->conversation($client, 'closed', $this->agentUser, 2);

        $this->postJson($this->url('/transfer-inquiries'), ['to_agent_id' => $this->other])->assertOk()->assertJsonPath('moved.moved', 1);

        $this->assertSame($this->otherUser, (int) DB::table('conversations')->where('id', $open)->value('agent_user_id'));
        $this->assertSame($this->agentUser, (int) DB::table('conversations')->where('id', $closed)->value('agent_user_id'));
        $this->assertSame(0, DB::table('conversation_users')->where('conversation_id', $open)->where('user_id', $this->agentUser)->count());
        $this->assertSame(1, DB::table('conversation_users')->where('conversation_id', $open)->where('user_id', $this->otherUser)->count());
        $this->assertSame(1, DB::table('inquiry_reassignments')->where('conversation_id', $open)->where('reassigned_by', $this->admin)->count());
        $this->assertCount(1, $this->configAudits('inquiries_transferred'));
    }

    public function test_sign_out_ends_every_session_and_a_sign_in_code_is_emailed_never_shown(): void
    {
        $this->token($this->agentUser, 'a');
        $this->token($this->agentUser, 'b');
        DB::table('device_tokens')->insert(['user_id' => $this->agentUser, 'token' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson($this->url('/sign-out'))->assertOk();
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->agentUser)->count());
        $this->assertSame(0, DB::table('device_tokens')->where('user_id', $this->agentUser)->count());
        $this->assertCount(1, $this->configAudits('signed_out_everywhere'));

        $answer = $this->postJson($this->url('/send-code'))->assertOk()->json();
        $code = (string) DB::table('users')->where('id', $this->agentUser)->value('verification');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $code);
        $this->assertStringNotContainsString($code, json_encode($answer));
        Mail::assertSent(LoginOtpMailer::class, fn (LoginOtpMailer $m) => $m->hasTo('old@gmail.com'));
        $this->assertStringNotContainsString($code, (string) $this->configAudits('sign_in_code_sent')->first()->new_values);
    }

    /** An inquiry (chat, conversation, both people in the thread) held by $agentUser. */
    private function conversation(int $client, string $status, int $agentUser, int $listing = 1): int
    {
        $chat = DB::table('chats')->insertGetId(['type' => 'listing', 'type_id' => $listing, 'user_id' => $client]);
        $id = DB::table('conversations')->insertGetId(['chat_id' => $chat, 'status' => $status, 'agent_user_id' => $agentUser]);

        foreach ([$client, $agentUser] as $user) {
            DB::table('conversation_users')->insert(['user_id' => $user, 'conversation_id' => $id]);
        }

        return $id;
    }
}
