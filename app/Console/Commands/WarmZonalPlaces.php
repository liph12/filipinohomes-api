<?php

namespace App\Console\Commands;

use App\Services\Zonal\ZonalValueService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Loads the BIR zonal values of every city and barangay that has a location page
 * (/for-sale/house/in-{city}-{province}, /for-sale/house/in-{barangay}-{city}-{province}
 * and the modifier pages under them) into the cache before visitors and crawlers
 * arrive. A big city's first upstream lookup can take ~10 s and the page waits at
 * most 3 s, so without this the block would be missing on the first render of a
 * cold city. Each city is one upstream call (ZonalValueService::city), kept two
 * days and refreshed daily; its barangay pages read the same answer.
 *
 * Cities: ten or more public listings (the sitemap's floor for a location page;
 * counted across types, so a few more than have a page). Barangays: the
 * barangay_listing_counts rows at that floor. A city that doesn't answer is asked
 * once more at the end; one the BIR tables don't have simply shows no block.
 */
class WarmZonalPlaces extends Command
{
    protected $signature = 'zonal:warm-places {--limit=0 : Only the first N cities, busiest first (a test run)}';

    protected $description = 'Load the BIR zonal values of every location page\'s city and barangay into the cache.';

    /** LOCATION_MIN_LISTINGS on the website: fewer listings and the place has no indexable page. */
    public const MIN_LISTINGS = 10;

    public function handle(ZonalValueService $zonal): int
    {
        if (! $zonal->configured()) {
            $this->info('No ZONAL_PARTNER_KEY: zonal values are off, nothing to load.');

            return self::SUCCESS;
        }

        $cities = [];
        foreach ($this->cities() as $c) {
            $cities[mb_strtolower($c->province.'|'.$c->city)] = ['province' => (string) $c->province, 'city' => (string) $c->city];
        }
        $barangays = $this->barangays();
        foreach ($barangays as $b) {
            $cities[mb_strtolower($b->province.'|'.$b->city)] ??= ['province' => (string) $b->province, 'city' => (string) $b->city];
        }
        $limit = max(0, (int) $this->option('limit'));
        if ($limit > 0) {
            $cities = array_slice($cities, 0, $limit, true);
            $barangays = $barangays->filter(fn ($b) => isset($cities[mb_strtolower($b->province.'|'.$b->city)]))->values();
        }

        $ready = 0;
        $retry = [];
        foreach ($cities as $key => $c) {
            if ($zonal->place($c['province'], $c['city'], null, true) !== null) {
                $ready++;
            } else {
                $retry[$key] = $c;
            }
        }
        // A slow city's first lookup finishes upstream after we gave up on it; by now it is quick.
        $missing = [];
        foreach ($retry as $key => $c) {
            if ($zonal->place($c['province'], $c['city'], null, true) !== null) {
                $ready++;
            } else {
                $missing[$key] = $c['city'].', '.$c['province'];
            }
        }

        $withOwn = 0;
        $cityOnly = 0;
        foreach ($barangays as $b) {
            if (isset($missing[mb_strtolower($b->province.'|'.$b->city)])) {
                continue;
            }
            $place = $zonal->place((string) $b->province, (string) $b->city, (string) $b->barangay);
            if ($place === null) {
                continue;
            }
            $place['barangay_stats'] !== null ? $withOwn++ : $cityOnly++;
        }

        $this->info(sprintf(
            'Zonal values ready for %d of %d cities, and %d of %d barangays (%d more show their city\'s figures).',
            $ready, count($cities), $withOwn, $barangays->count(), $cityOnly,
        ));
        if ($missing !== []) {
            $this->line('Not in the BIR tables, or not answering: '.implode('; ', array_slice(array_values($missing), 0, 40)).(count($missing) > 40 ? '; …' : ''));
        }

        return self::SUCCESS;
    }

    /**
     * Effective city (the map pin's, else the picked barangay's) with its public listings, busiest first.
     * The same place semantics as SitemapController::locationCounts.
     */
    private function cities(): Collection
    {
        return DB::table('listings')
            ->join('properties', 'properties.id', '=', 'listings.property_id')
            ->leftJoin('barangays', 'barangays.id', '=', 'properties.address_id')
            ->join('cities', 'cities.id', '=', DB::raw('COALESCE(properties.geo_city_id, barangays.city_id)'))
            ->join('provinces', 'provinces.id', '=', 'cities.province_id')
            ->whereNull('listings.deleted_at')
            ->whereNull('properties.deleted_at')
            ->where('listings.visibility', 'public')
            ->selectRaw('cities.name as city, provinces.name as province, COUNT(*) as total')
            ->groupBy('cities.id', 'cities.name', 'provinces.name')
            ->having('total', '>=', self::MIN_LISTINGS)
            ->orderByDesc('total')
            ->get();
    }

    /** The barangays with a location page: one row per barangay, busiest first. */
    private function barangays(): Collection
    {
        return DB::table('barangay_listing_counts')
            ->where('total', '>=', self::MIN_LISTINGS)
            ->selectRaw('barangay, city, province, MAX(total) as total')
            ->groupBy('barangay_id', 'barangay', 'city', 'province')
            ->orderByDesc('total')
            ->get();
    }
}
