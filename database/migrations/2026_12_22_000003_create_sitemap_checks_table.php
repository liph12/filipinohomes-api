<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per run of sitemap:check (daily): whether the website's sitemaps load, how many URLs each group
        // holds, what is wrong with them, and a small sample of their pages opened. fh_sitemap_status and the
        // morning brief read the latest; the counts of earlier rows are what a drop is measured against.
        // Rows older than 90 days are pruned by the command.
        if (Schema::hasTable('sitemap_checks')) {
            return;
        }

        Schema::create('sitemap_checks', function (Blueprint $table) {
            $table->id();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->boolean('ok')->default(false);
            $table->unsignedInteger('sitemaps_total')->default(0);
            $table->unsignedInteger('urls_total')->default(0);
            $table->unsignedInteger('problems_count')->default(0);
            $table->json('report')->nullable();
            $table->timestamps();

            $table->index('finished_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sitemap_checks');
    }
};
