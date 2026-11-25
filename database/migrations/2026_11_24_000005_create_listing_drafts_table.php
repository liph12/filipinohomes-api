<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Prepared listings (docs/mcp.md): what Claude read from a photo, saved for the agent to finish on the
// website. It is not a listing: it has no slug and no code, nothing public shows it, and only its owner
// can see it. The agent presses Create on the website, and only then does a listing exist.
//
// public_id is the only name that leaves the server (letters only, so the privacy filter on what Claude is
// told can never mangle it). The payload holds FH's own ids (category, type, barangay...), never a photo
// or a pin: the website adds those. content_hash lets a retry of the same save be recognised.
//
// status: open, publishing (the website is creating the listing from it right now), published (listing_id
// says which), discarded (the agent dropped it) or expired (it was not finished in time).
//
// claim_token names the one request that holds a publishing draft: only that request may finish or release it,
// so a request that was too slow to be waited for cannot undo the one that took over.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_drafts', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 32)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->constrained('agents')->cascadeOnDelete();
            // key (an MCP key) or connection (a person's Claude, signed in): how it got here.
            $table->string('source', 16);
            $table->unsignedBigInteger('mcp_key_id')->nullable();
            $table->unsignedBigInteger('mcp_connection_id')->nullable();
            $table->json('payload');
            // Kept apart from the payload for the lists.
            $table->string('title', 255)->nullable();
            $table->text('notes')->nullable();
            $table->json('missing')->nullable();
            $table->char('content_hash', 64);
            $table->unsignedSmallInteger('revisions')->default(1);
            $table->string('status', 12)->default('open');
            $table->timestamp('claimed_at')->nullable();
            $table->char('claim_token', 32)->nullable();
            $table->unsignedBigInteger('listing_id')->nullable()->index();
            $table->timestamp('expires_at');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('discarded_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_drafts');
    }
};
