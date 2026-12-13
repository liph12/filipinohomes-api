<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Leuterio Realty team sync's schema for a test: `teams` and `team_agents` (trimmed, created only when the test has
 * none yet) and then the REAL migration that adds agents.lr_team_*, agents.team_admin_set_at and teams.lr_team_id — so the
 * columns under test are the shipped ones. Call it after the trait that creates `agents`.
 *
 * A test of "before the migration has run" simply does not call it.
 */
trait CreatesLrTeamColumns
{
    protected function createLrTeamColumns(): void
    {
        $this->createTeamTables();

        (require database_path('migrations/2026_12_13_000006_add_lr_team_to_agents_and_teams.php'))->up();
    }

    protected function createTeamTables(): void
    {
        if (! Schema::hasTable('teams')) {
            Schema::create('teams', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('status')->default('active');
                $table->string('logo')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('team_agents')) {
            Schema::create('team_agents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('team_id')->nullable();
                $table->unsignedBigInteger('agent_id')->nullable();
                $table->boolean('is_leader')->default(false);
                $table->string('status')->default('active');
                $table->timestamps();
            });
        }
    }

    /** An FH team. `$lrTeamId` links it to LR's id (only once the migration has run). */
    protected function fhTeam(string $name, string $status = 'active', ?int $lrTeamId = null): int
    {
        return DB::table('teams')->insertGetId(
            ['name' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]
            + ($lrTeamId !== null ? ['lr_team_id' => $lrTeamId] : []),
        );
    }

    /** One team_agents row. */
    protected function membership(int $agentId, int $teamId, bool $leader = false, string $status = 'active'): int
    {
        return DB::table('team_agents')->insertGetId([
            'team_id' => $teamId, 'agent_id' => $agentId, 'is_leader' => $leader, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
