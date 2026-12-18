<?php

namespace App\Support;

use App\Models\SiteUpdate;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one definition of who a "What's new" entry applies to. Stats, the "not seen yet" lists, the CSV, the team leader's
 * view and the monthly digest all ask here, so the number on a card and the list behind it cannot disagree.
 *
 * Audience keys on an entry: `agent` (every active agent), `team_leader` (the people who lead an active team),
 * `secretary`, `admin`. An agent is "active" the way the sign-in gate says: a live agent row whose status is active.
 * That alone leaves out the people who left (resigned, terminated, removed) and the blocked ones (inactive,
 * deactivated), who cannot read it anyway. Someone whose account is newer than the entry was not meant to see it and is
 * not counted.
 */
final class SiteUpdateAudience
{
    /** The roles that have a "What's new" page of their own. Clients and editors have none in this version. */
    public const ROLES = ['agent', 'secretary'];

    /**
     * The audience keys this reader holds, for SiteUpdate::scopeVisibleTo(). `$role` is the role to read the page as
     * (RolePreview::scopeRole: an admin previewing the agent view sees what an agent sees).
     *
     * @return list<string>
     */
    public static function keysFor(User $viewer, ?string $role): array
    {
        return match ($role) {
            'agent' => array_merge(['agent'], self::leads((int) $viewer->id) ? ['team_leader'] : []),
            // The regional secretary and the outside secretary a team leader added read different notices.
            'secretary' => [$viewer->isTeamSecretary() ? 'team_secretary' : 'secretary'],
            default => [],
        };
    }

    /** Whether this user leads an active team. One query; the same rule as TeamLeadershipService::isTeamLeader. */
    public static function leads(int $userId): bool
    {
        return DB::table('team_agents as ta')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->where('a.user_id', $userId)
            ->whereNull('a.deleted_at')
            ->where('ta.is_leader', 1)
            ->where('ta.status', 'active')
            ->where('t.status', 'active')
            ->exists();
    }

    /**
     * The people this entry applies to, one row per user: user_id, name, role. Callers add what they need (a receipt
     * join, a team filter, paging). Not published yet: everyone it would apply to now.
     */
    public static function people(SiteUpdate $update): Builder
    {
        $keys = SiteUpdate::cleanAudience($update->audience);

        $query = DB::table('users as u')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->select('u.id as user_id', 'u.name', 'u.email', 'r.name as role');

        if ($keys === []) {
            return $query->whereRaw('1 = 0');
        }

        $query->where(function (Builder $w) use ($keys) {
            if (in_array('agent', $keys, true)) {
                $w->orWhere(fn (Builder $s) => $s->where('r.name', 'agent')->whereExists(self::activeAgentRow()));
            }
            if (in_array('team_leader', $keys, true)) {
                $w->orWhere(fn (Builder $s) => $s->where('r.name', 'agent')
                    ->whereExists(self::activeAgentRow())
                    ->whereExists(self::leaderRow()));
            }
            if (in_array('secretary', $keys, true)) {
                // The regional ones only: a team secretary has their own audience below.
                $w->orWhere(fn (Builder $s) => $s->where('r.name', 'secretary')->when(
                    TeamSecretaries::ready(),
                    fn (Builder $q) => $q->whereNotExists(self::teamSeat()),
                ));
            }
            if (in_array('team_secretary', $keys, true) && TeamSecretaries::ready()) {
                $w->orWhere(fn (Builder $s) => $s->where('r.name', 'secretary')->whereExists(self::teamSeat()));
            }
        });

        if ($update->published_at !== null) {
            $query->where('u.created_at', '<=', $update->published_at);
        }

        // Secretaries and admins are not agents, so the agent rule above does not reach them; someone who left is out of
        // every audience (the same rule the reports, FH One and the MCP use).
        return LeftCompany::excludeUsers($query, 'u.id');
    }

    /** A team secretary's seat on the account (current or ended), as an EXISTS subquery on users `u`. */
    private static function teamSeat(): \Closure
    {
        return function (Builder $q) {
            $q->select(DB::raw(1))->from('team_secretaries as ts')
                ->whereColumn('ts.user_id', 'u.id')
                ->whereIn('ts.status', ['active', 'removed']);
        };
    }

    /**
     * Narrow people() to these agents (a team leader's team, by agent id).
     *
     * @param  list<int>  $agentIds
     */
    public static function onlyAgents(Builder $query, array $agentIds): Builder
    {
        if ($agentIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(function (Builder $q) use ($agentIds) {
            $q->select(DB::raw(1))->from('agents as ta_a')
                ->whereColumn('ta_a.user_id', 'u.id')
                ->whereNull('ta_a.deleted_at')
                ->whereIn('ta_a.id', $agentIds);
        });
    }

    /** A live agent row of the user, active (a closure for whereExists). */
    private static function activeAgentRow(): \Closure
    {
        return function (Builder $q) {
            $q->select(DB::raw(1))->from('agents as aa')
                ->whereColumn('aa.user_id', 'u.id')
                ->whereNull('aa.deleted_at')
                ->where('aa.status', 'active');
        };
    }

    /** An active leader row on an active team for the user (a closure for whereExists). */
    private static function leaderRow(): \Closure
    {
        return function (Builder $q) {
            $q->select(DB::raw(1))->from('team_agents as lta')
                ->join('agents as la', 'la.id', '=', 'lta.agent_id')
                ->join('teams as lt', 'lt.id', '=', 'lta.team_id')
                ->whereColumn('la.user_id', 'u.id')
                ->whereNull('la.deleted_at')
                ->where('lta.is_leader', 1)
                ->where('lta.status', 'active')
                ->where('lt.status', 'active');
        };
    }
}
