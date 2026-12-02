<?php

namespace App\Http\Controllers;

use App\Services\Zonal\ZonalValueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /zonal/summary?province=&city=&barangay= — the BIR zonal-value range
 * for a listing's place, as the public listing page shows it. The partner key
 * stays on this server; the service caches each place for a day and answers
 * null (feature hidden) when the key is missing or the place is unknown.
 */
final class ZonalValueController extends Controller
{
    public function summary(Request $request, ZonalValueService $zonal): JsonResponse
    {
        $data = $request->validate([
            'province' => 'nullable|string|max:80',
            'city' => 'required|string|max:80',
            'barangay' => 'nullable|string|max:120',
        ]);

        $summary = $zonal->summary((string) ($data['province'] ?? ''), $data['city'], $data['barangay'] ?? null);

        return response()->json(['zonal' => $summary])->header('Cache-Control', 'public, max-age=3600');
    }
}
