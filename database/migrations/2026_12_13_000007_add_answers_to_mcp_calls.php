<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the AI was told back, so Recent activity on System Settings can show how a call went in plain words:
 *
 *  - mcp_calls.summary: a short line made from the sizes of the lists in the answer ("25 rows, 1,784 in all"). It holds
 *    no names or values, so it is kept for every tool.
 *  - mcp_call_answers: the answer's text as the AI read it, in its own table so the list (which counts and pages
 *    mcp_calls) never reads it. Only read when a call's details are opened. A tool whose answers hold clients' words
 *    (inbox, leads, inquiries) or a credential (an upload link) keeps none: see McpTool::keepsAnswer(). It goes with
 *    its call when mcp:prune-oauth drops calls older than 90 days (the foreign key cascades).
 *
 * Calls made before this have neither. Each step is guarded so a half-run migration can simply be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mcp_calls', 'summary')) {
            Schema::table('mcp_calls', function (Blueprint $table) {
                // Appended without after(): an instant change on MySQL 8.
                $table->string('summary', 300)->nullable();
            });
        }

        if (! Schema::hasTable('mcp_call_answers')) {
            Schema::create('mcp_call_answers', function (Blueprint $table) {
                $table->unsignedBigInteger('mcp_call_id')->primary();
                $table->mediumText('text');

                $table->foreign('mcp_call_id')->references('id')->on('mcp_calls')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_call_answers');

        if (Schema::hasColumn('mcp_calls', 'summary')) {
            Schema::table('mcp_calls', function (Blueprint $table) {
                $table->dropColumn('summary');
            });
        }
    }
};
