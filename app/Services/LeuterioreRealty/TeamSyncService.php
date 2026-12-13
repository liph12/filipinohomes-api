<?php

namespace App\Services\LeuterioreRealty;

use App\Models\TeamAgent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sign-in: put the agent on the team Leuterio Realty has them on.
 *
 * The rules are LrTeamReconciler's; this is only the sign-in caller. What sign-in may do is deliberately small
 * (config/lr_teams.php, `signin`):
 *
 *   additive  join the team LR names; move when the agent has exactly one membership and no admin set it by hand; become
 *             its leader only when the team has no leader. It never takes a leader's flag away and never replaces a
 *             leader — the old sync did both, silently, at every sign-in, and an admin's choice could never stick.
 *   off       change nothing.
 *
 * It runs AFTER the response is sent. Asking LR takes 2 to 12 seconds, and nobody should wait that long to be signed in;
 * the team is right a moment later. LR is only asked when the stored record is older than a day (the hourly sync keeps
 * most records fresher than that), and the answer is identity-checked and written down like any other lookup.
 *
 * Nothing here can fail a sign-in: every step is caught and logged.
 */
class TeamSyncService
{
    /** OTP and Google sign-in: refresh the record from LR when it is old, then reconcile. After the response. */
    public function syncForUser(User $user): void
    {
        defer(fn () => $this->reconcile($user, askLr: true));
    }

    /** Password sign-in: reconcile from the stored record only. After the response; LR is never asked. */
    public function syncFromRecord(User $user): void
    {
        defer(fn () => $this->reconcile($user, askLr: false));
    }

    /**
     * Do it now. Returns what happened, for the log and the tests: off | no_agent | applied:<outcome> | skipped:<reason> |
     * nothing:<outcome> | legacy:<…> | failed.
     */
    public function reconcile(User $user, bool $askLr = true): string
    {
        try {
            if (config('lr_teams.signin', 'additive') !== 'additive') {
                return 'off';
            }

            $agent = DB::table('agents')->where('user_id', $user->id)->whereNull('deleted_at')->orderBy('id')
                ->first(['id', 'lr_email', 'lr_employment_checked_at']);

            if ($agent === null) {
                return 'no_agent';
            }

            $lookup = $askLr && $this->isDue($agent->lr_employment_checked_at) ? $this->askLr((int) $agent->id, $agent->lr_email, (string) $user->email) : null;

            $reconciler = app(LrTeamReconciler::class);

            if (! $reconciler->ready()) {
                return $this->joinOnly((int) $agent->id, $lookup);
            }

            $row = $reconciler->classify((int) $agent->id);

            if ($row === null || ! in_array($row['outcome'], LrTeamReconciler::ADDITIVE, true)) {
                return 'nothing:'.($row['outcome'] ?? 'gone');
            }

            $result = $reconciler->apply(
                (int) $agent->id,
                $row['outcome'],
                ['fh_team_id' => $row['fh_team']['id'] ?? null, 'lr_team_name' => $row['lr_team']['name'], 'lr_is_leader' => $row['lr_team']['is_leader']],
                $user,
                'lr_team_signin',
                additive: true,
            );

            return $result['applied'] ? 'applied:'.$row['outcome'] : 'skipped:'.$result['reason'];
        } catch (Throwable $e) {
            Log::warning('LR team: the sign-in sync failed', ['user_id' => $user->id, 'error' => substr($e->getMessage(), 0, 300)]);

            return 'failed';
        }
    }

    private function isDue(?string $checkedAt): bool
    {
        return $checkedAt === null
            || Carbon::parse($checkedAt)->lt(now()->subHours(max(1, (int) config('lr_teams.signin_fresh_hours', 24))));
    }

    /**
     * Ask LR about this agent and write the answer down. Returns the lookup when LR knows them, else null.
     *
     * A failed lookup is NOT recorded here (the hourly sync records failures so its queue keeps moving; a sign-in has no
     * queue, and overwriting a good "found" with one timeout would hide the agent from the team report until LR is asked
     * again). An address another agent holds as their lr_email is not asked about either: LR's answer would be about them.
     *
     * @return array<string, mixed>|null
     */
    private function askLr(int $agentId, ?string $lrEmail, string $loginEmail): ?array
    {
        $key = LrEmploymentRecorder::lookupKey($lrEmail, $loginEmail);

        if ($key === null) {
            return null;
        }

        if (trim((string) $lrEmail) === '' && DB::table('agents')->where('id', '!=', $agentId)->whereRaw('LOWER(lr_email) = ?', [$key])->exists()) {
            return null;
        }

        $lookup = app(LrApiService::class)->lookupAgentStatus($key);

        if ($lookup['result'] === LrApiService::LOOKUP_ERROR) {
            return null;
        }

        app(LrEmploymentRecorder::class)->record($agentId, $lookup);

        return $lookup['result'] === LrApiService::LOOKUP_FOUND ? $lookup : null;
    }

    /**
     * Before the migration has run there is nowhere to keep LR's answer, so this works from the answer in hand and does the
     * one thing that needs no record: give an agent who has NO membership the team LR names, when exactly one active FH
     * team answers to that name. Leader only when the team has none. Everything else waits for the migration.
     *
     * @param  array<string, mixed>|null  $lookup
     */
    private function joinOnly(int $agentId, ?array $lookup): string
    {
        $name = LrTeamReconciler::normalize($lookup['team']['name'] ?? '');

        if ($name === '' || DB::table('team_agents')->where('agent_id', $agentId)->exists()) {
            return 'legacy:nothing';
        }

        $teams = DB::table('teams')->where('status', 'active')->get(['id', 'name'])
            ->filter(fn (object $team) => LrTeamReconciler::normalize($team->name) === $name)
            ->values();

        if ($teams->count() !== 1) {
            return 'legacy:no_team';
        }

        $teamId = (int) $teams->first()->id;
        $hasLeader = DB::table('team_agents')->where('team_id', $teamId)->where('is_leader', true)->where('status', 'active')->exists();

        $membership = new TeamAgent([
            'team_id' => $teamId,
            'agent_id' => $agentId,
            'is_leader' => ! empty($lookup['team']['is_leader']) && ! $hasLeader,
            'status' => 'active',
        ]);
        $membership->auditSource = 'lr_team_signin';
        $membership->save();

        return 'legacy:joined';
    }
}
