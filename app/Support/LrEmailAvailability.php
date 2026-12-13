<?php

namespace App\Support;

use App\Models\Agent;
use App\Models\User;

/**
 * Whether a Leuterio Realty address may become one agent's `lr_email`.
 *
 * lr_email is a sign-in identifier (LoginUserService accepts it next to the login email) and the key LR's own partner calls
 * match listings by, and it is unique, so an address that already belongs to anyone else must never be given to a second
 * agent. EmailChangeController asks the same three questions for the signed-in agent and aborts with sentences about "your
 * account"; an admin linking someone else's address needs the answer as data, so it is asked here for any agent.
 */
final class LrEmailAvailability
{
    /**
     * The reason `$lrEmail` cannot be linked to this agent (and their user account), or null when it can.
     *
     * @param  string  $lrEmail  trimmed and lowercased
     */
    public static function problem(string $lrEmail, Agent $agent): ?string
    {
        if (strtolower(trim((string) $agent->lr_email)) === $lrEmail) {
            return 'This address is already linked to this agent.';
        }

        $own = User::query()->whereKey($agent->user_id)->value('email');

        if ($own !== null && strtolower(trim((string) $own)) === $lrEmail) {
            return 'This is already the agent\'s sign-in email.';
        }

        if (Agent::query()->where('lr_email', $lrEmail)->where('id', '!=', $agent->id)->exists()) {
            return 'This address is already linked to another agent.';
        }

        if (User::query()->where('email', $lrEmail)->where('id', '!=', $agent->user_id)->exists()) {
            return 'This address is already used by another account.';
        }

        return null;
    }
}
