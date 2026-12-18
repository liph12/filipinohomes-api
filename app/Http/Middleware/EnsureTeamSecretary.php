<?php

namespace App\Http\Middleware;

use App\Support\TeamSecretaries;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Holds a team secretary to what a team secretary may do.
 *
 * - A removed or paused one (seat ended, feature switched off, team inactive) gets a 403 with `account_status`, on
 *   every signed-in call except the few that let the site show why and sign out. Their tokens were deleted at removal,
 *   so for `removed` this is only the safety net.
 * - An active one may call only the signed-in routes on the allowlist below. Everything else answers 403, so a route
 *   added to FH later does not quietly open to an outside person: it has to be added here on purpose. Public routes
 *   (no sign-in required) are not touched.
 *
 * Runs on the whole api group, so it reads the user from the sanctum guard itself: the route's own auth middleware has
 * not run yet. Anyone who is not a team secretary passes at once (one cheap role check, no query).
 */
class EnsureTeamSecretary
{
    /** Signed-in calls a blocked team secretary may still make: the site reads these to explain, and to sign out. */
    private const BLOCKED_MAY = [
        ['GET', 'api/agent/profile'],
        ['GET', 'api/user/profile'],
        ['GET', 'api/authenticate'],
        ['POST', 'api/logout'],
        ['POST', 'api/logout-all'],
        ['POST', 'api/admin/impersonate/stop'],
    ];

    /**
     * Signed-in routes an active team secretary may reach: [methods, path pattern]. Patterns use Request::is().
     * Each entry still checks the team scope inside its controller; this list only decides which doors exist.
     */
    public const ALLOWED = [
        // Who am I, and keeping the session alive.
        [['GET'], 'api/authenticate'],
        [['GET'], 'api/user/profile'],
        [['GET'], 'api/agent/profile'],
        [['POST'], 'api/user/session-ping'],
        [['POST'], 'api/logout'],
        [['POST'], 'api/logout-all'],
        [['POST'], 'api/admin/impersonate/stop'],
        [['GET'], 'api/sessions'],
        // The team's listings (read only) and agents.
        [['GET'], 'api/all-listings'],
        [['GET'], 'api/all-listings/map-markers'],
        [['GET'], 'api/agents/*/statistics'],
        // The stale-inquiry queue: look, reassign, reply.
        [['GET', 'POST'], 'api/inquiries/stale'],
        [['GET', 'POST'], 'api/inquiries/stale/*'],
        [['GET', 'POST'], 'api/inquiries/stale/*/*'],
        // Direct messages with the team's agents.
        [['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], 'api/chats'],
        [['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], 'api/chats/*'],
        [['POST'], 'api/conversations/*/mark-read'],
        [['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], 'api/messages'],
        [['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], 'api/messages/*'],
        [['GET'], 'api/users/search'],
        [['GET'], 'api/online-users'],
        // What the team secretary's own page needs.
        [['GET'], 'api/team-secretary/*'],
        [['GET'], 'api/updates'],
        [['GET'], 'api/updates/*'],
        [['POST'], 'api/updates/*/*'],
        // Bell and device notifications.
        [['GET', 'POST', 'PATCH', 'DELETE'], 'api/notifications'],
        [['GET', 'POST', 'PATCH', 'DELETE'], 'api/notifications/*'],
    ];

    public function handle(Request $request, Closure $next)
    {
        // Everyone who signs in here (the website, the apps) sends a Sanctum token ("12|secret"). A guest, or a call made with
        // another kind of key (FH One, MCP), has nothing to hold back and costs no lookup. (A test that acts as a user has
        // the guard's user already.)
        if (! Auth::guard('sanctum')->hasUser() && ! preg_match('/^\d+\|/', (string) $request->bearerToken())) {
            return $next($request);
        }

        $user = $request->user('sanctum');

        // Not signed in, or not a secretary: nothing to hold back (one in-memory role check, no query).
        if (! $user || $user->role?->name !== 'secretary' || ! TeamSecretaries::ready()) {
            return $next($request);
        }

        $block = TeamSecretaries::blockOf($user);

        if ($block !== null) {
            return $this->isAny($request, self::BLOCKED_MAY)
                ? $next($request)
                : response()->json([
                    'message' => TeamSecretaries::signInRefusal($user)[1] ?? 'This account cannot work right now.',
                    'account_status' => 'team_secretary_'.$block,
                ], 403);
        }

        if (! TeamSecretaries::isTeamSecretary($user) || ! $this->needsSignIn($request)) {
            return $next($request);
        }

        foreach (self::ALLOWED as [$methods, $pattern]) {
            if (in_array($request->method(), $methods, true) && $request->is($pattern)) {
                return $next($request);
            }
        }

        return response()->json(['message' => 'This is not part of a team secretary account.'], 403);
    }

    /** The matched route asks for a signed-in user, so it is one the allowlist governs. */
    private function needsSignIn(Request $request): bool
    {
        $route = $request->route();
        if ($route === null) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && (str_starts_with($middleware, 'auth:') || str_starts_with($middleware, 'Illuminate\\Auth\\Middleware\\Authenticate'))) {
                return true;
            }
        }

        return false;
    }

    private function isAny(Request $request, array $pairs): bool
    {
        foreach ($pairs as [$method, $path]) {
            if ($request->isMethod($method) && $request->is($path)) {
                return true;
            }
        }

        return false;
    }
}
