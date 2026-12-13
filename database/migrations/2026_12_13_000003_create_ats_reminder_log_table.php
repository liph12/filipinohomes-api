<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which Authority to Sell reminder was already sent for which expiry date (ats:expiry-reminders). It is what lets
        // the command remind at several stages (30, 14, 7 days, then the expiry day) without ever repeating one, and catch
        // up a stage after a day the scheduler missed. A renewed ATS has a new expiry date, so it starts over by itself.
        Schema::create('ats_reminder_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id')->index();
            // Days before the expiry date the reminder is for; 0 is the notice on the expiry day itself.
            $table->unsignedSmallInteger('stage');
            $table->date('expiration_date');
            $table->timestamp('sent_at')->nullable();

            $table->unique(['property_id', 'stage', 'expiration_date'], 'ats_reminder_log_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_reminder_log');
    }
};
