<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A seller can send photos of the property with their brief: the S3 keys
 * of the photos they uploaded through their Sellers Link, in order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_briefs', function (Blueprint $table) {
            $table->json('photos')->nullable()->after('profile');
        });
    }

    public function down(): void
    {
        Schema::table('client_briefs', function (Blueprint $table) {
            $table->dropColumn('photos');
        });
    }
};
