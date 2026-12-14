<?php

namespace App\Console\Commands;

use App\Services\SiteUpdateDigest;
use App\Support\SiteUpdateSchema;
use Illuminate\Console\Command;

/**
 * Step one of the monthly "What's new" digest: queue who gets last month's. Runs on the 1st at 08:00 Manila.
 * It sends nothing; updates:drain-digest does, a few at a time (SiteUpdateDigest explains why).
 *
 *   updates:queue-digest                  last month, per UPDATES_DIGEST_SEND_MODE
 *   updates:queue-digest --period=2026-11 a month named
 *   updates:queue-digest --dry-run        count who would be queued, write nothing
 *
 * In `off` mode (the default) it only reports the count: nothing is written until someone has set the mode.
 */
class QueueSiteUpdatesDigest extends Command
{
    protected $signature = 'updates:queue-digest
        {--period= : The month to queue, like 2026-11 (default: last month, in Manila)}
        {--dry-run : Count who would be queued; write nothing}';

    protected $description = 'Queue the monthly "What\'s new" digest for agents who have not opened last month\'s updates.';

    public function handle(SiteUpdateDigest $digest): int
    {
        if (! SiteUpdateSchema::digestReady()) {
            $this->warn('The Updates tables do not exist yet (migration 2026_12_14_000001). Nothing queued.');

            return self::SUCCESS;
        }

        $mode = (string) config('updates.digest.send_mode', 'off');
        if (! in_array($mode, ['off', 'whitelist', 'live'], true)) {
            $this->error("Unknown UPDATES_DIGEST_SEND_MODE '{$mode}'. Expected off, whitelist or live.");

            return self::FAILURE;
        }

        $period = (string) ($this->option('period') ?: SiteUpdateDigest::previousPeriod());
        if (! SiteUpdateDigest::isPeriod($period)) {
            $this->error('--period must be a month like 2026-11.');

            return self::FAILURE;
        }

        $entries = $digest->entries($period)->count();
        $recipients = count($digest->recipients($period));
        $label = SiteUpdateDigest::label($period);

        if ($this->option('dry-run') || $mode === 'off') {
            $this->warn($mode === 'off' ? 'UPDATES_DIGEST_SEND_MODE=off — nothing is queued.' : 'Dry run — nothing is queued.');
            $this->line("{$label}: {$entries} update(s) for agents; {$recipients} people have one they have not opened.");

            return self::SUCCESS;
        }

        $queued = $digest->queue($period);
        $this->info("{$label}: {$entries} update(s); {$recipients} people qualify, {$queued} newly queued.");

        return self::SUCCESS;
    }
}
