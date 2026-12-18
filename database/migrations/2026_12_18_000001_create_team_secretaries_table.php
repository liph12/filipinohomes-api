<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('team_secretaries')) {
            return;
        }

        // A secretary a team leader added to their own team: someone outside Leuterio Realty who works the team's
        // stale inquiries. One row is both the invitation and the seat, so a person's history sits in one place.
        Schema::create('team_secretaries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id')->index();
            $table->string('name', 120);
            $table->string('email', 191);
            // Null until the invitation is accepted (the account is made then, not at invite time).
            $table->unsignedBigInteger('user_id')->nullable()->index();
            // invited | active | expired | cancelled | removed
            $table->string('status', 16)->default('invited')->index();
            // Equals `email` while the seat is live (invited or active), null otherwise. Unique, so one email can hold
            // only one live seat at a time, in any team.
            $table->string('live_email', 191)->nullable()->unique();
            // SHA-256 of the link's secret. The secret itself is never stored; null once used, replaced or cancelled.
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestamp('token_expires_at')->nullable();
            $table->unsignedBigInteger('invited_by')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->unsignedSmallInteger('send_count')->default(0);
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedBigInteger('ended_by')->nullable();
            $table->string('end_reason', 32)->nullable();
            // The role the account had before the invitation turned it into a secretary (3 = client), so removing
            // the seat can hand a plain client account back.
            $table->unsignedTinyInteger('previous_role_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_secretaries');
    }
};
