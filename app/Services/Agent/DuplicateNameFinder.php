<?php

namespace App\Services\Agent;

use App\Services\LeuterioreRealty\LrApiService;
use App\Support\LrFireSchema;
use App\Support\NameKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts that share a first + last name, with what Leuterio Realty says about each address, and which one to keep.
 *
 * Grouping is done here rather than in SQL: the key strips punctuation, accents, initials and suffixes, which MySQL can
 * only do with REGEXP_REPLACE (the SQLite tests cannot), and a GROUP BY on an expression scans the table either way.
 * Around 8,000 narrow rows load in well under a second.
 */
class DuplicateNameFinder
{
    public const STATUS_FILTERS = ['active', 'deactivated', 'inactive', 'terminated', 'resigned'];

    /** The columns the table can sort by (a group's numbers, see build() 'stats'). */
    public const SORTS = ['name', 'accounts', 'in_lr', 'legacy', 'listings', 'last_online'];

    /**
     * @param  array{q?: ?string, no_lr_link?: bool, under_fire?: bool, has_listings?: bool, legacy?: bool, status?: list<string>, view?: string, sort?: ?string, dir?: ?string}  $filters
     * @return array{groups: list<array<string, mixed>>, total_groups: int, total_accounts: int, dismissed_groups: int}
     */
    public function groups(array $filters = []): array
    {
        $all = $this->build();
        $view = ($filters['view'] ?? 'open') === 'dismissed' ? 'dismissed' : 'open';

        $dismissedCount = count(array_filter($all, fn ($g) => $g['dismissed']));
        $groups = array_values(array_filter($all, fn ($g) => $view === 'dismissed' ? $g['dismissed'] : ! $g['dismissed']));
        $groups = array_values(array_filter($groups, fn ($g) => $this->matches($g, $filters)));

        $sort = in_array($filters['sort'] ?? null, self::SORTS, true) ? $filters['sort'] : null;
        $dir = ($filters['dir'] ?? null) === 'asc' ? 1 : -1;

        usort($groups, function ($a, $b) use ($sort, $dir) {
            if ($sort !== null) {
                // The chosen column first (the direction is the caller's), then the name A-Z so equal rows keep a stable order.
                $va = $this->sortValue($a, $sort);
                $vb = $this->sortValue($b, $sort);
                if ($va !== $vb) {
                    return ($va <=> $vb) * $dir;
                }

                return $a['label'] <=> $b['label'];
            }

            return [$a['needs_attention'] ? 0 : 1, -count($a['accounts']), $a['label']]
                <=> [$b['needs_attention'] ? 0 : 1, -count($b['accounts']), $b['label']];
        });

        return [
            'groups' => $groups,
            'total_groups' => count($groups),
            'total_accounts' => array_sum(array_map(fn ($g) => count($g['accounts']), $groups)),
            'dismissed_groups' => $dismissedCount,
        ];
    }

    /** @param array<string, mixed> $g */
    private function sortValue(array $g, string $sort): int|string
    {
        return match ($sort) {
            'name' => $g['label'],
            'accounts' => $g['stats']['accounts'],
            'in_lr' => $g['stats']['passing'],
            'legacy' => $g['stats']['legacy'],
            'listings' => $g['stats']['listings'],
            'last_online' => $g['stats']['last_online_at'] ? (int) strtotime($g['stats']['last_online_at']) : 0,
        };
    }

    /** The name key of one live agent, null when it has no usable first + last name. */
    public function keyOf(object $agent): ?string
    {
        return NameKey::of($agent->first_name ?? null, $agent->last_name ?? null);
    }

    /** @return list<array<string, mixed>> */
    private function build(): array
    {
        $fire = LrFireSchema::columnsReady();
        $hasTeamName = Schema::hasColumn('agents', 'lr_team_name');

        $select = [
            'a.id', 'a.first_name', 'a.middle_name', 'a.last_name', 'a.suffix', 'a.status', 'a.lr_email',
            'u.email as login_email', 'u.created_at as user_created_at', 'u.last_online_at',
            'a.lr_employment_lookup', 'a.lr_employment_status', 'a.lr_employment_checked_at',
        ];
        if ($fire) {
            array_push($select, 'a.lr_fire_certificates', 'a.lr_role_id');
        }
        if ($hasTeamName) {
            $select[] = 'a.lr_team_name';
        }

        $buckets = [];
        DB::table('agents as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereNull('a.deleted_at')
            ->where('u.role_id', 2)
            ->orderBy('a.id')
            ->select($select)
            ->chunk(2000, function ($rows) use (&$buckets) {
                foreach ($rows as $row) {
                    $key = NameKey::of($row->first_name, $row->last_name);
                    if ($key !== null) {
                        $buckets[$key][] = $row;
                    }
                }
            });

        $buckets = array_filter($buckets, fn ($rows) => count($rows) > 1);
        if ($buckets === []) {
            return [];
        }

        $ids = [];
        foreach ($buckets as $rows) {
            foreach ($rows as $r) {
                $ids[] = (int) $r->id;
            }
        }

        $listings = DB::table('listings')->whereIn('agent_id', $ids)->whereNull('deleted_at')
            ->groupBy('agent_id')->selectRaw('agent_id, COUNT(*) as c')->pluck('c', 'agent_id');
        $teams = Schema::hasTable('team_agents')
            ? DB::table('team_agents as ta')->join('teams as t', 't.id', '=', 'ta.team_id')
                ->whereIn('ta.agent_id', $ids)->pluck('t.name', 'ta.agent_id')
            : collect();
        $dismissed = $this->dismissedPairs($ids);

        $gate = Carbon::parse((string) config('agent_duplicates.lr_gate_at'));
        $out = [];

        foreach ($buckets as $key => $rows) {
            $accounts = [];
            foreach ($rows as $r) {
                $accounts[] = $this->account($r, (int) ($listings[$r->id] ?? 0), $teams[$r->id] ?? ($r->lr_team_name ?? null), $gate, $fire);
            }

            [$keeperId, $reason, $weak] = $this->keeper($accounts);
            foreach ($accounts as &$a) {
                $a['suggested_keeper'] = $a['agent_id'] === $keeperId;
            }
            unset($a);

            $pairs = 0;
            $hidden = 0;
            $batches = [];
            $n = count($accounts);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $pairs++;
                    $batch = $dismissed[$accounts[$i]['agent_id'].'-'.$accounts[$j]['agent_id']] ?? null;
                    if ($batch !== null) {
                        $hidden++;
                        $batches[$batch] = true;
                    }
                }
            }

            $out[] = [
                'key' => $key,
                'label' => NameKey::label($key),
                'accounts' => $accounts,
                'suggested_keeper_id' => $keeperId,
                'keeper_reason' => $reason,
                'keeper_weak' => $weak,
                'dismissed' => $pairs > 0 && $hidden === $pairs,
                'partially_dismissed' => $hidden > 0 && $hidden < $pairs,
                // What Undo needs: each click on "Not the same person" is one batch.
                'dismissal_batches' => array_keys($batches),
                'needs_attention' => (bool) array_filter($accounts, fn ($a) => $a['legacy'] || $a['qualifies'] !== true),
                // The table's columns: one line per group, so it can be read and sorted without opening it.
                'stats' => [
                    'accounts' => count($accounts),
                    'passing' => count(array_filter($accounts, fn ($a) => $a['qualifies'] === true)),
                    'not_in_lr' => count(array_filter($accounts, fn ($a) => $a['lr_lookup'] === LrApiService::LOOKUP_NOT_FOUND)),
                    'unchecked' => count(array_filter($accounts, fn ($a) => $a['qualifies'] === null)),
                    'legacy' => count(array_filter($accounts, fn ($a) => $a['legacy'])),
                    'listings' => array_sum(array_column($accounts, 'listings')),
                    'last_online_at' => collect($accounts)->pluck('last_online_at')->filter()->max(),
                ],
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function account(object $r, int $listings, ?string $team, Carbon $gate, bool $fire): array
    {
        $lookup = $r->lr_employment_lookup;
        $role = $fire && $r->lr_role_id !== null ? (int) $r->lr_role_id : null;
        $fireCount = $fire && $r->lr_fire_certificates !== null ? (int) $r->lr_fire_certificates : null;

        // true / false / null (= not known yet): LR's answer against today's sign-in rule. An address LR does not know
        // fails it; one LR knows but whose role has not been recorded yet is "not known", never a guess.
        $qualifies = match (true) {
            $lookup === LrApiService::LOOKUP_NOT_FOUND => false,
            $lookup === LrApiService::LOOKUP_FOUND && $role !== null => LrApiService::qualifies($role, $fireCount),
            default => null,
        };

        $created = $r->user_created_at ? Carbon::parse($r->user_created_at) : null;

        return [
            'agent_id' => (int) $r->id,
            'name' => trim(implode(' ', array_filter([$r->first_name, $r->middle_name, $r->last_name, $r->suffix]))),
            'login_email' => $r->login_email,
            'lr_email' => $r->lr_email,
            'status' => $r->status,
            'team' => $team,
            'listings' => $listings,
            'last_online_at' => $r->last_online_at ? Carbon::parse($r->last_online_at)->toIso8601String() : null,
            'created_at' => $created?->toIso8601String(),
            'lr_lookup' => $lookup,
            'lr_status' => $r->lr_employment_status,
            'lr_role_id' => $role,
            'lr_fire_certificates' => $fireCount,
            'lr_checked_at' => $r->lr_employment_checked_at ? Carbon::parse($r->lr_employment_checked_at)->toIso8601String() : null,
            'qualifies' => $qualifies,
            'legacy' => $qualifies === false && $created !== null && $created->lt($gate),
            'suggested_keeper' => false,
        ];
    }

    /**
     * The account to keep: the one that passes today's sign-in rule, then active, then the most listings, then the most
     * recent sign-in, then the oldest. With no account passing it, the suggestion is weak and says so.
     *
     * @param  list<array<string, mixed>>  $accounts
     * @return array{0: int, 1: string, 2: bool}
     */
    private function keeper(array $accounts): array
    {
        usort($accounts, fn ($a, $b) => [
            $a['qualifies'] === true ? 0 : 1,
            $a['status'] === 'active' ? 0 : 1,
            -$a['listings'],
            -strtotime((string) ($a['last_online_at'] ?? '')),
            $a['agent_id'],
        ] <=> [
            $b['qualifies'] === true ? 0 : 1,
            $b['status'] === 'active' ? 0 : 1,
            -$b['listings'],
            -strtotime((string) ($b['last_online_at'] ?? '')),
            $b['agent_id'],
        ]);

        $top = $accounts[0];
        $passes = array_values(array_filter($accounts, fn ($a) => $a['qualifies'] === true));

        if ($top['qualifies'] === true) {
            $why = $top['lr_role_id'] === 4 ? "LR knows this address and it has {$top['lr_fire_certificates']} FIRE certificates" : 'LR knows this address and its role needs no FIRE';
            if (count($passes) > 1) {
                $why .= '; '.count($passes).' accounts pass, so listings and last sign-in decided';
            }

            return [$top['agent_id'], $why, false];
        }

        return [$top['agent_id'], 'No account passes the LR sign-in rule yet (or LR has not been asked): most listings and recent sign-in decided', true];
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, string> the batch of each dismissed pair, keyed "lowId-highId"
     */
    private function dismissedPairs(array $ids): array
    {
        if (! LrFireSchema::ready()) {
            return [];
        }

        $pairs = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            DB::table('agent_duplicate_dismissals')->whereIn('agent_id', $chunk)->get(['agent_id', 'other_agent_id', 'batch'])
                ->each(function ($r) use (&$pairs) {
                    $pairs[$r->agent_id.'-'.$r->other_agent_id] = (string) $r->batch;
                });
        }

        return $pairs;
    }

    /** @param array<string, mixed> $g @param array<string, mixed> $f */
    private function matches(array $g, array $f): bool
    {
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $hay = $g['label'];
            foreach ($g['accounts'] as $a) {
                $hay .= ' '.$a['name'].' '.$a['login_email'].' '.$a['lr_email'];
            }
            foreach (preg_split('/\s+/', mb_strtolower($q)) as $word) {
                if ($word !== '' && ! str_contains(mb_strtolower($hay), $word)) {
                    return false;
                }
            }
        }

        $status = array_filter((array) ($f['status'] ?? []));
        $checks = [
            ! empty($f['no_lr_link']) ? fn ($a) => $a['lr_email'] === null || $a['lr_email'] === '' : null,
            ! empty($f['under_fire']) ? fn ($a) => $a['lr_role_id'] === 4 && $a['lr_fire_certificates'] !== null && $a['lr_fire_certificates'] < 3 : null,
            ! empty($f['has_listings']) ? fn ($a) => $a['listings'] > 0 : null,
            ! empty($f['legacy']) ? fn ($a) => $a['legacy'] : null,
            $status !== [] ? fn ($a) => in_array($a['status'], $status, true) : null,
        ];

        // Each chosen filter is met by some account of the group.
        foreach (array_filter($checks) as $check) {
            if (! array_filter($g['accounts'], $check)) {
                return false;
            }
        }

        return true;
    }
}
