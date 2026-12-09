<?php

namespace App\Support;

use App\Models\Agent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * People who have left Filipino Homes: an agent marked resigned or terminated,
 * or an agent whose profile an admin removed (soft-deleted agent row, account
 * still an agent). FH sends them no email at all: the global MessageSending
 * listener (AppServiceProvider) takes their addresses off every message.
 *
 * Narrower than Agent::isBlocked() on purpose. Inactive and deactivated agents
 * may come back (a reactivation request, the LR sync), so they keep the emails
 * the call sites already allow them. Admins never count as having left, the
 * same rule as isBlocked().
 */
final class LeftCompany
{
    public const STATUSES = ['resigned', 'terminated'];

    /** What System Users shows when the agent profile was removed. */
    public const REMOVED = 'removed';

    /**
     * Emails a person may still get after leaving, because they ask for them
     * themselves: the sign-in code (the sign-in then shows the blocked screen)
     * and the email-change code.
     */
    public const ALLOWED_MAILERS = ['LoginOtpMailer', 'EmailChangeOtpMailer'];

    /**
     * The person's agent status as System Users shows it: the agent row's
     * status, `removed` for a removed agent profile, null for an admin or for
     * someone who never had an agent profile. Reads `agentRecord` (load it).
     */
    public static function statusOf(User $user): ?string
    {
        if ($user->role?->name === 'admin') {
            return null;
        }

        // A live profile wins over an old removed one.
        $agent = $user->agent ?? $user->agentRecord;
        if (! $agent) {
            return null;
        }

        return $agent->trashed() ? self::REMOVED : (string) $agent->status;
    }

    /** Whether this user (with their agent row, removed or not) has left FH. */
    public static function hasLeft(?User $user, ?Agent $agent): bool
    {
        if ($user?->role?->name === 'admin') {
            return false;
        }
        if (! $agent) {
            return false;
        }
        if ($agent->trashed()) {
            // A removed profile counts only while the account is still an
            // agent: someone turned into a client keeps a client's emails.
            return $user === null || $user->role?->name === 'agent';
        }

        return in_array($agent->status, self::STATUSES, true);
    }

    /**
     * SQL: the ids of agent rows whose person has left, the same rule as
     * hasLeft() — resigned/terminated (account not an admin), or removed
     * (soft-deleted) while the account is still an agent. Use it with
     * excludeAgents() / excludeUsers() so reports, FH One and the MCP leave
     * these people out.
     */
    public static function agentIds(): QueryBuilder
    {
        return DB::table('agents as lc_a')
            ->leftJoin('users as lc_u', 'lc_u.id', '=', 'lc_a.user_id')
            ->leftJoin('roles as lc_r', 'lc_r.id', '=', 'lc_u.role_id')
            ->where(function ($q) {
                $q->where(function ($s) {
                    $s->whereIn('lc_a.status', self::STATUSES)
                        ->where(fn ($w) => $w->whereNull('lc_r.name')->orWhere('lc_r.name', '!=', 'admin'));
                })->orWhere(function ($s) {
                    $s->whereNotNull('lc_a.deleted_at')
                        ->where(fn ($w) => $w->whereNull('lc_r.name')->orWhere('lc_r.name', 'agent'));
                });
            })
            ->select('lc_a.id');
    }

    /**
     * SQL: the user ids of people who have left: they hold a left agent row
     * and no live agent row that is still with FH (someone with an old removed
     * row and a current profile is not gone).
     */
    public static function userIds(): QueryBuilder
    {
        return DB::table('agents as lu_a')
            ->whereIn('lu_a.id', self::agentIds())
            ->whereNotIn('lu_a.user_id', DB::table('agents as lu_live')
                ->whereNull('lu_live.deleted_at')
                ->whereNotIn('lu_live.status', self::STATUSES)
                ->select('lu_live.user_id'))
            ->select('lu_a.user_id');
    }

    /**
     * Leave out rows whose agent-id column points at someone who left. A NULL
     * column is kept (NOT IN would drop it).
     *
     * @template T of QueryBuilder|EloquentBuilder
     * @param  T  $query
     * @return T
     */
    public static function excludeAgents(QueryBuilder|EloquentBuilder $query, string $column): QueryBuilder|EloquentBuilder
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, self::agentIds()));
    }

    /**
     * Leave out rows whose user-id column belongs to someone who left. A NULL
     * column is kept.
     *
     * @template T of QueryBuilder|EloquentBuilder
     * @param  T  $query
     * @return T
     */
    public static function excludeUsers(QueryBuilder|EloquentBuilder $query, string $column): QueryBuilder|EloquentBuilder
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, self::userIds()));
    }

    /** Whether this agent id belongs to someone who left (for single lookups and refusals). */
    public static function isLeftAgentId(int|string|null $agentId): bool
    {
        return $agentId !== null && $agentId !== '' && self::agentIds()->where('lc_a.id', (int) $agentId)->exists();
    }

    /** Whether this user id belongs to someone who left. */
    public static function isLeftUserId(int|string|null $userId): bool
    {
        return $userId !== null && $userId !== '' && self::userIds()->where('lu_a.user_id', (int) $userId)->exists();
    }

    /**
     * Which of these addresses belong to someone who has left, lowercased. An
     * address is matched against the sign-in email and the agent's LR email;
     * if anyone who has NOT left also holds it, it is kept.
     *
     * @param  iterable<string>  $emails
     * @return list<string>
     */
    public static function addressesAmong(iterable $emails): array
    {
        $wanted = [];
        foreach ($emails as $email) {
            $email = strtolower(trim((string) $email));
            if ($email !== '') {
                $wanted[$email] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }
        $wanted = array_keys($wanted);

        $left = [];
        $stays = [];
        $note = function (?string $email, bool $hasLeft) use (&$left, &$stays): void {
            $email = strtolower(trim((string) $email));
            if ($email === '') {
                return;
            }
            if ($hasLeft) {
                $left[$email] = true;
            } else {
                $stays[$email] = true;
            }
        };

        // MySQL compares emails case-insensitively, so whereIn finds any casing.
        User::query()
            ->whereIn('email', $wanted)
            ->with(['role', 'agent', 'agentRecord'])
            ->get()
            ->each(fn (User $u) => $note($u->email, self::hasLeft($u, $u->agent ?? $u->agentRecord)));

        Agent::withTrashed()
            ->whereIn('lr_email', $wanted)
            ->with('user.role')
            ->get()
            ->each(fn (Agent $a) => $note($a->lr_email, self::hasLeft($a->user, $a)));

        return array_values(array_filter(
            $wanted,
            fn (string $email) => isset($left[$email]) && ! isset($stays[$email]),
        ));
    }
}
