<?php

namespace Tests\Feature;

use App\Http\Controllers\MapSettingsController;
use App\Models\Setting;
use App\Models\User;
use App\Services\Maps\MapUsageRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesMapTables;
use Tests\TestCase;

/** System Settings > Listing Map Provider: overview and cost, bills, prices, budget, history, key check, switch audit, shared billing check. */
class MapAdminTest extends TestCase
{
    use CreatesMapTables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMapTables();
    }

    private function admin(): User
    {
        return tap($this->person(1, 'admin@example.com'), fn ($u) => Sanctum::actingAs($u));
    }

    private function overview(string $query = ''): TestResponse
    {
        return $this->getJson('/api/admin/maps/overview'.$query);
    }

    public function test_only_admins_can_open_any_of_it(): void
    {
        Sanctum::actingAs($this->person(2));

        foreach (['/api/admin/maps/overview', '/api/admin/maps/history', '/api/admin/maps/bills', '/api/admin/maps/usage.csv'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->putJson('/api/admin/maps/budget', [])->assertForbidden();
        $this->postJson('/api/admin/maps/bills', [])->assertForbidden();
    }

    public function test_the_overview_prices_our_calls_after_the_monthly_free_amount_and_shares_it_by_feature_and_audience(): void
    {
        $this->admin();
        MapUsageRecorder::hit('maps_js', 'listing_page_map', 'visitor', 'browser', calls: 9000);
        MapUsageRecorder::hit('maps_js', 'home_map', 'visitor', 'browser', calls: 3000);
        MapUsageRecorder::hit('geocoding', 'listing_save', 'agent', 'server', calls: 4000);   // under its free 10,000
        MapUsageRecorder::hit('osm_geocoding', 'pin_lookup', 'agent', 'server', calls: 700);   // free service

        $body = $this->overview()->assertOk()->json();

        // 12,000 map loads: 2,000 over the free 10,000 at $7 per 1,000 = $14. Geocoding stays free.
        $maps = collect($body['by_service'])->firstWhere('service', 'maps_js');
        $this->assertEquals([12000, 10000, 2000, 14.0], [$maps['calls'], $maps['free'], $maps['billable'], $maps['cost']]);
        $this->assertSame(0.0, (float) collect($body['by_service'])->firstWhere('service', 'geocoding')['cost']);
        $this->assertSame(14.0, (float) $body['totals']['cost']);
        $this->assertSame(16700, $body['totals']['calls']);

        // The $14 is shared by calls: 9,000 / 12,000 of it on the listing page map.
        $this->assertSame(10.5, (float) collect($body['by_feature'])->firstWhere('key', 'listing_page_map')['cost']);
        $this->assertSame(14.0, (float) collect($body['by_audience'])->firstWhere('key', 'visitor')['cost']);
        $this->assertSame(['browser' => 12000, 'server' => 4700], ['browser' => $body['totals']['browser'], 'server' => $body['totals']['server']]);
        $this->assertSame(14.0, (float) $body['month']['cost']);
        $this->assertStringContainsString('not Google', $body['estimate_note']);
    }

    public function test_the_free_amount_is_per_calendar_month_and_the_range_can_be_chosen(): void
    {
        $this->admin();
        foreach (['2026-10-05' => 10000, '2026-11-05' => 10000] as $day => $calls) {
            DB::table('map_usage_days')->insert(['day' => $day, 'service' => 'maps_js', 'feature' => 'home_map', 'audience' => 'visitor', 'side' => 'browser', 'outcome' => 'ok', 'calls' => $calls, 'created_at' => now(), 'updated_at' => now()]);
        }

        // Two months, each within its own free 10,000: no cost. Both counted.
        $both = $this->overview('?from=2026-10-01&to=2026-11-30')->assertOk()->json();
        $this->assertSame(20000, $both['totals']['calls']);
        $this->assertSame(0.0, (float) $both['totals']['cost']);

        $this->overview('?from=2026-11-01&to=2026-11-30')->assertOk()->assertJsonPath('totals.calls', 10000);
        $this->overview('?from=bad')->assertUnprocessable();
    }

    public function test_editing_prices_reprices_history_and_is_logged(): void
    {
        $admin = $this->admin();
        MapUsageRecorder::hit('maps_js', 'home_map', 'visitor', 'browser', calls: 11000);

        $this->putJson('/api/admin/maps/prices', ['services' => ['maps_js' => ['price_per_1000' => 10, 'free_per_month' => 1000], 'osm_geocoding' => ['price_per_1000' => 99, 'free_per_month' => 0]]])
            ->assertOk()->assertJsonPath('prices_reviewed_on', now('Asia/Manila')->toDateString());

        // 10,000 over the new free 1,000, at $10 per 1,000.
        $this->assertSame(100.0, (float) $this->overview()->json('totals.cost'));
        // A free service cannot be given a price.
        $this->assertSame(0.0, (float) $this->getJson('/api/admin/maps/overview')->json('settings.prices.osm_geocoding.price_per_1000'));

        $row = $this->mapAudits('prices_edited')->first();
        $this->assertSame($admin->id, (int) $row->user_id);
        $this->assertSame('admin', $row->user_role ?? 'admin');
        $this->assertSame('system', $row->category);

        $this->putJson('/api/admin/maps/prices', ['services' => ['maps_js' => ['price_per_1000' => -1, 'free_per_month' => 0]]])->assertUnprocessable();
    }

    public function test_the_budget_is_validated_saved_and_logged(): void
    {
        $this->admin();
        $body = ['monthly_usd' => 200, 'levels' => [50, 80, 100], 'spike_factor' => 3, 'switch_at_limit' => true];

        $this->putJson('/api/admin/maps/budget', $body)->assertOk()->assertJsonPath('budget.monthly_usd', 200)->assertJsonPath('budget.switch_at_limit', true);
        $this->assertCount(1, $this->mapAudits('budget_edited'));

        // Same values again: nothing new to log.
        $this->putJson('/api/admin/maps/budget', $body)->assertOk();
        $this->assertCount(1, $this->mapAudits('budget_edited'));

        $this->putJson('/api/admin/maps/budget', ['monthly_usd' => -5] + $body)->assertUnprocessable();
        $this->putJson('/api/admin/maps/budget', ['spike_factor' => 1] + $body)->assertUnprocessable();
    }

    public function test_bills_are_added_edited_deleted_logged_and_set_against_our_estimate(): void
    {
        $this->admin();
        MapUsageRecorder::hit('maps_js', 'home_map', 'visitor', 'browser', calls: 12000);   // $14 estimated this month
        $month = now('Asia/Manila')->format('Y-m');

        $id = $this->postJson('/api/admin/maps/bills', ['paid_on' => now('Asia/Manila')->toDateString(), 'amount_usd' => 8717.56, 'period_month' => $month, 'reference' => 'CLOUD NT8H69', 'note' => 'Mastercard 0106'])
            ->assertCreated()->json('id');
        $bill = $this->getJson('/api/admin/maps/bills')->assertOk()->json('data.0');
        $this->assertSame(8717.56, (float) $bill['amount_usd']);
        $this->assertSame(14.0, (float) $bill['our_estimate_usd']);
        $this->assertSame(8703.56, (float) $bill['unexplained_usd']);
        $this->assertCount(1, $this->mapAudits('bill_added'));

        // The same Google reference twice, a future payment and a zero amount are refused.
        $this->postJson('/api/admin/maps/bills', ['paid_on' => now('Asia/Manila')->toDateString(), 'amount_usd' => 5, 'reference' => 'CLOUD NT8H69'])->assertUnprocessable();
        $this->postJson('/api/admin/maps/bills', ['paid_on' => now('Asia/Manila')->addDays(3)->toDateString(), 'amount_usd' => 5])->assertUnprocessable();
        $this->postJson('/api/admin/maps/bills', ['paid_on' => now('Asia/Manila')->toDateString(), 'amount_usd' => 0])->assertUnprocessable();

        $this->patchJson("/api/admin/maps/bills/{$id}", ['paid_on' => now('Asia/Manila')->toDateString(), 'amount_usd' => 8700, 'period_month' => $month, 'reference' => 'CLOUD NT8H69'])->assertOk();
        $edit = $this->mapAudits('bill_edited')->first();
        $this->assertSame(8700.0, (float) json_decode($edit->new_values, true)['amount_usd']);
        $this->assertSame(8717.56, (float) json_decode($edit->old_values, true)['amount_usd']);

        $this->deleteJson("/api/admin/maps/bills/{$id}")->assertOk()->assertJsonPath('data', []);
        $this->assertCount(1, $this->mapAudits('bill_deleted'));
        $this->deleteJson("/api/admin/maps/bills/{$id}")->assertNotFound();
    }

    public function test_the_risks_say_what_is_not_checked_what_is_open_and_what_is_fine(): void
    {
        $this->admin();
        $risk = fn (string $key) => collect($this->overview()->json('risks'))->firstWhere('key', $key);

        $this->assertSame('unchecked', $risk('key_services')['status']);
        $this->assertSame('unchecked', $risk('budget')['status']);
        $this->assertSame('unchecked', $risk('google_data')['status']);

        // The key check: one service accepted = needs attention, and it is logged.
        $this->putJson('/api/admin/maps/key-check', ['results' => [['key' => 'browser', 'service' => 'Places (New)', 'accepted' => true], ['key' => 'server', 'service' => 'Routes', 'accepted' => false]]])->assertOk();
        $this->assertSame('attention', $risk('key_services')['status']);
        $this->assertStringContainsString('Browser key accepts Places (New)', $risk('key_services')['detail']);
        $this->putJson('/api/admin/maps/key-check', ['results' => [['key' => 'browser', 'service' => 'Places (New)', 'accepted' => false]]])->assertOk();
        $this->assertSame('ok', $risk('key_services')['status']);
        $this->assertCount(2, $this->mapAudits('key_check_run'));

        // Too many billing checks in one day: the servers are not sharing the answer.
        MapUsageRecorder::hit('places_nearby', 'billing_check', 'system', 'server', calls: 5);
        $this->assertSame('ok', $risk('billing_checks')['status']);
        MapUsageRecorder::hit('places_nearby', 'billing_check', 'system', 'server', calls: 40);
        $this->assertSame('attention', $risk('billing_checks')['status']);

        // The latest bill against our estimate: most of it is unexplained.
        $month = now('Asia/Manila')->format('Y-m');
        $this->postJson('/api/admin/maps/bills', ['paid_on' => now('Asia/Manila')->toDateString(), 'amount_usd' => 8717.56, 'period_month' => $month])->assertCreated();
        $this->assertSame('attention', $risk('bill_gap')['status']);
        $this->assertStringContainsString('8,717.56', $risk('bill_gap')['detail']);
    }

    public function test_the_usage_csv_and_the_history_list_what_was_recorded(): void
    {
        $this->admin();
        MapUsageRecorder::hit('maps_js', 'home_map', 'visitor', 'browser', calls: 3);
        $this->putJson('/api/admin/map-settings', ['nearby_provider' => 'osm'])->assertOk();

        $csv = $this->get('/api/admin/maps/usage.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('day,service,feature,audience,side,outcome,calls', $csv);
        $this->assertStringContainsString('maps_js,home_map,visitor,browser,ok,3', $csv);

        $this->getJson('/api/admin/maps/history')->assertOk()->assertJsonPath('data.0.event', 'provider_switched')->assertJsonPath('data.0.by', 'Person 1');
    }

    public function test_every_switch_is_a_system_logs_row_with_who_made_it(): void
    {
        $admin = $this->admin();

        // By hand.
        $this->putJson('/api/admin/map-settings', ['nearby_provider' => 'osm'])->assertOk();
        $this->putJson('/api/admin/map-settings', ['nearby_provider' => 'osm'])->assertOk();           // unchanged: no new row
        $this->putJson('/api/admin/map-settings', ['auto_switch' => false])->assertOk();
        $this->putJson('/api/admin/map-settings', ['nearby_provider' => 'google'])->assertOk();

        // By the website: no person, written as the system.
        $this->web()->postJson('/api/maps/fallback')->assertOk()->assertJsonPath('nearby_provider', 'google');   // automatic switching is off
        $this->putJson('/api/admin/map-settings', ['auto_switch' => true])->assertOk();
        $this->web()->postJson('/api/maps/fallback')->assertOk()->assertJsonPath('nearby_provider', 'osm');
        $this->web()->postJson('/api/maps/restore')->assertOk()->assertJsonPath('nearby_provider', 'google');

        $switches = $this->mapAudits('provider_switched');
        $this->assertCount(4, $switches);
        $this->assertSame([$admin->id, $admin->id, null, null], $switches->pluck('user_id')->map(fn ($v) => $v === null ? null : (int) $v)->all());
        $this->assertSame('System (billing check)', $switches[2]->user_name);
        $this->assertStringContainsString('billing is off', $switches[2]->description);
        $this->assertStringContainsString('billing is on again', $switches[3]->description);
        $this->assertCount(2, $this->mapAudits('auto_switch_changed'));
        $this->assertSame('system', $switches[0]->category);
    }

    public function test_one_website_server_at_a_time_may_check_google_and_the_answer_is_shared(): void
    {
        $claim = fn (int $minAge = 3600) => $this->web()->postJson('/api/maps/status/claim', ['min_age' => $minAge]);

        $this->postJson('/api/maps/status/claim')->assertUnauthorized();
        $this->postJson('/api/maps/status', ['status' => 'ok'])->assertUnauthorized();

        // Nothing known yet: the first server is told to check, the second is not.
        $claim()->assertOk()->assertJsonPath('granted', true)->assertJsonPath('status', null);
        $claim()->assertOk()->assertJsonPath('granted', false);

        // Its answer is saved for everyone (and frees the claim).
        $this->web()->postJson('/api/maps/status', ['status' => 'ok'])->assertOk()->assertJsonPath('status.status', 'ok');
        $this->guest()->getJson('/api/maps/config')->assertOk()->assertJsonPath('google_status.status', 'ok');

        // A fresh answer is reused: nobody is sent to Google, however many ask, and a refresh button pressed again is refused.
        $claim(3600)->assertJsonPath('granted', false)->assertJsonPath('status.status', 'ok');
        $claim(30)->assertJsonPath('granted', false);

        // Once it is older than the asked age, one server is told to check again.
        $this->travel(2)->hours();
        $claim(3600)->assertJsonPath('granted', true);
        $claim(3600)->assertJsonPath('granted', false);

        // A change from ok to billing off is logged; an error answer is not a change of billing.
        $this->web()->postJson('/api/maps/status', ['status' => 'billing', 'message' => 'Billing is not enabled'])->assertOk();
        $this->assertCount(1, $this->mapAudits('billing_status_changed'));
        $this->web()->postJson('/api/maps/status', ['status' => 'error'])->assertOk();
        $this->assertCount(1, $this->mapAudits('billing_status_changed'));
        $this->web()->postJson('/api/maps/status', ['status' => 'maybe'])->assertUnprocessable();
    }

    public function test_the_nearby_scan_can_ask_who_is_signed_in(): void
    {
        $this->getJson('/api/maps/scan-access')->assertUnauthorized();

        Sanctum::actingAs($this->person(2));
        $this->getJson('/api/maps/scan-access')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('audience', 'agent');
    }

    public function test_a_budget_switch_is_not_undone_by_the_billing_check_and_a_manual_choice_clears_it(): void
    {
        $this->admin();
        Setting::set('maps.nearby_provider', 'google');

        MapSettingsController::switchForBudget('Reached the budget.');
        $this->getJson('/api/admin/map-settings')->assertJsonPath('nearby_provider', 'osm')->assertJsonPath('auto_fallback_at', null);
        $this->assertNotNull($this->getJson('/api/admin/map-settings')->json('auto_budget_at'));

        // Not an automatic billing fallback, so the website cannot switch it back.
        $this->web()->postJson('/api/maps/restore')->assertJsonPath('nearby_provider', 'osm');
        $this->assertStringContainsString('Reached the budget', $this->mapAudits('provider_switched')->first()->description);

        $this->putJson('/api/admin/map-settings', ['nearby_provider' => 'google'])->assertOk()->assertJsonPath('auto_budget_at', null);
    }
}
