<?php

namespace Tests\Feature;

use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Reports\Digest\InquirySummaryRecipients;
use App\Services\Reports\Digest\InquirySummarySettings;
use App\Services\Reports\InquiryDigestService;
use App\Support\SecretaryRegions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesExecutiveReportTables;
use Tests\TestCase;

/**
 * A secretary oversees the office region Leuterio Realty gives them (agents.region) PLUS the ones an admin adds in System
 * Users (secretary_regions). Fixture (seedExecutiveScenario()): a1, a2 are Cebu, a3 Davao, a4 no region, a6 Bohol.
 */
class SecretaryRegionsTest extends TestCase
{
    use CreatesExecutiveReportTables;

    /** @var array<string, int> */
    private array $id = [];

    private int $secretary;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.guest_api_secret' => 'guest-secret']);
        $this->createExecutiveReportTables();
        (require database_path('migrations/2026_12_12_000001_create_secretary_regions_table.php'))->up();

        DB::connection()->getPdo()->sqliteCreateFunction(
            'DATE_FORMAT',
            fn ($date, $format) => $date === null ? null : date(strtr((string) $format, ['%Y' => 'Y', '%m' => 'm']), (int) strtotime((string) $date)),
            2,
        );

        $this->id = $this->seedExecutiveScenario();
        $this->id['admin'] = $this->makeUser(self::ADMIN, ['name' => 'The Boss', 'email' => 'boss@example.com']);
        [, $this->secretary] = $this->makeAgent(['region' => 'cebu'], ['name' => 'Bea', 'email' => 'bea@example.com'], self::SECRETARY);
    }

    private function as(int $userId): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::query()->findOrFail($userId));
    }

    private function statistics(string $agent): TestResponse
    {
        return $this->getJson('/api/agents/'.$this->id[$agent].'/statistics');
    }

    private function assign(int $secretaryId, array|string $regions): TestResponse
    {
        return $this->putJson("/api/admin/secretaries/{$secretaryId}/regions", ['regions' => $regions]);
    }

    private function secretaryModel(): User
    {
        return User::query()->with(['role', 'agent'])->findOrFail($this->secretary);
    }

    // ── The set of regions ──────────────────────────────────────────────────

    public function test_a_secretary_covers_the_leuterio_region_and_the_ones_an_admin_added_in_the_maps_order(): void
    {
        $this->assertSame(['cebu'], $this->secretaryModel()->secretaryRegions());

        DB::table('secretary_regions')->insert([
            ['user_id' => $this->secretary, 'region' => 'palawan', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->secretary, 'region' => 'bohol', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->secretary, 'region' => 'cebu', 'created_at' => now(), 'updated_at' => now()], // already theirs
            ['user_id' => $this->secretary, 'region' => 'atlantis', 'created_at' => now(), 'updated_at' => now()], // not a region
        ]);

        $user = $this->secretaryModel();
        $this->assertSame(['cebu', 'bohol', 'palawan'], $user->secretaryRegions());
        $this->assertTrue($user->coversRegion('palawan'));
        $this->assertFalse($user->coversRegion('davao'));
        $this->assertFalse($user->coversRegion(null));
        $this->assertSame('Cebu, Bohol and Palawan', SecretaryRegions::labels($user->secretaryRegions()));

        // Anyone who is not a secretary covers nothing, whatever is stored for them.
        DB::table('secretary_regions')->insert(['user_id' => $this->id['u1'], 'region' => 'davao', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], User::query()->with(['role', 'agent'])->findOrFail($this->id['u1'])->secretaryRegions());
    }

    public function test_a_secretary_with_no_leuterio_region_can_still_be_given_one_by_an_admin(): void
    {
        [, $user] = $this->makeAgent(['region' => null], ['email' => 'new.sec@example.com'], self::SECRETARY);
        $this->assertSame([], User::query()->with(['role', 'agent'])->findOrFail($user)->secretaryRegions());

        $this->as($this->id['admin']);
        $this->assign($user, ['davao'])->assertOk();

        $this->assertSame(['davao'], User::query()->with(['role', 'agent'])->findOrFail($user)->secretaryRegions());
    }

    // ── What a secretary may read ───────────────────────────────────────────

    public function test_the_regions_an_admin_adds_open_that_regions_agents_and_no_others(): void
    {
        $this->as($this->secretary);
        $this->statistics('a1')->assertOk();
        $this->statistics('a3')->assertForbidden();

        $this->as($this->id['admin']);
        $this->assign($this->secretary, ['davao'])->assertOk();

        $this->as($this->secretary);
        $this->statistics('a1')->assertOk();
        $this->statistics('a3')->assertOk();
        $this->statistics('a6')->assertForbidden(); // Bohol: not given
        $this->statistics('a4')->assertForbidden(); // no region at all

        // Taking it away closes it again.
        $this->as($this->id['admin']);
        $this->assign($this->secretary, [])->assertOk();

        $this->as($this->secretary);
        $this->statistics('a3')->assertForbidden();
        $this->statistics('a1')->assertOk();
    }

    // ── Admin endpoints ─────────────────────────────────────────────────────

    public function test_only_an_admin_assigns_regions_and_only_to_a_secretary_and_only_real_ones(): void
    {
        $this->as($this->secretary);
        $this->assign($this->secretary, ['bohol'])->assertForbidden();
        $this->getJson('/api/admin/secretaries')->assertForbidden();

        $this->as($this->id['u1']); // an agent
        $this->assign($this->secretary, ['bohol'])->assertForbidden();

        $this->as($this->id['admin']);
        $this->assign($this->secretary, ['atlantis'])->assertStatus(422);
        $this->assign($this->secretary, 'cebu')->assertStatus(422);
        $this->putJson("/api/admin/secretaries/{$this->secretary}/regions", [])->assertStatus(422);
        $this->assign($this->id['u1'], ['bohol'])->assertStatus(422); // not a secretary

        $this->assertSame(0, DB::table('secretary_regions')->count());
    }

    public function test_assigning_replaces_the_added_regions_ignores_their_own_and_remembers_who(): void
    {
        $this->as($this->id['admin']);

        $this->assign($this->secretary, ['palawan', 'bohol', 'cebu'])
            ->assertOk()
            ->assertJsonPath('regions.0', ['key' => 'cebu', 'label' => 'Cebu', 'source' => 'lr'])
            ->assertJsonPath('regions.1', ['key' => 'bohol', 'label' => 'Bohol', 'source' => 'admin'])
            ->assertJsonPath('regions.2', ['key' => 'palawan', 'label' => 'Palawan', 'source' => 'admin']);

        $this->assertEqualsCanonicalizing(['bohol', 'palawan'], DB::table('secretary_regions')->where('user_id', $this->secretary)->pluck('region')->all());
        $this->assertSame([$this->id['admin']], DB::table('secretary_regions')->pluck('assigned_by')->unique()->values()->all());

        // The second save replaces, it does not add.
        $this->assign($this->secretary, ['davao', 'palawan'])->assertOk();
        $this->assertEqualsCanonicalizing(['davao', 'palawan'], DB::table('secretary_regions')->where('user_id', $this->secretary)->pluck('region')->all());
    }

    public function test_the_admin_list_shows_each_secretary_and_who_covers_every_region(): void
    {
        $this->as($this->id['admin']);
        $this->assign($this->secretary, ['palawan'])->assertOk();

        $response = $this->getJson('/api/admin/secretaries')->assertOk();

        $this->assertCount(13, $response->json('regions'));
        $regions = collect($response->json('regions'))->keyBy('key');
        $this->assertSame(['Bea'], array_column($regions['cebu']['secretaries'], 'name'));
        $this->assertSame(['Bea'], array_column($regions['palawan']['secretaries'], 'name'));
        $this->assertSame([], $regions['iloilo']['secretaries']); // nobody: shows as a gap
        $this->assertSame(2, $regions['cebu']['active_agents']); // a1, a2
        $this->assertSame(1, $regions['davao']['active_agents']);

        $bea = collect($response->json('secretaries'))->firstWhere('user_id', $this->secretary);
        $this->assertSame(['cebu', 'palawan'], array_column($bea['regions'], 'key'));
    }

    public function test_a_secretary_who_has_left_covers_no_region(): void
    {
        DB::table('agents')->where('user_id', $this->secretary)->update(['status' => 'resigned']);

        $this->as($this->id['admin']);
        $coverage = collect($this->getJson('/api/admin/secretaries')->assertOk()->json('regions'))->keyBy('key');

        $this->assertSame([], $coverage['cebu']['secretaries']);
    }

    // ── Their own profile ───────────────────────────────────────────────────

    public function test_the_profile_lists_the_regions_for_a_secretary_and_none_for_anyone_else(): void
    {
        $this->as($this->id['admin']);
        $this->assign($this->secretary, ['palawan'])->assertOk();

        $this->assertSame(
            [['key' => 'cebu', 'label' => 'Cebu', 'source' => 'lr'], ['key' => 'palawan', 'label' => 'Palawan', 'source' => 'admin']],
            (new UserResource($this->secretaryModel()))->resolve()['regions'],
        );
        $this->assertSame([], (new UserResource(User::query()->with(['role', 'agent'])->findOrFail($this->id['u1'])))->resolve()['regions']);
    }

    // ── The morning emails ──────────────────────────────────────────────────

    public function test_the_daily_summary_of_every_covered_region_goes_to_the_secretary(): void
    {
        app(InquirySummarySettings::class)->save(['enabled' => true, 'send_time' => '07:00', 'extra_recipients' => []]);

        $this->as($this->id['admin']);
        $this->assign($this->secretary, ['palawan', 'bohol'])->assertOk();

        $recipients = app(InquirySummaryRecipients::class);

        foreach (['cebu', 'palawan', 'bohol'] as $region) {
            $this->assertSame(['bea@example.com'], $recipients->addressesFor($region), $region);
        }
        $this->assertSame([], $recipients->addressesFor('davao'));
    }

    public function test_the_hand_run_digest_reads_the_agents_of_every_covered_region(): void
    {
        [, $palawanUser] = $this->makeAgent(['region' => 'palawan'], ['email' => 'pal@example.com']);

        $this->as($this->id['admin']);
        $this->assign($this->secretary, ['palawan'])->assertOk();

        $person = collect(app(InquiryDigestService::class)->recipients())->firstWhere('email', 'bea@example.com');

        $this->assertSame('Agents under Cebu and Palawan', $person['scope']);
        $this->assertContains($palawanUser, $person['agent_user_ids']);
        $this->assertContains($this->id['u1'], $person['agent_user_ids']);
        $this->assertNotContains($this->id['u3'], $person['agent_user_ids']); // Davao
    }

    public function test_a_missing_table_is_the_same_as_nothing_assigned(): void
    {
        Schema::drop('secretary_regions');

        $this->assertSame(['cebu'], $this->secretaryModel()->secretaryRegions());
        $this->as($this->secretary);
        $this->statistics('a1')->assertOk();
    }
}
