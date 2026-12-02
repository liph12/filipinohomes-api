<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Changes Claude prepares for a person to confirm on the website (docs/mcp.md, "Changes"). A row is what Claude
// ASKED for, never what happened: nothing changes until the person presses the one button on the confirm page, and
// then the same service the website's own button runs does it, once.
//
// public_id is the only name that leaves the server (letters only, so the privacy filter on what Claude is told
// can never mangle it). kind says what it is (agent_status, event_change, inquiry_reply...); record_type and
// record_id say what it is about. payload is what Claude asked for, validated and kept as FH's own values.
// fingerprint is the state of the record when it was prepared: if the record has moved on by the time the person
// confirms, the page shows what is true now and asks again.
//
// status: pending, executing (a confirm holds it right now), done, declined, expired, superseded (a newer one for
// the same record replaced it) or failed. claim_token names the one request that holds an executing action, so a
// request that was too slow to be waited for cannot undo the one that took over, and a double press runs it once.
// Limits and exactly-once live here, in the database: the cache is per instance in production.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_pending_actions', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The role the person acted as when Claude prepared it (admin, team_leader, agent).
            $table->string('role', 16);
            $table->string('kind', 48);
            $table->string('record_type', 32)->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->json('payload');
            $table->char('fingerprint', 64)->nullable();
            // Which AI, and how it got here: a person's Claude (connection) or an MCP key.
            $table->string('ai', 16)->default('claude');
            $table->unsignedBigInteger('mcp_key_id')->nullable();
            $table->unsignedBigInteger('mcp_connection_id')->nullable();
            $table->string('status', 12)->default('pending');
            $table->timestamp('claimed_at')->nullable();
            $table->char('claim_token', 32)->nullable();
            $table->json('result')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at']);
            $table->index(['kind', 'record_type', 'record_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_pending_actions');
    }
};
