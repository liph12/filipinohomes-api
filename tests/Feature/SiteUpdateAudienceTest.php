<?php

namespace Tests\Feature;

use App\Models\SiteUpdate;
use App\Models\User;
use App\Support\SiteUpdateAudience;
use App\Support\SiteUpdateSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\Concerns\CreatesSiteUpdateTables;
use Tests\TestCase;

/**
 * Who a "What's new" entry applies to: the one rule behind the counts, the "not seen yet" lists and the digest.
 */
class SiteUpdateAudienceTest extends TestCase
{
    use CreatesExecutiveReportTables;
    use CreatesSiteUpdateTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createExecutiveReportTables();
        $this->createSiteUpdateTables();
    }

    private function ids(SiteUpdate $update): array
    {
        return SiteUpdateAudience::people($update)->pluck('user_id')->map(fn ($i) => (int) $i)->sort()->values()->all();
    }

    private function entry(array $audience, array $o = []): SiteUpdate
    {
        return SiteUpdate::query()->findOrFail($this->makeSiteUpdate(array_merge(['audience' => $audience], $o)));
    }

    public function test_agent_audience_is_active_agents_only(): void
    {
        [, $active] = $this->makeAgent();
        [, $inactive] = $this->makeAgent(['status' => 'inactive']);
        [, $deactivated] = $this->makeAgent(['status' => 'deactivated']);
        [, $resigned] = $this->makeAgent(['status' => 'resigned']);
        [, $terminated] = $this->makeAgent(['status' => 'terminated']);
        [$removedAgent, $removed] = $this->makeAgent();
        DB::table('agents')->where('id', $removedAgent)->update(['deleted_at' => now()]);
        $client = $this->makeUser(self::CLIENT);
        $admin = $this->makeUser(self::ADMIN);
        $secretary = $this->makeUser(self::SECRETARY);

        $this->assertSame([$active], $this->ids($this->entry(['agent'])));
        $this->assertNotContains($inactive, $this->ids($this->entry(['agent'])));
        // Updates are for the people who use the dashboard; admins write them and are in no audience (2026-12-14).
        $this->assertSame([], $this->ids($this->entry(['admin'])));
        $this->assertNotContains($admin, $this->ids($this->entry(['agent', 'team_leader', 'secretary'])));
        $this->assertSame([$secretary], $this->ids($this->entry(['secretary'])));
        $this->assertNotContains($client, $this->ids($this->entry(['agent', 'secretary', 'admin'])));
        foreach ([$deactivated, $resigned, $terminated, $removed] as $gone) {
            $this->assertNotContains($gone, $this->ids($this->entry(['agent', 'secretary', 'admin'])));
        }
    }

    public function test_team_leader_audience_is_the_people_who_lead_an_active_team(): void
    {
        [$a1, $leaderUser] = $this->makeAgent();
        [$a2, $memberUser] = $this->makeAgent();
        [$a3, $lonelyLeaderUser] = $this->makeAgent();
        [$a4, $closedLeaderUser] = $this->makeAgent();
        $this->makeTeam('Alpha', [$a1, $a2], $a1);
        $this->makeTeam('Gone', [$a4], $a4, 'inactive');

        $this->assertSame([$leaderUser], $this->ids($this->entry(['team_leader'])));
        // "Agents" includes the leaders: a leader is an agent.
        $this->assertContains($leaderUser, $this->ids($this->entry(['agent'])));
        $this->assertContains($memberUser, $this->ids($this->entry(['agent'])));
        $this->assertNotContains($memberUser, $this->ids($this->entry(['team_leader'])));
        $this->assertNotContains($closedLeaderUser, $this->ids($this->entry(['team_leader'])));
        $this->assertNotContains($lonelyLeaderUser, $this->ids($this->entry(['team_leader'])));
    }

    public function test_someone_with_two_agent_rows_is_counted_once(): void
    {
        [, $user] = $this->makeAgent();
        DB::table('agents')->insert([
            'user_id' => $user, 'first_name' => 'Second', 'last_name' => 'Row', 'status' => 'active', 'region' => 'cebu',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame([$user], $this->ids($this->entry(['agent'])));
    }

    public function test_an_account_newer_than_the_entry_is_not_in_its_audience(): void
    {
        [, $old] = $this->makeAgent();
        [, $new] = $this->makeAgent([], ['created_at' => now()->addDay()->toDateTimeString()]);

        $ids = $this->ids($this->entry(['agent']));

        $this->assertContains($old, $ids);
        $this->assertNotContains($new, $ids);
    }

    public function test_a_draft_has_no_publish_time_so_the_account_age_rule_does_not_apply(): void
    {
        [, $new] = $this->makeAgent([], ['created_at' => now()->addDay()->toDateTimeString()]);

        $this->assertContains($new, $this->ids($this->entry(['agent'], ['status' => 'draft'])));
    }

    public function test_only_agents_narrows_to_a_team(): void
    {
        [$a1, $u1] = $this->makeAgent();
        [$a2, $u2] = $this->makeAgent();
        $entry = $this->entry(['agent']);

        $query = SiteUpdateAudience::onlyAgents(SiteUpdateAudience::people($entry), [$a1]);

        $this->assertSame([$u1], $query->pluck('user_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame([], SiteUpdateAudience::onlyAgents(SiteUpdateAudience::people($entry), [])->pluck('user_id')->all());
        $this->assertNotContains($u2, SiteUpdateAudience::onlyAgents(SiteUpdateAudience::people($entry), [$a1])->pluck('user_id')->all());
    }

    public function test_keys_for_a_reader(): void
    {
        [$a1, $leaderUser] = $this->makeAgent();
        [, $memberUser] = $this->makeAgent();
        $this->makeTeam('Alpha', [$a1], $a1);
        $admin = $this->makeUser(self::ADMIN);

        $this->assertSame(['agent', 'team_leader'], SiteUpdateAudience::keysFor(User::findOrFail($leaderUser), 'agent'));
        $this->assertSame(['agent'], SiteUpdateAudience::keysFor(User::findOrFail($memberUser), 'agent'));
        $this->assertSame(['secretary'], SiteUpdateAudience::keysFor(User::findOrFail($memberUser), 'secretary'));
        $this->assertSame([], SiteUpdateAudience::keysFor(User::findOrFail($admin), 'admin'));
        $this->assertSame([], SiteUpdateAudience::keysFor(User::findOrFail($admin), 'client'));
    }

    public function test_a_team_secretary_reads_their_own_notices_and_not_the_regional_ones(): void
    {
        (require database_path('migrations/2026_12_18_000001_create_team_secretaries_table.php'))->up();
        \App\Support\TeamSecretaries::forgetReady();

        [$a1] = $this->makeAgent();
        $team = $this->makeTeam('Alpha', [$a1], $a1);
        $outside = $this->makeUser(self::SECRETARY, ['name' => 'Bea', 'email' => 'bea@example.com']);
        DB::table('team_secretaries')->insert([
            'team_id' => $team, 'name' => 'Bea', 'email' => 'bea@example.com', 'user_id' => $outside, 'status' => 'active',
            'live_email' => 'bea@example.com', 'created_at' => now(), 'updated_at' => now(),
        ]);
        [, $regional] = $this->makeAgent([], [], self::SECRETARY);
        [, $agent] = $this->makeAgent();

        $this->assertSame(['team_secretary'], SiteUpdateAudience::keysFor(User::findOrFail($outside), 'secretary'));
        $this->assertSame(['secretary'], SiteUpdateAudience::keysFor(User::findOrFail($regional), 'secretary'));

        // Who each entry counts: the team secretary's own audience, and the regional one without them.
        $this->assertSame([$outside], $this->ids($this->entry(['team_secretary'])));
        $this->assertSame([$regional], $this->ids($this->entry(['secretary'])));
        $this->assertNotContains($agent, $this->ids($this->entry(['team_secretary'])));

        // What each reads.
        $mine = $this->makeSiteUpdate(['audience' => ['team_secretary']]);
        $theirs = $this->makeSiteUpdate(['audience' => ['secretary']]);
        $read = fn (int $user) => SiteUpdate::query()->visibleTo(SiteUpdateAudience::keysFor(User::findOrFail($user), 'secretary'))
            ->whereIn('id', [$mine, $theirs])->pluck('id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame([$mine], $read($outside));
        $this->assertSame([$theirs], $read($regional));
    }

    public function test_visible_to_hides_drafts_archived_future_and_other_audiences(): void
    {
        $visible = $this->makeSiteUpdate();
        $this->makeSiteUpdate(['status' => 'draft']);
        $this->makeSiteUpdate(['status' => 'archived', 'published_at' => now()->subDay()->toDateTimeString()]);
        $this->makeSiteUpdate(['published_at' => now()->addDay()->toDateTimeString()]);
        $this->makeSiteUpdate(['audience' => ['admin']]);
        $this->makeSiteUpdate(['audience' => ['team_leader']]);

        $this->assertSame([$visible], SiteUpdate::query()->visibleTo(['agent'])->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame([], SiteUpdate::query()->visibleTo([])->pluck('id')->all());
        $this->assertCount(2, SiteUpdate::query()->visibleTo(['agent', 'team_leader'])->get());
    }

    public function test_schema_guard_follows_the_tables(): void
    {
        $this->assertTrue(SiteUpdateSchema::ready());
        $this->assertTrue(SiteUpdateSchema::digestReady());

        // Remembered only while true: dropping the tables on a fresh container answers false.
        $this->app->forgetInstance('site_updates.schema_ready');
        Schema::drop('site_update_digest_sends');
        $this->assertTrue(SiteUpdateSchema::ready());
        $this->assertFalse(SiteUpdateSchema::digestReady());

        $this->app->forgetInstance('site_updates.schema_ready');
        Schema::drop('site_update_receipts');
        $this->assertFalse(SiteUpdateSchema::ready());
    }
}
