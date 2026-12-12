<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When a secretary (or an admin) last handed this inquiry to another agent. The "no reply in 24 hours" clock restarts
        // from here, so the new agent is not blamed for the wait the first one caused.
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('reassigned_at')->nullable()->after('reviewed_at');
        });

        // One row per hand-over: who it was with, who has it now, who moved it and why.
        Schema::create('inquiry_reassignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_agent_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('to_agent_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reassigned_by')->nullable()->constrained('users')->nullOnDelete();
            // What made it stale: no_reply, inactive_agent, agent_unavailable (comma-separated).
            $table->string('reason', 120)->nullable();
            $table->timestamps();

            $table->index('conversation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiry_reassignments');

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('reassigned_at');
        });
    }
};
