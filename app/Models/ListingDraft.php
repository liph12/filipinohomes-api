<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A prepared listing: what Claude read from a photo, kept for the agent who asked to finish on the
 * website (docs/mcp.md, "Prepared listings"). It is not a listing and nothing public can reach it.
 *
 * Only App\Services\ListingDrafts\DraftWriter writes it, so that every change to one, and every rule
 * about what may change, is in one place.
 */
class ListingDraft extends Model
{
    public const OPEN = 'open';

    /** The website is creating the listing from it right now. */
    public const PUBLISHING = 'publishing';

    public const PUBLISHED = 'published';

    public const DISCARDED = 'discarded';

    public const EXPIRED = 'expired';

    /** How long the website's claim on a draft (while it creates the listing) holds before another request may take over. */
    public const CLAIM_SECONDS = 120;

    protected $fillable = [
        'public_id', 'user_id', 'agent_id', 'client_brief_id', 'source', 'mcp_key_id', 'mcp_connection_id', 'payload', 'title', 'notes',
        'missing', 'content_hash', 'revisions', 'status', 'claimed_at', 'claim_token', 'listing_id', 'expires_at', 'published_at', 'discarded_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'missing' => 'array',
        'revisions' => 'integer',
        'claimed_at' => 'datetime',
        'expires_at' => 'datetime',
        'published_at' => 'datetime',
        'discarded_at' => 'datetime',
    ];

    /**
     * The ones that can still be finished: not past their end, and open, or claimed by a request that has been
     * gone longer than a claim holds (it died, so the draft is the agent's again).
     *
     * @param  Builder<ListingDraft>  $query
     * @return Builder<ListingDraft>
     */
    public function scopeFinishable(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now())->where(fn (Builder $either) => $either
            ->where('status', self::OPEN)
            ->orWhere(fn (Builder $claimed) => $claimed->where('status', self::PUBLISHING)
                ->where(fn (Builder $old) => $old->whereNull('claimed_at')->orWhere('claimed_at', '<=', now()->subSeconds(self::CLAIM_SECONDS)))));
    }

    /** Whether it can still be finished (see scopeFinishable). */
    public function isOpen(): bool
    {
        if (! $this->expires_at->isFuture()) {
            return false;
        }

        return $this->status === self::OPEN || $this->hasLapsedClaim();
    }

    /** Claimed by a request that has been gone longer than a claim holds. */
    public function hasLapsedClaim(): bool
    {
        return $this->status === self::PUBLISHING
            && ($this->claimed_at === null || $this->claimed_at->lte(now()->subSeconds(self::CLAIM_SECONDS)));
    }
}
