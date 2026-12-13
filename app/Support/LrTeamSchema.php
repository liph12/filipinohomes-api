<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Whether the columns of the Leuterio Realty team sync exist yet (migration 2026_12_13_000006).
 *
 * Migrations are run by hand on the server after the code is live, so for a while the code runs without them. Everything
 * that touches agents.lr_team_*, agents.team_admin_set_at or teams.lr_team_id asks here first and does without when the
 * answer is no: the hourly status sync keeps recording employment, sign-in keeps working, and the report says it is waiting.
 */
final class LrTeamSchema
{
    private const FLAG = 'lr_teams.schema_ready';

    /**
     * Remembered for the rest of the request once it is TRUE, never while it is false: a php-fpm worker (or a long-running
     * command) that remembered "missing" would keep doing without long after the migration ran. Kept on the application
     * container rather than in a static, so it starts again with each request and each test.
     */
    public static function ready(): bool
    {
        $app = app();

        if ($app->bound(self::FLAG)) {
            return true;
        }

        try {
            $ready = Schema::hasColumn('agents', 'lr_team_name')
                && Schema::hasColumn('agents', 'team_admin_set_at')
                && Schema::hasColumn('teams', 'lr_team_id');
        } catch (Throwable) {
            // No database at all (schedule:list in CI): the same as not migrated.
            return false;
        }

        if ($ready) {
            $app->instance(self::FLAG, true);
        }

        return $ready;
    }
}
