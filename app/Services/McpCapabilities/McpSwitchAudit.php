<?php

namespace App\Services\McpCapabilities;

use App\Models\Audit;
use App\Models\User;
use Throwable;

/**
 * The record of a switch under System Settings > AI access being moved: who, which switch, from what to what. It
 * lands in System Logs (category "system"), where an admin looks for what changed and who changed it.
 *
 * A failure to write it is reported and never stops the change: the switch is what the admin asked for.
 */
final class McpSwitchAudit
{
    private const LABELS = ['off' => 'Off', 'admins' => 'Admins only', 'on' => 'Everyone'];

    public static function record(?User $by, string $what, string $key, string $from, string $to): void
    {
        try {
            $request = request();
            $from = self::LABELS[$from] ?? $from;
            $to = self::LABELS[$to] ?? $to;

            Audit::query()->create([
                'event' => 'updated',
                'auditable_type' => null,
                'auditable_id' => null,
                'user_type' => $by === null ? null : User::class,
                'user_id' => $by?->id,
                'old_values' => ['setting' => $key, 'mode' => $from],
                'new_values' => ['setting' => $key, 'mode' => $to],
                'url' => $request?->fullUrl(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : substr((string) $request->userAgent(), 0, 1000),
                'category' => 'system',
                'source' => 'mcp_switch',
                'subject_label' => 'AI access: '.$what,
                'user_role' => $by?->role?->name,
                'user_name' => $by?->name,
                'description' => '"'.$what.'" for AI assistants was moved from '.$from.' to '.$to.'.',
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
