<?php

namespace App\Services\Maps;

use App\Models\Audit;
use App\Models\User;
use Throwable;

/**
 * Every change to the map provider, its budget, prices, bills and the key check, as a System Logs row (category
 * "system", source "map_provider"). Switches the website makes by itself have no person: they are written as
 * "System". A failure to write the row is reported and never stops the change.
 */
final class MapProviderAudit
{
    public const SOURCE = 'map_provider';

    private const LABEL = 'Listing Map Provider';

    public static function record(?User $by, string $event, string $description, array $old = [], array $new = [], ?string $systemName = null): void
    {
        try {
            $request = request();

            Audit::query()->create([
                'event' => $event,
                'auditable_type' => null,
                'auditable_id' => null,
                'user_type' => $by === null ? null : User::class,
                'user_id' => $by?->id,
                'old_values' => $old,
                'new_values' => $new,
                'url' => $request?->fullUrl(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : substr((string) $request->userAgent(), 0, 1000),
                'category' => 'system',
                'source' => self::SOURCE,
                'subject_label' => self::LABEL,
                'user_role' => $by?->role?->name,
                'user_name' => $by?->name ?? $systemName ?? 'System',
                'description' => $description,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
