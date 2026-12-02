<?php

namespace Tests\Feature;

use App\Mail\ReactivationApprovedMailer;
use App\Models\Agent;
use App\Models\User;
use App\Services\Agent\AgentStatusEffects;
use App\Services\AuditMailService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * What the admin's accept and decline endpoints answer and leave behind, word for word: the bodies and statuses of every
 * refusal, the audit row of an accept, what is sent and what is purged, and what a failed email does. These pin today's
 * behaviour so that the service the endpoints share with a change Claude prepared (Agent\ReactivationDecider) can be
 * lifted out of the controller without the endpoints moving. ReactivationRequestTest covers the rest of the flow.
 */
class ReactivationDecisionEndpointsTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const REASON = 'I was on a long leave and could not log in; I will sign in every week from now on.';

    private int $adminId;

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

        $this->adminId = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A deactivated agent who has been away, with a request waiting: [agent id, user id, request id]. */
    private function waiting(string $status = 'deactivated', array $user = []): array
    {
        [$agentId, $userId] = $this->makeAgent(['first_name' => 'Donita', 'last_name' => 'Dela Cruz', 'status' => $status], $user + ['name' => 'Donita Dela Cruz', 'last_online_at' => now()->subDays(60)->format('Y-m-d H:i:s')]);

        $requestId = DB::table('reactivation_requests')->insertGetId([
            'agent_id' => $agentId, 'user_id' => $userId, 'reason' => self::REASON, 'status' => 'pending',
            'created_at' => now()->subDay()->format('Y-m-d H:i:s'), 'updated_at' => now()->subDay()->format('Y-m-d H:i:s'),
        ]);

        return [$agentId, $userId, $requestId];
    }

    private function asAdmin(): void
    {
        Sanctum::actingAs(User::query()->findOrFail($this->adminId));
    }

    private function agentAudits(int $agentId): Collection
    {
        return DB::table('audits')->where('auditable_type', Agent::class)->where('auditable_id', $agentId)->orderBy('id')->get();
    }

    private function effects(int $times): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->times($times));
    }

    // ── Accepting ───────────────────────────────────────────────────────────

    public function test_accepting_answers_with_the_request_as_the_admin_page_reads_it(): void
    {
        Mail::fake();
        $this->effects(1);
        [$agentId, $userId, $requestId] = $this->waiting();
        $this->asAdmin();

        $response = $this->postJson("/api/admin/reactivation-requests/{$requestId}/approve")->assertOk();

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertSame(['id', 'status', 'reason', 'admin_note', 'created_at', 'reviewed_at', 'reviewed_by', 'agent'], array_keys($response->json('data')));
        $this->assertSame(['id', 'name', 'avatar', 'status', 'email', 'last_online_at'], array_keys($response->json('data.agent')));
        $this->assertSame($requestId, $response->json('data.id'));
        $this->assertSame('approved', $response->json('data.status'));
        $this->assertSame(self::REASON, $response->json('data.reason'));
        $this->assertNull($response->json('data.admin_note'));
        $this->assertSame('The Boss', $response->json('data.reviewed_by'));
        $this->assertSame($agentId, $response->json('data.agent.id'));
        $this->assertSame('Donita Dela Cruz', $response->json('data.agent.name'));
        $this->assertSame('active', $response->json('data.agent.status'));
        $this->assertNotNull($response->json('data.reviewed_at'));
    }

    public function test_accepting_leaves_one_audit_row_that_says_which_request_and_how(): void
    {
        Mail::fake();
        $this->effects(1);
        [$agentId, , $requestId] = $this->waiting();
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/approve")->assertOk();

        $audits = $this->agentAudits($agentId);
        $this->assertCount(1, $audits);
        $audit = $audits->first();

        $this->assertSame('reactivation_approval', $audit->source);
        $this->assertSame("Status: deactivated → active (reactivation request #{$requestId})", $audit->description);
        $this->assertSame('agents', $audit->category);
        $this->assertNull($audit->tags, 'the website\'s own button is not an AI action');
        $this->assertSame(['status' => 'deactivated'], json_decode($audit->old_values, true));
        $this->assertSame(['status' => 'active'], json_decode($audit->new_values, true));
    }

    public function test_accepting_restarts_the_clock_purges_once_and_emails_the_agent_once(): void
    {
        Mail::fake();
        $this->effects(1);
        [, $userId, $requestId] = $this->waiting();
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/approve")->assertOk();

        $this->assertSame(now()->format('Y-m-d H:i:s'), (string) DB::table('users')->where('id', $userId)->value('last_online_at'));
        Mail::assertSentCount(1);
        Mail::assertSent(ReactivationApprovedMailer::class, fn (ReactivationApprovedMailer $mail): bool => $mail->hasTo(DB::table('users')->where('id', $userId)->value('email'))
            && $mail->agentName === 'Donita Dela Cruz'
            && str_ends_with($mail->loginUrl, '/login'));
    }

    public function test_accepting_an_agent_whose_account_has_no_email_sends_nothing_and_still_works(): void
    {
        Mail::fake();
        $this->effects(1);
        [$agentId, , $requestId] = $this->waiting(user: ['email' => null]);
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/approve")->assertOk();

        $this->assertSame('active', DB::table('agents')->where('id', $agentId)->value('status'));
        Mail::assertNothingSent();
    }

    public function test_a_failed_email_does_not_undo_or_fail_the_accept_and_is_logged_and_audited(): void
    {
        $this->effects(1);
        $this->mock(AuditMailService::class, fn (MockInterface $audit) => $audit->shouldReceive('recordFailure')->once());
        Log::spy();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));
        [$agentId, , $requestId] = $this->waiting();
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame('active', DB::table('agents')->where('id', $agentId)->value('status'));
        $this->assertSame('approved', DB::table('reactivation_requests')->where('id', $requestId)->value('status'));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Reactivation approved email failed' && $context['agent_id'] === $agentId)->once();
    }

    public function test_accepting_a_request_that_was_already_handled_is_refused_in_words(): void
    {
        Mail::fake();
        $this->effects(0);
        [$agentId, , $requestId] = $this->waiting();
        DB::table('reactivation_requests')->where('id', $requestId)->update(['status' => 'declined']);
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/approve")
            ->assertStatus(422)
            ->assertExactJson(['message' => 'This request was already handled.']);

        $this->assertSame('deactivated', DB::table('agents')->where('id', $agentId)->value('status'));
        $this->assertSame('declined', DB::table('reactivation_requests')->where('id', $requestId)->value('status'));
        $this->assertCount(0, $this->agentAudits($agentId));
        Mail::assertNothingSent();
    }

    public function test_accepting_when_the_agent_is_no_longer_deactivated_or_was_deleted_is_refused_in_words_and_the_request_stays_waiting(): void
    {
        Mail::fake();
        $this->effects(0);
        $message = 'This agent is no longer deactivated, so there is nothing to reactivate. Decline the request to clear it.';
        $this->asAdmin();

        [$activeAgent, , $activeRequest] = $this->waiting('active');
        $this->postJson("/api/admin/reactivation-requests/{$activeRequest}/approve")->assertStatus(422)->assertExactJson(['message' => $message]);

        [$removedAgent, , $removedRequest] = $this->waiting();
        DB::table('agents')->where('id', $removedAgent)->update(['deleted_at' => now()]);
        $this->postJson("/api/admin/reactivation-requests/{$removedRequest}/approve")->assertStatus(422)->assertExactJson(['message' => $message]);

        $this->assertSame(['pending', 'pending'], DB::table('reactivation_requests')->orderBy('id')->pluck('status')->all());
        $this->assertSame('active', DB::table('agents')->where('id', $activeAgent)->value('status'));
        $this->assertCount(0, $this->agentAudits($removedAgent));
        Mail::assertNothingSent();
    }

    public function test_accepting_a_request_that_does_not_exist_is_a_404(): void
    {
        $this->effects(0);
        $this->asAdmin();

        $this->postJson('/api/admin/reactivation-requests/9999/approve')->assertNotFound();
    }

    // ── Declining ───────────────────────────────────────────────────────────

    public function test_declining_answers_with_the_request_and_leaves_the_agent_and_the_audit_alone(): void
    {
        Mail::fake();
        $this->effects(0);
        [$agentId, $userId, $requestId] = $this->waiting();
        $this->asAdmin();

        $response = $this->postJson("/api/admin/reactivation-requests/{$requestId}/decline", ['admin_note' => '  Please speak to your branch first.  '])->assertOk();

        $this->assertSame(['id', 'status', 'reason', 'admin_note', 'created_at', 'reviewed_at', 'reviewed_by', 'agent'], array_keys($response->json('data')));
        $this->assertSame('declined', $response->json('data.status'));
        $this->assertSame('Please speak to your branch first.', $response->json('data.admin_note'));
        $this->assertSame('The Boss', $response->json('data.reviewed_by'));
        $this->assertSame('deactivated', $response->json('data.agent.status'));

        $row = DB::table('reactivation_requests')->where('id', $requestId)->first();
        $this->assertSame('declined', $row->status);
        $this->assertSame($this->adminId, (int) $row->reviewed_by);
        $this->assertNotNull($row->reviewed_at);
        $this->assertSame('deactivated', DB::table('agents')->where('id', $agentId)->value('status'));
        $this->assertCount(0, $this->agentAudits($agentId));
        $this->assertSame(now()->subDays(60)->format('Y-m-d H:i:s'), (string) DB::table('users')->where('id', $userId)->value('last_online_at'), 'the clock is not restarted');
        Mail::assertNothingSent();
    }

    public function test_a_declined_note_that_is_empty_or_only_blanks_is_kept_as_nothing(): void
    {
        $this->effects(0);
        $this->asAdmin();

        foreach ([[], ['admin_note' => null], ['admin_note' => ''], ['admin_note' => "  \n "]] as $body) {
            [, , $requestId] = $this->waiting();

            $this->postJson("/api/admin/reactivation-requests/{$requestId}/decline", $body)->assertOk()->assertJsonPath('data.admin_note', null);
            $this->assertNull(DB::table('reactivation_requests')->where('id', $requestId)->value('admin_note'), json_encode($body));
        }
    }

    public function test_a_note_longer_than_a_thousand_characters_is_refused_before_anything_is_decided(): void
    {
        $this->effects(0);
        [, , $requestId] = $this->waiting();
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/decline", ['admin_note' => str_repeat('a', 1001)])->assertStatus(422)->assertJsonValidationErrors('admin_note');
        $this->postJson("/api/admin/reactivation-requests/{$requestId}/decline", ['admin_note' => str_repeat('a', 1000)])->assertOk();
    }

    public function test_declining_a_request_that_was_already_handled_is_refused_in_words(): void
    {
        $this->effects(0);
        [, , $requestId] = $this->waiting();
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/decline")->assertOk();
        $this->postJson("/api/admin/reactivation-requests/{$requestId}/decline", ['admin_note' => 'again'])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'This request was already handled.']);

        $this->assertNull(DB::table('reactivation_requests')->where('id', $requestId)->value('admin_note'), 'the second press changed nothing');
    }

    public function test_declining_is_still_possible_when_the_agent_is_no_longer_deactivated_which_is_how_a_stale_request_is_cleared(): void
    {
        $this->effects(0);
        [$agentId, , $requestId] = $this->waiting('active');
        $this->asAdmin();

        $this->postJson("/api/admin/reactivation-requests/{$requestId}/decline")->assertOk()->assertJsonPath('data.status', 'declined');

        $this->assertSame('active', DB::table('agents')->where('id', $agentId)->value('status'));
    }

    public function test_declining_a_request_that_does_not_exist_is_a_404(): void
    {
        $this->effects(0);
        $this->asAdmin();

        $this->postJson('/api/admin/reactivation-requests/9999/decline')->assertNotFound();
    }
}
