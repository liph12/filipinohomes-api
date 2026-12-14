<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One listing on its agent's Promotion Wishlist. See the migration. */
class PromotionWish extends Model
{
    protected $fillable = ['listing_id', 'agent_id'];

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }
}
