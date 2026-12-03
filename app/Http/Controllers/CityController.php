<?php

namespace App\Http\Controllers;

use App\Models\City;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CityController extends Controller
{
    /**
     * Every city and municipality with its province, by name, for a "pick a city" dropdown that needs no
     * province first (the magazine form). About 1,600 short rows; the list changes with the seeders only,
     * so it is kept for an hour.
     */
    public function index(): JsonResponse
    {
        $rows = Cache::remember('cities:all-with-province', 3600, fn () => City::query()
            ->with('province:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'province_id'])
            ->map(fn (City $c) => $c->pickerRow())
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all());

        return response()->json(['data' => $rows]);
    }

    /**
     * Cities and municipalities whose name starts with (then contains) the
     * typed text, with their province, for the Buyers & Sellers Link brief's
     * area search. At most ten, prefix matches first.
     */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => []]);
        }
        $like = str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($q, 0, 60));

        $rows = City::query()
            ->with('province:id,name')
            ->where('name', 'like', "%{$like}%")
            ->orderByRaw('(name like ?) desc', ["{$like}%"])
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name', 'province_id']);

        return response()->json([
            'data' => $rows->map(fn (City $c) => $c->pickerRow())->values(),
        ]);
    }

    public function barangays(City $city): JsonResponse
    {
        return response()->json([
            'data' => $city->barangays()
                ->orderBy('name')
                ->get(['id', 'name', 'city_id']),
        ]);
    }
}
