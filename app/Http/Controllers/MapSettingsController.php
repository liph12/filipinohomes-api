<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Maps\MapProviderAudit;
use App\Services\Maps\MapServices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which map service the listing wizard uses (pin map, address lookup, nearby-facilities scan):
 * Google Maps, or OpenStreetMap — a free stand-in while Google Maps billing is off. Stored in
 * the settings KV so it switches without a deploy.
 *
 * Automatic switching, both ways — the web (which holds the Google key) checks billing:
 *  - Google selected, billing off → POST /maps/fallback: SAVED as OpenStreetMap, with the time.
 *  - On OpenStreetMap BECAUSE of that fallback, billing on again → POST /maps/restore: saved
 *    back as Google, with the time. An OpenStreetMap an admin picked by hand is never touched.
 * Any manual choice in System Settings clears both notes. Automatic switching can be turned
 * off (`auto_switch`, on by default): then the provider only changes when an admin picks one.
 *
 *  - GET  /maps/config          public (guest token): the provider, and whether it's an automatic fallback
 *  - POST /maps/fallback        server-to-server (X-Build-Token): Google billing is off → OSM
 *  - POST /maps/restore         server-to-server (X-Build-Token): billing is on again → back to Google
 *  - GET|PUT /admin/map-settings  System Settings
 *
 * Every switch, by a person or by the website, is a System Logs row (MapProviderAudit). The billing check is shared:
 * ONE website server at a time may ask Google (POST /maps/status/claim), and its answer is saved for all
 * (POST /maps/status), so the number of paid check calls no longer grows with the number of servers.
 */
class MapSettingsController extends Controller
{
    public const KEY = 'maps.nearby_provider';

    public const FALLBACK_AT_KEY = 'maps.auto_fallback_at';

    public const RESTORED_AT_KEY = 'maps.auto_restored_at';

    public const AUTO_SWITCH_KEY = 'maps.auto_switch';

    /** When the monthly budget switched the site to OpenStreetMap (ISO 8601). Cleared by any manual choice. */
    public const BUDGET_AT_KEY = 'maps.auto_budget_at';

    /** The last billing answer any website server got from Google: {status, message, checked_at}. */
    public const STATUS_KEY = 'maps.google_status';

    /** Unix time (10 digits) a server last claimed the right to ask Google. */
    public const CLAIM_KEY = 'maps.status_claimed_at';

    private const CLAIM_HOLD_SECONDS = 120;

    public const PROVIDERS = ['google', 'osm'];

    public static function nearbyProvider(): string
    {
        $value = Setting::get(self::KEY, 'google');

        return in_array($value, self::PROVIDERS, true) ? $value : 'google';
    }

    /** Switch between Google and OpenStreetMap by itself as billing goes off / on? On by default. */
    public static function autoSwitch(): bool
    {
        return (string) Setting::get(self::AUTO_SWITCH_KEY, '1') !== '0';
    }

    /** When Google was last switched off automatically (ISO 8601), or null. */
    public static function autoFallbackAt(): ?string
    {
        return self::stamp(self::FALLBACK_AT_KEY);
    }

    /** When Google was last switched back on automatically (ISO 8601), or null. */
    public static function autoRestoredAt(): ?string
    {
        return self::stamp(self::RESTORED_AT_KEY);
    }

    /** When the monthly budget last switched the site to OpenStreetMap (ISO 8601), or null. */
    public static function autoBudgetAt(): ?string
    {
        return self::stamp(self::BUDGET_AT_KEY);
    }

    /** @return array{status: string, message: ?string, checked_at: string}|null */
    public static function googleStatus(): ?array
    {
        $saved = json_decode((string) Setting::get(self::STATUS_KEY, ''), true);

        return is_array($saved) && isset($saved['status'], $saved['checked_at']) ? $saved + ['message' => null] : null;
    }

    /** The monthly budget was reached: OpenStreetMap, as if an admin picked it (nothing switches it back by itself). */
    public static function switchForBudget(string $why): void
    {
        $old = self::nearbyProvider();
        if ($old === 'osm') {
            return;
        }

        Setting::set(self::KEY, 'osm');
        Setting::set(self::FALLBACK_AT_KEY, '');
        Setting::set(self::RESTORED_AT_KEY, '');
        Setting::set(self::BUDGET_AT_KEY, now()->toIso8601String());

        MapProviderAudit::record(null, 'provider_switched', 'Listing Map Provider: switched to OpenStreetMap automatically. '.$why, ['nearby_provider' => $old], ['nearby_provider' => 'osm', 'reason' => 'budget'], 'System (budget)');
    }

    public function config(): JsonResponse
    {
        $provider = self::nearbyProvider();

        return response()->json([
            'nearby_provider' => $provider,
            // The shared billing answer (null until a website server has checked once).
            'google_status' => self::googleStatus(),
            // Off: the web never switches the provider by itself.
            'auto_switch' => self::autoSwitch(),
            // OpenStreetMap only because Google billing was off — the web switches it back once billing is on.
            'auto_fallback' => $provider === 'osm' && self::autoFallbackAt() !== null,
        ]);
    }

    public function fallback(Request $request): JsonResponse
    {
        if (! $this->fromWeb($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Only Google → OpenStreetMap, and only while automatic switching is on. Already on
        // OpenStreetMap: nothing to do (and the original fallback time is kept).
        if (self::autoSwitch() && self::nearbyProvider() === 'google') {
            Setting::set(self::KEY, 'osm');
            Setting::set(self::FALLBACK_AT_KEY, now()->toIso8601String());
            Setting::set(self::RESTORED_AT_KEY, '');
            Setting::set(self::BUDGET_AT_KEY, '');

            MapProviderAudit::record(null, 'provider_switched', 'Listing Map Provider: Google Maps billing is off, so the site switched to OpenStreetMap automatically.', ['nearby_provider' => 'google'], ['nearby_provider' => 'osm', 'reason' => 'billing off'], 'System (billing check)');
        }

        return response()->json($this->state());
    }

    public function restore(Request $request): JsonResponse
    {
        if (! $this->fromWeb($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        // Only undoes an automatic fallback — an OpenStreetMap an admin chose stays — and only
        // while automatic switching is on.
        if (self::autoSwitch() && self::nearbyProvider() === 'osm' && self::autoFallbackAt() !== null) {
            Setting::set(self::KEY, 'google');
            Setting::set(self::FALLBACK_AT_KEY, '');
            Setting::set(self::RESTORED_AT_KEY, now()->toIso8601String());

            MapProviderAudit::record(null, 'provider_switched', 'Listing Map Provider: Google Maps billing is on again, so the site switched back to Google Maps automatically.', ['nearby_provider' => 'osm'], ['nearby_provider' => 'google', 'reason' => 'billing on'], 'System (billing check)');
        }

        return response()->json($this->state());
    }

    /**
     * The website's nearby scan asks "is this a signed-in person?" before it spends Google money. The limit is per
     * person (the route's throttle), so one account cannot run scans without end.
     */
    public function scanAccess(Request $request): JsonResponse
    {
        return response()->json(['ok' => true, 'audience' => MapServices::audienceOfRole($request->user()?->role_id)]);
    }

    /**
     * A website server asks to check Google's billing. Granted to one server at a time, and only when the shared answer
     * is older than `min_age` seconds, so many servers (or a refresh button pressed again and again) cost one call.
     */
    public function statusClaim(Request $request): JsonResponse
    {
        if (! $this->fromWeb($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $minAge = max(30, min(3600, (int) $request->input('min_age', 3600)));
        $status = self::googleStatus();
        $checked = $status === null ? null : strtotime($status['checked_at']);

        if ($checked !== null && now()->timestamp - $checked < $minAge) {
            return response()->json(['granted' => false, 'status' => $status]);
        }

        // The right to ask is taken with ONE update that only succeeds while no one else holds it, so two servers
        // arriving together cannot both be told yes (the cache is per server, the database is shared).
        $now = now()->timestamp;
        $stamp = str_pad((string) $now, 10, '0', STR_PAD_LEFT);
        $cutoff = str_pad((string) ($now - self::CLAIM_HOLD_SECONDS), 10, '0', STR_PAD_LEFT);
        DB::table('settings')->insertOrIgnore(['key' => self::CLAIM_KEY, 'value' => '0000000000', 'created_at' => now(), 'updated_at' => now()]);
        $granted = DB::table('settings')->where('key', self::CLAIM_KEY)->where('value', '<', $cutoff)->update(['value' => $stamp, 'updated_at' => now()]) === 1;

        return response()->json(['granted' => $granted, 'status' => $status]);
    }

    /** The answer a server got from Google, saved for every server. A change between ok and billing off is logged. */
    public function statusStore(Request $request): JsonResponse
    {
        if (! $this->fromWeb($request)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $data = $request->validate([
            'status' => 'required|in:ok,billing,error,no_key',
            'message' => 'nullable|string|max:500',
        ]);

        $before = self::googleStatus();
        Setting::set(self::STATUS_KEY, json_encode(['status' => $data['status'], 'message' => $data['message'] ?? null, 'checked_at' => now()->toIso8601String()]));
        Setting::set(self::CLAIM_KEY, '0000000000');

        $was = $before['status'] ?? null;
        if (in_array($data['status'], ['ok', 'billing'], true) && $was !== null && in_array($was, ['ok', 'billing'], true) && $was !== $data['status']) {
            MapProviderAudit::record(null, 'billing_status_changed', 'Listing Map Provider: Google Maps billing is now '.($data['status'] === 'ok' ? 'active' : 'off').'.', ['google_status' => $was], ['google_status' => $data['status']], 'System (billing check)');
        }

        return response()->json(['status' => self::googleStatus()]);
    }

    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nearby_provider' => 'required_without:auto_switch|in:'.implode(',', self::PROVIDERS),
            'auto_switch' => 'sometimes|boolean',
        ]);

        $by = $request->user();

        if (array_key_exists('auto_switch', $data)) {
            $was = self::autoSwitch();
            Setting::set(self::AUTO_SWITCH_KEY, $data['auto_switch'] ? '1' : '0');
            if ($was !== (bool) $data['auto_switch']) {
                MapProviderAudit::record($by, 'auto_switch_changed', 'Listing Map Provider: automatic switching turned '.($data['auto_switch'] ? 'on' : 'off').'.', ['auto_switch' => $was], ['auto_switch' => (bool) $data['auto_switch']]);
            }
        }

        if (isset($data['nearby_provider'])) {
            $was = self::nearbyProvider();
            Setting::set(self::KEY, $data['nearby_provider']);
            // A manual choice replaces any automatic one.
            Setting::set(self::FALLBACK_AT_KEY, '');
            Setting::set(self::RESTORED_AT_KEY, '');
            Setting::set(self::BUDGET_AT_KEY, '');
            if ($was !== $data['nearby_provider']) {
                MapProviderAudit::record($by, 'provider_switched', 'Listing Map Provider: switched by hand from '.self::name($was).' to '.self::name($data['nearby_provider']).'.', ['nearby_provider' => $was], ['nearby_provider' => $data['nearby_provider'], 'reason' => 'manual']);
            }
        }

        return response()->json($this->state());
    }

    private function state(): array
    {
        return [
            'nearby_provider' => self::nearbyProvider(),
            'auto_switch' => self::autoSwitch(),
            'auto_fallback_at' => self::autoFallbackAt(),
            'auto_restored_at' => self::autoRestoredAt(),
            'auto_budget_at' => self::autoBudgetAt(),
            'google_status' => self::googleStatus(),
        ];
    }

    private static function name(string $provider): string
    {
        return $provider === 'osm' ? 'OpenStreetMap' : 'Google Maps';
    }

    /** Server-to-server calls from the web carry the build token. */
    private function fromWeb(Request $request): bool
    {
        $token = (string) config('app.build_token', '');
        $given = (string) $request->header('X-Build-Token', '');

        return $token !== '' && $given !== '' && hash_equals($token, $given);
    }

    private static function stamp(string $key): ?string
    {
        $value = Setting::get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
