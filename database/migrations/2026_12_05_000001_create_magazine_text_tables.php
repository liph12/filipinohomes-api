<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The words inside each magazine, page by page, so they can be searched (the MCP server's magazines tool):
 * magazine_pages holds a page's text, magazine_texts which PDF was read, when, and what came of it.
 * Filled by App\Services\Magazines\MagazineText after an issue is saved and by `magazines:read-text`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('magazine_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('magazine_id')->constrained('magazines')->cascadeOnDelete();
            $table->unsignedSmallInteger('page');
            $table->mediumText('text');
            $table->unique(['magazine_id', 'page']);
        });

        Schema::create('magazine_texts', function (Blueprint $table) {
            $table->unsignedBigInteger('magazine_id')->primary();
            $table->foreign('magazine_id')->references('id')->on('magazines')->cascadeOnDelete();
            $table->string('pdf_url', 2048);
            $table->unsignedSmallInteger('pages')->default(0);
            $table->unsignedInteger('chars')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamp('read_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('magazine_texts');
        Schema::dropIfExists('magazine_pages');
    }
};
