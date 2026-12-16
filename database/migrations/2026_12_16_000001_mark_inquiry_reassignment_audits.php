<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hand-overs of inquiries (Reassign Inquiries) used to be logged in System Logs as the generic "updated" event. They are now
 * "reassigned", so an admin can filter for exactly them; this gives the rows written before the same event.
 *
 * Only rows from that one source with that one event change. Their descriptions already name the person who did it and both
 * agents; the IP, browser and the agents' names as values were not kept then and are not made up. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('audits')) {
            return;
        }

        DB::table('audits')->where('source', 'secretary_reassign')->where('event', 'updated')->update(['event' => 'reassigned']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('audits')) {
            return;
        }

        DB::table('audits')->where('source', 'secretary_reassign')->where('event', 'reassigned')->update(['event' => 'updated']);
    }
};
