<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\TeamSecretary;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Team secretaries: the one place that answers "is this person one, what team do they serve, and may they in
 * right now". A team secretary is an outside person (not in Leuterio Realty) a team leader added to their own team. They
 * are FH role 5 like the regional secretary, but their scope is one team, and they have no agents row.
 *
 * Everything here is read fresh from the database for the request (nothing is cached across requests), so removing
 * a secretary, switching the feature off or setting the team inactive takes effect on their very next call.
 *
 * The table arrives with a migration run by hand after the code is live. Until then nobody is a team secretary and
 * every question answers "no", so none of the code that asks can fail on a server that is not set up yet.
 */
final class TeamSecretaries
{
    public const TABLE = 'team_secretaries';

    /** System Settings switch: '1' = leaders may add team secretaries and they may work. Ships off. */
    public const SWITCH_KEY = 'team_secretaries.enabled';

    /** Remembered only once true: a table does not disappear, and "not yet" must be re-asked after the migration. */
    private static ?bool $ready = null;

    /** The table exists, so team secretaries can exist. */
    public static function ready(): bool
    {
        if (self::$ready === true) {
            return true;
        }

        $ready = Schema::hasTable(self::TABLE);

        return $ready ? (self::$ready = true) : false;
    }

    /** Tests (and a migration run inside one process) start from "not asked yet". */
    public static function forgetReady(): void
    {
        self::$ready = null;
        self::$messagesReady = null;
    }

    private static ?bool $messagesReady = null;

    /** The messages.secretary_team_id column exists (its own migration). Remembered only once true, like ready(). */
    public static function messagesReady(): bool
    {
        if (self::$messagesReady === true) {
            return true;
        }

        $ready = Schema::hasTable('messages') && Schema::hasColumn('messages', 'secretary_team_id');

        return $ready ? (self::$messagesReady = true) : false;
    }

    /** The feature is on: the table exists and an admin has switched it on. */
    public static function enabled(): bool
    {
        return self::ready() && Setting::get(self::SWITCH_KEY, '0') === '1';
    }

    public static function setEnabled(bool $on): void
    {
        Setting::set(self::SWITCH_KEY, $on ? '1' : '0');
    }

    /**
     * The seat that decides what this account is allowed: the newest one that was ever tied to the account (accepted),
     * whatever its status. Null for everyone who never accepted a seat, and for a plain client a removed secretary
     * was handed back as.
     */
    public static function seatOf(User $user): ?TeamSecretary
    {
        if (! self::ready() || ! $user->isSecretary()) {
            return null;
        }

        return TeamSecretary::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [TeamSecretary::ACTIVE, TeamSecretary::REMOVED])
            ->orderByDesc('id')
            ->first();
    }

    /** True for an account that holds (or held, and is now blocked from) a team secretary seat. */
    public static function isTeamSecretary(User $user): bool
    {
        return self::seatOf($user) !== null;
    }

    /**
     * Why this account may not work right now, or null when it may (or is not a team secretary at all):
     * `removed` (the leader or an admin ended the seat), `paused` (the feature is switched off) or `team_inactive`
     * (the team no longer runs).
     */
    public static function blockOf(User $user): ?string
    {
        $seat = self::seatOf($user);
        if ($seat === null) {
            return null;
        }
        if ($seat->status === TeamSecretary::REMOVED) {
            return 'removed';
        }
        if (! self::enabled()) {
            return 'paused';
        }

        return self::teamIsActive((int) $seat->team_id) ? null : 'team_inactive';
    }

    /** What a signed-in team secretary may see, or null when they are not one or may not work right now. */
    public static function scopeFor(User $user): ?TeamSecretaryScope
    {
        $seat = self::seatOf($user);
        if ($seat === null || self::blockOf($user) !== null) {
            return null;
        }

        $team = DB::table('teams')->where('id', $seat->team_id)->first(['id', 'name']);
        if ($team === null) {
            return null;
        }

        $members = DB::table('team_agents as ta')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->where('ta.team_id', $team->id)
            ->where('ta.status', 'active')
            ->whereNull('a.deleted_at')
            ->get(['a.id as agent_id', 'a.user_id']);

        return new TeamSecretaryScope(
            (int) $user->id,
            (int) $team->id,
            (string) $team->name,
            $members->pluck('agent_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
            $members->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
        );
    }

    /** True when $actor currently leads team $teamId: an active agent on an active leader row of an active team. */
    public static function leads(User $actor, int $teamId): bool
    {
        if ($actor->isAdmin()) {
            return self::teamIsActive($teamId);
        }

        return DB::table('team_agents as ta')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->where('a.user_id', $actor->id)
            ->whereNull('a.deleted_at')
            ->where('a.status', 'active')
            ->where('ta.team_id', $teamId)
            ->where('ta.is_leader', true)
            ->where('ta.status', 'active')
            ->where('t.status', 'active')
            ->exists();
    }

    /** The teams this account leads, as ids, for the management page (admins: none, they pick any team in the API). */
    public static function ledTeamIds(User $actor): array
    {
        return DB::table('team_agents as ta')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->where('a.user_id', $actor->id)
            ->whereNull('a.deleted_at')
            ->where('a.status', 'active')
            ->where('ta.is_leader', true)
            ->where('ta.status', 'active')
            ->where('t.status', 'active')
            ->orderBy('ta.team_id')
            ->pluck('ta.team_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The seat as the website and System Users show it, or null for anyone who is not a team secretary:
     * the team, who invited them, when they joined, and `block` (why they cannot work right now, or null).
     *
     * @return array{team_id: int, team_name: ?string, status: string, block: ?string, invited_by: ?string, accepted_at: ?string}|null
     */
    public static function describe(User $user): ?array
    {
        $seat = self::seatOf($user);
        if ($seat === null) {
            return null;
        }

        return [
            'seat_id' => (int) $seat->id,
            'team_id' => (int) $seat->team_id,
            'team_name' => DB::table('teams')->where('id', $seat->team_id)->value('name'),
            'status' => (string) $seat->status,
            'block' => self::blockOf($user),
            'invited_by' => $seat->invited_by ? DB::table('users')->where('id', $seat->invited_by)->value('name') : null,
            'accepted_at' => $seat->accepted_at?->toISOString(),
        ];
    }

    /** The team a message from this sender speaks for ("Secretary · Team name"), or null for anyone but a team secretary. */
    public static function stampFor(User $sender): ?int
    {
        if (! self::messagesReady()) {
            return null;
        }

        $seat = self::seatOf($sender);

        return $seat === null ? null : (int) $seat->team_id;
    }

    /** What a blocked account is told at sign-in (and by the API), as [code, message], or null when nothing blocks them. */
    public static function signInRefusal(User $user): ?array
    {
        return match (self::blockOf($user)) {
            'removed' => ['team_secretary_removed', 'This account has been removed from its team. Please contact your team leader.'],
            'paused' => ['team_secretary_paused', 'Team secretary access is not available right now. Please try again later.'],
            'team_inactive' => ['team_secretary_team_inactive', 'Your team is no longer active. Please contact your team leader.'],
            default => null,
        };
    }

    /** The JSON 403 for signInRefusal(), or null. For the sign-in endpoints to return as they are. */
    public static function refusalResponse(User $user): ?\Illuminate\Http\JsonResponse
    {
        $refusal = self::signInRefusal($user);

        return $refusal === null
            ? null
            : response()->json(['message' => $refusal[1], 'code' => $refusal[0]], 403);
    }

    private static function teamIsActive(int $teamId): bool
    {
        return DB::table('teams')->where('id', $teamId)->where('status', 'active')->exists();
    }
}
