<?php

namespace App\Services\Events;

use App\Models\Audit;
use App\Models\User;
use Throwable;

/**
 * The record of the site-wide rule for agents' events being changed (System Settings > "Agents' events"): who, and from
 * what to what. It lands in System Logs (category "system", source "event_settings"), the same row shape as the other
 * settings cards. The two existing helpers do not fit: DigestSettingsAudit only knows the digests' own keys, and
 * McpSwitchAudit is worded for the AI switches.
 *
 * A failure to write it is reported and never stops the change.
 */
final class EventSettingsAudit
{
    public const SOURCE = 'event_settings';

    private const LABEL = 'Agents\' events';

    public static function record(?User $by, string $from, string $to): void
    {
        if ($from === $to) {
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
                'old_values' => ['agent_placement' => $from],
                'new_values' => ['agent_placement' => $to],
                'url' => $request?->fullUrl(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : substr((string) $request->userAgent(), 0, 1000),
                'category' => 'system',
                'source' => self::SOURCE,
                'subject_label' => self::LABEL,
                'user_role' => $by?->role?->name,
                'user_name' => $by?->name,
                'description' => self::LABEL.': where events appear changed from "'.self::words($from).'" to "'.self::words($to).'".',
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function words(string $mode): string
    {
        return $mode === AgentEventPlacement::CHOOSE ? 'agents choose where each event appears' : 'agents\' events appear on their own page only';
    }
}
