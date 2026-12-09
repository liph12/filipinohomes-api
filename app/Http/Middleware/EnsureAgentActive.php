<?php

namespace App\Http\Middleware;

use App\Models\Agent;
use App\Models\User;
use App\Support\LeftCompany;
use Closure;
use Illuminate\Http\Request;

/**
 * Blocks agents whose status isn't `active` (inactive, resigned, deactivated,
 * terminated, removed profile, or any status added later) from acting on the API while still
 * letting them log in and see WHY they're blocked. The allowlist keeps the
 * account-blocked modal working (profile reads power AuthGuard + the modal),
 * lets the agent log out, and lets an impersonating admin exit the session.
 * Everything else returns 403.
 *
 * Runs after auth:sanctum. Admins are exempt so a stray status on an admin's
 * own agent row can never lock the admins out.
 */
class EnsureAgentActive
{
    /** [method, path] pairs a blocked agent may still call. */
    private const ALLOWED = [
        ['GET',  'api/agent/profile'],
        ['GET',  'api/user/profile'],
        ['GET',  'api/authenticate'],
        ['POST', 'api/logout'],
        ['POST', 'api/logout-all'],
        ['POST', 'api/admin/impersonate/stop'],
        // A deactivated agent asking to be switched back on (the controller
        // itself refuses any status but `deactivated`).
        ['GET',  'api/agent/reactivation-request'],
        ['POST', 'api/agent/reactivation-request'],
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (
            $user
            && $user->role?->name !== 'admin'
            && Agent::isBlockedStatus($status = self::statusOf($user))
            && ! $this->isAllowed($request)
        ) {

            return response()->json([
                'message' => "Your account has been marked as {$status}. Please contact the administrator.",
                'account_status' => $status,
            ], 403);
        }

        return $next($request);
    }

    /**
     * The status that decides access: the agent row's, or `removed` when an
     * admin removed the agent profile of an account that is still an agent.
     * `$user->agent` hides a removed row, so without this a removed agent
     * looked like an active one and kept full access.
     */
    public static function statusOf(User $user): ?string
    {
        if ($user->agent) {
            return $user->agent->status;
        }

        return $user->role?->name === 'agent' && $user->agentRecord?->trashed()
            ? LeftCompany::REMOVED
            : null;
    }

    private function isAllowed(Request $request): bool
    {
        foreach (self::ALLOWED as [$method, $path]) {
            if ($request->isMethod($method) && $request->is($path)) {
                return true;
            }
        }

        return false;
    }
}
