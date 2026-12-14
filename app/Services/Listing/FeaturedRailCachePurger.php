<?php

namespace App\Services\Listing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells the Next.js site to drop its cached copy of the homepage's Featured section the moment the set of boosted
 * listings changes, so a boost (or its removal) is on the homepage at the next visit.
 *
 * Without it the homepage shows a boost only when its own cache runs out: the page and the featured list it reads
 * are each kept for five minutes (`revalidate = 300`, tag `home-featured-listings`), so an admin who boosts a
 * listing and looks at the homepage sees nothing for up to five minutes, and takes the boost for broken.
 *
 * The same contract as AgentCachePurger: recorded once the write is durable (DB::afterCommit), sent after the
 * response has gone out (terminating), one POST however many listings changed in the request, and never able to
 * break a save: a refusal or a timeout is logged and forgotten. Silent where the site's address or the secret is
 * not set (local development).
 *
 * The result pages are not touched: a boosted listing leads them as their own caches run out. Dropping every
 * result page for one boost would rebuild thousands of pages for a change to one row.
 */
class FeaturedRailCachePurger
{
    /** The tag the site's fetch of GET /listings/featured carries (src/lib/featuredListings.ts). */
    public const TAG = 'home-featured-listings';

    private bool $armed = false;

    /** The Featured section changed: refresh it, once this request's write is durable and its response sent. */
    public function purge(): void
    {
        if (! $this->enabled()) {
            return;
        }

        DB::afterCommit(function () {
            if ($this->armed) {
                return;
            }
            $this->armed = true;
            app()->terminating(fn () => $this->flush());
        });
    }

    /** Send it now: for a console command, which has no response to wait for. */
    public function purgeNow(): void
    {
        if ($this->enabled()) {
            $this->send();
        }
    }

    private function flush(): void
    {
        // Nothing owed: this callback was registered by an earlier request on the same long-lived worker (the
        // callbacks pile up there), and that request's purge has been sent.
        if (! $this->armed) {
            return;
        }

        // Reset first: a failure below must not leave a reused worker thinking a purge is still owed.
        $this->armed = false;
        $this->send();
    }

    private function send(): void
    {
        $base = rtrim((string) config('services.frontend.url'), '/');

        try {
            $res = Http::timeout((int) config('services.frontend.revalidation_timeout', 5))
                ->withHeaders(['x-revalidation-token' => (string) config('services.frontend.revalidation_secret')])
                ->post($base.'/api/revalidate', ['tags' => [self::TAG]]);

            if ($res->failed()) {
                Log::warning('featured-rail: revalidate rejected', ['status' => $res->status()]);
            }
        } catch (\Throwable $e) {
            Log::warning('featured-rail: revalidate failed', ['error' => $e->getMessage()]);
        }
    }

    private function enabled(): bool
    {
        return (string) config('services.frontend.revalidation_secret') !== ''
            && (string) config('services.frontend.url') !== '';
    }
}
