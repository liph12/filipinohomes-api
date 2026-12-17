<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What Leuterio Realty says about an agent's role and FIRE training, recorded by agents:sync-lr-status from the
        // payload it already downloads (and at sign-in). The Duplicate Names page reads it to tell which of two accounts
        // would pass today's sign-in rule. NULL = never recorded.
        //
        // Appended without `after()`, each column guarded so a half-run migration can simply be run again.
        Schema::table('agents', function (Blueprint $table) {
            if (! Schema::hasColumn('agents', 'lr_fire_certificates')) {
                $table->unsignedSmallInteger('lr_fire_certificates')->nullable();
            }
            if (! Schema::hasColumn('agents', 'lr_role_id')) {
                $table->unsignedTinyInteger('lr_role_id')->nullable();
            }
        });
    }

    public function down(): void
    {
        foreach (['lr_fire_certificates', 'lr_role_id'] as $column) {
            if (Schema::hasColumn('agents', $column)) {
                Schema::table('agents', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
