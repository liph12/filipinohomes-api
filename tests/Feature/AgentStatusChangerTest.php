<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\User;
use App\Services\Agent\AgentStatusChanger;
use App\Services\Agent\AgentStatusEffects;
use App\Services\Agent\AgentStatusRefused;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Mockery\MockInterface;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * The one place an agent's status is set by an admin (the Agents page's dropdown, and a change Claude prepared that an
 * admin confirmed): which statuses there are, the rule that "deactivated" is for an agent who has been away, what the
 * audit says, and that the effects of a status (the public caches, the search engines' ping) follow a real change only.
 * The route that calls it is AgentStatusUpdateTest's.
 */
class AgentStatusChangerTest extends TestCase
{
    use CreatesExecutiveReportTables;

    private const DORMANT_MESSAGE = 'This agent has been active within the last 45 days, so they can\'t be marked as deactivated. Use "Inactive" instead.';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00', 'Asia/Manila')->utc());
        // The audit trail is not written from the console by default, which is where a test runs.
        config(['audit.console' => true]);
        $this->createExecutiveReportTables();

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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An agent whose user was last online `$daysAway` days ago (null: never), signed up `$signedUpDaysAgo` days ago. */
    private function agent(?int $daysAway, int $signedUpDaysAgo = 200, string $status = 'active'): Agent
    {
        [$agentId] = $this->makeAgent(['status' => $status], [
            'last_online_at' => $daysAway === null ? null : now()->subDays($daysAway)->format('Y-m-d H:i:s'),
            'created_at' => now()->subDays($signedUpDaysAgo)->format('Y-m-d H:i:s'),
        ]);

        return Agent::query()->findOrFail($agentId);
    }

    private function audits(Agent $agent): Collection
    {
        return DB::table('audits')->where('auditable_type', Agent::class)->where('auditable_id', $agent->id)->orderBy('id')->get();
    }

    private function changer(): AgentStatusChanger
    {
        return app(AgentStatusChanger::class);
    }

    private function effectsNeverRun(): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldNotReceive('afterChange'));
    }

    public function test_every_status_but_deactivated_is_an_admins_call_for_an_agent_seen_yesterday(): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->times(3));

        foreach (['inactive', 'resigned', 'terminated'] as $status) {
            $agent = $this->agent(1);

            $this->assertTrue($this->changer()->change($agent, $status), $status);
            $this->assertSame($status, Agent::query()->findOrFail($agent->id)->status, $status);
        }

        // Back to active from any of them is the same call.
        $inactive = $this->agent(1, status: 'inactive');
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->once());

        $this->assertTrue($this->changer()->change($inactive, 'active'));
        $this->assertSame('active', $inactive->fresh()->status);
    }

    public function test_a_status_that_is_not_one_of_the_five_is_refused_and_nothing_changes(): void
    {
        $this->effectsNeverRun();
        $agent = $this->agent(1);

        try {
            $this->changer()->change($agent, 'fired');
            $this->fail('an unknown status was accepted');
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->assertSame('active', $agent->fresh()->status);
        $this->assertCount(0, $this->audits($agent));
    }

    public function test_deactivated_is_refused_for_an_agent_seen_within_the_dormancy_window_and_says_so(): void
    {
        $this->effectsNeverRun();

        foreach ([$this->agent(3), $this->agent(44), $this->agent(null, signedUpDaysAgo: 10)] as $agent) {
            try {
                $this->changer()->change($agent, 'deactivated');
                $this->fail('a recently active agent was deactivated');
            } catch (AgentStatusRefused $e) {
                $this->assertSame(self::DORMANT_MESSAGE, $e->getMessage());
            }

            $this->assertSame('active', $agent->fresh()->status);
            $this->assertCount(0, $this->audits($agent), 'a refusal leaves no audit row');
        }
    }

    public function test_deactivated_is_allowed_for_an_agent_who_has_been_away_that_long_or_never_came(): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->times(3));

        foreach ([$this->agent(46), $this->agent(60), $this->agent(null, signedUpDaysAgo: 100)] as $agent) {
            $this->assertTrue($this->changer()->change($agent, 'deactivated'));
            $this->assertSame('deactivated', $agent->fresh()->status);
        }
    }

    public function test_the_rule_does_not_hold_back_an_agent_with_no_user_on_file(): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->once());
        $agent = $this->agent(1);
        DB::table('users')->where('id', $agent->user_id)->delete();

        $this->assertNull($this->changer()->deactivationBlock($agent));
        $this->assertTrue($this->changer()->change($agent, 'deactivated'));
    }

    public function test_the_helper_that_says_whether_deactivation_is_allowed_only_reads(): void
    {
        $recent = $this->agent(5);
        $away = $this->agent(90);

        $this->assertSame(self::DORMANT_MESSAGE, $this->changer()->deactivationBlock($recent));
        $this->assertNull($this->changer()->deactivationBlock($away));
        $this->assertSame('active', $recent->fresh()->status);
        $this->assertSame('active', $away->fresh()->status);
        $this->assertSame(0, DB::table('audits')->count());
    }

    public function test_a_real_change_is_audited_in_words_with_its_own_source_and_the_effects_follow_it_once(): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->once()->withArgs(fn (Agent $agent): bool => $agent->status === 'inactive'));
        $agent = $this->agent(2);

        $this->assertTrue($this->changer()->change($agent, 'inactive'));

        $audits = $this->audits($agent);
        $this->assertCount(1, $audits);
        $this->assertSame('updated', $audits[0]->event);
        $this->assertSame('admin_status_dropdown', $audits[0]->source);
        $this->assertSame('Status: active → inactive', $audits[0]->description);
        $this->assertSame('agents', $audits[0]->category);
        $this->assertSame(['status' => 'active'], json_decode($audits[0]->old_values, true));
        $this->assertSame(['status' => 'inactive'], json_decode($audits[0]->new_values, true));
        $this->assertContains($audits[0]->source, Agent::ADMIN_STATUS_SOURCES, 'the sync reads it as an admin\'s decision');
    }

    public function test_the_same_status_again_writes_no_audit_row_and_runs_no_effects(): void
    {
        $this->effectsNeverRun();
        $agent = $this->agent(2, status: 'inactive');

        $this->assertFalse($this->changer()->change($agent, 'inactive'));

        $this->assertSame('inactive', $agent->fresh()->status);
        $this->assertCount(0, $this->audits($agent));
    }

    public function test_it_changes_the_agent_it_is_given_so_the_caller_can_answer_with_it(): void
    {
        $this->mock(AgentStatusEffects::class, fn (MockInterface $effects) => $effects->shouldReceive('afterChange')->once());
        $agent = $this->agent(2);

        $this->changer()->change($agent, 'resigned');

        $this->assertSame('resigned', $agent->status);
        $this->assertInstanceOf(User::class, $agent->user);
    }
}
