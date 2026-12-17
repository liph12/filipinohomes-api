<?php

namespace App\Services\Maps;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Our calls turned into an ESTIMATED dollar figure: each service's calls for a month, less what Google lets through
 * free that month, at the price per 1,000 saved on the page. Worked out when asked, so editing a price re-prices the
 * whole history. It only knows what our own code called, not the bill.
 */
final class MapCost
{
    public const PRICES_KEY = 'maps.prices';

    /** @return array<string, array{price_per_1000: float, free_per_month: int}> */
    public static function prices(): array
    {
        $saved = json_decode((string) Setting::get(self::PRICES_KEY, ''), true);
        $saved = is_array($saved) ? ($saved['services'] ?? []) : [];
        $out = [];

        foreach (MapServices::DEFAULT_PRICES as $service => $default) {
            $mine = is_array($saved[$service] ?? null) ? $saved[$service] : [];
            $out[$service] = [
                'price_per_1000' => isset($mine['price_per_1000']) && is_numeric($mine['price_per_1000']) ? (float) $mine['price_per_1000'] : $default['price_per_1000'],
                'free_per_month' => isset($mine['free_per_month']) && is_numeric($mine['free_per_month']) ? (int) $mine['free_per_month'] : $default['free_per_month'],
            ];
        }

        return $out;
    }

    /** When an admin last checked the prices against Google's list (Y-m-d), or null while they are the starting figures. */
    public static function reviewedOn(): ?string
    {
        $saved = json_decode((string) Setting::get(self::PRICES_KEY, ''), true);
        $on = is_array($saved) ? ($saved['reviewed_on'] ?? null) : null;

        return is_string($on) && $on !== '' ? $on : null;
    }

    /**
     * Month by month, service by service. Rows: ['month' => '2026-12', 'service' => ..., 'calls' => n].
     *
     * @param  iterable<object>  $rows
     * @return array<string, array{calls: int, free: int, billable: int, cost: float}> keyed by "month|service"
     */
    public static function price(iterable $rows, ?array $prices = null): array
    {
        $prices ??= self::prices();
        $out = [];

        foreach ($rows as $row) {
            $key = $row->month.'|'.$row->service;
            $out[$key] = ($out[$key] ?? ['month' => $row->month, 'service' => $row->service, 'calls' => 0, 'free' => 0, 'billable' => 0, 'cost' => 0.0]);
            $out[$key]['calls'] += (int) $row->calls;
        }

        foreach ($out as $key => $line) {
            $p = $prices[$line['service']] ?? ['price_per_1000' => 0.0, 'free_per_month' => 0];
            $free = in_array($line['service'], MapServices::FREE, true) ? $line['calls'] : min($line['calls'], max(0, (int) $p['free_per_month']));
            $billable = max(0, $line['calls'] - $free);
            $out[$key]['free'] = $free;
            $out[$key]['billable'] = $billable;
            $out[$key]['cost'] = round($billable * ((float) $p['price_per_1000']) / 1000, 2);
        }

        return $out;
    }

    /** Calls per month and service between two dates (inclusive). */
    public static function monthly(string $from, string $to): array
    {
        if (! Schema::hasTable('map_usage_days')) {
            return [];
        }

        $month = DB::connection()->getDriverName() === 'sqlite' ? "strftime('%Y-%m', day)" : "DATE_FORMAT(day, '%Y-%m')";

        return DB::table('map_usage_days')
            ->whereBetween('day', [$from, $to])
            ->selectRaw("$month as month, service, SUM(calls) as calls")
            ->groupBy('month', 'service')
            ->get()
            ->all();
    }

    /** The estimated cost of the whole calendar month containing $day (Y-m-d), and its calls. */
    public static function monthEstimate(string $day): array
    {
        $start = substr($day, 0, 7).'-01';
        $end = date('Y-m-t', strtotime($start));
        $lines = self::price(self::monthly($start, $end));

        return [
            'month' => substr($day, 0, 7),
            'cost' => round(array_sum(array_column($lines, 'cost')), 2),
            'calls' => (int) array_sum(array_column($lines, 'calls')),
        ];
    }
}
