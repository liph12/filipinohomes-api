<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The company events tables as the migrations leave them: the two that made them, the one that gave events days, a
 * video, a map pin and their own sign-up questions, and the one that gave them an agent and a placement. The suite builds
 * its tables from the migrations by name (the full set is MySQL-only), so a migration that adds to these tables is named
 * here, once, and not in every test.
 *
 * An agent's event also depends on the agent's page (the page_builder table, which this adds when a test has not made one).
 * Those migrations (users, roles, agents) are the executive fixture's: a test that uses this builds that first.
 */
trait CreatesCompanyEventTables
{
    protected function createCompanyEventTables(): void
    {
        foreach ([
            '2026_09_07_000001_create_company_events_tables.php',
            '2026_09_15_000001_add_public_page_and_registrations_to_company_events.php',
            '2026_12_06_000001_add_days_video_pin_and_fields_to_company_events.php',
            '2026_12_07_000001_add_agent_and_placement_to_company_events.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        if (! Schema::hasTable('page_builder')) {
            Schema::create('page_builder', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('agent_id')->nullable();
                $table->string('title')->nullable();
                $table->string('slug')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    /** An agent's own page (the Website Builder's): what an agent needs to make an event, and where their events appear. */
    protected function givePage(int $agentId, string $slug): int
    {
        return DB::table('page_builder')->insertGetId(['agent_id' => $agentId, 'title' => $slug, 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);
    }
}
