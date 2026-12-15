<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the people who opened an agent's pages came from, per Philippine day — the agent dashboard's
 * "Traffic Source". One row per day, agent, surface ("listing", "profile" or "website") and channel
 * (google, facebook, direct… — LeadChannel's keys, the ones the visits log uses); each counted view
 * adds one to its visitor's channel.
 *
 * Its own table on purpose: the visits log stays one row per visitor per channel per day, untouched.
 * Starts empty: sources are known from the day this is deployed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_view_sources')) {
            Schema::create('agent_view_sources', function (Blueprint $table) {
                $table->date('date');
                $table->unsignedBigInteger('agent_id');
                $table->string('surface', 16);
                $table->string('channel', 32);
                $table->unsignedInteger('views')->default(0);
                // Agent first: the dashboard always asks for one agent's rows over some days.
                $table->primary(['agent_id', 'date', 'surface', 'channel']);
                // "Since when is this counted?" — the first day of all.
                $table->index('date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_view_sources');
    }
};
