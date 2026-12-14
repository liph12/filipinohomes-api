<?php

namespace App\Console\Commands;

use App\Models\Listing;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Un-features listings that should no longer be featured: the token's time is up (featured_until has passed), or the
 * listing's Authority to Sell is no longer good (expired, or rejected by an admin).
 *
 * An ATS that is only waiting for approval is left alone on purpose: any edit to the ATS sends it back to pending, and
 * un-featuring on that would spend an agent's token over a changed remark. Such a listing is simply kept off the public
 * featured rail while it waits (ListingController::featured asks for a valid ATS when it is read).
 *
 * Expired = ats_status 'expired', or the expiry date has come: the status flip is lazy, so the date is checked directly,
 * the same rule as listings:review-expired-ats.
 */
class ExpireFeaturedListings extends Command
{
    protected $signature = 'listings:expire-featured';

    protected $description = 'Un-feature listings whose featured_until date has passed, or whose Authority to Sell expired or was rejected';

    public function handle(): int
    {
        $count = Listing::where('is_featured', true)
            ->whereNotNull('featured_until')
            ->where('featured_until', '<', now())
            ->update(['is_featured' => false]);

        $today = Carbon::today()->toDateString();

        $ats = Listing::where('is_featured', true)
            ->whereHas('property', function ($q) use ($today) {
                $q->whereIn('ats_status', ['expired', 'rejected'])
                    ->orWhere(fn ($q) => $q->whereNotNull('ats_expiration_date')->whereDate('ats_expiration_date', '<=', $today));
            })
            ->update(['is_featured' => false, 'featured_until' => null]);

        // These are written straight to the table (no model events), so the homepage is told here.
        if ($count + $ats > 0) {
            app(\App\Services\Listing\FeaturedRailCachePurger::class)->purgeNow();
        }

        $this->info("Expired {$count} featured listing(s); un-featured {$ats} more whose Authority to Sell expired or was rejected.");

        return 0;
    }
}
