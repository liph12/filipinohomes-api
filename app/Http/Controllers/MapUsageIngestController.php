<?php

namespace App\Http\Controllers;

use App\Services\Maps\MapServices;
use App\Services\Maps\MapUsageRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where Google Maps calls made OUTSIDE the API are counted:
 *  - POST /maps/usage       the website server (build token): the nearby scan and the billing check.
 *  - POST /track/map-usage  the browser (guest token): map loads, address searches, geocodes, directions, batched.
 * Both only add counts to the day's rows (MapUsageRecorder); an unknown service or part of the site is refused or
 * stored as "other", and each request is capped, so this cannot grow the table or be used to inflate it far.
 */
class MapUsageIngestController extends Controller
{
    private const BROWSER_SERVICES = ['maps_js', 'places_autocomplete', 'geocoding', 'directions'];

    private const SERVER_SERVICES = ['places_nearby', 'geocoding'];

    public function fromWeb(Request $request): JsonResponse
    {
        $token = (string) config('app.build_token', '');
        $given = (string) $request->header('X-Build-Token', '');
        if ($token === '' || $given === '' || ! hash_equals($token, $given)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $data = $request->validate($this->rules(500));

        foreach ($data['items'] as $item) {
            if (! in_array($item['service'], self::SERVER_SERVICES, true)) {
                continue;
            }
            MapUsageRecorder::hit($item['service'], $item['feature'] ?? 'other', MapServices::audience($item['audience'] ?? 'system'), 'server', ($item['outcome'] ?? 'ok') === 'error' ? 'error' : 'ok', (int) $item['calls']);
        }

        return response()->json(['ok' => true]);
    }

    public function fromBrowser(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(50));
        $audience = MapServices::audienceOfRole($request->user('sanctum')?->role_id);

        foreach ($data['items'] as $item) {
            if (! in_array($item['service'], self::BROWSER_SERVICES, true)) {
                continue;
            }
            MapUsageRecorder::hit($item['service'], $item['feature'] ?? 'other', $audience, 'browser', 'ok', (int) $item['calls']);
        }

        return response()->json(['ok' => true]);
    }

    private function rules(int $maxCalls): array
    {
        return [
            'items' => 'required|array|min:1|max:20',
            'items.*.service' => 'required|string|in:'.implode(',', array_keys(MapServices::SERVICES)),
            'items.*.feature' => 'nullable|string|max:32',
            'items.*.audience' => 'nullable|string|max:16',
            'items.*.outcome' => 'nullable|string|max:8',
            'items.*.calls' => 'required|integer|min:1|max:'.$maxCalls,
        ];
    }
}
