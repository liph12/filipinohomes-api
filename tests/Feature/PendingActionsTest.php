<?php

namespace Tests\Feature;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Models\Agent;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKinds;
use App\Services\AiActions\AiAction;
use App\Services\AiActions\PendingActions;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Support\FakeActionKind;
use Tests\Support\FakeDraftKind;
use Tests\TestCase;

/**
 * The rules of a change Claude prepares for a person to confirm (docs/mcp.md, "Changes"), through a kind made for the
 * test: what proposing saves and limits, and that confirming checks the person again, shows a record that moved, claims
 * the action so a double press does it once, undoes everything when it cannot be done, and tags what it audits.
 */
class PendingActionsTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private User $admin;

    private User $agent;

    private PendingActions $actions;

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

        Schema::dropIfExists('audits');
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->text('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            $table->string('category', 64)->nullable();
            $table->string('source', 64)->nullable();
            $table->string('subject_label')->nullable();
            $table->string('user_role', 32)->nullable();
            $table->string('user_name', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });

        FakeActionKind::reset();
        ActionKinds::flush();
        ActionKinds::register(FakeActionKind::class);
        ActionKinds::register(FakeDraftKind::class);

        $this->admin = User::query()->findOrFail($this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']));
        [, $userId] = $this->makeAgent();
        $this->agent = User::query()->findOrFail($userId);
        $this->actions = app(PendingActions::class);

        CapabilitySwitch::set(Capability::Actions, 'on');
    }

    protected function tearDown(): void
    {
        ActionKinds::flush();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function propose(?User $person = null, int $record = 1, string $note = 'hello', string $kind = 'fake_note'): McpPendingAction
    {
        $person ??= $this->admin;

        return $this->actions->propose($person, McpRole::of($person), $kind, ['note' => $note], 'note', $record);
    }

    private function effects(): int
    {
        return DB::table('fake_effects')->count();
    }

    public function test_proposing_saves_a_waiting_change_and_changes_nothing(): void
    {
        $action = $this->propose();

        $this->assertSame(McpPendingAction::PENDING, $action->status);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $action->public_id);
        $this->assertSame($this->admin->id, $action->user_id);
        $this->assertSame('admin', $action->role);
        $this->assertSame('claude', $action->ai);
        $this->assertSame(['note' => 'hello'], $action->payload);
        $this->assertSame(hash('sha256', 'fake|1|one'), $action->fingerprint);
        $this->assertTrue(now()->addHours(24)->equalTo($action->expires_at));
        $this->assertSame(0, $this->effects());
        $this->assertSame(0, FakeActionKind::$runs);
    }

    public function test_a_kind_that_does_not_exist_cannot_be_prepared(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->propose(kind: 'nonsense');
    }

    public function test_a_newer_change_for_the_same_record_replaces_the_one_before_it(): void
    {
        $first = $this->propose(record: 7);
        $other = $this->propose(record: 8);
        $second = $this->propose(record: 7, note: 'again');

        $this->assertSame(McpPendingAction::SUPERSEDED, $first->fresh()->status);
        $this->assertSame(McpPendingAction::PENDING, $other->fresh()->status);
        $this->assertSame(McpPendingAction::PENDING, $second->fresh()->status);
        $this->assertSame(2, $this->actions->waiting($this->admin)->count());
    }

    public function test_at_most_ten_wait_for_one_person_and_the_limit_is_each_persons_own(): void
    {
        foreach (range(1, 10) as $record) {
            $this->propose(record: $record);
        }

        try {
            $this->propose(record: 11);
            $this->fail('the eleventh was prepared');
        } catch (Refusal $e) {
            $this->assertStringContainsString('10 changes waiting', $e->getMessage());
        }

        $this->assertSame(10, $this->actions->waiting($this->admin)->count());
        $this->assertSame('pending', $this->propose($this->agent, record: 1)->status, 'another person is not held to this person\'s limit');

        // A newer one for a record that is already waiting takes its place, so it is not one more.
        $this->assertSame(McpPendingAction::PENDING, $this->propose(record: 3)->status);
        $this->actions->decline($this->admin, $this->actions->waiting($this->admin)->first());
        $this->assertSame(McpPendingAction::PENDING, $this->propose(record: 12)->status);
    }

    public function test_a_draft_the_website_finishes_is_not_one_of_the_ten_that_wait_and_is_not_held_to_the_limit(): void
    {
        // Drafts first: a dozen wait, and the room for changes is untouched.
        foreach (range(1, 12) as $record) {
            $this->assertSame(McpPendingAction::PENDING, $this->propose(record: $record, kind: 'fake_draft')->status);
        }

        foreach (range(1, 10) as $record) {
            $this->propose(record: $record);
        }

        // Ten changes wait, which is the most: another change is refused (and counts ten, not twenty-two), a draft is not.
        try {
            $this->propose(record: 11);
            $this->fail('the eleventh change was prepared');
        } catch (Refusal $e) {
            $this->assertStringContainsString('10 changes waiting', $e->getMessage());
        }

        $this->assertSame(McpPendingAction::PENDING, $this->propose(record: 13, kind: 'fake_draft')->status);
        $this->assertSame(23, $this->actions->waiting($this->admin)->count());
    }

    public function test_one_that_ran_out_stops_counting_and_cannot_be_confirmed(): void
    {
        $action = $this->propose();
        Carbon::setTestNow(now()->addHours(25));

        $this->assertSame(0, $this->actions->waiting($this->admin)->count());
        $outcome = $this->actions->confirm($this->admin, $action->public_id);

        $this->assertSame(PendingActions::OVER, $outcome['state']);
        $this->assertSame(McpPendingAction::EXPIRED, $action->fresh()->status);
        $this->assertSame(0, $this->effects());
    }

    public function test_someone_elses_change_looks_like_one_that_is_not_there(): void
    {
        $action = $this->propose($this->admin);

        $this->assertNull($this->actions->find($this->agent, $action->public_id));
        $this->assertSame(PendingActions::NOT_FOUND, $this->actions->confirm($this->agent, $action->public_id)['state']);
        $this->assertSame(PendingActions::NOT_FOUND, $this->actions->confirm($this->admin, 'nonsense')['state']);
        $this->assertSame(0, $this->effects());
    }

    public function test_confirming_does_it_once_as_the_person_and_marks_it_done(): void
    {
        $action = $this->propose();

        $outcome = $this->actions->confirm($this->admin, $action->public_id);

        $this->assertSame(PendingActions::DONE, $outcome['state']);
        $this->assertSame('The note was written.', $outcome['result']['message']);
        $this->assertSame(1, FakeActionKind::$runs);
        $this->assertSame([['note' => 'hello', 'by' => $this->admin->id]], DB::table('fake_effects')->get(['note', 'by'])->map(fn ($row) => (array) $row)->all());

        $row = $action->fresh();
        $this->assertSame(McpPendingAction::DONE, $row->status);
        $this->assertNotNull($row->executed_at);
        $this->assertNull($row->claim_token);
        $this->assertSame('The note was written.', $row->result['message']);

        // The button pressed again, or a second tab, does nothing more.
        $again = $this->actions->confirm($this->admin, $action->public_id);
        $this->assertSame(PendingActions::OVER, $again['state']);
        $this->assertSame(1, FakeActionKind::$runs);
        $this->assertSame(1, $this->effects());
    }

    public function test_a_record_that_moved_after_the_person_looked_is_shown_again_and_nothing_is_done(): void
    {
        $action = $this->propose();
        $seen = $this->actions->detail($action, $this->admin);
        $this->assertFalse($seen['changed']);

        FakeActionKind::$state = 'two';
        $outcome = $this->actions->confirm($this->admin, $action->public_id, $seen['version']);

        $this->assertSame(PendingActions::CHANGED, $outcome['state']);
        $this->assertSame('two', $outcome['preview']->changes[0]['before']);
        $this->assertSame(hash('sha256', 'fake|1|two'), $outcome['version']);
        $this->assertSame(0, $this->effects());
        $this->assertSame(McpPendingAction::PENDING, $action->fresh()->status);

        // They read it again and confirm what they now see.
        $this->assertSame(PendingActions::DONE, $this->actions->confirm($this->admin, $action->public_id, $outcome['version'])['state']);
        $this->assertSame(1, $this->effects());
    }

    public function test_what_changed_since_claude_prepared_it_is_flagged_but_confirms_when_the_person_saw_it(): void
    {
        $action = $this->propose();
        FakeActionKind::$state = 'two';

        $detail = $this->actions->detail($action, $this->admin);
        $this->assertTrue($detail['changed']);
        $this->assertTrue($detail['can_confirm']);
        $this->assertSame(PendingActions::DONE, $this->actions->confirm($this->admin, $action->public_id, $detail['version'])['state']);
    }

    public function test_without_a_version_it_is_held_to_the_record_as_claude_prepared_it(): void
    {
        $action = $this->propose();
        FakeActionKind::$state = 'two';

        $this->assertSame(PendingActions::CHANGED, $this->actions->confirm($this->admin, $action->public_id)['state']);
        $this->assertSame(0, $this->effects());
    }

    public function test_the_person_their_role_and_the_switch_are_checked_again_when_they_confirm(): void
    {
        $action = $this->propose();

        CapabilitySwitch::set(Capability::Actions, 'off');
        $this->assertSame(PendingActions::NOT_ALLOWED, $this->actions->confirm($this->admin, $action->public_id)['state']);
        $this->assertFalse($this->actions->detail($action, $this->admin)['can_confirm']);

        CapabilitySwitch::set(Capability::Actions, 'admins');
        FakeActionKind::$may = false;
        $this->assertSame(PendingActions::NOT_ALLOWED, $this->actions->confirm($this->admin, $action->public_id)['state'], 'no longer theirs to make');

        FakeActionKind::$may = true;
        $this->assertSame(PendingActions::DONE, $this->actions->confirm($this->admin, $action->public_id)['state']);
        $this->assertSame(1, $this->effects());
    }

    public function test_an_agent_is_held_to_the_switch_and_to_a_role_that_still_covers_the_change(): void
    {
        $action = $this->propose($this->agent);

        CapabilitySwitch::set(Capability::Actions, 'admins');
        $this->assertSame(PendingActions::NOT_ALLOWED, $this->actions->confirm($this->agent, $action->public_id)['state']);

        CapabilitySwitch::set(Capability::Actions, 'on');
        // Prepared as a team leader, then no longer one: the role it was prepared for is not theirs now.
        DB::table('mcp_pending_actions')->where('id', $action->id)->update(['role' => 'team_leader']);
        $this->assertSame(PendingActions::NOT_ALLOWED, $this->actions->confirm($this->agent, $action->public_id)['state']);

        DB::table('mcp_pending_actions')->where('id', $action->id)->update(['role' => 'agent']);
        $this->assertSame(PendingActions::DONE, $this->actions->confirm($this->agent, $action->public_id)['state']);
    }

    public function test_a_change_that_is_blocked_cannot_be_confirmed_from_the_page(): void
    {
        $action = $this->propose();
        FakeActionKind::$state = 'blocked';

        $detail = $this->actions->detail($action, $this->admin);

        $this->assertSame('This note cannot be written now.', $detail['preview']->blocked);
        $this->assertFalse($detail['can_confirm']);
    }

    public function test_a_change_that_cannot_be_done_is_undone_told_plainly_and_closed(): void
    {
        $action = $this->propose();
        FakeActionKind::$refuse = 'That agent has already been changed by someone else.';

        $outcome = $this->actions->confirm($this->admin, $action->public_id);

        $this->assertSame(PendingActions::FAILED, $outcome['state']);
        $this->assertSame('That agent has already been changed by someone else.', $outcome['message']);
        $this->assertSame(0, $this->effects(), 'what it had written is undone');
        $this->assertSame(McpPendingAction::FAILED, $action->fresh()->status);
        $this->assertSame('That agent has already been changed by someone else.', $action->fresh()->error);
        $this->assertNull($action->fresh()->claim_token);
    }

    public function test_something_that_breaks_is_reported_and_shows_the_person_nothing_of_the_inside(): void
    {
        $action = $this->propose();
        FakeActionKind::$crash = true;

        $outcome = $this->actions->confirm($this->admin, $action->public_id);

        $this->assertSame(PendingActions::ERROR, $outcome['state']);
        $this->assertStringNotContainsString('SQLSTATE', (string) $outcome['message']);
        $this->assertStringNotContainsString('secret', (string) $outcome['message']);
        $this->assertSame(0, $this->effects());

        // Nothing was kept, so it is not over: the claim goes back and the person can press again.
        $this->assertSame(McpPendingAction::PENDING, $action->fresh()->status);
        $this->assertNull($action->fresh()->claim_token);
        $this->assertNull($action->fresh()->error);

        FakeActionKind::$crash = false;
        $this->assertSame(PendingActions::DONE, $this->actions->confirm($this->admin, $action->public_id)['state']);
        $this->assertSame(1, $this->effects());
    }

    public function test_a_claim_that_was_never_finished_is_given_back_by_the_next_look_and_not_only_by_a_press(): void
    {
        $action = $this->propose();
        DB::table('mcp_pending_actions')->where('id', $action->id)->update(['status' => 'executing', 'claimed_at' => now(), 'claim_token' => str_repeat('c', 32)]);

        // A claim that is fresh is left alone (a request may be making it right now).
        $this->assertSame(0, $this->actions->waiting($this->admin)->count());
        $this->assertSame('executing', $action->fresh()->status);

        Carbon::setTestNow(now()->addSeconds(McpPendingAction::CLAIM_SECONDS + 5));
        $detail = $this->actions->detail($this->actions->find($this->admin, $action->public_id), $this->admin);

        $this->assertSame('pending', $action->fresh()->status);
        $this->assertTrue($detail['can_confirm'], 'the page can be pressed again');
        $this->assertSame(1, $this->actions->waiting($this->admin)->count());

        // And one that nobody comes back to expires and is pruned like any other, instead of staying "executing" for good.
        DB::table('mcp_pending_actions')->where('id', $action->id)->update(['status' => 'executing', 'claimed_at' => now()->subMinutes(10), 'claim_token' => str_repeat('c', 32)]);
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame(1, $this->actions->sweep());
        $this->assertSame('expired', $action->fresh()->status);
        Carbon::setTestNow(now()->addDays(100));
        $this->assertSame(1, $this->actions->prune(90));
    }

    public function test_what_a_person_may_no_longer_have_is_not_in_their_list(): void
    {
        $this->propose();
        $this->propose(record: 2);

        CapabilitySwitch::set(Capability::Actions, 'off');
        $this->assertSame(0, $this->actions->waiting($this->admin)->count());

        CapabilitySwitch::set(Capability::Actions, 'on');
        $this->assertSame(2, $this->actions->waiting($this->admin)->count());
    }

    public function test_what_an_ended_connection_or_key_prepared_is_cancelled_and_nothing_else(): void
    {
        $through = $this->propose(record: 1);
        $other = $this->propose(record: 2);
        $mine = $this->propose(record: 3);
        DB::table('mcp_pending_actions')->where('id', $through->id)->update(['mcp_connection_id' => 7]);
        DB::table('mcp_pending_actions')->where('id', $other->id)->update(['mcp_connection_id' => 8]);
        DB::table('mcp_pending_actions')->where('id', $mine->id)->update(['mcp_key_id' => 5]);

        $this->assertSame(1, PendingActions::cancelPreparedThrough(connectionId: 7));
        $this->assertSame('declined', $through->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);

        $this->assertSame(1, PendingActions::cancelPreparedThrough(keyId: 5));
        $this->assertSame('declined', $mine->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);
        $this->assertSame(0, PendingActions::cancelPreparedThrough(), 'with nothing named it does nothing');

        // One that was already made is history, and is left as it is.
        DB::table('mcp_pending_actions')->where('id', $other->id)->update(['status' => 'done']);
        $this->assertSame(0, PendingActions::cancelPreparedThrough(connectionId: 8));
        $this->assertSame('done', $other->fresh()->status);
    }

    public function test_a_second_request_while_one_is_making_the_change_is_told_to_wait(): void
    {
        $action = $this->propose();
        $inner = null;
        FakeActionKind::$during = function (McpPendingAction $running) use (&$inner): void {
            // At this moment the first request holds the claim: a second press arrives.
            $inner = $this->actions->confirm($this->admin, $running->public_id);
        };

        $first = $this->actions->confirm($this->admin, $action->public_id);

        $this->assertSame(PendingActions::DONE, $first['state']);
        $this->assertSame(PendingActions::BUSY, $inner['state']);
        $this->assertSame(1, FakeActionKind::$runs);
        $this->assertSame(1, $this->effects());
    }

    public function test_a_claim_that_was_never_finished_is_the_persons_again_after_a_while(): void
    {
        $action = $this->propose();
        DB::table('mcp_pending_actions')->where('id', $action->id)->update(['status' => 'executing', 'claimed_at' => now(), 'claim_token' => str_repeat('a', 32)]);

        $this->assertSame(PendingActions::BUSY, $this->actions->confirm($this->admin, $action->public_id)['state']);
        $this->assertSame(0, $this->effects());

        Carbon::setTestNow(now()->addSeconds(McpPendingAction::CLAIM_SECONDS + 5));
        $this->assertSame(PendingActions::DONE, $this->actions->confirm($this->admin, $action->public_id)['state']);
        $this->assertSame(1, $this->effects());
    }

    public function test_declining_closes_it_and_a_second_decline_or_a_confirm_after_it_does_nothing(): void
    {
        $action = $this->propose();

        $this->assertTrue($this->actions->decline($this->admin, $action));
        $this->assertSame(McpPendingAction::DECLINED, $action->fresh()->status);
        $this->assertFalse($this->actions->decline($this->admin, $action));
        $this->assertSame(PendingActions::OVER, $this->actions->confirm($this->admin, $action->public_id)['state']);
        $this->assertSame(0, $this->effects());
        $this->assertFalse($this->actions->decline($this->agent, $this->propose($this->admin, 2)), 'not theirs to decline');
    }

    public function test_a_draft_is_used_by_the_website_and_never_confirmed(): void
    {
        $draft = $this->propose(kind: 'fake_draft');

        $this->assertSame(PendingActions::NOT_CONFIRMABLE, $this->actions->confirm($this->admin, $draft->public_id)['state']);
        $this->assertFalse($this->actions->used($this->agent, $draft), 'someone else cannot mark it');
        $this->assertTrue($this->actions->used($this->admin, $draft));
        $this->assertSame(McpPendingAction::DONE, $draft->fresh()->status);
        $this->assertFalse($this->actions->used($this->admin, $draft), 'once');

        $this->assertFalse($this->actions->used($this->admin, $this->propose(record: 5)), 'a change the confirm page makes is not "used"');
    }

    public function test_the_audit_rows_of_a_confirmed_change_are_tagged_and_say_who_did_it_through_which_ai(): void
    {
        config(['audit.console' => true]);
        [$agentId] = $this->makeAgent(['status' => 'active']);
        $action = $this->propose();

        AiAction::run($action, function () use ($agentId): void {
            $agent = Agent::query()->findOrFail($agentId);
            $agent->auditSource = 'admin_status_dropdown';
            $agent->auditDescription = 'Status: active → inactive';
            $agent->update(['status' => 'inactive']);
        });

        $agent = Agent::query()->findOrFail($agentId);
        $agent->auditSource = 'admin_status_dropdown';
        $agent->update(['status' => 'active']);

        $rows = DB::table('audits')->where('auditable_type', Agent::class)->where('auditable_id', $agentId)->where('event', 'updated')->orderBy('id')->get();

        $this->assertCount(2, $rows);
        $this->assertSame('ai_action', $rows[0]->tags);
        $this->assertSame('admin_status_dropdown', $rows[0]->source, 'the source other code reads is left as the service set it');
        $this->assertStringContainsString('Status: active → inactive', (string) $rows[0]->description);
        $this->assertStringContainsString('Done through Claude and confirmed by the person on the website', (string) $rows[0]->description);
        $this->assertStringContainsString($action->public_id, (string) $rows[0]->description);
        $this->assertNull($rows[1]->tags, 'what is done outside a confirmed change is not tagged');
        $this->assertNull(AiAction::current());
    }

    public function test_sweep_and_prune_only_touch_what_is_over(): void
    {
        $waiting = $this->propose(record: 1);
        $old = $this->propose(record: 2);
        $done = $this->propose(record: 3);
        $this->actions->confirm($this->admin, $done->public_id);
        $this->actions->decline($this->admin, $this->actions->find($this->admin, $old->public_id));

        Carbon::setTestNow(now()->addHours(30));
        $this->assertSame(1, $this->actions->sweep(), 'only the one still waiting past its end');
        $this->assertSame(McpPendingAction::EXPIRED, $waiting->fresh()->status);
        $this->assertSame(0, $this->actions->sweep(), 'twice is harmless');

        $this->assertSame(0, $this->actions->prune(90));
        Carbon::setTestNow(now()->addDays(91));
        $this->assertSame(3, $this->actions->prune(90));
        $this->assertSame(0, McpPendingAction::query()->count());
    }

    public function test_a_change_nobody_else_can_see_is_made_at_once_and_kept_as_done(): void
    {
        config(['audit.console' => true]);
        [$agentId] = $this->makeAgent(['status' => 'active']);

        $action = $this->actions->runNow($this->admin, McpRole::Admin, 'fake_note', ['note' => 'hidden'], 'note', null, function (McpPendingAction $running) use ($agentId): array {
            Agent::query()->findOrFail($agentId)->update(['region' => 'davao']);
            DB::table('fake_effects')->insert(['note' => 'hidden', 'by' => 0]);

            return ['message' => 'Saved hidden.', 'link' => 'https://filipinohomes.com/x', 'record_id' => 42];
        });

        $this->assertSame(McpPendingAction::DONE, $action->status);
        $this->assertSame(42, $action->record_id);
        $this->assertSame('Saved hidden.', $action->fresh()->result['message']);
        $this->assertNotNull($action->executed_at);
        $this->assertSame(0, $this->actions->waiting($this->admin)->count(), 'it never waits, and never counts against the limit');
        $this->assertSame('ai_action', DB::table('audits')->where('auditable_type', Agent::class)->value('tags'));
    }

    public function test_a_change_made_at_once_that_throws_keeps_nothing(): void
    {
        try {
            $this->actions->runNow($this->admin, McpRole::Admin, 'fake_note', [], 'note', null, function (): array {
                DB::table('fake_effects')->insert(['note' => 'half', 'by' => 0]);

                throw new Refusal('No.');
            });
            $this->fail('it was kept');
        } catch (Refusal) {
            $this->assertSame(0, $this->effects());
            $this->assertSame(0, McpPendingAction::query()->count());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->actions->runNow($this->admin, McpRole::Admin, 'nonsense', [], null, null, fn (): array => ['message' => '', 'link' => null]);
    }

    public function test_the_ai_is_named_for_a_person_to_read(): void
    {
        $this->assertSame('Claude', PendingActions::aiName($this->propose()));
    }
}
