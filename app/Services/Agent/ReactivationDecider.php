<?php

namespace App\Services\Agent;

use App\Mail\ReactivationApprovedMailer;
use App\Models\Agent;
use App\Models\ReactivationRequest;
use App\Models\User;
use App\Services\AuditMailService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * An admin deciding a deactivated agent's request to be switched back on: the one place the decision lives, so the
 * Reactivation Requests page's buttons (ReactivationRequestController) and a decision Claude prepared and an admin confirmed
 * (AiActions\Kinds\ReactivationDecisionAction) do exactly the same thing.
 *
 * Accepting sets the agent Active (audited as a reactivation approval, which the Leuterio Realty sync treats as an admin's
 * final word, Agent::ADMIN_STATUS_SOURCES), restarts the dormancy clock (otherwise agents:deactivate-dormant puts the account
 * straight back), marks the request approved, and then purges the public caches, pings the search engines and emails the
 * agent. Declining only marks the request declined, with the admin's note: the agent stays deactivated and nothing is sent.
 *
 * Everything that leaves the database (the purge, the ping, the email) waits for the transaction to commit. On the
 * website's own button there is no transaction around this, so it runs at once; inside a confirmed change it runs only if
 * the whole of it is kept, and never for one that was undone. A failure there never fails the decision: it is already made.
 */
class ReactivationDecider
{
    public const ALREADY_HANDLED = 'This request was already handled.';

    public const NOT_DEACTIVATED = 'This agent is no longer deactivated, so there is nothing to reactivate. Decline the request to clear it.';

    /**
     * Accepts the request: the agent is Active again.
     *
     * @return array{request: ReactivationRequest, agent: Agent}
     *
     * @throws ReactivationRefused when the request was already handled, or the agent is gone or no longer deactivated
     * @throws ModelNotFoundException when there is no such request
     */
    public function approve(int $requestId, User $reviewer): array
    {
        $result = DB::transaction(function () use ($requestId, $reviewer) {
            $req = ReactivationRequest::lockForUpdate()->findOrFail($requestId);

            if ($req->status !== ReactivationRequest::PENDING) {
                throw new ReactivationRefused(self::ALREADY_HANDLED);
            }

            $agent = Agent::withTrashed()->with('user')->find($req->agent_id);

            if (! $agent || $agent->trashed() || $agent->status !== 'deactivated') {
                throw new ReactivationRefused(self::NOT_DEACTIVATED);
            }

            $agent->auditDescription = "Status: deactivated → active (reactivation request #{$req->id})";
            $agent->auditSource = 'reactivation_approval';
            $agent->update(['status' => 'active']);

            // Restart the 45-day clock, otherwise agents:deactivate-dormant puts
            // the account straight back to deactivated before they next sign in.
            $agent->user?->recordLoginActivity();

            $req->update([
                'status' => ReactivationRequest::APPROVED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
            ]);

            return ['request' => $req, 'agent' => $agent];
        });

        /** @var Agent $agent */
        $agent = $result['agent'];

        DB::afterCommit(fn () => $this->afterApproval($agent));

        return $result;
    }

    /**
     * Declines the request, with the admin's note (kept as nothing when it is blank). The agent is not touched, so it can be
     * declined whatever the agent's status now is: it is how a request that cannot be accepted any more is cleared.
     *
     * @throws ReactivationRefused when the request was already handled
     * @throws ModelNotFoundException when there is no such request
     */
    public function decline(int $requestId, User $reviewer, ?string $note): ReactivationRequest
    {
        return DB::transaction(function () use ($requestId, $reviewer, $note) {
            $req = ReactivationRequest::lockForUpdate()->findOrFail($requestId);

            if ($req->status !== ReactivationRequest::PENDING) {
                throw new ReactivationRefused(self::ALREADY_HANDLED);
            }

            $req->update([
                'status' => ReactivationRequest::DECLINED,
                'admin_note' => $note === null ? null : (trim($note) ?: null),
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
            ]);

            return $req;
        });
    }

    /** What follows an accept, once it is kept: the public caches and the search engines, then the agent's email. */
    private function afterApproval(Agent $agent): void
    {
        try {
            app(AgentStatusEffects::class)->afterChange($agent);
        } catch (Throwable $e) {
            // The account is already reactivated and its email still has to go.
            report($e);
        }

        $this->sendApprovedEmail($agent);
    }

    private function sendApprovedEmail(Agent $agent): void
    {
        $email = $agent->user?->email;
        if (! $email) {
            return;
        }

        $loginUrl = rtrim((string) env('FRONTEND_URL', 'https://filipinohomes.com'), '/').'/login';
        $name = trim($agent->first_name.' '.$agent->last_name) ?: ($agent->user->name ?? 'Agent');

        // The account is already reactivated; a mail failure must not undo or
        // fail the approval. It is logged and audited for follow-up.
        try {
            Mail::to($email)->send(new ReactivationApprovedMailer($name, $loginUrl));
        } catch (Throwable $e) {
            Log::warning('Reactivation approved email failed', ['agent_id' => $agent->id, 'error' => $e->getMessage()]);
            app(AuditMailService::class)->recordFailure(
                $e,
                ReactivationApprovedMailer::class,
                [$email],
                'Your Filipino Homes account is active again',
            );
        }
    }
}
