<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PacesLrCalls;
use App\Services\LeuterioreRealty\LrTeamReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Put FH agents on the team — and under the leader — Leuterio Realty has. The reviewed way to change team_agents from
 * LR's word; agents:sync-lr-status only records what LR says (agents.lr_team_*), and sign-in applies the additive cases.
 *
 * A team's leader decides who sees the team's inquiries, listings and numbers, and gets its daily inquiry email. So, like
 * agents:apply-lr-status, it is a REPORT unless --force, and --force is never blind:
 *
 *   --only=…      which kinds of difference to apply, named every time: join, move, leader_on, leader_change, leader_off.
 *   --from-csv=…  apply only the reviewed list (`--csv` prints the differences in that format), or --limit=N for a small
 *                 batch (capped by lr_teams.max_unreviewed_batch: a limit alone takes agents from the LIVE differences,
 *                 which can include agents the sync recorded after anyone looked).
 *   --exclude=…   ids to hold back.
 *
 * The same options on a REPORT preview exactly the batch --force would apply.
 *
 * It never asks LR anything: it works from the record, skips a record older than lr_teams.max_record_age_days, and
 * re-classifies each agent under a lock just before changing them (LrTeamReconciler::apply), so a list reviewed
 * yesterday cannot apply a decision that no longer holds. The rules — one row per agent, an admin's choice sticks, one
 * leader per team, what is only ever reported — are LrTeamReconciler's.
 */
class ApplyLrAgentTeams extends Command
{
    use PacesLrCalls;

    protected $signature = 'agents:apply-lr-teams
        {--force : Apply the changes. Without it the run only reports.}
        {--only= : Kinds of difference to apply, comma-separated (required with --force): join,move,leader_on,leader_change,leader_off}
        {--from-csv= : Apply only the agent ids in this reviewed list (first column of the --csv report)}
        {--exclude= : Comma-separated agent ids to leave alone}
        {--limit= : Stop after this many agents}
        {--csv : Print the differences as CSV on stdout (report only)}';

    protected $description = 'Match agents\' teams and team leaders to Leuterio Realty (reports only unless --force).';

    private const CSV_HEADER = ['agent_id', 'name', 'email', 'outcome', 'fh_team', 'lr_team', 'fh_leader', 'lr_leader', 'held', 'replaces_leader', 'lr_checked_at'];

    public function handle(LrTeamReconciler $reconciler): int
    {
        // Console model auditing is off by default (config('audit.console')), and owen-it reads it once, when TeamAgent
        // first boots — so this has to be the first thing the command does, or a change below leaves no audit row.
        config(['audit.console' => true]);

        $force = (bool) $this->option('force');

        if ($force && $this->option('csv')) {
            return $this->refuse('--csv is for the report; it can’t be combined with --force.');
        }

        $named = collect(explode(',', (string) $this->option('only')))->map(fn ($k) => strtolower(trim($k)))->filter()->unique()->values();
        $unknown = $named->reject(fn ($k) => in_array($k, LrTeamReconciler::APPLICABLE, true));
        if ($unknown->isNotEmpty()) {
            return $this->refuse("Unknown --only '{$unknown->first()}'. Use any of: ".implode(', ', LrTeamReconciler::APPLICABLE).'.');
        }

        $limit = $this->wholeOption('limit');
        if ($limit === false) {
            return $this->refuse('--limit must be a whole number.');
        }
        $limit ??= 0;
        $exclude = $this->ids((string) $this->option('exclude'));

        $reviewed = null;
        $path = (string) $this->option('from-csv');
        if ($path !== '') {
            $reviewed = $this->readReviewedIds($path);
            if ($reviewed === null || $reviewed === []) {
                return $this->refuse("Can’t use the reviewed list given to --from-csv ({$path}): it is missing, unreadable, or has no agent ids.");
            }
        }

        if ($force) {
            if ($named->isEmpty()) {
                return $this->refuse('--force needs --only=… naming the kinds of difference to apply (e.g. --only=join,move).');
            }
            if ($reviewed === null && $limit === 0) {
                return $this->refuse('--force needs the reviewed list (--from-csv=…) or a batch size (--limit=…).');
            }

            $max = (int) config('lr_teams.max_unreviewed_batch', 50);
            if ($reviewed === null && $limit > $max) {
                return $this->refuse("--limit above {$max} needs the reviewed list (--from-csv=…): a batch that big should be one somebody has looked at.");
            }
        }

        if (! $reconciler->ready()) {
            // The columns arrive with a migration that is run by hand after the code is live. Not an error: the
            // scheduled report simply has nothing to say yet.
            $this->warn('Waiting for a database update: the Leuterio Realty team columns are not there yet (run the migrations).');

            return self::SUCCESS;
        }

        $kinds = $named->isNotEmpty() ? $named->all() : LrTeamReconciler::APPLICABLE;
        $narrowed = $named->isNotEmpty() || $reviewed !== null || $exclude !== [] || $limit > 0;
        [$targets, $notCandidates] = $this->selectTargets($reconciler, $kinds, $reviewed, $exclude, $limit);

        if (! $force) {
            return $this->report($reconciler, $targets, $notCandidates, $narrowed);
        }

        return $this->apply($reconciler, $targets, $notCandidates);
    }

    // ── choosing who ───────────────────────────────────────────────────────

    /**
     * The batch --force would apply: the agents whose difference is one of `$kinds`, narrowed to the reviewed list, minus
     * --exclude, capped by --limit. Held agents are not among them (their outcome is `held`), so they never use up a slot.
     *
     * @param  list<string>  $kinds
     * @param  list<int>|null  $reviewed
     * @param  list<int>  $exclude
     * @return array{0: Collection<int, array<string, mixed>>, 1: int} the batch, and how many reviewed ids are not in it
     */
    private function selectTargets(LrTeamReconciler $reconciler, array $kinds, ?array $reviewed, array $exclude, int $limit): array
    {
        $targets = $reconciler->filtered(['outcome' => $kinds]);

        $notCandidates = 0;
        if ($reviewed !== null) {
            $notCandidates = count(array_diff($reviewed, $targets->pluck('agent_id')->all()));
            $targets = $targets->filter(fn (array $row) => in_array($row['agent_id'], $reviewed, true));
        }

        $targets = $targets->reject(fn (array $row) => in_array($row['agent_id'], $exclude, true))->values();

        if ($limit > 0) {
            $targets = $targets->take($limit)->values();
        }

        return [$targets, $notCandidates];
    }

    // ── the report ─────────────────────────────────────────────────────────

    /**
     * @param  Collection<int, array<string, mixed>>  $targets
     * @param  bool  $narrowed  --only / --from-csv / --exclude / --limit were given: preview that batch
     */
    private function report(LrTeamReconciler $reconciler, Collection $targets, int $notCandidates, bool $narrowed): int
    {
        $rows = $narrowed ? $targets : $reconciler->filtered();

        if ($this->option('csv')) {
            $this->csvLine(self::CSV_HEADER);
            foreach ($rows as $row) {
                $this->csvLine([
                    $row['agent_id'],
                    $row['name'],
                    (string) $row['email'],
                    $row['outcome'].($row['wanted'] !== null ? " ({$row['wanted']})" : ''),
                    (string) ($row['fh_team']['name'] ?? ''),
                    (string) ($row['lr_team']['name'] ?? ''),
                    ($row['fh_team']['is_leader'] ?? false) ? 'yes' : 'no',
                    ($row['lr_team']['is_leader'] ?? false) ? 'yes' : 'no',
                    $row['held'] ? 'yes' : 'no',
                    (string) ($row['displaces']['name'] ?? ''),
                    (string) $row['checked_at'],
                ]);
            }

            return self::SUCCESS;
        }

        $counts = $reconciler->counts();
        $tiles = $reconciler->tiles();
        $unknown = $reconciler->unknownTeams();
        $duplicates = $reconciler->duplicateTeamNames();

        $this->line(sprintf('Leuterio Realty knows %d of %d agents (not found %d, lookup failed %d, never asked %d).',
            $tiles['found'], array_sum($tiles), $tiles['not_found'], $tiles['error'], $tiles['never']));
        $this->newLine();
        $this->line('Can be applied (--force --only=…):');
        foreach (LrTeamReconciler::APPLICABLE as $kind) {
            $this->line(sprintf('  %-16s %d', $kind, $counts[$kind]));
        }
        $this->newLine();
        $this->line('Reported only — a person decides:');
        foreach ([
            LrTeamReconciler::HELD => 'held (an admin set their team by hand)',
            LrTeamReconciler::LEADER_CONFLICT => 'leader_conflict (the team has a leader LR does not contradict)',
            LrTeamReconciler::LR_TEAM_UNKNOWN => 'lr_team_unknown (LR names a team FH does not have)',
            LrTeamReconciler::LR_TEAM_CLOSED => 'lr_team_closed (that FH team is resigned or inactive)',
            LrTeamReconciler::AMBIGUOUS_TEAM => 'ambiguous_team (several active FH teams share the name)',
            LrTeamReconciler::MULTI_TEAM => 'multi_team (more than one membership row)',
            LrTeamReconciler::LR_NO_TEAM => 'lr_no_team (LR has them on no team)',
        ] as $kind => $label) {
            $this->line(sprintf('  %-66s %d', $label, $counts[$kind]));
        }
        $this->newLine();
        $this->line(sprintf('In sync %d · not in LR %d · not checked yet %d · record too old %d.',
            $counts[LrTeamReconciler::IN_SYNC], $counts[LrTeamReconciler::NOT_IN_LR], $counts[LrTeamReconciler::NOT_CHECKED], $counts[LrTeamReconciler::STALE]));

        if ($unknown !== []) {
            $this->newLine();
            $this->line(sprintf('LR teams FH does not have (%d):', count($unknown)));
            foreach (array_slice($unknown, 0, 20) as $team) {
                $this->output->writeln(sprintf('  %-40s %d agent%s', $team['name'], $team['agents'], $team['agents'] === 1 ? '' : 's'), OutputInterface::OUTPUT_RAW);
            }
            if (count($unknown) > 20) {
                $this->line(sprintf('  … and %d more.', count($unknown) - 20));
            }
        }

        if ($duplicates !== []) {
            $this->newLine();
            $this->line(sprintf('Active FH teams that share a name (%d) — rename, close or link one:', count($duplicates)));
            foreach ($duplicates as $duplicate) {
                $this->output->writeln('  '.$duplicate['name'].'  (teams '.implode(', ', array_column($duplicate['teams'], 'id')).')', OutputInterface::OUTPUT_RAW);
            }
        }

        if ($narrowed) {
            $batch = $targets->groupBy('outcome')->map->count();
            $this->newLine();
            $this->line(sprintf(
                'This batch — what --force would apply with these options: %d agent%s%s.',
                $targets->count(),
                $targets->count() === 1 ? '' : 's',
                $batch->isEmpty() ? '' : ' ('.$batch->map(fn ($n, $k) => "{$k} {$n}")->implode(', ').')',
            ));
            if ($notCandidates > 0) {
                $this->line(sprintf('  %d id%s from the reviewed list %s not a difference of that kind and would be ignored.', $notCandidates, $notCandidates === 1 ? '' : 's', $notCandidates === 1 ? 'is' : 'are'));
            }
        }

        // A sample of names and addresses is for a person at a terminal. The scheduled run is not interactive, and its
        // output goes to the scheduler's log — agents' email addresses don't belong there (--csv is the explicit way).
        if ($rows->isNotEmpty() && $this->input->isInteractive()) {
            $this->newLine();
            $this->table(
                ['Agent', 'Email', 'Difference', 'FH team', 'LR team', 'Checked'],
                $rows->take(15)->map(fn (array $r) => [
                    $r['agent_id'],
                    (string) $r['email'],
                    $r['outcome'],
                    (string) ($r['fh_team']['name'] ?? '—'),
                    (string) ($r['lr_team']['name'] ?? '—'),
                    $r['checked_at'] ? Carbon::parse($r['checked_at'])->diffForHumans() : 'never',
                ])->all(),
            );
            if ($rows->count() > 15) {
                $this->line(sprintf('… and %d more.', $rows->count() - 15));
            }
        }

        $this->newLine();
        $this->warn('Dry run — nothing was changed.');
        $this->line('A team’s leader decides who sees its inquiries and listings. Review the list (--csv prints it),');
        $this->line('delete the rows you want to leave alone, then apply that list, one kind at a time:');
        $this->line('  agents:apply-lr-teams --force --only=join --from-csv=reviewed.csv');

        Log::info('LR team apply (report)', ['counts' => $counts, 'lr' => $tiles, 'unknown_teams' => count($unknown), 'duplicate_names' => count($duplicates)]);

        return self::SUCCESS;
    }

    // ── applying ───────────────────────────────────────────────────────────

    /** @param  Collection<int, array<string, mixed>>  $targets */
    private function apply(LrTeamReconciler $reconciler, Collection $targets, int $notCandidates): int
    {
        $this->line("Applying to {$targets->count()} agent(s), re-checking each just before…");

        $applied = [];
        $skipped = [];

        foreach ($targets as $row) {
            try {
                $result = $reconciler->apply(
                    $row['agent_id'],
                    $row['outcome'],
                    ['fh_team_id' => $row['fh_team']['id'] ?? null, 'lr_team_name' => $row['lr_team']['name'], 'lr_is_leader' => $row['lr_team']['is_leader']],
                );
            } catch (\Throwable $e) {
                // One agent failing must not stop the rest, nor leave what was already applied unlogged.
                $result = ['applied' => false, 'reason' => 'failed'];
                Log::warning('LR team apply: skipped an agent after an error', ['agent_id' => $row['agent_id'], 'error' => substr($e->getMessage(), 0, 300)]);
            }

            if ($result['applied']) {
                $applied[$row['outcome']] = ($applied[$row['outcome']] ?? 0) + 1;
            } else {
                $skipped[$result['reason']] = ($skipped[$result['reason']] ?? 0) + 1;
            }
        }

        Log::info('LR team apply (forced)', ['applied' => $applied, 'skipped' => $skipped]);

        $total = array_sum($applied);
        $this->newLine();
        $this->info(sprintf(
            'Changed %d agent%s%s.',
            $total,
            $total === 1 ? '' : 's',
            $applied === [] ? '' : ' ('.collect($applied)->map(fn ($n, $k) => "{$k} {$n}")->implode(', ').')',
        ));
        $this->line('Skipped: '.($skipped === [] ? 'none' : collect($skipped)->map(fn ($n, $k) => "{$k} {$n}")->implode(' · ')).'.');
        if ($notCandidates > 0) {
            $this->line(sprintf('%d id%s from the reviewed list %s not a difference of that kind and was ignored.', $notCandidates, $notCandidates === 1 ? '' : 's', $notCandidates === 1 ? 'is' : 'are'));
        }

        return self::SUCCESS;
    }

    // ── small helpers ──────────────────────────────────────────────────────

    /** @return list<int> */
    private function ids(string $list): array
    {
        return collect(explode(',', $list))
            ->map(fn ($id) => trim($id))
            ->filter(fn ($id) => ctype_digit($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The agent ids in a reviewed CSV: the first column; the header and blank lines are skipped. Null when the file can't
     * be read.
     *
     * @return list<int>|null
     */
    private function readReviewedIds(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path) || ($handle = fopen($path, 'r')) === false) {
            return null;
        }

        $ids = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $first = trim((string) ($row[0] ?? ''));
            if (ctype_digit($first)) {
                $ids[] = (int) $first;
            }
        }
        fclose($handle);

        return array_values(array_unique($ids));
    }

    /** One CSV row on stdout, raw so a name like "<x>" isn't read as console markup. */
    private function csvLine(array $fields): void
    {
        $memory = fopen('php://memory', 'r+');
        fputcsv($memory, array_map(fn ($field) => is_string($field) ? $this->spreadsheetSafe($field) : $field, $fields), ',', '"', '');
        rewind($memory);
        $this->output->writeln(rtrim((string) stream_get_contents($memory), "\r\n"), OutputInterface::OUTPUT_RAW);
        fclose($memory);
    }

    /**
     * Agent and team names are typed by people, and the reviewers open this in Excel or Sheets — which runs a cell starting
     * with = + - @ (or a tab or CR) as a formula. A leading apostrophe makes it plain text (the same guard as
     * agents:apply-lr-status). The id column is an integer and --from-csv reads only that column, so the round trip is unaffected.
     */
    private function spreadsheetSafe(string $value): string
    {
        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'".$value : $value;
    }
}
