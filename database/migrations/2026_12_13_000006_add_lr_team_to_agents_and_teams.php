<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private const AGENT_COLUMNS = ['lr_team_id', 'lr_team_name', 'lr_is_leader', 'lr_team_changed_at', 'team_admin_set_at'];

    public function up(): void
    {
        // What Leuterio Realty says about each agent's TEAM, recorded by agents:sync-lr-status from the payload it already
        // downloads for the employment status (and at sign-in). Recording changes nobody's team: App\Services\
        // LeuterioreRealty\LrTeamReconciler compares it with team_agents, and only a reviewed apply (or the additive
        // sign-in rule) writes a membership.
        //
        // Appended without `after()`: a column added at the end of a MySQL 8 table is an instant change, and this table
        // is shared with other LR apps. Each column is guarded so a half-run migration can simply be run again.
        Schema::table('agents', function (Blueprint $table) {
            // LR's own id of the sales team, when its payload carries one. It survives a rename, which a name cannot.
            if (! Schema::hasColumn('agents', 'lr_team_id')) {
                $table->unsignedBigInteger('lr_team_id')->nullable();
            }
            // LR's team name as LR writes it. '' = LR answered and the agent has no team; NULL = never recorded.
            if (! Schema::hasColumn('agents', 'lr_team_name')) {
                $table->string('lr_team_name', 191)->nullable();
            }
            if (! Schema::hasColumn('agents', 'lr_is_leader')) {
                $table->boolean('lr_is_leader')->nullable();
            }
            // When LR's team or leader flag last CHANGED from one we had recorded. NULL on the first observation, so a
            // team an admin set by hand before the sync existed still counts as the admin's choice.
            if (! Schema::hasColumn('agents', 'lr_team_changed_at')) {
                $table->timestamp('lr_team_changed_at')->nullable();
            }
            // When an admin last added, changed or removed this agent's team by hand (TeamAgentController). On the agent,
            // not on team_agents: removing a member deletes that row, and the choice "no team" must be remembered too.
            if (! Schema::hasColumn('agents', 'team_admin_set_at')) {
                $table->timestamp('team_admin_set_at')->nullable();
            }
        });

        // Which LR team an FH team is. Not unique: nothing stops LR from merging two teams FH still keeps apart, and a
        // duplicate must show up in the report rather than fail a write.
        Schema::table('teams', function (Blueprint $table) {
            if (! Schema::hasColumn('teams', 'lr_team_id')) {
                $table->unsignedBigInteger('lr_team_id')->nullable();
                $table->index('lr_team_id', 'teams_lr_team_id_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            if (Schema::hasColumn('teams', 'lr_team_id')) {
                $table->dropIndex('teams_lr_team_id_idx');
                $table->dropColumn('lr_team_id');
            }
        });

        $present = array_values(array_filter(self::AGENT_COLUMNS, fn (string $column) => Schema::hasColumn('agents', $column)));

        if ($present !== []) {
            Schema::table('agents', fn (Blueprint $table) => $table->dropColumn($present));
        }
    }
};
