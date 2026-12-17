<?php

namespace Tests\Feature;

use App\Http\Controllers\MapSettingsController;
use App\Mail\AdminAlertMailer;
use App\Models\Setting;
use App\Services\Maps\MapBudget;
use App\Services\Maps\MapUsageRecorder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesMapTables;
use Tests\TestCase;

/** maps:budget-check: each budget level is emailed once a month, an unusual day once a day, and the limit can switch the site to OpenStreetMap. */
class MapBudgetTest extends TestCase
{
    use CreatesMapTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-17 10:00:00', 'Asia/Manila'));
        $this->createMapTables();
        Mail::fake();
        config(['digests.send_mode' => 'whitelist', 'digests.test_recipients' => ['test@example.com']]);
    }

    private function budget(float $usd, bool $switch = false): void
    {
        MapBudget::save(['monthly_usd' => $usd, 'levels' => [50, 80, 100], 'spike_factor' => 3.0, 'switch_at_limit' => $switch]);
    }

    /**
     * About $dollars of estimated spend this month: map loads past the free 10,000, at $7 per 1,000. Put on the 2nd, outside
     * the 14 days before today, so it counts for the month without making today look unusual.
     */
    private function spend(float $dollars): void
    {
        $key = ['day' => '2026-12-02', 'service' => 'maps_js', 'feature' => 'home_map', 'audience' => 'visitor', 'side' => 'browser', 'outcome' => 'ok'];
        $calls = DB::table('map_usage_days')->where($key)->exists() ? (int) round($dollars / 7 * 1000) : 10000 + (int) round($dollars / 7 * 1000);

        DB::table('map_usage_days')->where($key)->exists()
            ? DB::table('map_usage_days')->where($key)->increment('calls', $calls)
            : DB::table('map_usage_days')->insert($key + ['calls' => $calls, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_nothing_happens_while_the_budget_is_zero(): void
    {
        $this->spend(500);

        $this->artisan('maps:budget-check')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame('google', MapSettingsController::nearbyProvider());
    }

    public function test_a_level_is_emailed_once_a_month_and_the_next_level_when_it_is_passed(): void
    {
        $this->budget(100);
        $this->spend(55);                                    // 55%

        $this->artisan('maps:budget-check')->assertSuccessful();
        $this->artisan('maps:budget-check')->assertSuccessful();                // already told: nothing more
        Mail::assertSent(AdminAlertMailer::class, 1);
        $this->assertStringContainsString('55', Mail::sent(AdminAlertMailer::class)->first()->title);
        $this->assertCount(1, $this->mapAudits('budget_alert_sent'));

        $this->spend(30);                                    // now 85%: the 80% level
        $this->artisan('maps:budget-check')->assertSuccessful();
        Mail::assertSent(AdminAlertMailer::class, 2);

        // A new month starts clean.
        $this->assertSame([], MapBudget::sent('2099-01')['levels']);
    }

    public function test_with_sending_off_nothing_is_mailed_and_the_level_is_not_used_up(): void
    {
        config(['digests.send_mode' => 'off']);
        $this->budget(100);
        $this->spend(60);

        $this->artisan('maps:budget-check')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame([], MapBudget::sent()['levels']);

        config(['digests.send_mode' => 'whitelist']);
        $this->artisan('maps:budget-check')->assertSuccessful();
        Mail::assertSent(AdminAlertMailer::class, 1);
    }

    public function test_at_the_limit_the_site_can_switch_itself_to_openstreetmap_once_and_log_it(): void
    {
        $this->budget(100, switch: true);
        $this->spend(110);

        $this->artisan('maps:budget-check')->assertSuccessful();

        $this->assertSame('osm', MapSettingsController::nearbyProvider());
        $this->assertNotNull(MapSettingsController::autoBudgetAt());
        $audit = $this->mapAudits('provider_switched')->first();
        $this->assertSame('System (budget)', $audit->user_name);
        $this->assertStringContainsString('reached', $audit->description);
        Mail::assertSent(AdminAlertMailer::class, fn (AdminAlertMailer $m) => str_contains($m->detail, 'switching to OpenStreetMap'));

        // Already switched: running again changes and logs nothing more.
        $this->artisan('maps:budget-check')->assertSuccessful();
        $this->assertCount(1, $this->mapAudits('provider_switched'));
    }

    public function test_without_the_switch_option_the_limit_only_emails(): void
    {
        $this->budget(100, switch: false);
        $this->spend(120);

        $this->artisan('maps:budget-check')->assertSuccessful();

        $this->assertSame('google', MapSettingsController::nearbyProvider());
        Mail::assertSent(AdminAlertMailer::class, 1);
    }

    public function test_dry_run_says_what_it_would_do_and_changes_nothing(): void
    {
        $this->budget(100, switch: true);
        $this->spend(120);

        $this->artisan('maps:budget-check --dry-run')->expectsOutputToContain('Would alert')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame('google', MapSettingsController::nearbyProvider());
    }

    public function test_an_unusual_day_is_emailed_once_that_day_and_only_with_enough_calls(): void
    {
        $this->budget(0);
        // The last 14 days: about 20 calls a day.
        foreach (range(1, 14) as $back) {
            DB::table('map_usage_days')->insert(['day' => now('Asia/Manila')->subDays($back)->toDateString(), 'service' => 'geocoding', 'feature' => 'listing_save', 'audience' => 'agent', 'side' => 'server', 'outcome' => 'ok', 'calls' => 20, 'created_at' => now(), 'updated_at' => now()]);
        }

        MapUsageRecorder::hit('geocoding', 'listing_save', calls: 300);          // many times the average, but under the minimum
        $this->artisan('maps:budget-check')->assertSuccessful();
        Mail::assertNothingSent();

        MapUsageRecorder::hit('geocoding', 'listing_save', calls: 400);          // 700 today
        $this->artisan('maps:budget-check')->assertSuccessful();
        $this->artisan('maps:budget-check')->assertSuccessful();
        Mail::assertSent(AdminAlertMailer::class, 1);
        $this->assertStringContainsString('unusual', Mail::sent(AdminAlertMailer::class)->first()->title);
    }

    public function test_free_openstreetmap_lookups_do_not_count_toward_an_unusual_day(): void
    {
        $this->budget(0);
        MapUsageRecorder::hit('osm_geocoding', 'listing_save', calls: 5000);

        $this->artisan('maps:budget-check')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertFalse(MapBudget::spike()['unusual']);
        $this->assertNull(Setting::get('maps.budget_alerts'));
    }
}
