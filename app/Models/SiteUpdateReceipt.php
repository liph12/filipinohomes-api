<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What one person did with one "What's new" entry: seen, "Got it", thumbs up, "Try it". Created the first time they see
 * it, never at publish. Not audited: it is the person's own click, and there would be a row per click.
 */
class SiteUpdateReceipt extends Model
{
    protected $table = 'site_update_receipts';

    protected $fillable = ['site_update_id', 'user_id', 'seen_at', 'acknowledged_at', 'liked_at', 'tried_at'];

    protected $casts = [
        'seen_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'liked_at' => 'datetime',
        'tried_at' => 'datetime',
    ];
}
