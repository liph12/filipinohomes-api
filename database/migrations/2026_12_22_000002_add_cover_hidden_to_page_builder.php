<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An admin's "Hide cover on AgentPages": the page's banner (a poster or a screenshot full of text) is not
        // used on the /page/agents card, which shows the branded cover instead. The agent's own website keeps the
        // banner. A new banner from the agent clears it (PageBuilderController::update).
        Schema::table('page_builder', function (Blueprint $table) {
            if (! Schema::hasColumn('page_builder', 'cover_hidden')) {
                $table->boolean('cover_hidden')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('page_builder', 'cover_hidden')) {
            Schema::table('page_builder', fn (Blueprint $table) => $table->dropColumn('cover_hidden'));
        }
    }
};
