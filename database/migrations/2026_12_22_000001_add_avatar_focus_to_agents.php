<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the face is in the agent's profile photo, so the public cards can show head and shoulders even when
        // the photo is a small full-length shot: {x, y, w, ar, src} = face centre and face width as fractions of the
        // image, the image's width / height, and the photo URL it was measured on (AgentResource only uses it while
        // the agent still has that photo). Filled by agents:import-avatar-focus. NULL = not measured.
        //
        // Appended without `after()` and guarded, so a half-run migration can simply be run again.
        Schema::table('agents', function (Blueprint $table) {
            if (! Schema::hasColumn('agents', 'avatar_focus')) {
                $table->json('avatar_focus')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('agents', 'avatar_focus')) {
            Schema::table('agents', fn (Blueprint $table) => $table->dropColumn('avatar_focus'));
        }
    }
};
