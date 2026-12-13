<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Contacted client": an agent who phoned or messaged the client outside the chat leaves a short note IN the chat, so it
        // is an ordinary message from our side and every "has someone replied" check counts it without being touched. This
        // column says which kind of contact it was (call, whatsapp, sms, email, in_person); NULL on every normal message.
        if (! Schema::hasColumn('messages', 'contact_method')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->string('contact_method', 16)->nullable()->after('automated');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('messages', 'contact_method')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->dropColumn('contact_method');
            });
        }
    }
};
