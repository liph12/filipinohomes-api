<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('messages') || Schema::hasColumn('messages', 'secretary_team_id')) {
            return;
        }

        // Set on a message a team secretary wrote: which team they spoke for ("Secretary · Team name" in the chat), and
        // the mark that keeps their reply from counting as the agent's own (an inquiry stays stale until the agent answers).
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('secretary_team_id')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('messages', 'secretary_team_id')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->dropColumn('secretary_team_id');
            });
        }
    }
};
