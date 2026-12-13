<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a listing actually sold for, when the agent chooses to say (the "Sold for" field beside "Mark sold").
     * Until now only the asking price (listings.price) was kept, so a deal had no closing figure at all.
     *
     * Captured only for now: no page or report reads it yet, and the Property model hides it, so it never travels
     * with a listing to the public site. Appended, with no after(): an appended nullable column is an instant change
     * on a table this size.
     */
    public function up(): void
    {
        if (Schema::hasColumn('properties', 'sold_price')) {
            return;
        }

        Schema::table('properties', function (Blueprint $table) {
            $table->decimal('sold_price', 15, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('properties', 'sold_price')) {
            return;
        }

        Schema::table('properties', function (Blueprint $table) {
            $table->dropColumn('sold_price');
        });
    }
};
