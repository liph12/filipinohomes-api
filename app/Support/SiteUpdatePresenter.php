<?php

namespace App\Support;

use App\Models\SiteUpdate;
use App\Models\SiteUpdateImage;

/**
 * How a "What's new" entry leaves the API. Two shapes and no shared builder, on purpose: the reader's shape is built from
 * a short list of fields, so a column added to the table later (the internal notes were the first) is not sent to an
 * agent by default. A field goes to agents only when it is named in forReader().
 */
final class SiteUpdatePresenter
{
    /**
     * An entry as a reader (agent, secretary, or an admin reading as one) sees it. No internal notes, no admin-only
     * pictures, no audience, no status.
     *
     * @param  array{seen?: bool, got_it?: bool, liked?: bool, tried?: bool}  $me
     */
    public static function forReader(SiteUpdate $update, array $me = []): array
    {
        return [
            'id' => (int) $update->id,
            'slug' => $update->slug,
            'title' => $update->title,
            'summary' => $update->summary,
            'what_changed' => $update->what_changed,
            'where_to_find' => $update->where_to_find,
            'what_to_do' => $update->what_to_do,
            'kind' => $update->kind,
            'area' => $update->area,
            'is_pinned' => (bool) $update->is_pinned,
            'show_popup' => (bool) $update->show_popup,
            'try_path' => $update->try_path,
            'feature_key' => $update->feature_key,
            'published_at' => $update->published_at?->toIso8601String(),
            'likes_count' => (int) $update->likes_count,
            'images' => $update->images
                ->reject(fn (SiteUpdateImage $image) => $image->admin_only)
                ->map(fn (SiteUpdateImage $image) => self::image($image))
                ->values()
                ->all(),
            'me' => [
                'seen' => (bool) ($me['seen'] ?? false),
                'got_it' => (bool) ($me['got_it'] ?? false),
                'liked' => (bool) ($me['liked'] ?? false),
                'tried' => (bool) ($me['tried'] ?? false),
            ],
        ];
    }

    /** An entry as an admin manages it: everything, including the internal notes and the admin-only pictures. */
    public static function forAdmin(SiteUpdate $update): array
    {
        return [
            'id' => (int) $update->id,
            'slug' => $update->slug,
            'title' => $update->title,
            'summary' => $update->summary,
            'what_changed' => $update->what_changed,
            'where_to_find' => $update->where_to_find,
            'what_to_do' => $update->what_to_do,
            'kind' => $update->kind,
            'area' => $update->area,
            'audience' => SiteUpdate::cleanAudience($update->audience),
            'show_popup' => (bool) $update->show_popup,
            'is_pinned' => (bool) $update->is_pinned,
            'status' => $update->status,
            'published_at' => $update->published_at?->toIso8601String(),
            'try_path' => $update->try_path,
            'feature_key' => $update->feature_key,
            'internal_notes' => $update->internal_notes,
            'import_key' => $update->import_key,
            'likes_count' => (int) $update->likes_count,
            'created_by' => $update->created_by,
            'updated_by' => $update->updated_by,
            'created_at' => $update->created_at?->toIso8601String(),
            'updated_at' => $update->updated_at?->toIso8601String(),
            'images' => $update->images->map(fn (SiteUpdateImage $image) => self::image($image) + ['admin_only' => (bool) $image->admin_only])->values()->all(),
        ];
    }

    private static function image(SiteUpdateImage $image): array
    {
        return [
            'id' => (int) $image->id,
            'kind' => $image->kind,
            'image_url' => $image->image_url,
            'thumb_url' => $image->thumb_url,
            'width' => $image->width,
            'height' => $image->height,
            'alt' => $image->alt,
            'caption' => $image->caption,
        ];
    }
}
