<?php

namespace Tests\Feature;

use App\Mail\ReactivationApprovedMailer;
use App\Models\Agent;
use App\Models\ReactivationRequest;
use App\Models\User;
use App\Services\Agent\AgentStatusEffects;
use App\Services\Agent\ReactivationDecider;
use App\Services\Agent\ReactivationRefused;
use App\Services\AuditMailService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The service that decides a reactivation request (the Reactivation Requests page's buttons and a change Claude prepared
 * run it): every way an accept and a decline can go, and that what leaves the database (the purge, the search engines'
 * ping, the email) waits for the commit, so a decision that is undone sends nothing. The endpoints around it are
 * ReactivationRequestTest's and ReactivationDecisionEndpointsTest's.
 */
class ReactivationDeciderTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const REASON = 'I was on a long leave and could not log in; I will sign in every week from now on.';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        // The audit trail is not written from the console by default, which is where a test runs.
        config(['audit.console' => true]);
        $this->createExecutiveReportTables();
        (require database_path('migrations/2026_11_20_000001_create_reactivation_requests_table.php'))->up();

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

        $this->admin = User::query()->findOrFail($this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A deactivated agent who has been away, with a request waiting: [agent id, user id, request id]. */
    private function waiting(string $status = 'deactivated'): array
    {
        [$agentId, $userId] = $this->makeAgent(['first_name' => 'Donita', 'last_name' => 'Dela Cruz', 'status' => $status], ['name' => 'Donita Dela Cruz', 'last_online_at' => now()->subDays(60)->format('Y-m-d H:i:s')]);

        $requestId = DB::table('reactivation_requests')->insertGetId([
            'agent_id' => $agentId, 'user_id' => $userId, 'reason' => self::REASON, 'status' => 'pending',
            'created_at' => now()->subDay()->format('Y-m-d H:i:s'), 'updated_at' => now()->subDay()->format('Y-m-d H:i:s'),
        ]);

        return [$agentId, $userId, $requestId];
    }

    private function decider(): ReactivationDecider
    {
        return app(ReactivationDecider::class);
    }

    private function statusOf(int $agentId): string
    {
        return (string) DB::table('agents')->where('id', $agentId)->value('status');
    }

    private function requestOf(int $requestId): object
    {
        return DB::table('reactivation_requests')->where('id', $requestId)->first();
    }

    private function agentAudits(int $agentId): int
    {
        return DB::table('audits')->where('auditable_type', Agent::class)->where('auditable_id', $agentId)->count();
    }

    private function effects(int $times): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->times($times));
    }

    // ── Accepting ───────────────────────────────────────────────────────────

    public function test_accepting_sets_the_agent_active_restarts_the_clock_and_marks_the_request(): void
    {
        Mail::fake();
        $this->effects(1);
        [$agentId, $userId, $requestId] = $this->waiting();

        $result = $this->decider()->approve($requestId, $this->admin);

        $this->assertSame(['request', 'agent'], array_keys($result));
        $this->assertInstanceOf(ReactivationRequest::class, $result['request']);
        $this->assertInstanceOf(Agent::class, $result['agent']);
        $this->assertSame($requestId, $result['request']->id);
        $this->assertSame($agentId, $result['agent']->id);

        $this->assertSame('active', $this->statusOf($agentId));
        $this->assertSame(now()->format('Y-m-d H:i:s'), (string) DB::table('users')->where('id', $userId)->value('last_online_at'));

        $request = $this->requestOf($requestId);
        $this->assertSame('approved', $request->status);
        $this->assertSame($this->admin->id, (int) $request->reviewed_by);
        $this->assertNotNull($request->reviewed_at);
        $this->assertNull($request->admin_note);
    }

    public function test_accepting_is_audited_as_a_reactivation_approval_naming_the_request(): void
    {
        Mail::fake();
        $this->effects(1);
        [$agentId, , $requestId] = $this->waiting();

        $this->decider()->approve($requestId, $this->admin);

        $audit = DB::table('audits')->where('auditable_type', Agent::class)->where('auditable_id', $agentId)->sole();
        $this->assertSame('reactivation_approval', $audit->source);
        $this->assertContains($audit->source, Agent::ADMIN_STATUS_SOURCES);
        $this->assertSame("Status: deactivated → active (reactivation request #{$requestId})", $audit->description);
    }

    public function test_accepting_emails_the_agent_once_and_purges_once_when_there_is_no_transaction_around_it(): void
    {
        Mail::fake();
        $this->effects(1);
        [, $userId, $requestId] = $this->waiting();

        $this->decider()->approve($requestId, $this->admin);

        Mail::assertSentCount(1);
        Mail::assertSent(ReactivationApprovedMailer::class, fn (ReactivationApprovedMailer $mail): bool => $mail->hasTo((string) DB::table('users')->where('id', $userId)->value('email')) && $mail->agentName === 'Donita Dela Cruz');
    }

    public function test_the_agent_is_named_by_the_account_when_the_agent_has_no_name_of_their_own(): void
    {
        Mail::fake();
        $this->effects(1);
        [$agentId, , $requestId] = $this->waiting();
        DB::table('agents')->where('id', $agentId)->update(['first_name' => '', 'last_name' => '']);

        $this->decider()->approve($requestId, $this->admin);

        Mail::assertSent(ReactivationApprovedMailer::class, fn (ReactivationApprovedMailer $mail): bool => $mail->agentName === 'Donita Dela Cruz');
    }

    public function test_an_agent_with_no_email_is_reactivated_and_nothing_is_sent(): void
    {
        Mail::fake();
        $this->effects(1);
        [$agentId, $userId, $requestId] = $this->waiting();
        DB::table('users')->where('id', $userId)->update(['email' => null]);

        $this->decider()->approve($requestId, $this->admin);

        $this->assertSame('active', $this->statusOf($agentId));
        Mail::assertNothingSent();
    }

    public function test_accepting_a_request_that_was_already_handled_is_refused_and_changes_nothing(): void
    {
        Mail::fake();
        $this->effects(0);

        foreach (['approved', 'declined'] as $handled) {
            [$agentId, , $requestId] = $this->waiting();
            DB::table('reactivation_requests')->where('id', $requestId)->update(['status' => $handled]);

            try {
                $this->decider()->approve($requestId, $this->admin);
                $this->fail('it should have been refused');
            } catch (ReactivationRefused $e) {
                $this->assertSame('This request was already handled.', $e->getMessage());
            }

            $this->assertSame('deactivated', $this->statusOf($agentId), $handled);
            $this->assertSame($handled, $this->requestOf($requestId)->status);
            $this->assertSame(0, $this->agentAudits($agentId));
        }

        Mail::assertNothingSent();
    }

    public function test_accepting_when_the_agent_is_not_deactivated_any_more_or_is_gone_is_refused_and_the_request_stays_waiting(): void
    {
        Mail::fake();
        $this->effects(0);
        $message = 'This agent is no longer deactivated, so there is nothing to reactivate. Decline the request to clear it.';

        [$terminated, , $terminatedRequest] = $this->waiting('terminated');
        [$removed, , $removedRequest] = $this->waiting();
        DB::table('agents')->where('id', $removed)->update(['deleted_at' => now()]);
        [$deleted, , $deletedRequest] = $this->waiting();
        // The request is deleted with its agent where the database holds the key, so this is the row without its agent.
        Schema::disableForeignKeyConstraints();
        DB::table('agents')->where('id', $deleted)->delete();
        Schema::enableForeignKeyConstraints();

        foreach ([$terminatedRequest, $removedRequest, $deletedRequest] as $requestId) {
            try {
                $this->decider()->approve($requestId, $this->admin);
                $this->fail('it should have been refused');
            } catch (ReactivationRefused $e) {
                $this->assertSame($message, $e->getMessage());
            }

            $this->assertSame('pending', $this->requestOf($requestId)->status);
        }

        $this->assertSame('terminated', $this->statusOf($terminated));
        $this->assertSame('deactivated', $this->statusOf($removed));
        $this->assertSame(0, $this->agentAudits($terminated) + $this->agentAudits($removed));
        Mail::assertNothingSent();
    }

    public function test_accepting_a_request_that_does_not_exist_is_a_missing_model(): void
    {
        $this->effects(0);

        $this->expectException(ModelNotFoundException::class);
        $this->decider()->approve(9999, $this->admin);
    }

    // ── What leaves the database waits for the commit ───────────────────────

    public function test_inside_a_transaction_the_purge_and_the_email_wait_for_the_commit_and_then_happen_once(): void
    {
        Mail::fake();
        $purged = 0;
        $this->mock(AgentStatusEffects::class, function (MockInterface $effects) use (&$purged): void {
            $effects->shouldReceive('afterChange')->once()->andReturnUsing(function () use (&$purged): void {
                $purged++;
            });
        });
        [$agentId, , $requestId] = $this->waiting();

        DB::transaction(function () use ($requestId, $agentId, &$purged): void {
            $this->decider()->approve($requestId, $this->admin);

            $this->assertSame('active', $this->statusOf($agentId), 'the change is made inside the transaction');
            $this->assertSame(0, $purged, 'the purge has not run');
            Mail::assertNothingSent();
        });

        $this->assertSame(1, $purged);
        Mail::assertSentCount(1);
    }

    public function test_a_decision_that_is_undone_sends_nothing_and_purges_nothing(): void
    {
        Mail::fake();
        $this->effects(0);
        [$agentId, $userId, $requestId] = $this->waiting();

        try {
            DB::transaction(function () use ($requestId): void {
                $this->decider()->approve($requestId, $this->admin);

                throw new RuntimeException('something after it went wrong');
            });
            $this->fail('the transaction should have been undone');
        } catch (RuntimeException $e) {
            $this->assertSame('something after it went wrong', $e->getMessage());
        }

        $this->assertSame('deactivated', $this->statusOf($agentId));
        $this->assertSame('pending', $this->requestOf($requestId)->status);
        $this->assertSame(now()->subDays(60)->format('Y-m-d H:i:s'), (string) DB::table('users')->where('id', $userId)->value('last_online_at'));
        $this->assertSame(0, $this->agentAudits($agentId));
        Mail::assertNothingSent();
    }

    public function test_a_failing_purge_does_not_fail_the_decision_and_the_email_still_goes(): void
    {
        Mail::fake();
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->once()->andThrow(new RuntimeException('cache host down')));
        [$agentId, , $requestId] = $this->waiting();

        DB::transaction(fn () => $this->decider()->approve($requestId, $this->admin));

        $this->assertSame('active', $this->statusOf($agentId));
        $this->assertSame('approved', $this->requestOf($requestId)->status);
        Mail::assertSentCount(1);
    }

    public function test_a_failing_email_does_not_fail_the_decision_and_is_audited_for_follow_up(): void
    {
        $this->effects(1);
        $this->mock(AuditMailService::class, fn (MockInterface $audit) => $audit->shouldReceive('recordFailure')->once()->withArgs(fn ($error, string $mailable, array $recipients, ?string $subject): bool => $error->getMessage() === 'smtp down'
            && $mailable === ReactivationApprovedMailer::class
            && $subject === 'Your Filipino Homes account is active again'));
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp down'));
        [$agentId, , $requestId] = $this->waiting();

        DB::transaction(fn () => $this->decider()->approve($requestId, $this->admin));

        $this->assertSame('active', $this->statusOf($agentId));
        $this->assertSame('approved', $this->requestOf($requestId)->status);
    }

    // ── Declining ───────────────────────────────────────────────────────────

    public function test_declining_marks_the_request_with_the_note_and_leaves_the_agent_alone(): void
    {
        Mail::fake();
        $this->effects(0);
        [$agentId, $userId, $requestId] = $this->waiting();

        $request = $this->decider()->decline($requestId, $this->admin, '  Please speak to your branch first.  ');

        $this->assertInstanceOf(ReactivationRequest::class, $request);
        $row = $this->requestOf($requestId);
        $this->assertSame('declined', $row->status);
        $this->assertSame('Please speak to your branch first.', $row->admin_note);
        $this->assertSame($this->admin->id, (int) $row->reviewed_by);
        $this->assertNotNull($row->reviewed_at);

        $this->assertSame('deactivated', $this->statusOf($agentId));
        $this->assertSame(0, $this->agentAudits($agentId));
        $this->assertSame(now()->subDays(60)->format('Y-m-d H:i:s'), (string) DB::table('users')->where('id', $userId)->value('last_online_at'), 'the clock is not restarted');
        Mail::assertNothingSent();
    }

    public function test_a_blank_note_is_kept_as_nothing(): void
    {
        $this->effects(0);

        foreach ([null, '', '   ', "\n\t "] as $note) {
            [, , $requestId] = $this->waiting();

            $this->decider()->decline($requestId, $this->admin, $note);

            $this->assertNull($this->requestOf($requestId)->admin_note, var_export($note, true));
        }
    }

    public function test_declining_works_whatever_the_agents_status_is_now_which_is_how_a_stale_request_is_cleared(): void
    {
        $this->effects(0);

        foreach (['active', 'terminated'] as $status) {
            [$agentId, , $requestId] = $this->waiting($status);

            $this->decider()->decline($requestId, $this->admin, null);

            $this->assertSame('declined', $this->requestOf($requestId)->status);
            $this->assertSame($status, $this->statusOf($agentId));
        }

        [$removed, , $removedRequest] = $this->waiting();
        DB::table('agents')->where('id', $removed)->update(['deleted_at' => now()]);
        $this->decider()->decline($removedRequest, $this->admin, null);
        $this->assertSame('declined', $this->requestOf($removedRequest)->status);
    }

    public function test_declining_a_request_that_was_already_handled_is_refused_and_keeps_the_first_decision(): void
    {
        $this->effects(0);
        [, , $requestId] = $this->waiting();
        $this->decider()->decline($requestId, $this->admin, 'First word.');

        try {
            $this->decider()->decline($requestId, $this->admin, 'Second word.');
            $this->fail('it should have been refused');
        } catch (ReactivationRefused $e) {
            $this->assertSame('This request was already handled.', $e->getMessage());
        }

        $this->assertSame('First word.', $this->requestOf($requestId)->admin_note);

        [$agentId, , $approvedRequest] = $this->waiting();
        Mail::fake();
        $this->effects(0);
        DB::table('reactivation_requests')->where('id', $approvedRequest)->update(['status' => 'approved']);
        $this->expectException(ReactivationRefused::class);
        $this->decider()->decline($approvedRequest, $this->admin, null);
        $this->assertSame('deactivated', $this->statusOf($agentId));
    }

    public function test_declining_a_request_that_does_not_exist_is_a_missing_model(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->decider()->decline(9999, $this->admin, null);
    }

    public function test_a_decline_that_is_undone_leaves_the_request_waiting(): void
    {
        [, , $requestId] = $this->waiting();

        try {
            DB::transaction(function () use ($requestId): void {
                $this->decider()->decline($requestId, $this->admin, 'No.');

                throw new RuntimeException('undone');
            });
        } catch (RuntimeException) {
            // expected
        }

        $row = $this->requestOf($requestId);
        $this->assertSame('pending', $row->status);
        $this->assertNull($row->admin_note);
        $this->assertNull($row->reviewed_by);
    }
}
