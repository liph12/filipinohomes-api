<?php

namespace App\Services\TeamSecretary;

use App\Models\Audit;
use App\Models\Team;
use App\Models\TeamSecretary;
use App\Models\User;
use Throwable;

/**
 * The System Logs record of a team secretary seat changing: invited, resent, cancelled, accepted, removed, and the
 * master switch. A failure to write the row is reported and never stops the change itself.
 */
final class TeamSecretaryAudit
{
    public const CATEGORY = 'team_secretaries';

    public static function record(?User $by, string $event, ?TeamSecretary $seat, string $description, array $extra = [], string $source = 'team_secretaries'): void
    {
        try {
            $request = request();
            $team = $seat === null ? null : Team::query()->whereKey($seat->team_id)->value('name');

            Audit::query()->create([
                'event' => $event,
                'auditable_type' => $seat === null ? null : TeamSecretary::class,
                'auditable_id' => $seat?->id,
                'user_type' => $by === null ? null : User::class,
                'user_id' => $by?->id,
                'old_values' => null,
                'new_values' => $extra === [] ? null : $extra,
                'url' => $request?->fullUrl(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : substr((string) $request->userAgent(), 0, 1000),
                'category' => self::CATEGORY,
                'source' => $source,
                'subject_label' => $seat === null ? 'Team secretaries' : $seat->name.($team ? ' · '.$team : ''),
                'user_role' => $by?->role?->name,
                'user_name' => $by?->name,
                'description' => $description,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
