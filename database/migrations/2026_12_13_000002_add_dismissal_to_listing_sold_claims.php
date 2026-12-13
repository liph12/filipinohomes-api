<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The agent's answer to "you replied 'sold na' on this listing: is it sold?". "Mark sold" changes the listing;
     * "Still available" stamps the listing's claims here, so the question is not asked again, the listing stops
     * counting as "Said sold, still listed", and the hourly rotation stops holding it back.
     *
     * The stamp is on the claim rows that existed when the agent answered: a LATER reply that says sold again is a
     * new row with no stamp, and asks again. The scanner's upsert never writes these two columns, so re-reading the
     * same messages leaves an answer in place.
     */
    public function up(): void
    {
        if (! Schema::hasTable('listing_sold_claims') || Schema::hasColumn('listing_sold_claims', 'dismissed_at')) {
            return;
        }

        Schema::table('listing_sold_claims', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable();
            // Who answered. No foreign key, like the rest of this table: a claim row must never block deleting a user.
            $table->unsignedBigInteger('dismissed_by')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('listing_sold_claims') || ! Schema::hasColumn('listing_sold_claims', 'dismissed_at')) {
            return;
        }

        Schema::table('listing_sold_claims', function (Blueprint $table) {
            $table->dropColumn(['dismissed_at', 'dismissed_by']);
        });
    }
};
