<?php

namespace App\Services\Maps;

use App\Http\Controllers\MapSettingsController;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Where could Google money leak?": one line each with OK / needs attention / not checked, in plain words. It reports the
 * situation as it is now, from our own records; it changes nothing. The two checks that need a browser or the website
 * server (the open nearby scan, the key test) are filled in by the page / saved by the key check.
 */
final class MapRisks
{
    public const KEY_CHECK = 'maps.key_check';

    /** More billing checks than this in a day means servers are not sharing the answer. */
    private const BILLING_CHECKS_OK_PER_DAY = 30;

    /** @return list<array{key: string, title: string, status: 'ok'|'attention'|'unchecked', detail: string}> */
    public static function list(): array
    {
        $today = now('Asia/Manila')->toDateString();
        $out = [];

        // 1. Does the website key accept Google services our code never uses? (the way October's bill could happen)
        $check = self::keyCheck();
        if ($check === null) {
            $out[] = self::row('key_services', 'Services the keys accept that we never use', 'unchecked', 'Not tested yet. Run the key check on the Overview tab: it asks Google, free of charge, whether the browser key and the server key accept services this site never calls.');
        } else {
            $open = array_values(array_filter($check['results'], fn (array $r) => ($r['accepted'] ?? null) === true));
            $out[] = $open === []
                ? self::row('key_services', 'Services the keys accept that we never use', 'ok', 'Checked '.$check['checked_at'].': both keys refused every service this site does not use.')
                : self::row('key_services', 'Services the keys accept that we never use', 'attention', 'Checked '.$check['checked_at'].': '.collect($open)->map(fn (array $r) => ucfirst($r['key']).' key accepts '.$r['service'])->implode('; ').'. Anyone who copies the key can use these and the bill is ours. In Google Cloud, limit the key to the services listed under "Our usage".');
        }

        // 2. Billing checks (each one is a paid Google call)
        if (Schema::hasTable('map_usage_days')) {
            $checks = (int) DB::table('map_usage_days')->where('day', $today)->where('feature', 'billing_check')->sum('calls');
            $out[] = $checks > self::BILLING_CHECKS_OK_PER_DAY
                ? self::row('billing_checks', 'Billing checks today', 'attention', "$checks billing checks so far today. They should be shared across servers, about one an hour.")
                : self::row('billing_checks', 'Billing checks today', 'ok', $checks === 0 ? 'None yet today. One is made about every hour while Google is in use.' : "$checks so far today, within the expected one an hour.");

            $kept = (int) DB::table('map_usage_days')->where('service', 'osm_geocoding')->where('day', '>=', substr($today, 0, 7).'-01')->sum('calls');
            $out[] = self::row('geocoding_follows', 'Address lookups follow the provider switch', 'ok', MapSettingsController::nearbyProvider() === 'osm'
                ? "On OpenStreetMap: $kept lookup(s) this month were answered there instead of Google."
                : 'On Google Maps now. When you switch to OpenStreetMap, address lookups made by the server switch with it.');
        }

        // 3. Which key does the API use for geocoding
        $own = trim((string) env('GOOGLE_MAPS_API_KEY', '')) !== '';
        $browser = trim((string) env('NEXT_PUBLIC_GOOGLE_MAPS_API_KEY', '')) !== '';
        $has = trim((string) config('services.google_maps.geocoding_key', '')) !== '';
        $out[] = ! $has
            ? self::row('api_key', 'The API\'s own Google key', 'attention', 'No key is set for address lookups from the server: they fail until one is added.')
            : (! $own && $browser
                ? self::row('api_key', 'The API\'s own Google key', 'attention', 'Address lookups from the server use the browser key (GOOGLE_MAPS_API_KEY is not set). A browser key is restricted by website address and is public; give the server its own key, limited to Geocoding.')
                : self::row('api_key', 'The API\'s own Google key', 'ok', 'The server has its own key for address lookups.'));

        // 4. The last bill we know about against what our code accounts for
        $bill = Schema::hasTable('map_bills') ? DB::table('map_bills')->whereNotNull('period_month')->orderByDesc('period_month')->first() : null;
        if ($bill === null) {
            $out[] = self::row('bill_gap', 'Our usage against the latest bill', 'unchecked', 'Add a payment with its month under Bills to compare it with what our code accounts for.');
        } else {
            $estimate = MapCost::monthEstimate($bill->period_month.'-01')['cost'];
            $amount = (float) $bill->amount_usd;
            $gap = round($amount - $estimate, 2);
            $out[] = $gap > max(50.0, $amount * 0.25)
                ? self::row('bill_gap', 'Our usage against the latest bill', 'attention', 'For '.$bill->period_month.' Google charged US$'.number_format($amount, 2).' and our own code accounts for about US$'.number_format($estimate, 2).'. The other US$'.number_format($gap, 2).' came from calls this site does not make, or from other projects on the same Google account.')
                : self::row('bill_gap', 'Our usage against the latest bill', 'ok', 'For '.$bill->period_month.' Google charged US$'.number_format($amount, 2).' and our code accounts for about US$'.number_format($estimate, 2).'.');
        }

        // 5. Budget and the unusual day
        $b = MapBudget::state($today);
        $out[] = $b['budget'] <= 0
            ? self::row('budget', 'Monthly budget', 'unchecked', 'No budget is set, so no alerts are sent. Set one under Budget and prices.')
            : ($b['pct'] >= 100
                ? self::row('budget', 'Monthly budget', 'attention', 'Our estimated use this month is US$'.number_format($b['cost'], 2).', '.$b['pct'].'% of the US$'.number_format($b['budget'], 2).' budget.')
                : self::row('budget', 'Monthly budget', 'ok', 'Estimated US$'.number_format($b['cost'], 2).' of US$'.number_format($b['budget'], 2).' this month ('.$b['pct'].'%).'));

        $spike = MapBudget::spike($today);
        $out[] = $spike['unusual']
            ? self::row('spike', 'Today against the last 14 days', 'attention', 'Today: '.$spike['today'].' paid calls so far, against an average of '.$spike['average'].' a day.')
            : self::row('spike', 'Today against the last 14 days', 'ok', 'Today: '.$spike['today'].' paid calls so far, in line with an average of '.$spike['average'].' a day.');

        // 6. Billing state of the provider
        $status = MapSettingsController::googleStatus();
        if ($status !== null && $status['status'] !== 'ok') {
            $out[] = self::row('google_status', 'Google answer to the last billing check', 'attention', ($status['status'] === 'billing' ? 'Google says billing is off.' : 'Google answered with an error: '.($status['message'] ?? 'no detail').'.'));
        }

        // 7. Google's own numbers
        $out[] = self::row('google_data', 'Google\'s own numbers', 'unchecked', 'Not connected. This page counts only what our own code calls; calls made by anyone else using our key appear on Google\'s bill but not here.');

        return $out;
    }

    /** @return array{checked_at: string, results: list<array{key: string, service: string, accepted: ?bool}>}|null */
    public static function keyCheck(): ?array
    {
        $saved = json_decode((string) Setting::get(self::KEY_CHECK, ''), true);

        return is_array($saved) && isset($saved['checked_at'], $saved['results']) && is_array($saved['results']) ? $saved : null;
    }

    private static function row(string $key, string $title, string $status, string $detail): array
    {
        return ['key' => $key, 'title' => $title, 'status' => $status, 'detail' => $detail];
    }
}
