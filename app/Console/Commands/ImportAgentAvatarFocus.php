<?php

namespace App\Console\Commands;

use App\Http\Resources\AgentResource;
use App\Models\Agent;
use App\Services\Agent\AgentCachePurger;
use App\Support\AvatarUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stores where the face is in each agent's profile photo (agents.avatar_focus), from a face scan run offline
 * (scripts/avatar-focus/scan.py writes database/data/agent-avatar-focus.json). The public cards then zoom the photo
 * to the face, so a small full-length shot shows head and shoulders like everyone else's.
 *
 * A row is written only while the agent still has the photo it was measured on: the URL in the file must equal the
 * one AgentResource emits today. Rows for a changed photo are skipped (and a later new photo drops the stored
 * position by itself: AgentResource::focusFor()).
 *
 * Reports unless --force. Writes go through the query builder: a face position is not a change anyone needs in the
 * activity log, and agents.updated_at stays as it was.
 */
class ImportAgentAvatarFocus extends Command
{
    protected $signature = 'agents:import-avatar-focus
                            {--file= : The scan file (default: database/data/agent-avatar-focus.json).}
                            {--force : Write. Without it the run only reports.}';

    protected $description = 'Store the face position of each agent photo from the face scan (reports unless --force).';

    public function handle(AgentCachePurger $purger): int
    {
        if (! Schema::hasColumn('agents', 'avatar_focus')) {
            $this->error('agents.avatar_focus does not exist yet: run the migration first.');

            return self::FAILURE;
        }

        $path = (string) ($this->option('file') ?: database_path('data/agent-avatar-focus.json'));
        $rows = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($rows)) {
            $this->error("Could not read a list of rows from {$path}.");

            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $counts = ['rows' => count($rows), 'invalid' => 0, 'no agent' => 0, 'photo changed' => 0, 'unchanged' => 0, 'to write' => 0];
        $writes = [];

        $byAgent = [];
        foreach ($rows as $row) {
            $focus = is_array($row) ? $this->focusOf($row) : null;
            if ($focus === null || ! is_numeric($row['agent_id'] ?? null)) {
                $counts['invalid']++;

                continue;
            }
            $byAgent[(int) $row['agent_id']] = $focus;
        }

        foreach (array_chunk(array_keys($byAgent), 500) as $ids) {
            $agents = Agent::with('user:id,avatar')->whereIn('id', $ids)->get(['id', 'user_id', 'avatar', 'avatar_focus'])->keyBy('id');
            foreach ($ids as $id) {
                $agent = $agents->get($id);
                if (! $agent) {
                    $counts['no agent']++;

                    continue;
                }
                $focus = $byAgent[$id];
                $avatar = AvatarUrl::clean(AgentResource::firstNonBlank($agent->avatar) ?? $agent->user?->avatar);
                if (AgentResource::focusFor($focus, $avatar) === null) {
                    $counts['photo changed']++;

                    continue;
                }
                if ($agent->avatar_focus == $focus) {
                    $counts['unchanged']++;

                    continue;
                }
                $counts['to write']++;
                $writes[$id] = $focus;
            }
        }

        $this->table(['', 'Agents'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());

        if (! $force) {
            $this->warn('Report only: nothing was written. Run again with --force to store '.count($writes).'.');

            return self::SUCCESS;
        }

        foreach ($writes as $id => $focus) {
            DB::table('agents')->where('id', $id)->update(['avatar_focus' => json_encode($focus, JSON_UNESCAPED_SLASHES)]);
        }
        if ($writes !== []) {
            $purger->purgeDirectory();
        }
        $this->info('Stored the face position for '.count($writes).' agents.');

        return self::SUCCESS;
    }

    /**
     * One row of the scan as it is stored: {x, y, w, ar, src}, or null when anything is missing or out of range.
     *
     * @param  array<string, mixed>  $row
     * @return array{x: float, y: float, w: float, ar: float, src: string}|null
     */
    private function focusOf(array $row): ?array
    {
        $src = $row['src'] ?? null;
        if (! is_string($src) || $src === '') {
            return null;
        }
        $focus = AgentResource::focusFor($row, $src);

        return $focus === null ? null : [...$focus, 'src' => $src];
    }
}
