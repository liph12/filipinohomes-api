<?php

namespace App\Support;

use App\Models\SiteUpdate;
use App\Services\TeamLeadershipService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a team leader sees of a "What's new" entry: who in the teams they lead has seen it and pressed "Got it". Only
 * their own members, never anyone else's, and no email addresses: the leader follows up in person.
 *
 * The members are read once per call (a few dozen rows) and the receipts for the whole page of entries in one more
 * query, so the feed does not run a query per card.
 */
final class SiteUpdateTeam
{
    /**
     * The people in the teams this user leads: user_id, name, created_at, is_leader (leads any active team). Active
     * agents only, the same rule as SiteUpdateAudience; the leader is one of them.
     *
     * @return Collection<int, object>
     */
    public static function members(int $leaderUserId): Collection
    {
        $teamIds = app(TeamLeadershipService::class)->getLedTeamIds($leaderUserId);
        if ($teamIds === []) {
            return collect();
        }

        $query = DB::table('team_agents as ta')
            ->join('teams as t', 't.id', '=', 'ta.team_id')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->whereIn('ta.team_id', $teamIds)
            ->where('ta.status', 'active')
            ->where('t.status', 'active')
            ->whereNull('a.deleted_at')
            ->where('a.status', 'active')
            ->where('r.name', 'agent')
            ->groupBy('u.id', 'u.name', 'u.created_at')
            ->selectRaw('u.id as user_id, u.name as name, u.created_at as created_at, MAX(ta.is_leader) as is_leader');

        return LeftCompany::excludeUsers($query, 'u.id')->get();
    }

    /** Whether the entry applies to this member (the entry's audience, and an account that already existed). */
    public static function applies(SiteUpdate $update, object $member): bool
    {
        $audience = SiteUpdate::cleanAudience($update->audience);
        $reaches = in_array('agent', $audience, true)
            || (in_array('team_leader', $audience, true) && (int) $member->is_leader === 1);

        if (! $reaches) {
            return false;
        }

        return $update->published_at === null
            || strtotime((string) $member->created_at) <= $update->published_at->getTimestamp();
    }

    /**
     * Seen / got-it counts out of the people it applies to, for each entry.
     *
     * @param  Collection<int, SiteUpdate>  $updates
     * @return array<int, array{total: int, seen: int, got_it: int}>
     */
    public static function counts(int $leaderUserId, Collection $updates): array
    {
        $members = self::members($leaderUserId);
        $receipts = self::receipts($updates->pluck('id')->all(), $members->pluck('user_id')->all());

        $out = [];
        foreach ($updates as $update) {
            $total = $seen = $gotIt = 0;
            foreach ($members as $member) {
                if (! self::applies($update, $member)) {
                    continue;
                }
                $total++;
                $receipt = $receipts[$update->id][$member->user_id] ?? null;
                $seen += ($receipt?->seen_at !== null) ? 1 : 0;
                $gotIt += ($receipt?->acknowledged_at !== null) ? 1 : 0;
            }
            $out[(int) $update->id] = ['total' => $total, 'seen' => $seen, 'got_it' => $gotIt];
        }

        return $out;
    }

    /**
     * The members this entry applies to, with what each did. Those who have not seen it come first.
     *
     * @param  string|null  $state  not_seen | seen | got_it
     * @return list<array{user_id: int, name: string, seen_at: ?string, got_it_at: ?string}>
     */
    public static function people(int $leaderUserId, SiteUpdate $update, ?string $state = null): array
    {
        $members = self::members($leaderUserId)->filter(fn ($m) => self::applies($update, $m));
        $receipts = self::receipts([$update->id], $members->pluck('user_id')->all())[$update->id] ?? [];

        $rows = $members->map(function ($m) use ($receipts) {
            $r = $receipts[$m->user_id] ?? null;

            return [
                'user_id' => (int) $m->user_id,
                'name' => (string) $m->name,
                'seen_at' => $r?->seen_at ? date('c', strtotime((string) $r->seen_at)) : null,
                'got_it_at' => $r?->acknowledged_at ? date('c', strtotime((string) $r->acknowledged_at)) : null,
            ];
        });

        $rows = match ($state) {
            'not_seen' => $rows->filter(fn ($r) => $r['seen_at'] === null),
            'seen' => $rows->filter(fn ($r) => $r['seen_at'] !== null),
            'got_it' => $rows->filter(fn ($r) => $r['got_it_at'] !== null),
            default => $rows,
        };

        return $rows
            ->sortBy([fn ($a, $b) => ($a['seen_at'] === null ? 0 : 1) <=> ($b['seen_at'] === null ? 0 : 1), fn ($a, $b) => strcasecmp($a['name'], $b['name'])])
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $updateIds
     * @param  list<int>  $userIds
     * @return array<int, array<int, object>> update id => user id => receipt
     */
    private static function receipts(array $updateIds, array $userIds): array
    {
        if ($updateIds === [] || $userIds === []) {
            return [];
        }

        $out = [];
        $rows = DB::table('site_update_receipts')
            ->whereIn('site_update_id', $updateIds)
            ->whereIn('user_id', $userIds)
            ->get(['site_update_id', 'user_id', 'seen_at', 'acknowledged_at']);

        foreach ($rows as $row) {
            $out[(int) $row->site_update_id][(int) $row->user_id] = $row;
        }

        return $out;
    }
}
