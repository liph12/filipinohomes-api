<?php

namespace App\Services\Office;

use App\Http\Controllers\MapSettingsController;
use App\Services\Maps\MapUsageRecorder;
use App\Services\Maps\OsmGeocoder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class GoogleGeocodingService
{
    /**
     * Placeholder or unusable address fragments that should not be geocoded.
     *
     * @var string[]
     */
    private array $unusableAddressPatterns = [
        'no official office address yet',
        'not available',
        'n/a',
        'tbd',
        'to be announced',
        'coming soon',
    ];

    public function hasApiKey(): bool
    {
        return trim((string) config('services.google_maps.geocoding_key', '')) !== '';
    }

    public function hasUsableAddress(?string $address): bool
    {
        $normalized = strtolower(trim((string) $address));

        if ($normalized === '' || mb_strlen($normalized) < 8) {
            return false;
        }

        foreach ($this->unusableAddressPatterns as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return false;
            }
        }

        return true;
    }

    /**
     * While the Listing Map Provider is OpenStreetMap this asks that instead of Google (the switch covers every lookup).
     * Every call is counted for System Settings > Listing Map Provider under $feature.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function geocode(string $address, string $feature = 'other'): ?array
    {
        if ($this->onOpenStreetMap()) {
            MapUsageRecorder::hit('osm_geocoding', $feature);

            return app(OsmGeocoder::class)->forward($this->normalizeAddress($address));
        }

        try {
            $found = $this->googleGeocode($address);
        } catch (Throwable $e) {
            MapUsageRecorder::hit('geocoding', $feature, outcome: 'error');

            throw $e;
        }
        MapUsageRecorder::hit('geocoding', $feature);

        return $found;
    }

    /** True while the saved Listing Map Provider is OpenStreetMap. Google if it cannot be read. */
    public function onOpenStreetMap(): bool
    {
        try {
            return MapSettingsController::nearbyProvider() === 'osm';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    private function googleGeocode(string $address): ?array
    {
        $apiKey = trim((string) config('services.google_maps.geocoding_key', ''));

        if ($apiKey === '') {
            throw new RuntimeException('Missing GOOGLE_MAPS_API_KEY configuration in filipinohomes-api/.env.');
        }

        $response = Http::timeout(15)
            ->retry(2, 500)
            ->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'address' => $this->normalizeAddress($address),
                'region' => 'ph',
                'key' => $apiKey,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Google Geocoding request failed with status '.$response->status().'.');
        }

        $payload = $response->json();
        $status = (string) ($payload['status'] ?? 'UNKNOWN_ERROR');

        if ($status === 'ZERO_RESULTS') {
            return null;
        }

        if ($status !== 'OK') {
            throw $this->refused('Google Geocoding', $status, $payload);
        }

        $location = $payload['results'][0]['geometry']['location'] ?? null;

        if (! is_array($location) || ! isset($location['lat'], $location['lng'])) {
            return null;
        }

        return [
            'lat' => (float) $location['lat'],
            'lng' => (float) $location['lng'],
        ];
    }

    /**
     * Reverse-geocode a lat/lng to its Philippine admin components. `source` says who answered (google / osm).
     *
     * @return array{locality: ?string, sublocality: ?string, province: ?string, route: ?string, formatted: ?string, source: string}|null
     */
    public function reverseGeocode(float $lat, float $lng, string $feature = 'other'): ?array
    {
        if ($this->onOpenStreetMap()) {
            MapUsageRecorder::hit('osm_geocoding', $feature);

            return app(OsmGeocoder::class)->reverse($lat, $lng);
        }

        try {
            $found = $this->googleReverse($lat, $lng);
        } catch (Throwable $e) {
            MapUsageRecorder::hit('geocoding', $feature, outcome: 'error');

            throw $e;
        }
        MapUsageRecorder::hit('geocoding', $feature);

        return $found;
    }

    /** @return array{locality: ?string, sublocality: ?string, province: ?string, route: ?string, formatted: ?string, source: string}|null */
    private function googleReverse(float $lat, float $lng): ?array
    {
        $apiKey = trim((string) config('services.google_maps.geocoding_key', ''));

        if ($apiKey === '') {
            throw new RuntimeException('Missing GOOGLE_MAPS_API_KEY configuration in filipinohomes-api/.env.');
        }

        $response = Http::timeout(15)
            ->retry(2, 500)
            ->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'latlng' => $lat.','.$lng,
                'region' => 'ph',
                'key' => $apiKey,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Google reverse geocoding failed with status '.$response->status().'.');
        }

        $payload = $response->json();
        $status = (string) ($payload['status'] ?? 'UNKNOWN_ERROR');

        if ($status === 'ZERO_RESULTS') {
            return null;
        }
        if ($status !== 'OK') {
            throw $this->refused('Google reverse geocoding', $status, $payload);
        }

        // Pull the first component of each type across all results (the first
        // result is the most specific). PH mapping: locality = city/municipality,
        // sublocality_level_1 = barangay, administrative_area_level_2 = province.
        $find = function (string $type) use ($payload): ?string {
            foreach (($payload['results'] ?? []) as $result) {
                foreach (($result['address_components'] ?? []) as $c) {
                    if (in_array($type, $c['types'] ?? [], true)) {
                        return $c['long_name'] ?? null;
                    }
                }
            }

            return null;
        };

        return [
            'locality' => $find('locality'),
            'sublocality' => $find('sublocality_level_1') ?? $find('sublocality'),
            'province' => $find('administrative_area_level_2'),
            'route' => $find('route'),
            'formatted' => $payload['results'][0]['formatted_address'] ?? null,
            'source' => 'google',
        ];
    }

    /**
     * Google answered, but not with a result (REQUEST_DENIED, OVER_QUERY_LIMIT, ...). Its own reason (for example "The
     * provided API key is expired.") goes into the exception and into the log, once per status every ten minutes so a
     * backfill of hundreds of pins does not write hundreds of lines. Callers catch these and move on, so without a log
     * line a dead key looks like nothing at all. The key itself is never written.
     */
    private function refused(string $what, string $status, array $payload): RuntimeException
    {
        $reason = trim((string) ($payload['error_message'] ?? ''));

        try {
            if (Cache::add('google-geocoding-refused:'.$status, 1, 600)) {
                Log::warning($what.' refused by Google', ['status' => $status, 'reason' => $reason !== '' ? $reason : null]);
            }
        } catch (Throwable) {
            // logging must never hide the failure itself
        }

        return new RuntimeException($what.' returned status '.$status.($reason !== '' ? ' ('.$reason.')' : '').'.');
    }

    private function normalizeAddress(string $address): string
    {
        $normalized = trim($address);

        if ($normalized === '') {
            return $normalized;
        }

        if (! preg_match('/philippines|cebu|davao|manila|quezon city|taguig|makati|butuan|bacolod|iloilo|cagayan de oro|ormoc|tacloban|bais|palawan|bohol|cavite|pampanga/i', $normalized)) {
            $normalized .= ', Philippines';
        }

        return $normalized;
    }
}
