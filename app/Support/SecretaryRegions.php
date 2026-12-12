<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The office regions a secretary looks after: the one Leuterio Realty gives them (agents.region, written at sign-in)
 * plus the ones an admin added in System Users (the secretary_regions table). Every place that scopes a secretary asks
 * here, through User::secretaryRegions() / User::coversRegion(), so the two sources can never disagree between screens.
 *
 * Keys are OfficeRegionMap keys. The Leuterio Realty region comes first, the added ones follow in the map's order.
 */
class SecretaryRegions
{
    public const TABLE = 'secretary_regions';

    /** @return list<string> the regions one secretary covers; empty when they have none */
    public static function forUser(User $user): array
    {
        return self::merge($user->agent?->region, self::extrasFor((int) $user->id));
    }

    /**
     * @param  list<string>  $extras
     * @return list<string>
     */
    public static function merge(?string $home, array $extras): array
    {
        $home = self::clean($home);
        $out = $home === null ? [] : [$home];

        foreach (OfficeRegionMap::REGIONS as $region) {
            if ($region !== $home && in_array($region, $extras, true)) {
                $out[] = $region;
            }
        }

        return $out;
    }

    /** @return list<string> the regions an admin added for one account */
    public static function extrasFor(int $userId): array
    {
        return self::allExtras([$userId])[$userId] ?? [];
    }

    /**
     * The regions admins added, by account.
     *
     * The table arrives with a migration that is run by hand on the server after the code is live. Until then nothing has
     * been assigned, which is exactly what an empty answer says, so a missing table must not take the secretary's
     * dashboard or the morning emails down with it.
     *
     * @param  list<int>|null  $userIds  null = every account
     * @return array<int, list<string>>
     */
    public static function allExtras(?array $userIds = null): array
    {
        if ($userIds === []) {
            return [];
        }

        try {
            $rows = DB::table(self::TABLE)
                ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))
                ->orderBy('id')
                ->get(['user_id', 'region']);
        } catch (QueryException $e) {
            Log::warning('secretary_regions could not be read; the added regions are ignored', ['error' => $e->getMessage()]);

            return [];
        }

        $out = [];

        foreach ($rows as $row) {
            $region = self::clean($row->region);

            if ($region !== null && ! in_array($region, $out[(int) $row->user_id] ?? [], true)) {
                $out[(int) $row->user_id][] = $region;
            }
        }

        return $out;
    }

    /**
     * Replace the regions an admin added for one secretary. The Leuterio Realty region is theirs already and is never
     * stored here.
     *
     * @param  list<string>  $regions
     * @return list<string> what is now stored
     */
    public static function replace(User $secretary, array $regions, ?User $by = null): array
    {
        $home = self::clean($secretary->agent?->region);
        $wanted = [];

        foreach (OfficeRegionMap::REGIONS as $region) {
            if ($region !== $home && in_array($region, $regions, true)) {
                $wanted[] = $region;
            }
        }

        DB::transaction(function () use ($secretary, $wanted, $by): void {
            $have = DB::table(self::TABLE)->where('user_id', $secretary->id)->pluck('region')->all();

            DB::table(self::TABLE)->where('user_id', $secretary->id)->whereNotIn('region', $wanted)->delete();

            foreach (array_diff($wanted, $have) as $region) {
                DB::table(self::TABLE)->insert([
                    'user_id' => $secretary->id,
                    'region' => $region,
                    'assigned_by' => $by?->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return $wanted;
    }

    /**
     * Each region with its label and where it comes from, for the API.
     *
     * @param  list<string>  $extras
     * @return list<array{key: string, label: string, source: string}>
     */
    public static function describe(?string $home, array $extras): array
    {
        $home = self::clean($home);

        return array_map(fn (string $region) => [
            'key' => $region,
            'label' => OfficeRegionMap::label($region),
            'source' => $region === $home ? 'lr' : 'admin',
        ], self::merge($home, $extras));
    }

    /**
     * "Palawan, Cebu and Bohol".
     *
     * @param  list<string>  $regions
     */
    public static function labels(array $regions): string
    {
        $labels = array_map(fn (string $region) => OfficeRegionMap::label($region), $regions);

        if (count($labels) < 3) {
            return implode(' and ', $labels);
        }

        return implode(', ', array_slice($labels, 0, -1)).' and '.end($labels);
    }

    private static function clean(?string $region): ?string
    {
        $region = strtolower(trim((string) $region));

        return OfficeRegionMap::isValid($region) ? $region : null;
    }
}
