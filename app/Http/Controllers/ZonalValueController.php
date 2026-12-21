<?php

namespace App\Http\Controllers;

use App\Services\OpenAI\ZonalCommandService;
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

    /**
     * GET /zonal/place?province=&city=&barangay= — a city or barangay location page's block: the
     * place's range and median, the city's, the barangay's rank in its city and the city's highest
     * and lowest barangays. `{"zonal": null}` when there is nothing to show.
     */
    public function place(Request $request, ZonalValueService $zonal): JsonResponse
    {
        $data = $request->validate([
            'province' => 'nullable|string|max:80',
            'city' => 'required|string|max:80',
            'barangay' => 'nullable|string|max:120',
        ]);

        $place = $zonal->place((string) ($data['province'] ?? ''), $data['city'], $data['barangay'] ?? null);

        return response()->json(['zonal' => $place])->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * GET /zonal/listing/{listing} — the listing page's block: the summary of the listing's place
     * (its map pin's barangay first) and what it means for this property — its land class and
     * area, the BIR record its building or street falls under, the class's street rates to pick
     * from and the "all other lots" rate. `{"zonal": null}` when there is nothing to show.
     */
    public function listing(int $listing, ZonalCommandService $zonal): JsonResponse
    {
        $data = $zonal->listingZonal($listing);

        return response()->json($data ?? ['zonal' => null, 'estimate' => null])->header('Cache-Control', 'public, max-age=3600');
    }
}
