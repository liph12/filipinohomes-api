<?php

namespace App\Services\Maps;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The free stand-in for Google geocoding while the Listing Map Provider is OpenStreetMap (Nominatim). Same answers as
 * GoogleGeocodingService, thinner coverage. Nominatim's rule is one request a second for the whole site and an
 * identifying User-Agent, so requests are spaced 1.1 s apart.
 */
final class OsmGeocoder
{
    private const AREA_PARTS = ['neighbourhood', 'quarter', 'hamlet', 'village', 'suburb', 'city_district', 'borough'];

    private const CITY_PARTS = ['city', 'town', 'municipality'];

    private const PROVINCE_PARTS = ['province', 'state', 'state_district', 'county'];

    /** @return array{lat: float, lng: float}|null */
    public function forward(string $address): ?array
    {
        $rows = $this->get('search', ['q' => $address, 'format' => 'jsonv2', 'countrycodes' => 'ph', 'limit' => 1]);
        $first = is_array($rows) ? ($rows[0] ?? null) : null;

        if (! is_array($first) || ! isset($first['lat'], $first['lon'])) {
            return null;
        }

        return ['lat' => (float) $first['lat'], 'lng' => (float) $first['lon']];
    }

    /** @return array{locality: ?string, sublocality: ?string, province: ?string, route: ?string, formatted: ?string, source: string}|null */
    public function reverse(float $lat, float $lng): ?array
    {
        $body = $this->get('reverse', ['lat' => $lat, 'lon' => $lng, 'format' => 'jsonv2', 'addressdetails' => 1, 'zoom' => 18]);
        $address = is_array($body) ? ($body['address'] ?? null) : null;

        if (! is_array($address) || ($address['country_code'] ?? 'ph') !== 'ph') {
            return null;
        }

        $first = fn (array $names): ?string => collect($names)->map(fn ($n) => is_string($address[$n] ?? null) ? trim($address[$n]) : '')->first(fn ($v) => $v !== '');

        return [
            'locality' => $first(self::CITY_PARTS),
            'sublocality' => $first(self::AREA_PARTS),
            'province' => $first(self::PROVINCE_PARTS),
            'route' => $first(['road', 'pedestrian']),
            'formatted' => is_string($body['display_name'] ?? null) ? $body['display_name'] : null,
            'source' => 'osm',
        ];
    }

    private function get(string $path, array $query): mixed
    {
        try {
            $this->wait();
            $res = Http::withHeaders(['User-Agent' => 'FilipinoHomes-Locations/1.0 (https://filipinohomes.com)', 'Accept-Language' => 'en'])
                ->timeout(8)
                ->get('https://nominatim.openstreetmap.org/'.$path, $query);

            return $res->ok() ? $res->json() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function wait(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        $wait = 1.1 - (microtime(true) - (float) Cache::get('pin-place:osm-last', 0));
        if ($wait > 0 && $wait <= 1.1) {
            usleep((int) ($wait * 1_000_000));
        }
        Cache::put('pin-place:osm-last', microtime(true), 60);
    }
}
