<?php

namespace App\Services\Reports\Digest;

use App\Models\Setting;
use App\Support\OfficeRegionMap;
use Throwable;

/**
 * The daily inquiry summary's settings (System Settings > "Daily inquiry summary"), kept as one JSON value in the
 * settings table like the website analytics report's: on or off, the Manila time it goes out, and the addresses an admin
 * adds to a region on top of its secretaries (an office mailbox, or a region that has no secretary account yet).
 *
 * Whether anything actually leaves the server is config('digests.send_mode')'s, not this.
 */
final class InquirySummarySettings
{
    public const KEY = 'inquiry_day_summary';

    public const DEFAULT_TIME = '07:00';

    /** The most extra addresses one region may carry. */
    public const MAX_EXTRA = 10;

    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /** @return array{enabled: bool, send_time: string, team_leaders: bool, extra_recipients: array<string, list<string>>} */
    public function settings(): array
    {
        $raw = Setting::get(self::KEY);
        $stored = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'send_time' => preg_match(self::TIME, (string) ($stored['send_time'] ?? '')) === 1 ? (string) $stored['send_time'] : self::DEFAULT_TIME,
            // Team leaders are on unless an admin turned them off: the master switch above is the one that starts the emails.
            'team_leaders' => (bool) ($stored['team_leaders'] ?? true),
            'extra_recipients' => self::cleanExtra((array) ($stored['extra_recipients'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{enabled: bool, send_time: string, team_leaders: bool, extra_recipients: array<string, list<string>>}
     */
    public function save(array $input): array
    {
        Setting::set(self::KEY, json_encode([
            'enabled' => (bool) ($input['enabled'] ?? false),
            'send_time' => (string) ($input['send_time'] ?? self::DEFAULT_TIME),
            'team_leaders' => (bool) ($input['team_leaders'] ?? true),
            'extra_recipients' => self::cleanExtra((array) ($input['extra_recipients'] ?? [])),
        ]));

        return $this->settings();
    }

    /**
     * The Manila time for the scheduler. Static and exception-safe on purpose: routes/console.php evaluates it on every
     * artisan invocation, so a missing database (a fresh clone, a migration half way) must fall back, not break artisan.
     */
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

    /**
     * Only the 13 office regions, only addresses that are addresses, lower-cased, no duplicates, at most MAX_EXTRA a region.
     *
     * @param  array<array-key, mixed>  $extra
     * @return array<string, list<string>>
     */
    public static function cleanExtra(array $extra): array
    {
        $out = [];

        foreach ($extra as $region => $emails) {
            if (! is_string($region) || ! OfficeRegionMap::isValid($region)) {
                continue;
            }

            $clean = array_values(array_unique(array_filter(
                array_map(fn (mixed $email): string => strtolower(trim((string) $email)), (array) $emails),
                fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            )));

            if ($clean !== []) {
                $out[$region] = array_slice($clean, 0, self::MAX_EXTRA);
            }
        }

        return $out;
    }
}
