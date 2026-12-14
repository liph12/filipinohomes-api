<?php

namespace App\Support;

use App\Models\SiteUpdate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind an entry, and the people behind the numbers. Both come from SiteUpdateAudience::people() joined to
 * the receipts, so "seen 412 of 6,060" and the list of the 5,648 who have not are the same population by construction.
 */
final class SiteUpdateStats
{
    /** @return array{audience: int, seen: int, got_it: int, liked: int, tried: int} */
    public static function for(SiteUpdate $update): array
    {
        $row = self::joined($update)->select(DB::raw(
            'COUNT(*) as audience,'
            .' COALESCE(SUM(CASE WHEN sr.seen_at IS NOT NULL THEN 1 ELSE 0 END), 0) as seen,'
            .' COALESCE(SUM(CASE WHEN sr.acknowledged_at IS NOT NULL THEN 1 ELSE 0 END), 0) as got_it,'
            .' COALESCE(SUM(CASE WHEN sr.liked_at IS NOT NULL THEN 1 ELSE 0 END), 0) as liked,'
            .' COALESCE(SUM(CASE WHEN sr.tried_at IS NOT NULL THEN 1 ELSE 0 END), 0) as tried'
        ))->first();

        return [
            'audience' => (int) $row->audience,
            'seen' => (int) $row->seen,
            'got_it' => (int) $row->got_it,
            'liked' => (int) $row->liked,
            'tried' => (int) $row->tried,
        ];
    }

    /**
     * The people list: user_id, name, email, role and what each did. Those who have not seen it come first.
     *
     * @param  string|null  $state  not_seen | seen | got_it | liked | tried
     * @param  list<int>|null  $agentIds  narrow to these agents (a team)
     */
    public static function people(SiteUpdate $update, ?string $state = null, ?string $q = null, ?array $agentIds = null): Builder
    {
        $query = self::joined($update)->select(
            'u.id as user_id', 'u.name', 'u.email', 'r.name as role',
            'sr.seen_at', 'sr.acknowledged_at as got_it_at', 'sr.liked_at', 'sr.tried_at',
        );

        if ($agentIds !== null) {
            SiteUpdateAudience::onlyAgents($query, $agentIds);
        }

        match ($state) {
            'not_seen' => $query->whereNull('sr.seen_at'),
            'seen' => $query->whereNotNull('sr.seen_at'),
            'got_it' => $query->whereNotNull('sr.acknowledged_at'),
            'liked' => $query->whereNotNull('sr.liked_at'),
            'tried' => $query->whereNotNull('sr.tried_at'),
            default => null,
        };

        if ($q !== null && trim($q) !== '') {
            $like = '%'.addcslashes(trim($q), '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('u.name', 'like', $like)->orWhere('u.email', 'like', $like));
        }

        return $query->orderByRaw('CASE WHEN sr.seen_at IS NULL THEN 0 ELSE 1 END')->orderBy('u.name')->orderBy('u.id');
    }

    private static function joined(SiteUpdate $update): Builder
    {
        return SiteUpdateAudience::people($update)->leftJoin('site_update_receipts as sr', function ($join) use ($update) {
            $join->on('sr.user_id', '=', 'u.id')->where('sr.site_update_id', '=', $update->id);
        });
    }
}
