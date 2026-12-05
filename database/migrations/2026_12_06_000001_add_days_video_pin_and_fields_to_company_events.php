<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company events grow the parts an event page needs beyond a title, a time and a place:
 *
 *  - Days. `event_days` (1 to 7) is how many consecutive days the event runs; `day_times` and `day_seats` hold one
 *    entry per day ("HH:MM" or null = same time as day 1; seats or null = the event's `capacity`). Existing events stay
 *    one day: nothing is backfilled, because an event that "ends on a later date" may only be an overnight one.
 *  - A video link (`video_url`, one of the hosts EventVideo allows) and an optional map pin (`place_lat`, `place_lng`,
 *    `place_id`; the id is only there when the venue came from a place search).
 *  - The sign-up form's own questions. `registration_fields` is the list the public form asks after name, email and
 *    mobile number; `retired_registration_fields` keeps the definition of a question that was removed after people
 *    answered it, so its answers still have a name in the sign-ups table and the export, and its key is never reused.
 *
 * Sign-ups get the matching columns: `answers` (a JSON object keyed by field key), `invited_by`, and `days` (the days a
 * person chose; null only on a row from before this column, which counts for every day). `address` stays NOT NULL (new
 * sign-ups store an empty text), so the code that still reads it keeps working and nothing here needs a column change.
 *
 * Every column is nullable or has a default, and JSON columns have no default (MySQL 8.0 allows none), so the code from
 * before this migration runs unchanged on the new schema. Run it by hand on api2 before the code that reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_events', function (Blueprint $table) {
            $table->unsignedTinyInteger('event_days')->default(1)->after('ends_at');
            $table->json('day_times')->nullable()->after('event_days');
            $table->json('day_seats')->nullable()->after('day_times');
            $table->string('video_url', 500)->nullable()->after('place');
            $table->decimal('place_lat', 10, 7)->nullable()->after('video_url');
            $table->decimal('place_lng', 10, 7)->nullable()->after('place_lat');
            $table->string('place_id', 255)->nullable()->after('place_lng');
            $table->json('registration_fields')->nullable();
            $table->json('retired_registration_fields')->nullable();
        });

        Schema::table('company_event_registrations', function (Blueprint $table) {
            $table->json('answers')->nullable()->after('notes');
            $table->string('invited_by', 120)->nullable()->after('answers');
            $table->json('days')->nullable()->after('invited_by');
        });
    }

    public function down(): void
    {
        Schema::table('company_event_registrations', function (Blueprint $table) {
            $table->dropColumn(['answers', 'invited_by', 'days']);
        });

        Schema::table('company_events', function (Blueprint $table) {
            $table->dropColumn(['event_days', 'day_times', 'day_seats', 'video_url', 'place_lat', 'place_lng', 'place_id', 'registration_fields', 'retired_registration_fields']);
        });
    }
};
