<?php

namespace App\Services\Agent;

use App\Models\Agent;
use App\Models\Audit;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One System Logs row for something an admin did to an agent's account from the Configure panel (category "agents",
 * source "admin_agent_config"). Names are kept as they were then, so a row still reads right after a rename or a merge.
 *
 * The change writes through the query builder or saveQuietly, so this row is the one record of it (not a second,
 * generic "updated" row beside it). A failed log write never undoes the change.
 */
final class AgentAdminAudit
{
    public const SOURCE = 'admin_agent_config';

    public const EVENTS = [
        'agent_profile_edited', 'email_changed', 'lr_email_changed', 'region_changed', 'listings_transferred',
        'inquiries_transferred', 'accounts_merged', 'signed_out_everywhere', 'sign_in_code_sent',
        'duplicate_dismissed', 'duplicate_restored',
    ];

    /** The short code an admin types in System Logs' search to find every row of one action. */
    public static function batchCode(string $batch): string
    {
        return strtoupper(substr(str_replace('-', '', $batch), 0, 6));
    }

    public static function newBatch(): string
    {
        return (string) Str::uuid();
    }

    public static function nameOf(Agent $agent): string
    {
        $name = trim(implode(' ', array_filter([$agent->first_name, $agent->last_name])));

        return $name !== '' ? $name : (string) ($agent->user?->name ?? 'the agent');
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function record(User $actor, string $event, Agent $agent, string $what, array $old = [], array $new = [], ?string $batch = null): void
    {
        try {
            $request = request();

            Audit::create([
                'user_id' => $actor->id,
                'user_type' => User::class,
                'user_role' => $actor->role?->name,
                'user_name' => $actor->name,
                'event' => $event,
                'category' => 'agents',
                'source' => self::SOURCE,
                'auditable_type' => Agent::class,
                'auditable_id' => $agent->id,
                'subject_label' => self::nameOf($agent),
                'description' => sprintf('%s %s for %s%s', $actor->name, $what, self::nameOf($agent), $batch === null ? '' : ' · action '.self::batchCode($batch)),
                'old_values' => $old,
                'new_values' => $batch === null ? $new : $new + ['batch' => $batch],
                'url' => $request?->fullUrl(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request === null ? null : substr((string) $request->userAgent(), 0, 1000),
            ]);
        } catch (Throwable $e) {
            Log::warning('Agent config audit write failed', ['event' => $event, 'agent_id' => $agent->id, 'error' => $e->getMessage()]);
        }
    }
}
