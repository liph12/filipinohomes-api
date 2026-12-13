<?php

namespace App\Console\Commands;

use App\Models\Chat;
use App\Support\LeadChannel;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fill chats.lead_channel for inquiries opened before it was recorded, from the visits log.
 *
 * Each chat's client is tied to their visits by the visitor id stamped on the account at signup (users.visitor_id) or by
 * the account id on a signed-in visit. First touch = the earliest visit that says where it came from, last touch = the
 * latest one before the inquiry. Visits that say nothing are skipped: a plain direct arrival, and the "referral" rows our
 * own pages produced when a new tab reported the site itself as the referrer.
 *
 * It can only recover what the log holds: users.visitor_id exists only from signup, and a visitor has one visit row per
 * channel per day, so an inquiry from a client with no visits stays unrecorded. `--dry-run` prints that coverage and writes
 * nothing; run it first. Inquiries that already have a channel are never touched. Not scheduled.
 */
class BackfillChatLeadChannel extends Command
{
    protected $signature = 'inquiries:backfill-lead-channel
        {--dry-run : Report how many inquiries could be filled, write nothing}
        {--limit= : Stop after looking at this many inquiries}
        {--chunk=200 : Inquiries per batch}
        {--sleep-ms=100 : Pause between batches, so the visits table is not hammered}';

    protected $description = 'Backfill chats.lead_channel (where the inquiry came from) from the visits log.';

    public function handle(): int
    {
        if (! LeadChannel::ready()) {
            $this->warn('Waiting for a database update: chats.lead_channel does not exist yet. Run the migration first.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = $this->option('limit') !== null && $this->option('limit') !== '' ? max(1, (int) $this->option('limit')) : null;
        $chunk = max(10, min(1000, (int) $this->option('chunk')));
        $sleepUs = max(0, (int) $this->option('sleep-ms')) * 1000;

        $seen = 0;
        $filled = 0;
        $noVisits = 0;
        $byChannel = [];

        // Listing inquiries and agent messages are both "inquiries"; blog and reel chats are not leads.
        DB::table('chats')
            ->whereNull('lead_channel')
            ->whereNull('deleted_at')
            ->whereIn('type', ['listing', 'agent'])
            ->orderBy('id')
            ->chunkById($chunk, function ($rows) use (&$seen, &$filled, &$noVisits, &$byChannel, $dryRun, $limit, $sleepUs) {
                foreach ($rows as $row) {
                    if ($limit !== null && $seen >= $limit) {
                        return false;
                    }

                    $seen++;

                    $found = LeadChannel::fromVisits(
                        LeadChannel::userVisitorId((int) $row->user_id),
                        (int) $row->user_id,
                        $row->created_at ? Carbon::parse($row->created_at) : now(),
                    );

                    if ($found === null) {
                        $noVisits++;

                        continue;
                    }

                    $filled++;
                    $byChannel[$found['channel']] = ($byChannel[$found['channel']] ?? 0) + 1;

                    if (! $dryRun) {
                        $found['detail']['backfilled'] = true;
                        LeadChannel::write((new Chat)->forceFill(['id' => $row->id]), $found);
                    }
                }

                if ($sleepUs > 0) {
                    usleep($sleepUs);
                }

                return null;
            });

        arsort($byChannel);
        $this->info(($dryRun ? 'Dry run: ' : '').sprintf('looked at %d inquiries without a channel.', $seen));
        $this->line(sprintf('  %s %d (%s)', $dryRun ? 'could be filled:' : 'filled:', $filled, $seen > 0 ? round($filled / $seen * 100).'%' : '0%'));
        $this->line(sprintf('  no visit on record (stay "not recorded"): %d', $noVisits));

        foreach ($byChannel as $channel => $count) {
            $this->line(sprintf('    %-12s %d', LeadChannel::label($channel) ?? $channel, $count));
        }

        return self::SUCCESS;
    }
}
