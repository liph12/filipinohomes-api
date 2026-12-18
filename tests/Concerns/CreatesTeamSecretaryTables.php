<?php

namespace Tests\Concerns;

use App\Models\Setting;
use App\Support\TeamSecretaries;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tables and builders the team secretary tests share: the sign-in chain (CreatesAuthTables) plus teams, the
 * settings table, and the real migration of the team_secretaries table, so the test schema is the shipped one.
 */
trait CreatesTeamSecretaryTables
{
    use CreatesAuthTables;

    protected const ROLE_ADMIN = 1;
    protected const ROLE_AGENT = 2;
    protected const ROLE_CLIENT = 3;
    protected const ROLE_EDITOR = 4;
    protected const ROLE_SECRETARY = 5;

    protected function createTeamSecretaryTables(bool $withSeatTable = true): void
    {
        TeamSecretaries::forgetReady();
        config(['app.guest_api_secret' => 'guest-secret']);

        $this->createAuthTables();

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'admin'], ['id' => 2, 'name' => 'agent'], ['id' => 3, 'name' => 'client'],
            ['id' => 4, 'name' => 'editor'], ['id' => 5, 'name' => 'secretary'],
        ]);

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('team_agents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('agent_id');
            $table->boolean('is_leader')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
        Schema::create('mcp_connections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('client_id')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        if ($withSeatTable) {
            (require database_path('migrations/2026_12_18_000001_create_team_secretaries_table.php'))->up();
        }
    }

    protected function switchTeamSecretaries(bool $on): void
    {
        Setting::set(TeamSecretaries::SWITCH_KEY, $on ? '1' : '0');
    }

    protected function makeUser(int $role, string $name, string $email, array $extra = []): int
    {
        return DB::table('users')->insertGetId(array_merge([
            'name' => $name, 'email' => $email, 'password' => 'x', 'role_id' => $role,
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    /** An agent (and user). Returns [agentId, userId]. */
    protected function makeAgentUser(string $name, string $email, array $agent = []): array
    {
        $userId = $this->makeUser(self::ROLE_AGENT, $name, $email);
        $agentId = DB::table('agents')->insertGetId(array_merge([
            'user_id' => $userId, 'first_name' => $name, 'last_name' => 'Test', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ], $agent));

        return [$agentId, $userId];
    }

    /** A team with its members; $leaderAgentId (when given) leads it. Returns the team id. */
    protected function makeTeam(string $name, array $agentIds, ?int $leaderAgentId = null, string $status = 'active'): int
    {
        $teamId = DB::table('teams')->insertGetId(['name' => $name, 'status' => $status]);
        foreach ($agentIds as $agentId) {
            DB::table('team_agents')->insert([
                'team_id' => $teamId, 'agent_id' => $agentId, 'is_leader' => $agentId === $leaderAgentId, 'status' => 'active',
            ]);
        }

        return $teamId;
    }

    protected function guestHeaders(): array
    {
        $payload = json_encode(['exp' => time() + 3600]);

        return ['X-Guest-Token' => base64_encode($payload).'.'.hash_hmac('sha256', $payload, 'guest-secret')];
    }

    /** The secret of the link in the newest invitation mail (the link is the only place it exists). */
    protected function tokenFromMail(): string
    {
        $mail = collect(\Illuminate\Support\Facades\Mail::sent(\App\Mail\TeamSecretaryInviteMailer::class))->last();
        $this->assertNotNull($mail, 'no invitation mail was sent');
        $this->assertMatchesRegularExpression('~/invite/team-secretary#([A-Za-z0-9_\-]+)~', $mail->link);
        preg_match('~#([A-Za-z0-9_\-]+)$~', $mail->link, $m);

        return $m[1];
    }
}
