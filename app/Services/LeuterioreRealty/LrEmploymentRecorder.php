<?php

namespace App\Services\LeuterioreRealty;

use App\Support\LrFireSchema;
use App\Support\LrTeamSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared by agents:sync-lr-status and agents:apply-lr-status: which address to
 * ask Leuterio Realty about for an agent, and how an answer is written down.
 */
class LrEmploymentRecorder
{
    /**
     * The address LR knows this agent by: their lr_email when they have linked
     * one, else their login email — trimmed, lowercased, and null when it
     * isn't a usable address (LrApiService::fetchAgentByEmail() does neither
     * clean-up, and LR keys a lookup on the exact string).
     */
    public static function lookupKey(?string $lrEmail, ?string $loginEmail): ?string
    {
        $lr = strtolower(trim((string) $lrEmail));
        $key = $lr !== '' ? $lr : strtolower(trim((string) $loginEmail));

        return filter_var($key, FILTER_VALIDATE_EMAIL) ? $key : null;
    }

    /**
     * Write down what a lookup found.
     *
     * Straight to the table, not through the model: a check happens for every
     * agent every week, and none of it should write an audit row or touch
     * updated_at (which agent pages and sitemaps read).
     *
     * `lr_employment_changed_at` moves only when LR's value differs from the one
     * IN THE ROW at that moment. The very first observation leaves it NULL, so
     * any admin decision made before the sync existed still counts as an
     * override (see agents:apply-lr-status). A not_found or error keeps the last
     * good status — an outage must not erase what we knew — and only restamps
     * the lookup, so it comes round again on its own schedule.
     *
     * The comparison is made by the database, not by the caller against a value
     * it read earlier. The sync and the apply command both record, and a
     * caller working from a snapshot that is hours old would re-advance
     * changed_at after another run had already recorded the same value — past
     * an admin's override, un-holding the agent.
     *
     * The TEAM LR names in the same answer is written down too, by recordTeam() — after this, in a statement of its own,
     * so nothing about it can stop the employment record.
     *
     * @param  array{result: string, status: ?string, team?: ?array{id: ?int, name: string, is_leader: bool}}  $lookup  from LrApiService::lookupAgentStatus()
     */
    public function record(int $agentId, array $lookup): void
    {
        $now = now();

        if ($lookup['result'] !== LrApiService::LOOKUP_FOUND) {
            DB::table('agents')->where('id', $agentId)->update([
                'lr_employment_lookup' => $lookup['result'],
                'lr_employment_checked_at' => $now,
            ]);

            return;
        }

        $status = (string) $lookup['status'];

        // ⚠️ The changed_at assignment MUST come before the status assignment.
        // MySQL evaluates a single-table UPDATE's assignments left to right and a
        // later one sees the NEW value of an earlier one, so reading
        // lr_employment_status after it has been assigned would always compare
        // equal and changed_at would never move. (SQLite evaluates against the old
        // row either way, so the tests can't catch this ordering — it is verified
        // on MySQL by hand.)
        DB::update(
            'UPDATE agents SET lr_employment_lookup = ?, lr_employment_checked_at = ?, '
            .'lr_employment_changed_at = CASE WHEN lr_employment_status IS NOT NULL AND lr_employment_status <> ? THEN ? ELSE lr_employment_changed_at END, '
            .'lr_employment_status = ? WHERE id = ?',
            [$lookup['result'], $now, $status, $now, $status, $agentId],
        );

        if (is_array($lookup['team'] ?? null)) {
            $this->recordTeam($agentId, $lookup['team']);
        }

        $this->recordProfile($agentId, $lookup);
    }

    /**
     * Write down the LR role and FIRE certificate count (agents.lr_role_id, lr_fire_certificates). Found hits only, in a
     * statement of its own that never throws, for the same reason as recordTeam(): the columns arrive with a migration run
     * by hand, and a missing one must not stop the employment record.
     *
     * @param  array{fire_certificates?: ?int, role_id?: ?int}  $lookup
     */
    public function recordProfile(int $agentId, array $lookup): void
    {
        if (! LrFireSchema::columnsReady()) {
            return;
        }

        try {
            DB::table('agents')->where('id', $agentId)->update([
                'lr_fire_certificates' => $lookup['fire_certificates'] ?? null,
                'lr_role_id' => $lookup['role_id'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::warning('LR profile: could not record an agent\'s role and FIRE count', [
                'agent_id' => $agentId,
                'error' => substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    /**
     * Write down the sales team LR has an agent on (agents.lr_team_id, lr_team_name, lr_is_leader). Only ever for a found
     * hit: a miss or an error says nothing about the team, so what we knew stays. It changes nobody's team — comparing it
     * with team_agents and acting on the difference is LrTeamReconciler's job.
     *
     * Separate from the employment write on purpose, and it never throws. The columns arrive with a migration that is run
     * by hand after the code is live; inside the employment UPDATE a missing column would make EVERY record() fail, and
     * the status sync would quietly record nothing for anyone.
     *
     * `lr_team_changed_at` moves only when LR's answer differs from the one IN THE ROW: a different team (by LR's id when
     * both answers have one, else by name — a rename under the same id is the same team) or a different leader flag. The
     * first observation leaves it NULL, so a team an admin set by hand before the sync existed is still the admin's choice
     * (LrTeamReconciler's hold rule reads it against agents.team_admin_set_at). As with the status, the database makes the
     * comparison, not a caller working from a snapshot, and the changed_at assignment comes FIRST: MySQL evaluates the
     * assignments left to right, and a later one sees the new value of an earlier one.
     *
     * @param  array{id: ?int, name: string, is_leader: bool}  $team
     */
    public function recordTeam(int $agentId, array $team): void
    {
        if (! LrTeamSchema::ready()) {
            return;
        }

        $name = mb_substr(trim((string) ($team['name'] ?? '')), 0, LrApiService::TEAM_NAME_MAX_LENGTH);
        $id = $name !== '' && is_numeric($team['id'] ?? null) && (int) $team['id'] > 0 ? (int) $team['id'] : null;
        $leader = $name !== '' && ! empty($team['is_leader']) ? 1 : 0;

        try {
            DB::update(
                'UPDATE agents SET '
                .'lr_team_changed_at = CASE WHEN lr_team_name IS NOT NULL AND ('
                .'(lr_team_id IS NOT NULL AND ? IS NOT NULL AND lr_team_id <> ?) '
                .'OR ((lr_team_id IS NULL OR ? IS NULL) AND LOWER(lr_team_name) <> LOWER(?)) '
                .'OR COALESCE(lr_is_leader, 0) <> ?'
                .') THEN ? ELSE lr_team_changed_at END, '
                .'lr_team_id = ?, lr_team_name = ?, lr_is_leader = ? WHERE id = ?',
                [$id, $id, $id, $name, $leader, now(), $id, $name, $leader, $agentId],
            );
        } catch (Throwable $e) {
            Log::warning('LR team: could not record an agent\'s team', [
                'agent_id' => $agentId,
                'error' => substr($e->getMessage(), 0, 300),
            ]);
        }
    }
}
