<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Audit;
use App\Models\User;
use App\Support\LeftCompany;
use App\Support\OfficeRegionMap;
use App\Models\TeamSecretary;
use App\Support\SecretaryRegions;
use App\Support\TeamSecretaries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Admin: which office regions each secretary looks after. Leuterio Realty gives a secretary one (agents.region, written at
 * sign-in); an admin can add more here, kept in secretary_regions so no sign-in or backfill undoes them. Admin role only,
 * see routes/api.php.
 */
class SecretaryRegionController extends Controller
{
    /**
     * GET /admin/secretaries
     *
     * Every secretary with their regions, and the 13 regions with who covers each, so a region nobody looks after shows.
     */
    public function index(): JsonResponse
    {
        $secretaries = User::query()
            ->whereHas('role', fn ($q) => $q->where('name', 'secretary'))
            // Team secretaries are scoped by their team, not by a region: they are not part of regional coverage.
            ->when(TeamSecretaries::ready(), fn ($q) => $q->whereNotIn('id', TeamSecretary::query()->whereNotNull('user_id')->select('user_id')))
            ->with(['agent', 'agentRecord'])
            ->orderBy('name')
            ->get();

        $extras = SecretaryRegions::allExtras($secretaries->pluck('id')->map(fn ($id) => (int) $id)->all());

        $people = [];
        $coverage = array_fill_keys(OfficeRegionMap::REGIONS, []);

        foreach ($secretaries as $secretary) {
            $left = LeftCompany::hasLeft($secretary, $secretary->agent ?? $secretary->agentRecord);
            $regions = SecretaryRegions::describe($secretary->agent?->region, $extras[(int) $secretary->id] ?? []);

            $people[] = [
                'user_id' => (int) $secretary->id,
                'name' => $secretary->name,
                'email' => $secretary->email,
                'avatar' => $secretary->avatar,
                'agent_status' => $secretary->agent?->status,
                'left_company' => $left,
                'last_online_at' => $secretary->last_online_at?->toISOString(),
                'regions' => $regions,
            ];

            if ($left) {
                continue; // someone who has left covers nothing
            }

            foreach ($regions as $region) {
                $coverage[$region['key']][] = ['user_id' => (int) $secretary->id, 'name' => $secretary->name, 'source' => $region['source']];
            }
        }

        $agentCounts = DB::table('agents as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('r.name', 'agent')
            ->where('a.status', 'active')
            ->whereNull('a.deleted_at')
            ->whereNotNull('a.region')
            ->groupBy('a.region')
            ->pluck(DB::raw('COUNT(*)'), 'a.region');

        return response()->json([
            'secretaries' => $people,
            'regions' => array_map(fn (string $key) => [
                'key' => $key,
                'label' => OfficeRegionMap::label($key),
                'active_agents' => (int) ($agentCounts[$key] ?? 0),
                'secretaries' => $coverage[$key],
            ], OfficeRegionMap::REGIONS),
        ]);
    }

    /**
     * PUT /admin/secretaries/{user}/regions  {regions: ["cebu", "bohol"]}
     *
     * Replaces the regions an admin added for this secretary. Their Leuterio Realty region is theirs already and is never
     * stored (naming it is accepted and ignored).
     */
    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($user->isSecretary(), 422, 'Regions can only be assigned to a secretary.');
        abort_if($user->isTeamSecretary(), 422, 'A team secretary works for one team, not a region.');

        $validated = $request->validate([
            'regions' => 'present|array|max:'.count(OfficeRegionMap::REGIONS),
            'regions.*' => ['string', Rule::in(OfficeRegionMap::REGIONS)],
        ]);

        $before = SecretaryRegions::extrasFor((int) $user->id);
        $now = SecretaryRegions::replace($user, $validated['regions'], $request->user());

        if ($before !== $now) {
            $all = SecretaryRegions::merge($user->agent?->region, $now);
            $actor = $request->user();

            // The regions live in their own table, so this row is the record of who changed what (System Logs).
            try {
                Audit::create([
                    'user_id' => $actor->id,
                    'user_type' => User::class,
                    'user_role' => $actor->role?->name,
                    'user_name' => $actor->name,
                    'event' => 'updated',
                    'category' => 'users',
                    'source' => 'system_users',
                    'auditable_type' => User::class,
                    'auditable_id' => $user->id,
                    'subject_label' => $user->name,
                    'description' => 'Regions for '.$user->name.': '.($all === [] ? 'none' : SecretaryRegions::labels($all)),
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'url' => $request->fullUrl(),
                    'old_values' => ['secretary_regions' => $before],
                    'new_values' => ['secretary_regions' => $now],
                ]);
            } catch (\Throwable $e) {
                // The assignment is saved; a failed log line must not undo or hide it.
                Log::warning('Secretary regions audit write failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        $user->forgetSecretaryRegions();

        return response()->json([
            'user_id' => (int) $user->id,
            'regions' => SecretaryRegions::describe($user->agent?->region, $now),
        ]);
    }
}
