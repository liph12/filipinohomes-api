<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agent's own video of a listing (a YouTube, Facebook, Instagram, TikTok, Vimeo or Google Drive link), shown on the
 * listing page ahead of the generated slideshow. Run by hand on api2; until then the code neither reads nor writes it
 * (ListingVideo::ready()).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('listings', 'video_url')) {
            return;
        }

        Schema::table('listings', function (Blueprint $table) {
            $table->string('video_url', 500)->nullable()->after('youtube_video_uploaded_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('listings', 'video_url')) {
            return;
        }

        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn('video_url');
        });
    }
};
