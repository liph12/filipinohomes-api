<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change Claude prepared for a person to confirm on the website (docs/mcp.md, "Changes"): what was ASKED for,
 * never what happened. Only App\Services\AiActions\PendingActions writes it, so every rule about what may change
 * and when is in one place.
 */
class McpPendingAction extends Model
{
    public const PENDING = 'pending';

    /** A confirm holds it right now. */
    public const EXECUTING = 'executing';

    public const DONE = 'done';

    public const DECLINED = 'declined';

    public const EXPIRED = 'expired';

    /** A newer one for the same record replaced it. */
    public const SUPERSEDED = 'superseded';

    public const FAILED = 'failed';

    /** How long a confirm's claim on an action holds before another request may take over (it died). */
    public const CLAIM_SECONDS = 120;

    protected $fillable = [
        'public_id', 'user_id', 'role', 'kind', 'record_type', 'record_id', 'payload', 'fingerprint', 'ai', 'mcp_key_id',
        'mcp_connection_id', 'status', 'claimed_at', 'claim_token', 'result', 'error', 'expires_at', 'decided_at', 'executed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'result' => 'array',
        'claimed_at' => 'datetime',
        'expires_at' => 'datetime',
        'decided_at' => 'datetime',
        'executed_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Waiting for the person: pending and not past its end.
     *
     * @param  Builder<McpPendingAction>  $query
     * @return Builder<McpPendingAction>
     */
    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where('status', self::PENDING)->where(fn (Builder $open) => $open->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** Whether it can still be confirmed, declined or used: pending, and not past its end. */
    public function isWaiting(): bool
    {
        return $this->status === self::PENDING && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
