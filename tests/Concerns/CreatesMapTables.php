<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\Maps\MapUsageRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What System Settings > Listing Map Provider needs: roles + users, the settings table, the System Logs table and the two
 * map tables (their real migrations), plus helpers for the guest token and the build token.
 */
trait CreatesMapTables
{
    use CreatesAuthTables;

    protected function createMapTables(): void
    {
        config(['app.guest_api_secret' => 'guest-secret', 'app.build_token' => 'build-secret']);
        $this->createAuthTables();
        DB::table('roles')->insert([['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent'], ['id' => 3, 'name' => 'client']]);

        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->longText('value')->nullable();
            $t->timestamps();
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
        (require database_path('migrations/2026_12_17_000001_create_map_usage_days_table.php'))->up();
        (require database_path('migrations/2026_12_17_000002_create_map_bills_table.php'))->up();
        MapUsageRecorder::reset();
    }

    protected function guest(): static
    {
        $payload = json_encode(['exp' => time() + 600]);

        return $this->withHeader('X-Guest-Token', base64_encode($payload).'.'.hash_hmac('sha256', $payload, 'guest-secret'));
    }

    protected function web(): static
    {
        return $this->withHeader('X-Build-Token', 'build-secret');
    }

    protected function person(int $role, ?string $email = null): User
    {
        return User::forceCreate(['name' => 'Person '.$role, 'email' => $email ?? "p{$role}-".uniqid().'@example.com', 'password' => 'x', 'role_id' => $role]);
    }

    protected function mapAudits(?string $event = null): Collection
    {
        return DB::table('audits')->where('source', 'map_provider')->when($event, fn ($q) => $q->where('event', $event))->orderBy('id')->get();
    }

    protected function usage(string $service, ?string $feature = null): int
    {
        return (int) DB::table('map_usage_days')->where('service', $service)->when($feature, fn ($q) => $q->where('feature', $feature))->sum('calls');
    }
}
