<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an inquiry's client came from: the marketing channel (google, facebook, chatgpt, direct…) the visit that
 * led to it arrived through. Visits were already classified (visits.channel); the inquiry row never carried it, so no
 * report could say "this lead came from Google". NULL = not recorded (every inquiry before this, and any sent by an
 * old cached copy of the website).
 *
 *   lead_channel        the channel the report leads with: the LAST outside arrival (direct when it is over 30 days old)
 *   lead_first_channel  the channel of the FIRST arrival, kept apart so "first touch" can be shown beside it
 *   lead_campaign       the utm_campaign of that arrival, when there was one
 *   lead_detail         JSON: how it was found (browser or the visits log), the visitor id, and each touch's utm source and
 *                       medium, referrer HOST (never a full address), and landing path without its query string
 *
 * Appended, nullable and without an index: an added column on this table is an instant change, and the reports group a
 * date-ranged slice that the existing chats indexes already narrow.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'lead_channel' => fn (Blueprint $t) => $t->string('lead_channel', 32)->nullable(),
            'lead_first_channel' => fn (Blueprint $t) => $t->string('lead_first_channel', 32)->nullable(),
            'lead_campaign' => fn (Blueprint $t) => $t->string('lead_campaign', 191)->nullable(),
            'lead_detail' => fn (Blueprint $t) => $t->json('lead_detail')->nullable(),
        ] as $column => $define) {
            if (! Schema::hasColumn('chats', $column)) {
                Schema::table('chats', fn (Blueprint $table) => $define($table));
            }
        }
    }

    public function down(): void
    {
        foreach (['lead_detail', 'lead_campaign', 'lead_first_channel', 'lead_channel'] as $column) {
            if (Schema::hasColumn('chats', $column)) {
                Schema::table('chats', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
