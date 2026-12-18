<?php

namespace App\Services\Reports\Digest;

use App\Services\Reports\InquiryDigestService;
use App\Support\OfficeRegionMap;
use App\Support\SecretaryRegions;
use Illuminate\Support\Facades\DB;

/**
 * Who gets the daily inquiry summary: for each office region its secretary accounts and the extra addresses an admin added to
 * it (InquirySummarySettings), and each team leader for their team.
 *
 * A secretary is a user with the secretary role and an active agent profile whose `region` is one of the 13 office
 * regions (the region is how a secretary is scoped everywhere: User::secretaryRegion()). Left out: a secretary
 * whose agent profile is switched off or deleted or has no region, a user with no email, and the seeded staff
 * accounts (`staff:seed-accounts` makes a test secretary for Cebu: it is not Cebu's head). Read with the query builder.
 */
final class InquirySummaryRecipients
{
    /** A secretary not seen for this long gets no summary. */
    public const STALE_DAYS = 90;

    public function __construct(
        private readonly InquirySummarySettings $settings,
        private readonly InquiryDigestService $digest,
    ) {}

    /**
     * Every region, in the map's order, with who it goes to.
     *
     * @return list<array{key: string, label: string, secretaries: list<array{name: string, email: string}>, extra: list<string>}>
     */
    public function byRegion(): array
    {
        $extra = $this->settings->settings()['extra_recipients'];
        $secretaries = $this->secretaries();
        $out = [];

        foreach (OfficeRegionMap::REGIONS as $region) {
            $out[] = [
                'key' => $region,
                'label' => OfficeRegionMap::label($region),
                'secretaries' => $secretaries[$region] ?? [],
                'extra' => $extra[$region] ?? [],
            ];
        }

        return $out;
    }

    /**
     * The addresses one region's summary goes to, each once.
     *
     * @return list<string>
     */
    public function addressesFor(string $region): array
    {
        foreach ($this->byRegion() as $row) {
            if ($row['key'] === $region) {
                return array_values(array_unique([...array_column($row['secretaries'], 'email'), ...$row['extra']]));
            }
        }

        return [];
    }

    /**
     * The team leaders, each with the accounts of the agents of the teams they lead (themselves included). Who leads which
     * team is InquiryDigestService::recipients()'s answer, so the two reports reach the same people; the seeded staff accounts
     * are left out here as for the secretaries.
     *
     * @param  bool  $onlyIfOn  nothing when an admin has switched the team leaders' summary off
     * @return list<array{user_id: int, name: string, email: string, scope: string, agent_user_ids: list<int>}>
     */
    public function teamLeaders(bool $onlyIfOn = true): array
    {
        if ($onlyIfOn && ! $this->settings->settings()['team_leaders']) {
            return [];
        }

        $out = [];

        foreach ($this->digest->recipients() as $person) {
            $email = strtolower(trim($person['email']));

            if ($person['role'] !== InquiryDigestService::TEAM_LEADER || $person['agent_user_ids'] === [] || str_starts_with($email, 'staff.')) {
                continue;
            }

            $out[] = ['user_id' => $person['user_id'], 'name' => $person['name'], 'email' => $email, 'scope' => $person['scope'], 'agent_user_ids' => $person['agent_user_ids']];
        }

        return $out;
    }

    /** @return array<string, list<array{name: string, email: string}>> by region */
    private function secretaries(): array
    {
        $rows = DB::table('users as u')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->join('agents as a', 'a.user_id', '=', 'u.id')
            ->where('r.name', 'secretary')
            // A team secretary is no regional recipient (and has no agent row anyway): never listed for a region.
            ->when(\App\Support\TeamSecretaries::ready(), fn ($q) => $q->whereNotIn('u.id', DB::table('team_secretaries')->whereNotNull('user_id')->select('user_id')))
            ->where('a.status', 'active')
            ->whereNull('a.deleted_at')
            ->whereNotNull('u.email')
            // Nothing syncs a secretary's status from Leuterio Realty, so one who has left stays active here: someone not seen for
            // three months is not sent a list of clients. (Never seen at all is a secretary whose region was filled in by the backfill.)
            ->where(fn ($q) => $q->whereNull('u.last_online_at')->orWhere('u.last_online_at', '>=', now()->subDays(self::STALE_DAYS)))
            ->where('u.email', '<>', '')
            ->orderBy('u.id')
            ->orderBy('a.id')
            ->get(['u.id as user_id', 'u.name', 'u.email', 'a.region']);

        $extras = SecretaryRegions::allExtras($rows->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $out = [];
        $seen = [];

        foreach ($rows as $row) {
            $email = strtolower(trim((string) $row->email));

            // The seeded staff accounts (staff.secretary@...) are for testing the roles; one user with two agent rows counts once.
            if (str_starts_with($email, 'staff.') || isset($seen[$row->user_id])) {
                continue;
            }

            $seen[$row->user_id] = true;

            // One person, one email a region: a secretary who covers two regions is listed under both, and gets each region's
            // own summary. (A secretary with no region at all has no list to be sent.)
            foreach (SecretaryRegions::merge(strtolower(rtrim((string) $row->region)), $extras[(int) $row->user_id] ?? []) as $region) {
                $out[$region][] = ['name' => trim((string) $row->name), 'email' => $email];
            }
        }

        return $out;
    }
}
