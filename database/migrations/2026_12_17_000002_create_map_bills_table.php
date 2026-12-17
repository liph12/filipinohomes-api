<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Google Cloud payments typed in by an admin (System Settings > Listing Map Provider > Bills), to set beside our own usage. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('map_bills', function (Blueprint $table) {
            $table->id();
            $table->date('paid_on');
            $table->decimal('amount_usd', 12, 2);
            $table->char('period_month', 7)->nullable();
            $table->string('reference', 64)->nullable()->unique();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index('paid_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('map_bills');
    }
};
