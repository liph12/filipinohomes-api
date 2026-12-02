<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpRole;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKinds;
use App\Services\AiActions\PendingActions;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Support\Impersonation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Support\FakeActionKind;
use Tests\Support\FakeDraftKind;
use Tests\TestCase;

/**
 * What the website calls to let a person confirm a change Claude prepared (docs/mcp.md, "Changes"): the list, one to
 * read, confirm and cancel. Only the person's own is ever visible, and nothing here answers 401 for a change that is
 * missing, over or not theirs (the website signs a person out on a 401).
 */
class McpActionsApiTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private User $admin;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        $this->createExecutiveReportTables();
        (require database_path('migrations/2026_12_03_000001_create_mcp_pending_actions_table.php'))->up();

        Schema::create('fake_effects', function (Blueprint $table) {
            $table->id();
            $table->string('note');
            $table->unsignedBigInteger('by');
        });

        FakeActionKind::reset();
        ActionKinds::flush();
        ActionKinds::register(FakeActionKind::class);
        ActionKinds::register(FakeDraftKind::class);

        $this->admin = User::query()->findOrFail($this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']));
        [, $userId] = $this->makeAgent();
        $this->agent = User::query()->findOrFail($userId);

        CapabilitySwitch::set(Capability::Actions, 'on');
    }

    protected function tearDown(): void
    {
        ActionKinds::flush();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function prepare(User $person, int $record = 1, string $kind = 'fake_note'): McpPendingAction
    {
        return app(PendingActions::class)->propose($person, McpRole::of($person), $kind, ['note' => 'hello'], 'note', $record);
    }

    public function test_nothing_is_open_without_signing_in(): void
    {
        $action = $this->prepare($this->admin);

        $this->getJson('/api/mcp/actions')->assertUnauthorized();
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertUnauthorized();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertUnauthorized();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/decline')->assertUnauthorized();
        $this->assertSame(0, DB::table('fake_effects')->count());
    }

    public function test_the_list_is_the_persons_own_waiting_changes_newest_first(): void
    {
        $first = $this->prepare($this->admin, 1);
        $second = $this->prepare($this->admin, 2);
        $this->prepare($this->agent, 3);
        app(PendingActions::class)->decline($this->admin, $this->prepare($this->admin, 4));

        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/mcp/actions')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(2, $response->json('waiting'));
        $this->assertSame([$second->public_id, $first->public_id], array_column($response->json('data'), 'id'));
        $row = $response->json('data.0');
        $this->assertSame(['id', 'kind', 'title', 'status', 'confirmable', 'ai', 'prepared_at', 'expires_at', 'open_path'], array_keys($row));
        $this->assertSame('pending', $row['status']);
        $this->assertSame(['id' => 'claude', 'name' => 'Claude'], $row['ai']);
        $this->assertSame('Write note hello', $row['title']);
        $this->assertSame('/connect/action?id='.$second->public_id, $row['open_path']);
        $this->assertTrue($row['confirmable']);
    }

    public function test_one_change_is_read_from_the_record_as_it_is_now(): void
    {
        $action = $this->prepare($this->admin);
        FakeActionKind::$state = 'two';

        Sanctum::actingAs($this->admin);
        $data = $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk()->json('data');

        $this->assertSame('pending', $data['status']);
        $this->assertSame('Write the note "hello"', $data['preview']['summary']);
        $this->assertSame('two', $data['preview']['changes'][0]['before'], 'what the person is shown is the record now, not what Claude saw');
        $this->assertSame('Write the note', $data['preview']['confirm_label']);
        $this->assertSame(['Nobody else is told.'], $data['preview']['consequences']);
        $this->assertSame(hash('sha256', 'fake|1|two'), $data['version']);
        $this->assertTrue($data['can_confirm']);
        $this->assertTrue($data['changed_since_prepared']);
        $this->assertNull($data['result']);
    }

    public function test_someone_elses_change_and_a_made_up_id_are_not_there(): void
    {
        $action = $this->prepare($this->admin);

        Sanctum::actingAs($this->agent);
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertNotFound();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertNotFound();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/decline')->assertNotFound();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/used')->assertNotFound();
        $this->getJson('/api/mcp/actions/'.str_repeat('a', 32))->assertNotFound();
        $this->getJson('/api/mcp/actions/not-an-id')->assertNotFound();
        $this->assertSame(0, DB::table('fake_effects')->count());
        $this->assertSame('pending', $action->fresh()->status);
    }

    public function test_confirming_does_it_and_says_what_was_done(): void
    {
        $action = $this->prepare($this->admin);

        Sanctum::actingAs($this->admin);
        $version = $this->getJson('/api/mcp/actions/'.$action->public_id)->json('data.version');
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm', ['version' => $version])
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.result.message', 'The note was written.')
            ->assertJsonPath('data.result.link', 'https://filipinohomes.com/notes/1')
            ->assertJsonPath('data.result.link_label', 'Open the note');

        $this->assertSame(1, DB::table('fake_effects')->count());

        $after = $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk()->json('data');
        $this->assertSame('done', $after['status']);
        $this->assertSame('The note was written.', $after['result']['message']);
        $this->assertSame('Open the note', $after['result']['link_label']);
        $this->assertNull($after['preview']);
        $this->assertFalse($after['can_confirm']);

        // A second press is told it was already made, and does nothing more.
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm', ['version' => $version])
            ->assertStatus(410)
            ->assertJsonPath('status', 'done');
        $this->assertSame(1, DB::table('fake_effects')->count());
    }

    public function test_a_record_that_moved_is_answered_with_the_fresh_preview_and_nothing_is_done(): void
    {
        $action = $this->prepare($this->admin);

        Sanctum::actingAs($this->admin);
        $version = $this->getJson('/api/mcp/actions/'.$action->public_id)->json('data.version');
        FakeActionKind::$state = 'two';

        $response = $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm', ['version' => $version])
            ->assertStatus(409)
            ->assertJsonPath('status', 'changed')
            ->assertJsonPath('data.preview.changes.0.before', 'two')
            ->assertJsonPath('data.can_confirm', true);

        $this->assertSame(0, DB::table('fake_effects')->count());
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm', ['version' => $response->json('data.version')])->assertOk();
        $this->assertSame(1, DB::table('fake_effects')->count());
    }

    public function test_a_version_that_is_not_one_is_refused_before_anything_happens(): void
    {
        $action = $this->prepare($this->admin);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm', ['version' => 'abc'])->assertUnprocessable();
        $this->assertSame(0, DB::table('fake_effects')->count());
    }

    public function test_a_switch_that_was_turned_off_after_it_was_prepared_stops_the_confirm(): void
    {
        $action = $this->prepare($this->admin);
        CapabilitySwitch::set(Capability::Actions, 'off');

        Sanctum::actingAs($this->admin);
        // What waits for a person the switch no longer lets have it is not there for them: not in the list, not on the page.
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertNotFound();
        $this->getJson('/api/mcp/actions')->assertOk()->assertJsonPath('waiting', 0);
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertForbidden()->assertJsonPath('status', 'not_allowed');
        $this->assertSame(0, DB::table('fake_effects')->count());

        // It comes back with the switch.
        CapabilitySwitch::set(Capability::Actions, 'on');
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk();
    }

    public function test_an_admin_signed_in_as_someone_reads_what_they_see_and_does_not_press_their_buttons(): void
    {
        $action = $this->prepare($this->agent, 1);
        $draft = $this->prepare($this->agent, 2, 'fake_draft');

        // The token an admin's "sign in as" makes carries the admin's id in its name.
        $this->agent->withAccessToken(new PersonalAccessToken(['name' => Impersonation::tokenName($this->admin->id)]));
        $this->actingAs($this->agent, 'sanctum');

        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk();
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertForbidden()->assertJsonPath('status', 'not_allowed');
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/decline')->assertForbidden();
        $this->postJson('/api/mcp/actions/'.$draft->public_id.'/used')->assertForbidden();

        $this->assertSame(0, DB::table('fake_effects')->count());
        $this->assertSame(['pending', 'pending'], McpPendingAction::query()->orderBy('id')->pluck('status')->all());

        // Their own sign-in does.
        Sanctum::actingAs($this->agent);
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertOk();
    }

    public function test_a_change_that_cannot_be_made_is_told_plainly(): void
    {
        $action = $this->prepare($this->admin);
        FakeActionKind::$refuse = 'That agent is already inactive.';

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'That agent is already inactive.');
        $this->assertSame(0, DB::table('fake_effects')->count());
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error', 'That agent is already inactive.');
    }

    public function test_cancelling_closes_it(): void
    {
        $action = $this->prepare($this->admin);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/decline')->assertOk()->assertJsonPath('data.status', 'declined');
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/decline')->assertStatus(410)->assertJsonPath('status', 'declined');
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertStatus(410)->assertJsonPath('status', 'declined');
        $this->assertSame(0, DB::table('fake_effects')->count());
        $this->getJson('/api/mcp/actions')->assertOk()->assertJsonPath('waiting', 0);
    }

    public function test_one_that_ran_out_is_told_so_and_not_signed_out(): void
    {
        $action = $this->prepare($this->admin);
        Carbon::setTestNow(now()->addHours(25));

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertStatus(410)->assertJsonPath('status', 'expired');
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk()->assertJsonPath('data.status', 'expired');
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/decline')->assertStatus(410)->assertJsonPath('status', 'expired');
    }

    public function test_a_draft_is_marked_used_by_its_page_and_is_never_confirmed_here(): void
    {
        $draft = $this->prepare($this->agent, 1, 'fake_draft');
        $change = $this->prepare($this->agent, 2);

        Sanctum::actingAs($this->agent);
        $this->postJson('/api/mcp/actions/'.$draft->public_id.'/confirm')->assertStatus(422)->assertJsonPath('status', 'not_confirmable');
        $this->postJson('/api/mcp/actions/'.$change->public_id.'/used')->assertStatus(422)->assertJsonPath('status', 'not_confirmable');
        $this->postJson('/api/mcp/actions/'.$draft->public_id.'/used')->assertOk()->assertJsonPath('data.status', 'done');
        $this->postJson('/api/mcp/actions/'.$draft->public_id.'/used')->assertStatus(410)->assertJsonPath('status', 'done');
        $this->assertSame('pending', $change->fresh()->status);
    }

    public function test_a_draft_hands_its_page_what_it_needs_and_a_change_has_no_draft(): void
    {
        $draft = $this->prepare($this->agent, 9, 'fake_draft');
        $change = $this->prepare($this->agent, 2);

        Sanctum::actingAs($this->agent);
        $this->getJson('/api/mcp/actions/'.$draft->public_id)->assertOk()
            ->assertJsonPath('data.draft.text', 'hello')
            ->assertJsonPath('data.draft.open_path', '/agent/listing-inquiries?chat=9&reply='.$draft->public_id)
            ->assertJsonPath('data.preview', null);
        $this->getJson('/api/mcp/actions/'.$change->public_id)->assertOk()->assertJsonPath('data.draft', null);

        $this->postJson('/api/mcp/actions/'.$draft->public_id.'/used')->assertOk();
        $this->getJson('/api/mcp/actions/'.$draft->public_id)->assertOk()->assertJsonPath('data.draft', null)->assertJsonPath('data.status', 'done');
    }

    public function test_a_press_while_it_is_being_made_is_told_to_wait(): void
    {
        $action = $this->prepare($this->admin);
        DB::table('mcp_pending_actions')->where('id', $action->id)->update(['status' => 'executing', 'claimed_at' => now(), 'claim_token' => str_repeat('b', 32)]);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/confirm')->assertStatus(409)->assertJsonPath('status', 'busy');
        $this->postJson('/api/mcp/actions/'.$action->public_id.'/decline')->assertStatus(409)->assertJsonPath('status', 'busy');
        $this->getJson('/api/mcp/actions/'.$action->public_id)->assertOk()->assertJsonPath('data.status', 'pending');
    }
}
