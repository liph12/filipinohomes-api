<?php

namespace App\Services\Reports\Digest;

use App\Models\Setting;
use Throwable;

/**
 * The admins' morning email and urgent alerts (System Settings > "Morning brief and alerts"): the brief on or off and the
 * Manila time it goes out, and the alerts on or off. One JSON value in the settings table, like the other digests.
 *
 * Whether anything actually leaves the server is config('digests.send_mode')'s, not this.
 */
final class MorningBriefSettings
{
    public const KEY = 'admin_morning_brief';

    public const DEFAULT_TIME = '07:00';

    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /** @return array{enabled: bool, alerts_enabled: bool, send_time: string} */
    public function settings(): array
    {
        $raw = Setting::get(self::KEY);
        $stored = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'alerts_enabled' => (bool) ($stored['alerts_enabled'] ?? false),
            'send_time' => preg_match(self::TIME, (string) ($stored['send_time'] ?? '')) === 1 ? (string) $stored['send_time'] : self::DEFAULT_TIME,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{enabled: bool, alerts_enabled: bool, send_time: string}
     */
    public function save(array $input): array
    {
        Setting::set(self::KEY, json_encode([
            'enabled' => (bool) ($input['enabled'] ?? false),
            'alerts_enabled' => (bool) ($input['alerts_enabled'] ?? false),
            'send_time' => (string) ($input['send_time'] ?? self::DEFAULT_TIME),
        ]));

        return $this->settings();
    }

    /** The Manila time for the scheduler: static and exception-safe, because routes/console.php evaluates it on every artisan call. */
    public static function sendTime(): string
    {
        try {
            $raw = Setting::get(self::KEY);
            $stored = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            $time = (string) ($stored['send_time'] ?? '');

            return preg_match(self::TIME, $time) === 1 ? $time : self::DEFAULT_TIME;
        } catch (Throwable) {
            return self::DEFAULT_TIME;
        }
    }
}
