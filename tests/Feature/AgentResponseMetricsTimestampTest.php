<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesAuthTables;
use Tests\TestCase;

/**
 * agents:recompute-response-metrics runs hourly over every agent. It writes the metrics without stamping the agent
 * as updated: it did, so every agent's updated_at was always within the hour, and the website's agent sitemap told
 * Google every profile had changed that day.
 */
class AgentResponseMetricsTimestampTest extends TestCase
{
    use CreatesAuthTables;

    public function test_recomputing_the_metrics_leaves_the_agents_updated_at_alone(): void
    {
        $this->createAuthTables();
        Schema::table('agents', function (Blueprint $t) {
            $t->unsignedInteger('median_first_response_seconds')->nullable();
            $t->decimal('within_1h_response_pct', 5, 2)->nullable();
            $t->decimal('unanswered_response_pct', 5, 2)->nullable();
            $t->unsignedInteger('response_sample_size')->default(0);
            $t->unsignedInteger('response_metrics_window_days')->nullable();
            $t->timestamp('response_metrics_updated_at')->nullable();
        });
        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('chat_id')->default(1);
            $t->unsignedBigInteger('agent_user_id')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('active');
            $t->timestamps();
        });

        $userId = DB::table('users')->insertGetId(['name' => 'Agent', 'email' => 'a@example.test', 'password' => 'x']);
        $agentId = DB::table('agents')->insertGetId([
            'user_id' => $userId, 'first_name' => 'Ana', 'last_name' => 'Cruz',
            'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-03-04 05:06:07',
        ]);
        $conversation = DB::table('conversations')->insertGetId(['agent_user_id' => $userId, 'reviewed_at' => now()->subDays(2)]);
        DB::table('messages')->insert(['conversation_id' => $conversation, 'user_id' => $userId, 'created_at' => now()->subDays(2)->addMinutes(10)]);

        $this->artisan('agents:recompute-response-metrics')->assertSuccessful();

        $agent = DB::table('agents')->find($agentId);
        $this->assertSame(600, (int) $agent->median_first_response_seconds, 'the metrics are still written');
        $this->assertNotNull($agent->response_metrics_updated_at);
        $this->assertSame('2025-03-04 05:06:07', $agent->updated_at, 'but the agent is not stamped as edited');
    }
}
