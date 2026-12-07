<?php

namespace App\Http\Controllers;

use App\Services\Location\PinPlaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /locations/at?lat=…&lng=…[&address[road]=…&address[suburb]=…&label=…]
 *
 * The province, city and barangay (our own rows, by ID) a map pin is in, and its street, so a form fills its
 * location dropdowns from the pin. 200 { found, province, city, barangay, alternatives, street, label, source }:
 * `found` is false when no city of ours could be named for the pin, `barangay` null when the city was found but
 * no barangay, and `alternatives` the other barangays of ours the pin is also said to be in (a pin in Banawa is
 * also inside the official barangay Guadalupe). See PinPlaceResolver.
 */
class PinPlaceController extends Controller
{
    public function __invoke(Request $request, PinPlaceResolver $places): JsonResponse
    {
        // The Philippines, with a margin: a pin outside it has no place of ours to be in.
        $v = $request->validate([
            'lat' => 'required|numeric|between:4,21.5',
            'lng' => 'required|numeric|between:116,127',
            // The picked OpenStreetMap search result's own `address` object and label, when the pin came from one.
            'address' => 'nullable|array|max:40',
            'address.*' => 'nullable|string|max:150',
            'label' => 'nullable|string|max:400',
        ]);

        return response()->json($places->at((float) $v['lat'], (float) $v['lng'], $v['address'] ?? null, $v['label'] ?? null));
    }
}
