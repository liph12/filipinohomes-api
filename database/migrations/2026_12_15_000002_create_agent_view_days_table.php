<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Views of an agent's public profile (/agents/…) and of their website (/website/…) per Philippine
 * day, for the agent dashboard's trend — the listing_view_days of those two pages. Profile views were
 * never counted before, and the website only kept a running total (page_builder.impressions), so both
 * trends start empty and build from the day this is deployed.
 *
 * One row per day, agent and surface ("profile" or "website"); a view counts once per visitor per day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_view_days')) {
            Schema::create('agent_view_days', function (Blueprint $table) {
                $table->date('date');
                $table->unsignedBigInteger('agent_id');
                $table->string('surface', 16);
                $table->unsignedInteger('views')->default(0);
                // Agent first: the dashboard always asks for one agent's rows over some days.
                $table->primary(['agent_id', 'date', 'surface']);
                // "Since when is this counted?" — the first day of a surface.
                $table->index(['surface', 'date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_view_days');
    }
};
