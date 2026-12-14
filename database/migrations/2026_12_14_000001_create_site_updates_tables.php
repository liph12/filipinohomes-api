<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "What's new": the updates admins publish to agents (and the admin record of every change), who has seen each one and
 * what they did with it, and the log of the monthly digest email.
 *
 * Migrations are run by hand on the server after the code is live, so every reader asks App\Support\SiteUpdateSchema
 * first and does without until this has run. All four tables are made here so that one check covers them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_updates', function (Blueprint $table) {
            $table->id();
            // Minted once from the title and never rewritten: the link of an update may have been shared.
            $table->string('slug', 191)->unique();
            $table->string('title', 160);
            // One or two plain sentences, shown on the card and in the pop-up.
            $table->string('summary', 500);
            // The three labelled lines of a card. All plain text: the site strips tags from every request.
            $table->text('what_changed')->nullable();
            $table->text('where_to_find')->nullable();
            $table->text('what_to_do')->nullable();
            // new | improved | fixed | technical
            $table->string('kind', 16)->default('new');
            // listings | inquiries | agents_teams | analytics | events | ai_tools | account | system
            $table->string('area', 24)->default('listings');
            // Who it applies to: any of agent, team_leader, secretary, admin. Only ["admin"] is an admin-only entry.
            $table->json('audience');
            $table->boolean('show_popup')->default(true);
            $table->boolean('is_pinned')->default(false);
            // draft | published | archived
            $table->string('status', 16)->default('draft');
            $table->timestamp('published_at')->nullable();
            // The page "Try it" opens: a path inside the dashboard, never an outside link.
            $table->string('try_path', 255)->nullable();
            // The feature this update is about, for the "New" tag (see src/lib/featureKeys.ts on the website).
            $table->string('feature_key', 64)->nullable();
            // For admins only: commits, migrations, env switches. Never part of an agent's answer.
            $table->text('internal_notes')->nullable();
            // The bundle an update was imported from (updates:import); null for one written by hand.
            $table->string('import_key', 191)->nullable()->unique();
            // Kept here and recounted on each toggle, so the feed does not count receipts for every card.
            $table->unsignedInteger('likes_count')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'published_at'], 'site_updates_feed_idx');
        });

        Schema::create('site_update_images', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('site_update_id');
            // highlight (the changed part outlined) | before | after | plain
            $table->string('kind', 16)->default('plain');
            // Hidden from agents. The file itself is public on S3 like every upload, so nothing real may be in it.
            $table->boolean('admin_only')->default(false);
            $table->string('image_url', 2048);
            $table->string('thumb_url', 2048)->nullable();
            $table->string('s3_key', 255)->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            // What a screen reader says, and the line under the picture.
            $table->string('alt', 300)->nullable();
            $table->string('caption', 300)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            // sha1 of the file an import uploaded, so a second import does not upload it again.
            $table->string('source_hash', 40)->nullable();
            $table->timestamps();

            $table->index(['site_update_id', 'sort_order'], 'site_update_images_order_idx');
        });

        Schema::create('site_update_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('site_update_id');
            $table->unsignedBigInteger('user_id');
            // Opened or shown: stamped once, the first time.
            $table->timestamp('seen_at')->nullable();
            // The "Got it" button.
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('liked_at')->nullable();
            // The "Try it" button.
            $table->timestamp('tried_at')->nullable();
            $table->timestamps();

            $table->unique(['site_update_id', 'user_id'], 'site_update_receipts_once');
            $table->index('user_id', 'site_update_receipts_user_idx');
        });

        Schema::create('site_update_digest_sends', function (Blueprint $table) {
            $table->id();
            // The month the digest is about, "2026-12".
            $table->char('period', 7);
            $table->unsignedBigInteger('user_id');
            $table->string('email', 191);
            // queued | sending | sent | failed | skipped
            $table->string('status', 16)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 300)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['period', 'user_id'], 'site_update_digest_once');
            $table->index(['status', 'period'], 'site_update_digest_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_update_digest_sends');
        Schema::dropIfExists('site_update_receipts');
        Schema::dropIfExists('site_update_images');
        Schema::dropIfExists('site_updates');
    }
};
