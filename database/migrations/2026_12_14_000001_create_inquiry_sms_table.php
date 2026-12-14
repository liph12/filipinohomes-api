<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every "you have a new inquiry" text handed to the SMS gateway for an agent, sent or failed: what it said, which
 * number it went to and what the gateway answered. A text costs a credit and cannot be recalled, so each has a row;
 * the rows are also what the daily caps count (config/sms.php).
 *
 * A text left out (the switch is off, no usable number, a cap reached) has no row: it is a line in the log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiry_sms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('chat_id')->index();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('agent_user_id');
            $table->unsignedBigInteger('listing_id')->nullable();
            // The agent's own number, and the numbers the text really went to (the test numbers on a rehearsal).
            $table->string('msisdn', 16);
            $table->string('sent_to', 255);
            $table->string('body', 500);
            $table->string('send_mode', 12);
            // sending: claimed, and being handed to the gateway. sent: the gateway took it (never "delivered", which
            // nothing here can see). failed: it did not.
            $table->string('status', 12);
            $table->unsignedSmallInteger('credits')->default(0);
            $table->string('provider_message_id', 32)->nullable();
            $table->string('provider_status', 16)->nullable();
            $table->string('network', 16)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();

            // The caps: one agent's texts, and all texts, in the last 24 hours.
            $table->index(['agent_user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiry_sms');
    }
};
