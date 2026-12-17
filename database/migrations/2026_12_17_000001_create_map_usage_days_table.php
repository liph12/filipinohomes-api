<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Maps usage as our own code sees it: one row per day (Manila) and kind of call, with a count. Counts are
 * added to the row, never one row per call, so the table stays small. See App\Services\Maps\MapUsageRecorder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('map_usage_days', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('service', 32);
            $table->string('feature', 32);
            $table->string('audience', 16);
            $table->string('side', 8);
            $table->string('outcome', 8);
            $table->unsignedBigInteger('calls')->default(0);
            $table->timestamps();

            $table->unique(['day', 'service', 'feature', 'audience', 'side', 'outcome'], 'map_usage_days_unique');
            $table->index(['service', 'day'], 'map_usage_days_service_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('map_usage_days');
    }
};
