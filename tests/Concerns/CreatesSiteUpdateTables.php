<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * The "What's new" tables as the migration leaves them, plus builders for an entry and its receipt.
 *
 * Needs the executive fixture's users, roles, agents and teams (createExecutiveReportTables) built first. Rows go in
 * through DB::table, never the models, so a fixture writes no `audits` rows.
 */
trait CreatesSiteUpdateTables
{
    protected function createSiteUpdateTables(): void
    {
        (require database_path('migrations/2026_12_14_000001_create_site_updates_tables.php'))->up();
    }

    /** An entry. Published an hour ago for agents unless the options say otherwise. Returns its id. */
    protected function makeSiteUpdate(array $o = []): int
    {
        static $n = 0;
        $n++;

        $now = now()->toDateTimeString();
        $status = $o['status'] ?? 'published';

        $row = array_merge([
            'slug' => "update-{$n}",
            'title' => "Update {$n}",
            'summary' => "What changed in update {$n}.",
            'what_changed' => 'A button moved.',
            'where_to_find' => 'My Listings',
            'what_to_do' => 'Nothing.',
            'kind' => 'new',
            'area' => 'listings',
            'audience' => ['agent'],
            'show_popup' => true,
            'is_pinned' => false,
            'status' => $status,
            'published_at' => $status === 'published' ? now()->subHour()->toDateTimeString() : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $o);

        $row['audience'] = json_encode($row['audience']);
        $row['show_popup'] = (int) $row['show_popup'];
        $row['is_pinned'] = (int) $row['is_pinned'];

        return DB::table('site_updates')->insertGetId($row);
    }

    /** A picture on an entry. */
    protected function makeSiteUpdateImage(int $updateId, array $o = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('site_update_images')->insertGetId(array_merge([
            'site_update_id' => $updateId,
            'kind' => 'highlight',
            'admin_only' => 0,
            'image_url' => 'https://cdn.example.com/u/'.$updateId.'.webp',
            'thumb_url' => 'https://cdn.example.com/u/'.$updateId.'-480.webp',
            'alt' => 'The changed button, outlined.',
            'caption' => null,
            'sort_order' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $o));
    }

    protected function makeReceipt(int $updateId, int $userId, array $o = []): int
    {
        $now = now()->toDateTimeString();

        return DB::table('site_update_receipts')->insertGetId(array_merge([
            'site_update_id' => $updateId,
            'user_id' => $userId,
            'seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $o));
    }
}
