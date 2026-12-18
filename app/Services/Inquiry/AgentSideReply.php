<?php

namespace App\Services\Inquiry;

use App\Support\TeamSecretaries;

/**
 * What counts as "our side answered" when an inquiry is judged unanswered or stale: a message from someone who is not the
 * client and not the automatic assistant. A team secretary's reply is deliberately NOT one: they answer from the stale queue
 * to keep the client warm, but the inquiry stays in the queue (and the agent's 24-hour lock stays) until the agent, a team
 * leader or an admin answers it themselves.
 *
 * The clause only mentions `secretary_team_id` on a server whose database has that column (its migration is run by hand).
 */
final class AgentSideReply
{
    /** The same test as raw SQL, for a messages table aliased `$alias`: e.g. "m.automated = 0 AND m.secretary_team_id IS NULL". */
    public static function sql(string $alias): string
    {
        return "{$alias}.automated = 0".(TeamSecretaries::messagesReady() ? " AND {$alias}.secretary_team_id IS NULL" : '');
    }

    /** The same test on a query over messages (aliased `$alias`; an empty alias for the bare table). */
    public static function scope($query, string $alias = 'm')
    {
        $prefix = $alias === '' ? '' : $alias.'.';
        $query->where($prefix.'automated', false);

        if (TeamSecretaries::messagesReady()) {
            $query->whereNull($prefix.'secretary_team_id');
        }

        return $query;
    }
}
