<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/**
 * What the admin Configure panel and the account merge touch, on top of the Executive Report fixture: the sign-in columns of
 * users and agents, the full audit table, the thread membership and reassignment tables, device tokens, the day counts and
 * the Claude connection tables (their real migrations).
 */
trait CreatesAgentConfigTables
{
    use CreatesExecutiveReportTables;

    protected function createAgentConfigTables(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00', 'Asia/Manila')->utc());
        config(['audit.console' => true]);
        $this->createExecutiveReportTables();

        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id')->nullable()->unique();
            $table->string('verification')->nullable();
            $table->boolean('role_locked')->default(false);
            $table->string('mobile_no')->nullable();
        });
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
        });
        Schema::table('agents', function (Blueprint $table) {
            $table->string('middle_name')->nullable();
            $table->string('suffix')->nullable();
            $table->string('mobile_no')->nullable();
            $table->string('whats_app_no')->nullable();
            $table->string('address')->nullable();
            $table->text('bio')->nullable();
            $table->text('socials')->nullable();
            $table->text('geo_location')->nullable();
            $table->date('birthdate')->nullable();
            $table->string('gender')->nullable();
            $table->string('lr_email')->nullable()->unique();
            $table->string('lr_employment_lookup')->nullable();
            $table->string('lr_employment_status')->nullable();
            $table->timestamp('lr_employment_checked_at')->nullable();
            $table->timestamp('profile_updated_at')->nullable();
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
        Schema::create('conversation_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id');
            $table->timestamp('last_read_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'conversation_id']);
        });
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('token')->nullable();
            $table->timestamps();
        });
        Schema::create('page_builder', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->string('slug')->unique();
        });
        (require database_path('migrations/2026_12_12_000002_add_inquiry_reassignments.php'))->up();
        (require database_path('migrations/2026_12_15_000002_create_agent_view_days_table.php'))->up();
        (require database_path('migrations/2026_11_24_000001_create_mcp_keys_and_calls_tables.php'))->up();
        (require database_path('migrations/2026_11_24_000004_create_mcp_oauth_tables.php'))->up();
        config(['app.guest_api_secret' => 'guest-secret']);
    }

    protected function actAs(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    protected function token(int $userId, string $name = 'phone'): void
    {
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class, 'tokenable_id' => $userId, 'name' => $name, 'token' => hash('sha256', $name.$userId.microtime()),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The audit rows the Configure panel wrote, oldest first. */
    protected function configAudits(?string $event = null): Collection
    {
        return DB::table('audits')->where('source', 'admin_agent_config')->when($event, fn ($q) => $q->where('event', $event))->orderBy('id')->get();
    }
}
