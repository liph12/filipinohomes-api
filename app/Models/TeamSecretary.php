<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A secretary a team leader added to their team. See App\Support\TeamSecretaries for the rules around it.
 * Deliberately not audited through the model observers: the service writes its own, named System Logs rows.
 */
class TeamSecretary extends Model
{
    public const INVITED = 'invited';
    public const ACTIVE = 'active';
    public const EXPIRED = 'expired';
    public const CANCELLED = 'cancelled';
    public const REMOVED = 'removed';

    /** The statuses that hold the email's one live seat. */
    public const LIVE = [self::INVITED, self::ACTIVE];

    protected $table = 'team_secretaries';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
