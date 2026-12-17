<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Whether the Duplicate Names columns and table exist yet (migrations 2026_12_17_000003 and 000004).
 *
 * Migrations are run by hand after the code is live, so for a while the code runs without them. Everything that touches
 * agents.lr_fire_certificates, agents.lr_role_id or agent_duplicate_dismissals asks here first and does without when the
 * answer is no. Same shape as LrTeamSchema.
 */
final class LrFireSchema
{
    private const FLAG = 'lr_fire.schema_ready';

    public static function ready(): bool
    {
        $app = app();

        if ($app->bound(self::FLAG)) {
            return true;
        }

        try {
            $ready = self::columnsReady() && Schema::hasTable('agent_duplicate_dismissals');
        } catch (Throwable) {
            return false;
        }

        if ($ready) {
            $app->instance(self::FLAG, true);
        }

        return $ready;
    }

    /** Only the two agents columns (what the sync records); the dismissal table is not needed for that. */
    public static function columnsReady(): bool
    {
        try {
            return Schema::hasColumn('agents', 'lr_fire_certificates') && Schema::hasColumn('agents', 'lr_role_id');
        } catch (Throwable) {
            return false;
        }
    }
}
