<?php

namespace App\Services\Maps;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The monthly budget for what OUR code is estimated to spend on Google Maps, the levels that email the admins, and the
 * unusual-day test. It measures our own counts, not Google's bill, and cannot stop anyone else using the key.
 * A budget of 0 means off, which is how it starts.
 */
final class MapBudget
{
    public const KEY = 'maps.budget';

    public const SENT_KEY = 'maps.budget_alerts';

    /** A day must also have at least this many calls before it can be called unusual. */
    public const SPIKE_MIN_CALLS = 500;

    /** @return array{monthly_usd: float, levels: list<int>, spike_factor: float, switch_at_limit: bool} */
    public static function config(): array
    {
        $saved = json_decode((string) Setting::get(self::KEY, ''), true);
        $saved = is_array($saved) ? $saved : [];
        $levels = array_values(array_unique(array_filter(array_map('intval', (array) ($saved['levels'] ?? [50, 80, 100])), fn (int $l) => $l >= 1 && $l <= 300)));
        sort($levels);

        return [
            'monthly_usd' => isset($saved['monthly_usd']) && is_numeric($saved['monthly_usd']) ? max(0.0, (float) $saved['monthly_usd']) : 0.0,
            'levels' => $levels === [] ? [50, 80, 100] : $levels,
            'spike_factor' => isset($saved['spike_factor']) && is_numeric($saved['spike_factor']) ? max(1.5, (float) $saved['spike_factor']) : 3.0,
            'switch_at_limit' => (bool) ($saved['switch_at_limit'] ?? false),
        ];
    }

    public static function save(array $config): void
    {
        Setting::set(self::KEY, json_encode($config));
    }

    /** @return array{month: string, cost: float, calls: int, budget: float, pct: ?float} */
    public static function state(?string $today = null): array
    {
        $today ??= now('Asia/Manila')->toDateString();
        $month = MapCost::monthEstimate($today);
        $budget = self::config()['monthly_usd'];

        return $month + ['budget' => $budget, 'pct' => $budget > 0 ? round($month['cost'] / $budget * 100, 1) : null];
    }

    /** What has been emailed already: {month, levels: [..], spike_day}. A new month starts clean. */
    public static function sent(?string $month = null): array
    {
        $month ??= now('Asia/Manila')->format('Y-m');
        $saved = json_decode((string) Setting::get(self::SENT_KEY, ''), true);
        $saved = is_array($saved) ? $saved : [];

        return [
            'month' => $month,
            'levels' => ($saved['month'] ?? null) === $month ? array_map('intval', (array) ($saved['levels'] ?? [])) : [],
            'spike_day' => is_string($saved['spike_day'] ?? null) ? $saved['spike_day'] : null,
        ];
    }

    public static function markSent(array $sent): void
    {
        Setting::set(self::SENT_KEY, json_encode($sent));
    }

    /**
     * Is today far above the last 14 days? Counts only calls that cost money (not the free OpenStreetMap lookups).
     *
     * @return array{today: int, average: float, factor: float, unusual: bool}
     */
    public static function spike(?string $today = null): array
    {
        $today ??= now('Asia/Manila')->toDateString();
        $factor = self::config()['spike_factor'];
        $out = ['today' => 0, 'average' => 0.0, 'factor' => $factor, 'unusual' => false];

        if (! Schema::hasTable('map_usage_days')) {
            return $out;
        }

        $paid = fn () => DB::table('map_usage_days')->whereNotIn('service', MapServices::FREE);
        $out['today'] = (int) $paid()->where('day', $today)->sum('calls');
        $from = date('Y-m-d', strtotime($today.' -14 days'));
        $before = date('Y-m-d', strtotime($today.' -1 day'));
        $out['average'] = round(((int) $paid()->whereBetween('day', [$from, $before])->sum('calls')) / 14, 1);
        $out['unusual'] = $out['today'] >= self::SPIKE_MIN_CALLS && $out['today'] > $factor * max($out['average'], 1);

        return $out;
    }
}
