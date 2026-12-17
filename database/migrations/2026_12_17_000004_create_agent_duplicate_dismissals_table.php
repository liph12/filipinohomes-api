<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agent_duplicate_dismissals')) {
            return;
        }

        // "These accounts only share a name": one row per PAIR of accounts (lower id first), so a third account that
        // later gets the same name brings the group back. One click = one batch, which is what Undo removes.
        Schema::create('agent_duplicate_dismissals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('other_agent_id');
            $table->string('name_key', 191);
            $table->char('batch', 36)->index();
            $table->unsignedBigInteger('dismissed_by')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['agent_id', 'other_agent_id'], 'agent_dup_dismissal_pair');
            $table->index('other_agent_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_duplicate_dismissals');
    }
};
