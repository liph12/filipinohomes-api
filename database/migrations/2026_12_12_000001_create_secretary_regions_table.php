<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The office regions an admin gives a secretary ON TOP OF the one Leuterio Realty sets (agents.region). Kept apart
        // from agents.region on purpose: every sign-in, backfill and `agents:backfill-region --remap` writes that column,
        // and none of them may undo what an admin assigned here.
        Schema::create('secretary_regions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // An OfficeRegionMap key ("cebu", "metro-manila").
            $table->string('region', 32)->index();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'region']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('secretary_regions');
    }
};
