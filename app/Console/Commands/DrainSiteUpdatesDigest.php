<?php

namespace App\Console\Commands;

use App\Services\SiteUpdateDigest;
use App\Support\SiteUpdateSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Step two of the monthly "What's new" digest: send what the queue allows right now. Every five minutes between 08:00 and
 * 18:00 Manila. A few emails a run (UPDATES_DIGEST_PER_RUN), at most UPDATES_DIGEST_DAILY_CAP a day, and the whole run
 * stops at the first error about the sending account.
 *
 *   updates:drain-digest                  per UPDATES_DIGEST_SEND_MODE: off and whitelist send nothing; live drains
 *   updates:drain-digest --sample         ONE preview to UPDATES_DIGEST_TEST_RECIPIENTS (whitelist or live)
 *   updates:drain-digest --period=2026-11 a month named (default: last month)
 */
class DrainSiteUpdatesDigest extends Command
{
    protected $signature = 'updates:drain-digest
        {--period= : The month to send, like 2026-11 (default: last month, in Manila)}
        {--sample : Send one preview to the test recipients instead of draining}';

    protected $description = 'Send the queued monthly "What\'s new" digest, a few at a time (live mode only).';

    public function handle(SiteUpdateDigest $digest): int
    {
        if (! SiteUpdateSchema::digestReady()) {
            $this->warn('The Updates tables do not exist yet (migration 2026_12_14_000001). Nothing to send.');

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

        if ($this->option('sample')) {
            return $this->sample($digest, $mode, $period);
        }

        $queued = DB::table('site_update_digest_sends')->where('period', $period)->where('status', 'queued')->count();

        if ($mode !== 'live') {
            $this->warn("UPDATES_DIGEST_SEND_MODE={$mode} — nothing is sent. {$queued} queued for ".SiteUpdateDigest::label($period).'.');

            return self::SUCCESS;
        }

        $r = $digest->drain($period);
        $this->line("Sent {$r['sent']}, skipped {$r['skipped']}, failed {$r['failed']}, will retry {$r['retry']} (room for {$r['budget']} this run); {$r['remaining']} still queued.");

        if ($r['stopped'] !== null) {
            $this->warn("Stopped: the sending account reported '{$r['stopped']}'. The rest stay queued.");
        }

        return self::SUCCESS;
    }

    private function sample(SiteUpdateDigest $digest, string $mode, string $period): int
    {
        if ($mode === 'off') {
            $this->error('UPDATES_DIGEST_SEND_MODE=off — set it to whitelist to send a preview.');

            return self::FAILURE;
        }

        $to = (array) config('updates.digest.test_recipients');
        if ($to === []) {
            $this->error('UPDATES_DIGEST_TEST_RECIPIENTS is empty.');

            return self::FAILURE;
        }

        $sent = 0;
        foreach ($to as $address) {
            $sent += $digest->sample((string) $address, $period) ? 1 : 0;
        }

        $sent === 0
            ? $this->warn('Nothing sent: no one has an unopened update for '.SiteUpdateDigest::label($period).', or the send failed.')
            : $this->info("Sent {$sent} preview(s).");

        return $sent === 0 ? self::FAILURE : self::SUCCESS;
    }
}
