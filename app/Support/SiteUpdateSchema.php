<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Whether the "What's new" tables exist yet (migration 2026_12_14_000001).
 *
 * Migrations are run by hand on the server after the code is live, so for a while the code runs without them. Every
 * reader asks here first: the summary the dashboard loads answers with nothing to show (and 200), the admin page says
 * it is not ready, and the two digest commands do nothing.
 */
final class SiteUpdateSchema
{
    private const FLAG = 'site_updates.schema_ready';

    /**
     * Remembered for the rest of the request once it is TRUE, never while it is false: a php-fpm worker that remembered
     * "missing" would keep doing without long after the migration ran. Kept on the container, not in a static, so it
     * starts again with each request and each test.
     */
    public static function ready(): bool
    {
        $app = app();

        if ($app->bound(self::FLAG)) {
            return true;
        }

        try {
            $ready = Schema::hasTable('site_updates')
                && Schema::hasTable('site_update_images')
                && Schema::hasTable('site_update_receipts');
        } catch (Throwable) {
            // No database at all (schedule:list in CI): the same as not migrated.
            return false;
        }

        if ($ready) {
            $app->instance(self::FLAG, true);
        }

        return $ready;
    }

    /** The digest's own log, made by the same migration. */
    public static function digestReady(): bool
    {
        if (! self::ready()) {
            return false;
        }

        try {
            return Schema::hasTable('site_update_digest_sends');
        } catch (Throwable) {
            return false;
        }
    }
}
