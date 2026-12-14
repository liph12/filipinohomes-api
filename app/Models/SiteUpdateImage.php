<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A picture on a "What's new" entry. URLs are computed once at upload time and stored absolute next to the s3_key
 * (the gallery convention). Not audited on its own: the entry's save is.
 */
class SiteUpdateImage extends Model
{
    public const KINDS = ['highlight', 'before', 'after', 'plain'];

    protected $table = 'site_update_images';

    protected $fillable = [
        'site_update_id', 'kind', 'admin_only', 'image_url', 'thumb_url', 's3_key', 'width', 'height', 'alt', 'caption',
        'sort_order', 'source_hash',
    ];

    protected $casts = [
        'admin_only' => 'boolean',
        'width' => 'integer',
        'height' => 'integer',
        'sort_order' => 'integer',
    ];

    public function siteUpdate(): BelongsTo
    {
        return $this->belongsTo(SiteUpdate::class, 'site_update_id');
    }
}
