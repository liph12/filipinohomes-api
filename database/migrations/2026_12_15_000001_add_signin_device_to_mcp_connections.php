<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a person's AI was connected from, for System Settings > AI access (an admin's "View details").
 *
 * The person says yes on our website, in their own browser: the address and browser of that answer are the only trace of
 * which device and which app (the Claude desktop app, a browser on a computer, a phone) a connection was made on. The
 * AI's own requests come from its company's servers, so they cannot tell. The answer is kept on the request
 * (mcp_oauth_requests, pruned a day later) and copied to the connection when Claude trades the code for its tokens.
 *
 * Connections made before this have neither. Each step is guarded so a half-run migration can simply be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mcp_oauth_requests', 'approved_ip')) {
            Schema::table('mcp_oauth_requests', function (Blueprint $table) {
                $table->string('approved_ip', 45)->nullable();
                $table->string('approved_user_agent', 255)->nullable();
            });
        }

        if (! Schema::hasColumn('mcp_connections', 'signin_ip')) {
            Schema::table('mcp_connections', function (Blueprint $table) {
                $table->string('signin_ip', 45)->nullable();
                $table->string('signin_user_agent', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mcp_connections', 'signin_ip')) {
            Schema::table('mcp_connections', function (Blueprint $table) {
                $table->dropColumn(['signin_ip', 'signin_user_agent']);
            });
        }

        if (Schema::hasColumn('mcp_oauth_requests', 'approved_ip')) {
            Schema::table('mcp_oauth_requests', function (Blueprint $table) {
                $table->dropColumn(['approved_ip', 'approved_user_agent']);
            });
        }
    }
};
