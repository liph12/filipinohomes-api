<?php

namespace App\Services\Reports\Digest;

use App\Models\Audit;
use App\Models\User;
use App\Support\OfficeRegionMap;
use Throwable;

/**
 * The record of a digest's settings being changed (System Settings > "Daily inquiry summary", "Morning brief and alerts"): who,
 * and what: switched on or off, the time, and above all which addresses were added to or taken off which region, since an
 * address on a region's list receives the names of its clients every morning. It lands in System Logs (category "system").
 *
 * A failure to write it is reported and never stops the change.
 */
final class DigestSettingsAudit
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public static function record(?User $by, string $label, string $source, array $before, array $after): void
    {
        $changes = self::changes($before, $after);

        if ($changes === []) {
            return;
        }

        try {
            $request = request();

            Audit::query()->create([
                'event' => 'updated',
                'auditable_type' => null,
                'auditable_id' => null,
                'user_type' => $by === null ? null : User::class,
                'user_id' => $by?->id,
                'old_values' => $before,
                'new_values' => $after,
                'url' => $request?->fullUrl(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : substr((string) $request->userAgent(), 0, 1000),
                'category' => 'system',
                'source' => $source,
                'subject_label' => $label,
                'user_role' => $by?->role?->name,
                'user_name' => $by?->name,
                'description' => mb_substr($label.': '.implode('; ', $changes).'.', 0, 480),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * What differs, in words.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    public static function changes(array $before, array $after): array
    {
        $out = [];

        foreach (['enabled' => 'sending', 'alerts_enabled' => 'urgent alerts', 'team_leaders' => 'summaries to team leaders'] as $key => $words) {
            if (array_key_exists($key, $after) && ($before[$key] ?? false) !== $after[$key]) {
                $out[] = $words.' turned '.($after[$key] ? 'on' : 'off');
            }
        }

        if (array_key_exists('send_time', $after) && ($before['send_time'] ?? null) !== $after['send_time']) {
            $out[] = 'time changed from '.($before['send_time'] ?? '?').' to '.$after['send_time'].' Manila time';
        }

        if (array_key_exists('extra_recipients', $after)) {
            $was = (array) ($before['extra_recipients'] ?? []);
            $now = (array) $after['extra_recipients'];

            foreach (array_unique([...array_keys($was), ...array_keys($now)]) as $region) {
                $label = OfficeRegionMap::isValid((string) $region) ? OfficeRegionMap::label((string) $region) : (string) $region;

                foreach (array_diff((array) ($now[$region] ?? []), (array) ($was[$region] ?? [])) as $email) {
                    $out[] = "added {$email} to {$label}";
                }

                foreach (array_diff((array) ($was[$region] ?? []), (array) ($now[$region] ?? [])) as $email) {
                    $out[] = "removed {$email} from {$label}";
                }
            }
        }

        return $out;
    }
}
