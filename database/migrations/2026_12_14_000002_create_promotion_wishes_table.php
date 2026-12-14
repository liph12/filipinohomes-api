<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agent's Promotion Wishlist: the listings of theirs they would like boosted, so an admin who boosts something of
 * that agent's does not have to guess which. A row is one listing on its agent's list.
 *
 * Its own table rather than a column on `listings`: ticking a listing must not touch the listing itself (its
 * "updated" date leads the public result pages and the sitemap, and an edit to a listing is an audited activity).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_wishes', function (Blueprint $table) {
            $table->id();
            // One listing is on the list once.
            $table->unsignedBigInteger('listing_id')->unique();
            // The listing's agent when it was put on the list (agents.id): what the limit for each agent counts.
            $table->unsignedBigInteger('agent_id')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_wishes');
    }
};
