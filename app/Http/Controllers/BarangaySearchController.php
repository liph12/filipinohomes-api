<?php

namespace App\Http\Controllers;

use App\Services\Location\PinPlaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /locations/barangays?q=…[&city_id=…]
 *
 * Barangays by name across the whole country, each with its city and province, for a form where the barangay is
 * the one thing picked and its city and province follow from it. 200 { data: [{ id, name, city, province }] }, at
 * most 25: the barangays of `city_id` first (the city the form is already in), then names that start with the
 * text, then names that contain it.
 */
class BarangaySearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => 'required|string|min:2|max:80',
            'city_id' => 'nullable|integer|min:1',
        ]);

        // Wildcards typed by the person are not wildcards here.
        $text = trim(str_replace(['%', '_', '\\'], ' ', $v['q']));
        if (mb_strlen($text) < 2) {
            return response()->json(['data' => []]);
        }

        $rows = DB::table('barangays as b')
            ->join('cities as c', 'c.id', '=', 'b.city_id')
            ->leftJoin('provinces as p', 'p.id', '=', 'c.province_id')
            ->where('b.name', 'like', "%{$text}%")
            ->orderByRaw('CASE WHEN c.id = ? THEN 0 ELSE 1 END', [(int) ($v['city_id'] ?? 0)])
            ->orderByRaw('CASE WHEN b.name LIKE ? THEN 0 ELSE 1 END', ["{$text}%"])
            ->orderBy('b.name')
            ->orderBy('c.name')
            ->limit(25)
            ->get(['b.id', 'b.name', 'c.id as city_id', 'c.name as city', 'c.postalcode', 'p.id as province_id', 'p.name as province']);

        return response()->json(['data' => $rows->map(fn ($row) => [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'city' => PinPlaceResolver::cityOf($row->city_id, (string) $row->city, $row->postalcode),
            'province' => $row->province_id ? ['id' => (int) $row->province_id, 'name' => (string) $row->province] : null,
        ])->all()]);
    }
}
