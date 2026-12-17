<?php

namespace Tests\Feature;

use App\Services\LeuterioreRealty\LrApiService;
use App\Support\NameKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\CreatesDuplicateNameTables;
use Tests\Concerns\FakesLrAgentStatus;
use Tests\TestCase;

/**
 * Duplicate Names: same first + last name on more than one account, with LR's answer per address, the account to keep, the
 * "not the same person" memory, the export and the live LR check.
 */
class DuplicateNamesTest extends TestCase
{
    use CreatesDuplicateNameTables;
    use FakesLrAgentStatus;

    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAgentConfigTables();
        $this->createDuplicateNameMigrations();
        Cache::flush();
        RateLimiter::clear('lr-live-lookup');

        $this->admin = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@fh.test']);
        $this->actAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fetch(string $query = ''): array
    {
        return $this->getJson('/api/admin/duplicate-names'.$query)->assertOk()->json();
    }

    /** @return array{0:int,1:int} a Novie pair: the old account and the one LR vouches for */
    private function novies(): array
    {
        [$old] = $this->makeDuplicate('Novie', 'Villaflor', 'old@gmail.com', ['lr_employment_lookup' => 'not_found']);
        [$lr] = $this->makeDuplicate('Novie', 'Villaflor', 'nvnv06@gmail.com', [
            'lr_email' => 'nvnv06@gmail.com', 'lr_employment_lookup' => 'found', 'lr_role_id' => 4, 'lr_fire_certificates' => 3,
        ]);

        return [$old, $lr];
    }

    public function test_only_an_admin_may_use_it(): void
    {
        foreach ([self::AGENT, self::SECRETARY] as $role) {
            $this->actAs($this->makeUser($role));
            $this->getJson('/api/admin/duplicate-names')->assertForbidden();
            $this->getJson('/api/admin/duplicate-names/export')->assertForbidden();
            $this->postJson('/api/admin/duplicate-names/dismiss', ['agent_ids' => [1, 2]])->assertForbidden();
            $this->postJson('/api/admin/duplicate-names/check-lr', ['agent_id' => 1, 'email' => 'a@b.test'])->assertForbidden();
        }
    }

    public function test_names_group_across_case_spaces_initials_suffixes_and_accents(): void
    {
        $this->assertSame('maria|santos', NameKey::of('  MARIA ', 'Santos'));
        $this->assertSame('maria|santos', NameKey::of('Maria S.', 'Santos Jr.'));
        $this->assertSame('jose|nunez', NameKey::of('José', 'Núñez'));
        $this->assertNull(NameKey::of('Maria', ''));
        $this->assertNull(NameKey::of('None', 'None'), 'a placeholder is not a name');
        $this->assertNull(NameKey::of('N/A', 'Reyes'));
        $this->assertSame('hana|na', NameKey::of('Hana', 'Na'), 'a real surname that looks like an abbreviation stays');
        $this->assertNotSame(NameKey::of('Maria', 'Santos'), NameKey::of('Maria Clara', 'Santos'));

        $this->makeDuplicate('Jose', 'Nunez', 'a@x.test');
        $this->makeDuplicate('José', 'Núñez Jr.', 'b@x.test');
        $this->makeDuplicate('Maria', 'Santos', 'c@x.test');
        $this->makeDuplicate('Maria Clara', 'Santos', 'd@x.test');

        $json = $this->fetch();
        $this->assertSame(1, $json['meta']['total_groups']);
        $this->assertSame('jose nunez', $json['groups'][0]['label']);
    }

    public function test_single_removed_and_non_agent_accounts_are_left_out(): void
    {
        $this->makeDuplicate('Solo', 'Person', 's@x.test');
        [$gone] = $this->makeDuplicate('Rey', 'Cruz', 'r1@x.test');
        $this->makeDuplicate('Rey', 'Cruz', 'r2@x.test');
        DB::table('agents')->where('id', $gone)->update(['deleted_at' => now()]);
        $this->makeAgent(['first_name' => 'Rey', 'last_name' => 'Cruz'], ['email' => 'r3@x.test'], self::SECRETARY);

        $this->assertSame(0, $this->fetch()['meta']['total_groups']);
    }

    public function test_the_account_lr_vouches_for_is_the_suggested_keeper_even_with_fewer_listings(): void
    {
        [$old, $lr] = $this->novies();
        foreach (range(1, 3) as $i) {
            $this->makeListing($old);
        }

        $g = $this->fetch()['groups'][0];

        $this->assertSame($lr, $g['suggested_keeper_id']);
        $this->assertFalse($g['keeper_weak']);
        $byId = collect($g['accounts'])->keyBy('agent_id');
        $this->assertTrue($byId[$lr]['qualifies']);
        $this->assertFalse($byId[$old]['qualifies']);
        $this->assertSame(3, $byId[$old]['listings']);
        $this->assertTrue($byId[$old]['legacy'], 'made before the cutoff and LR does not know the address');
        $this->assertFalse($byId[$lr]['legacy']);
    }

    public function test_a_team_leader_passes_without_fire_but_an_agent_with_two_certificates_does_not(): void
    {
        [$leader] = $this->makeDuplicate('Leo', 'Tan', 'l1@x.test', ['lr_employment_lookup' => 'found', 'lr_role_id' => 6, 'lr_fire_certificates' => 0]);
        [$agent] = $this->makeDuplicate('Leo', 'Tan', 'l2@x.test', ['lr_employment_lookup' => 'found', 'lr_role_id' => 4, 'lr_fire_certificates' => 2]);

        $g = $this->fetch()['groups'][0];
        $byId = collect($g['accounts'])->keyBy('agent_id');

        $this->assertTrue($byId[$leader]['qualifies']);
        $this->assertFalse($byId[$agent]['qualifies']);
        $this->assertSame($leader, $g['suggested_keeper_id']);
        $this->assertTrue(LrApiService::qualifies(1, null));
        $this->assertFalse(LrApiService::qualifies(4, 2));
        $this->assertFalse(LrApiService::qualifies(2, 9), 'a role LR sign-in does not allow');
    }

    public function test_when_nobody_passes_the_suggestion_is_weak_and_goes_to_listings(): void
    {
        [$a] = $this->makeDuplicate('Ana', 'Lim', 'a1@x.test', ['lr_employment_lookup' => 'not_found']);
        [$b] = $this->makeDuplicate('Ana', 'Lim', 'a2@x.test', ['lr_employment_lookup' => 'not_found']);
        $this->makeListing($b);

        $g = $this->fetch()['groups'][0];

        $this->assertSame($b, $g['suggested_keeper_id']);
        $this->assertTrue($g['keeper_weak']);
    }

    public function test_an_account_made_after_the_cutoff_is_never_legacy_and_an_unasked_one_is_unknown(): void
    {
        $this->makeDuplicate('Mia', 'Go', 'm1@x.test', ['lr_employment_lookup' => 'not_found'], [], ['created_at' => $this->utc('2026-06-01 09:00')]);
        $this->makeDuplicate('Mia', 'Go', 'm2@x.test');

        $accounts = collect($this->fetch()['groups'][0]['accounts'])->keyBy('login_email');

        $this->assertFalse($accounts['m1@x.test']['qualifies']);
        $this->assertFalse($accounts['m1@x.test']['legacy']);
        $this->assertNull($accounts['m2@x.test']['qualifies']);
        $this->assertFalse($accounts['m2@x.test']['legacy']);
    }

    public function test_filters_keep_a_group_when_some_account_matches_and_pages_never_split_a_group(): void
    {
        $this->novies();
        $this->makeDuplicate('Zed', 'Ang', 'z1@x.test', ['lr_email' => 'zed@lr.test', 'lr_employment_lookup' => 'found', 'lr_role_id' => 4, 'lr_fire_certificates' => 1]);
        $this->makeDuplicate('Zed', 'Ang', 'z2@x.test', ['lr_email' => 'zed2@lr.test']);

        $this->assertSame(2, $this->fetch()['meta']['total_groups']);
        $this->assertSame(1, $this->fetch('?no_lr_link=1')['meta']['total_groups']);   // only the Novie pair has an account with no LR email
        $this->assertSame(1, $this->fetch('?under_fire=1')['meta']['total_groups']);
        $this->assertSame('zed ang', $this->fetch('?under_fire=1')['groups'][0]['label']);
        // Both groups hold an old account LR does not vouch for (Novie: unknown to LR; Zed: role 4 with 1 FIRE certificate).
        $this->assertSame(2, $this->fetch('?legacy=1')['meta']['total_groups']);
        $this->assertSame(0, $this->fetch('?has_listings=1')['meta']['total_groups']);
        $this->assertSame(0, $this->fetch('?status[]=terminated')['meta']['total_groups']);
        $this->assertSame(2, $this->fetch('?status[]=active')['meta']['total_groups']);
        $this->assertSame(1, $this->fetch('?q=villaflor')['meta']['total_groups']);

        $first = $this->fetch('?per_page=5&page=1');
        $this->assertSame(1, $first['meta']['last_page']);
        $this->assertCount(2, $first['groups']);
        $this->assertCount(2, $first['groups'][0]['accounts'], 'a group is never cut by a page');
    }

    public function test_dismiss_hides_the_group_logs_each_account_and_restore_brings_it_back(): void
    {
        [$a, $b] = $this->novies();

        $batch = $this->postJson('/api/admin/duplicate-names/dismiss', ['agent_ids' => [$b, $a], 'note' => 'two different women'])
            ->assertOk()->json('batch');

        $this->assertSame(0, $this->fetch()['meta']['total_groups']);
        $dismissed = $this->fetch('?view=dismissed');
        $this->assertSame(1, $dismissed['meta']['total_groups']);
        $this->assertTrue($dismissed['groups'][0]['dismissed']);
        $this->assertSame([$batch], $dismissed['groups'][0]['dismissal_batches']);
        $this->assertSame(1, DB::table('agent_duplicate_dismissals')->count());
        $this->assertSame([$a, $b], [(int) DB::table('agent_duplicate_dismissals')->value('agent_id'), (int) DB::table('agent_duplicate_dismissals')->value('other_agent_id')], 'lower id first');
        $this->assertSame(2, $this->configAudits('duplicate_dismissed')->count());

        $this->postJson('/api/admin/duplicate-names/restore', ['batch' => $batch])->assertOk();
        $this->assertSame(1, $this->fetch()['meta']['total_groups']);
        $this->assertSame(0, DB::table('agent_duplicate_dismissals')->count());
        $this->assertSame(2, $this->configAudits('duplicate_restored')->count());
        $this->postJson('/api/admin/duplicate-names/restore', ['batch' => $batch])->assertNotFound();
    }

    public function test_a_new_account_with_the_same_name_brings_a_dismissed_group_back(): void
    {
        [$a, $b] = $this->novies();
        $this->postJson('/api/admin/duplicate-names/dismiss', ['agent_ids' => [$a, $b]])->assertOk();
        $this->assertSame(0, $this->fetch()['meta']['total_groups']);

        $this->makeDuplicate('Novie', 'Villaflor', 'third@gmail.com');

        $g = $this->fetch()['groups'][0];
        $this->assertCount(3, $g['accounts']);
        $this->assertTrue($g['partially_dismissed']);
        $this->assertFalse($g['dismissed']);
    }

    public function test_dismiss_refuses_accounts_that_do_not_share_a_name(): void
    {
        [$a] = $this->novies();
        [$other] = $this->makeDuplicate('Someone', 'Else', 'se@x.test');

        $this->postJson('/api/admin/duplicate-names/dismiss', ['agent_ids' => [$a, $other]])->assertStatus(422);
        $this->postJson('/api/admin/duplicate-names/dismiss', ['agent_ids' => [$a]])->assertStatus(422);
        $this->assertSame(0, DB::table('agent_duplicate_dismissals')->count());
    }

    public function test_the_export_has_a_header_follows_the_filters_and_neutralises_formulas(): void
    {
        $this->makeDuplicate('=HYPERLINK("http://x.test")', 'Evil', 'e1@x.test');
        $this->makeDuplicate('=HYPERLINK("http://x.test")', 'Evil', 'e2@x.test');
        $this->novies();

        $all = $this->get('/api/admin/duplicate-names/export')->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF".'Group,"Matched name"', $all);
        $this->assertStringContainsString("'=HYPERLINK", $all);
        $this->assertStringNotContainsString(',=HYPERLINK', $all);
        $this->assertStringNotContainsString("\n=HYPERLINK", $all);

        $filtered = $this->get('/api/admin/duplicate-names/export?q=villaflor')->assertOk()->streamedContent();
        $this->assertStringContainsString('nvnv06@gmail.com', $filtered);
        $this->assertStringNotContainsString('e1@x.test', $filtered);
    }

    public function test_the_page_reports_not_ready_and_refuses_writes_before_the_migrations(): void
    {
        DB::statement('DROP TABLE agent_duplicate_dismissals');
        $this->app->forgetInstance('lr_fire.schema_ready');
        $this->makeDuplicate('Ron', 'Dee', 'r1@x.test');
        $this->makeDuplicate('Ron', 'Dee', 'r2@x.test');

        $this->assertFalse($this->fetch()['ready']);
        $this->assertSame(1, $this->fetch()['meta']['total_groups'], 'reading still works');
        $this->postJson('/api/admin/duplicate-names/dismiss', ['agent_ids' => [1, 2]])->assertStatus(503)->assertJsonPath('ready', false);
    }

    public function test_a_live_check_records_role_and_fire_only_for_the_address_the_sync_would_ask(): void
    {
        [$old, $lr] = $this->novies();
        $this->lr([
            'nvnv06@gmail.com' => $this->lrHit('active', 50, null, ['roleId' => 4, 'fire_certificates' => 5, 'name' => 'Novie S. Villaflor']),
            'old@gmail.com' => $this->lrHit('active', 49, null, ['roleId' => 4, 'fire_certificates' => 1]),
        ]);

        $res = $this->postJson('/api/admin/duplicate-names/check-lr', ['agent_id' => $lr, 'email' => 'NVNV06@gmail.com'])->assertOk();
        $res->assertJsonPath('result', 'found')->assertJsonPath('fire_certificates', 5)->assertJsonPath('role_id', 4)
            ->assertJsonPath('qualifies', true)->assertJsonPath('lr_name', 'Novie S. Villaflor')->assertJsonPath('which', 'lr_email')->assertJsonPath('recorded', true);
        $this->assertSame(5, (int) DB::table('agents')->where('id', $lr)->value('lr_fire_certificates'));
        $this->assertSame('active', DB::table('agents')->where('id', $lr)->value('lr_employment_status'));

        // The old account's login email is a different address from its (missing) LR email: it is the sync's own key, so recorded.
        $this->postJson('/api/admin/duplicate-names/check-lr', ['agent_id' => $old, 'email' => 'old@gmail.com'])->assertOk()->assertJsonPath('recorded', true)->assertJsonPath('qualifies', false);
        $this->assertSame(1, (int) DB::table('agents')->where('id', $old)->value('lr_fire_certificates'));
    }

    public function test_a_login_email_that_another_account_holds_as_its_lr_email_is_shown_but_not_recorded(): void
    {
        [$old, $lr] = $this->novies();
        // The legacy account signs in with the address the LR account has linked.
        DB::table('users')->where('email', 'old@gmail.com')->update(['email' => 'nvnv06@gmail.com']);
        $this->lr(['nvnv06@gmail.com' => $this->lrHit('active', 50, null, ['roleId' => 4, 'fire_certificates' => 5])]);

        $this->postJson('/api/admin/duplicate-names/check-lr', ['agent_id' => $old, 'email' => 'nvnv06@gmail.com'])
            ->assertOk()->assertJsonPath('recorded', false)->assertJsonPath('held_by_agent_id', $lr);

        $this->assertNull(DB::table('agents')->where('id', $old)->value('lr_fire_certificates'));
    }

    public function test_a_live_check_refuses_an_address_the_account_does_not_hold(): void
    {
        [$a] = $this->novies();
        Http::preventStrayRequests();

        $this->postJson('/api/admin/duplicate-names/check-lr', ['agent_id' => $a, 'email' => 'stranger@x.test'])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_an_lr_error_records_nothing_and_a_low_budget_stops_the_next_call(): void
    {
        [$a] = $this->novies();
        DB::table('agents')->where('id', $a)->update(['lr_fire_certificates' => 7, 'lr_role_id' => 4]);
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response('', 429, ['X-RateLimit-Remaining' => '0']));

        $this->postJson('/api/admin/duplicate-names/check-lr', ['agent_id' => $a, 'email' => 'old@gmail.com'])->assertStatus(503);
        $this->assertSame(7, (int) DB::table('agents')->where('id', $a)->value('lr_fire_certificates'), 'what we knew stays');

        $this->postJson('/api/admin/duplicate-names/check-lr', ['agent_id' => $a, 'email' => 'old@gmail.com'])->assertStatus(429)->assertJsonPath('retry_after', 60);
    }

    public function test_the_lookup_reads_role_and_fire_as_plain_numbers_and_a_miss_reads_nothing(): void
    {
        $this->lr([
            'a@x.test' => $this->lrHit('active', 50, null, ['roleId' => '4', 'fire_certificates' => '3']),
            'b@x.test' => $this->lrHit('active', 50, null, ['fire_certificates' => -2]),
            'c@x.test' => $this->lrHit('active', 50, null, ['roleId' => 'admin', 'fire_certificates' => 'many']),
        ]);
        $lr = app(LrApiService::class);

        $a = $lr->lookupAgentStatus('a@x.test');
        $this->assertSame([4, 3], [$a['role_id'], $a['fire_certificates']]);
        $b = $lr->lookupAgentStatus('b@x.test');
        $this->assertSame([null, null], [$b['role_id'], $b['fire_certificates']]);
        $c = $lr->lookupAgentStatus('c@x.test');
        $this->assertSame([null, null], [$c['role_id'], $c['fire_certificates']]);
        $miss = $lr->lookupAgentStatus('nobody@x.test');
        $this->assertSame([null, null], [$miss['role_id'], $miss['fire_certificates']]);
    }

    public function test_the_hourly_sync_records_role_and_fire_and_a_found_agent_without_them_is_asked_again(): void
    {
        [$done] = $this->makeDuplicate('Ann', 'Uy', 'u1@x.test', ['lr_employment_lookup' => 'found', 'lr_employment_checked_at' => now(), 'lr_role_id' => 4, 'lr_fire_certificates' => 3]);
        [$old] = $this->makeDuplicate('Ann', 'Uy', 'u2@x.test', ['lr_employment_lookup' => 'found', 'lr_employment_checked_at' => now()]);
        $this->lr(['u2@x.test' => $this->lrHit('active', 50, null, ['roleId' => 4, 'fire_certificates' => 6])]);

        $this->artisan('agents:sync-lr-status')->assertSuccessful();

        $this->assertSame(['u2@x.test'], $this->asked(), 'only the agent whose role was never recorded');
        $this->assertSame([4, 6], [(int) DB::table('agents')->where('id', $old)->value('lr_role_id'), (int) DB::table('agents')->where('id', $old)->value('lr_fire_certificates')]);
        $this->assertSame(3, (int) DB::table('agents')->where('id', $done)->value('lr_fire_certificates'));
    }

    public function test_a_miss_or_an_outage_keeps_the_role_and_fire_we_knew(): void
    {
        [$a] = $this->makeDuplicate('Bea', 'Co', 'b1@x.test', ['lr_employment_lookup' => 'found', 'lr_role_id' => 4, 'lr_fire_certificates' => 4]);
        $recorder = app(\App\Services\LeuterioreRealty\LrEmploymentRecorder::class);

        $recorder->record($a, ['result' => 'not_found', 'status' => null]);
        $recorder->record($a, ['result' => 'error', 'status' => null]);

        $this->assertSame([4, 4], [(int) DB::table('agents')->where('id', $a)->value('lr_role_id'), (int) DB::table('agents')->where('id', $a)->value('lr_fire_certificates')]);
    }

    public function test_the_recorder_works_without_the_new_columns(): void
    {
        [$a] = $this->makeDuplicate('Cy', 'Do', 'c1@x.test', ['lr_employment_lookup' => 'found']);
        DB::statement('ALTER TABLE agents DROP COLUMN lr_fire_certificates');
        DB::statement('ALTER TABLE agents DROP COLUMN lr_role_id');

        app(\App\Services\LeuterioreRealty\LrEmploymentRecorder::class)->record($a, ['result' => 'found', 'status' => 'active', 'fire_certificates' => 3, 'role_id' => 4]);

        $this->assertSame('active', DB::table('agents')->where('id', $a)->value('lr_employment_status'));
    }

    public function test_changing_the_lr_email_forgets_the_recorded_role_and_fire(): void
    {
        [$a] = $this->makeDuplicate('Di', 'Ex', 'd1@x.test', ['lr_email' => 'old@lr.test', 'lr_employment_lookup' => 'found', 'lr_role_id' => 4, 'lr_fire_certificates' => 4]);
        $this->lr(['new@lr.test' => $this->lrHit('active', 50, null, ['roleId' => 4, 'fire_certificates' => 9])]);

        $this->patchJson("/api/admin/agents/{$a}/config/lr-email", ['lr_email' => 'new@lr.test', 'confirm' => true])->assertOk();

        $row = DB::table('agents')->where('id', $a)->first();
        $this->assertSame('new@lr.test', $row->lr_email);
        $this->assertNull($row->lr_role_id);
        $this->assertNull($row->lr_fire_certificates);
    }

    public function test_the_table_sorts_by_each_column_in_the_direction_asked_with_the_name_breaking_ties(): void
    {
        // Ana: 2 accounts, 0 listings. Bo: 3 accounts, 4 listings, one passes. Cy: 2 accounts, 1 listing, signed in most recently.
        $this->makeDuplicate('Ana', 'Zed', 'a1@x.test');
        $this->makeDuplicate('Ana', 'Zed', 'a2@x.test');
        [$b1] = $this->makeDuplicate('Bo', 'Yu', 'b1@x.test', ['lr_employment_lookup' => 'found', 'lr_role_id' => 4, 'lr_fire_certificates' => 3]);
        $this->makeDuplicate('Bo', 'Yu', 'b2@x.test', ['lr_employment_lookup' => 'not_found']);
        $this->makeDuplicate('Bo', 'Yu', 'b3@x.test');
        foreach (range(1, 4) as $i) {
            $this->makeListing($b1);
        }
        [$c1] = $this->makeDuplicate('Cy', 'Xu', 'c1@x.test', [], [], ['last_online_at' => $this->utc('2026-12-15 09:00')]);
        $this->makeDuplicate('Cy', 'Xu', 'c2@x.test');
        $this->makeListing($c1);

        $labels = fn (string $q) => array_column($this->fetch($q)['groups'], 'label');

        $this->assertSame(['ana zed', 'bo yu', 'cy xu'], $labels('?sort=name&dir=asc'));
        $this->assertSame(['cy xu', 'bo yu', 'ana zed'], $labels('?sort=name&dir=desc'));
        $this->assertSame(['bo yu', 'ana zed', 'cy xu'], $labels('?sort=accounts&dir=desc'), 'most accounts first, equal ones by name');
        $this->assertSame(['ana zed', 'cy xu', 'bo yu'], $labels('?sort=accounts&dir=asc'));
        $this->assertSame(['bo yu', 'cy xu', 'ana zed'], $labels('?sort=listings&dir=desc'));
        $this->assertSame('bo yu', $labels('?sort=in_lr&dir=desc')[0]);
        $this->assertSame('cy xu', $labels('?sort=last_online&dir=desc')[0]);
        $this->assertSame(['bo yu'], array_slice($labels('?sort=legacy&dir=desc'), 0, 1), 'the one account LR does not know, made before the cutoff');

        $stats = collect($this->fetch()['groups'])->keyBy('label')['bo yu']['stats'];
        $this->assertSame([3, 1, 1, 1, 1, 4], [$stats['accounts'], $stats['passing'], $stats['not_in_lr'], $stats['unchecked'], $stats['legacy'], $stats['listings']]);

        $this->getJson('/api/admin/duplicate-names?sort=password')->assertStatus(422);
        $this->assertStringContainsString('bo yu', $this->get('/api/admin/duplicate-names/export?sort=listings&dir=desc')->assertOk()->streamedContent());
    }
}
