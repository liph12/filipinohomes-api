<?php

namespace App\Services\Agent;

use App\Models\Agent;
use App\Models\User;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * An admin setting an agent's status: the one place the rule and the change live, so the Agents page's dropdown
 * (AgentController::updateStatus) and a change Claude prepared and an admin confirmed (AiActions\Kinds\AgentStatusAction)
 * do exactly the same thing.
 *
 * The rule: "deactivated" is the dormancy status, so it is only for an agent whose user has been away for at least
 * User::DORMANT_DAYS days (an agent seen more recently is set Inactive instead). Every other status is an admin's call.
 *
 * The change: a readable audit description and a source of its own (so an admin's status change stands out in System
 * Logs and the Leuterio Realty sync treats it as final, Agent::ADMIN_STATUS_SOURCES), and, when the status really
 * changed, the effects that follow (AgentStatusEffects: the public caches, the search engines' ping).
 */
class AgentStatusChanger
{
    /** The audit source of a status an admin sets. */
    public const SOURCE = 'admin_status_dropdown';

    /**
     * Why "deactivated" is not allowed for this agent yet, in the words an admin is told, or null when it is (or the
     * agent has no user, which the rule has never held back). Reads only.
     */
    public function deactivationBlock(Agent $agent): ?string
    {
        $dormantDays = User::DORMANT_DAYS;
        $threshold = Carbon::now()->subDays($dormantDays);

        $hasUser = User::where('id', $agent->user_id)->exists();
        $isDormant = User::where('id', $agent->user_id)->dormantSince($threshold)->exists();

        if ($hasUser && ! $isDormant) {
            return "This agent has been active within the last {$dormantDays} days, so they can't be marked as deactivated. Use \"Inactive\" instead.";
        }

        return null;
    }

    /**
     * Sets the status. Changes the agent it is given (the caller answers with it) and says whether the status really
     * changed: nothing is written to the audit when it did not.
     *
     * @throws AgentStatusRefused when "deactivated" is not allowed for the agent yet
     * @throws InvalidArgumentException for a status that is not one of Agent::STATUSES
     */
    public function change(Agent $agent, string $status): bool
    {
        if (! in_array($status, Agent::STATUSES, true)) {
            throw new InvalidArgumentException("{$status} is not an agent status.");
        }

        $old = $agent->status;

        if ($status === 'deactivated' && ($block = $this->deactivationBlock($agent)) !== null) {
            throw new AgentStatusRefused($block);
        }

        // First-class audit: a readable summary + a distinct source so an admin
        // status change stands out in the activity log and is separable from a
        // generic profile edit or the dormancy auto-deactivation. The owen-it
        // 'updated' event still records the old→new status diff in
        // old_values/new_values; this only adds the human-readable label. No
        // audit row is written when the status is unchanged (nothing dirty).
        $agent->auditDescription = "Status: {$old} → {$status}";
        $agent->auditSource = self::SOURCE;
        $agent->update(['status' => $status]);

        $changed = $old !== $status;

        // A status flip changes whether this agent's profile/listings are
        // publicly visible at all (see AgentController::show) and whether they
        // appear in the /agents directory. Only a real change purges and pings.
        if ($changed) {
            app(AgentStatusEffects::class)->afterChange($agent);
        }

        return $changed;
    }
}
