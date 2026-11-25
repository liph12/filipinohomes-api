<?php

namespace App\Console\Commands;

use App\Services\ListingDrafts\DraftWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Housekeeping for prepared listings: one that was not finished in time is marked expired (the agent's list
 * stops showing it), a claim that never finished is let go, and a finished, dropped or expired one is deleted
 * once it has been dead a while. Safe to run twice, and from two servers at once.
 */
class PruneListingDrafts extends Command
{
    protected $signature = 'fhmcp:prune-drafts';

    protected $description = 'Expire unfinished prepared listings and delete long-dead ones';

    public function handle(): int
    {
        // Before the migration has run there is nothing to prune, and nothing to report as a failure every night.
        if (! Schema::hasTable('listing_drafts')) {
            $this->info('Prepared listings are not set up on this server yet (the migration has not run).');

            return self::SUCCESS;
        }

        $done = DraftWriter::prune();

        $this->info("Expired {$done['expired']} prepared listings, let go {$done['released']} unfinished claims and deleted {$done['deleted']} long-dead ones.");

        return self::SUCCESS;
    }
}
