<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A seller's brief can become a listing: the agent starts the Create Listing
 * wizard from the brief and, once the listing is saved, the brief remembers
 * which one, so the dashboard can say "Listed" and open it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_briefs', function (Blueprint $table) {
            $table->foreignId('listing_id')->nullable()->after('photos')->constrained('listings')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_briefs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('listing_id');
        });
    }
};
