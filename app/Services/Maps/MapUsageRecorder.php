<?php

namespace App\Services\Maps;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Counts a Google Maps call. One row per day (Manila), service, part of the site, audience, side and outcome, with the
 * count added to it. It never throws: a counting problem must not break a map, a listing save or a lookup, and while the
 * table is not migrated yet it does nothing, so the deploy order does not matter.
 */
final class MapUsageRecorder
{
    private static ?bool $ready = null;

    public static function hit(string $service, string $feature = 'other', string $audience = 'system', string $side = 'server', string $outcome = 'ok', int $calls = 1): void
    {
        $service = MapServices::service($service);
        if ($service === null || $calls < 1) {
            return;
        }

        try {
            if (! self::ready()) {
                return;
            }

            $key = [
                'day' => now('Asia/Manila')->toDateString(),
                'service' => $service,
                'feature' => MapServices::feature($feature),
                'audience' => MapServices::audience($audience),
                'side' => in_array($side, MapServices::SIDES, true) ? $side : 'server',
                'outcome' => in_array($outcome, MapServices::OUTCOMES, true) ? $outcome : 'ok',
            ];

            if (DB::table('map_usage_days')->where($key)->increment('calls', $calls, ['updated_at' => now()]) > 0) {
                return;
            }

            try {
                DB::table('map_usage_days')->insert($key + ['calls' => $calls, 'created_at' => now(), 'updated_at' => now()]);
            } catch (QueryException) {
                // Another request made the row a moment ago: add to it.
                DB::table('map_usage_days')->where($key)->increment('calls', $calls, ['updated_at' => now()]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Forget the "table exists" answer (tests create and drop it). */
    public static function reset(): void
    {
        self::$ready = null;
    }

    private static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('map_usage_days');
    }
}
