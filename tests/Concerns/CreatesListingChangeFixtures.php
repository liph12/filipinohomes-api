<?php

namespace Tests\Concerns;

use App\Services\Agent\AgentCachePurger;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a test needs to change one listing's status, visibility or price through the website's own endpoints (and
 * through the change Claude prepares for them): the executive report's tables, the columns the listing and its
 * property are stamped with when they are saved, the lookups the listing's resource reads and a full audit table.
 *
 * Sits on CreatesExecutiveReportTables (roles, users, agents, teams, listings, properties). The agent's cache purge
 * and the search-engine ping are switched off here: neither leaves the test.
 */
trait CreatesListingChangeFixtures
{
    use CreatesExecutiveReportTables;

    protected function createListingChangeFixtures(): void
    {
        config(['services.indexnow.enabled' => false, 'audit.console' => true]);
        $this->createExecutiveReportTables();

        DB::table('categories')->insert(['id' => 4, 'name' => 'Assume Balance']);

        Schema::create('furnishings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('nearby_facilities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('property_id');
        });
        Schema::create('assume_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('listing_id');
        });
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id');
            $table->string('slug')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::table('property_attributes', function (Blueprint $table) {
            $table->softDeletes();
        });
        // A changed address records the old one (the listing's own hook reads it on every save).
        (require database_path('migrations/2026_07_07_000002_create_listing_slug_histories_table.php'))->up();

        Schema::table('listings', function (Blueprint $table) {
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->unsignedInteger('clicks')->default(0);
            $table->boolean('is_featured')->default(false);
            // What an owner changing the price is put back in review with (Listing's updating hook).
            $table->json('agent_edited_fields')->nullable();
            $table->json('audit_edited_fields')->nullable();
            $table->timestamp('re_submitted_at')->nullable();
        });
        Schema::table('properties', function (Blueprint $table) {
            $table->text('status_remark')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
        });

        Schema::dropIfExists('audits');
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('user_type')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event');
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->text('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            $table->string('category', 64)->nullable();
            $table->string('source', 64)->nullable();
            $table->string('subject_label')->nullable();
            $table->string('user_role', 32)->nullable();
            $table->string('user_name', 191)->nullable();
            $table->string('description', 500)->nullable();
            $table->timestamps();
        });

        $this->mock(AgentCachePurger::class)->shouldReceive('purgeAgent')->andReturnNull();
    }

    /** The audit rows of one kind of record (a Listing, a Property), oldest first. */
    protected function auditRows(string $model, ?int $id = null): array
    {
        return DB::table('audits')->where('auditable_type', $model)
            ->when($id !== null, fn ($query) => $query->where('auditable_id', $id))
            ->orderBy('id')->get()->all();
    }

    /** The property a listing is built on. */
    protected function propertyOf(int $listingId): object
    {
        return DB::table('properties')->where('id', DB::table('listings')->where('id', $listingId)->value('property_id'))->first();
    }
}
