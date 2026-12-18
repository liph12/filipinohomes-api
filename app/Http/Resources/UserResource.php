<?php
namespace App\Http\Resources;
use App\Services\TeamLeadershipService;
use App\Support\AvatarUrl;
use App\Support\Impersonation;
use App\Support\OfficeRegionMap;
use App\Support\SecretaryRegions;
use App\Support\TeamSecretaries;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Carbon\Carbon;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lastActive = Carbon::parse($this->active_at ?? $this->updated_at);
        $lastSeen = $lastActive->isToday()
        ? 'Active at ' . $lastActive->format('g:i A')
        : ($lastActive->isYesterday()
            ? 'Yesterday at ' . $lastActive->format('g:i A')
            : $lastActive->format('F j \a\t g:i A'));

        $teamService = app(TeamLeadershipService::class);
        $isTeamLeader = $teamService->isTeamLeader($this->id);

        $data = [
            'id'        => $this->id,
            'name'      => $this->name,
            // The person's actual name. `name` above is the LOGIN name
            // ("johnrobertmaizo2"), which is no use in a byline — the real
            // one lives on the agent profile. Same collect()->filter()->join
            // shape as TeamAgentResource, falling back to the login name for
            // users with no agent profile.
            'full_name' => collect([
                $this->agent?->first_name, $this->agent?->middle_name, $this->agent?->last_name,
            ])->filter()->join(' ') ?: $this->name,
            'email'     => $this->email,
            'mobile_no' => $this->agent->mobile_no ?? $this->mobile_no ?? "",
            // WhatsApp lives only on the agent profile (no users column), so a
            // plain client resolves to null. Email above stays the users-table
            // value for everyone; for an agent participant mobile/WhatsApp come
            // from their agents profile via the eager-loaded `agent` relation.
            'whats_app_no' => $this->agent?->whats_app_no ?? null,
            // Client demographics (null until provided). Age is intentionally
            // NOT exposed — birthdate is present and age is a trivial
            // frontend computation.
            'birthdate' => $this->birthdate,
            'gender'    => $this->gender,
            'avatar'    => AvatarUrl::clean($this->avatar),
            'role'      => $this->role?->name,
            'role_id'   => $this->role_id,
            // Admin-pinned role (System Users "force" checkbox): true = LR
            // login syncs must not change role_id; drives the lock badge.
            'role_locked' => (bool) $this->role_locked,
            // Per-admin email mute (System Users mute button) — drives the
            // muted-envelope badge on admin rows.
            'admin_emails_muted' => (bool) $this->admin_emails_muted,
            // System Users' Status column: the agent status (active, inactive,
            // resigned, deactivated, terminated), `removed` when an admin
            // removed the agent profile, null for admins and people with no
            // agent profile. Only where the list loaded agentRecord.
            'agent_status' => $this->when(
                $this->resource->relationLoaded('agentRecord'),
                fn () => \App\Support\LeftCompany::statusOf($this->resource),
            ),
            // System Users' "Also an agent · N listings" chip: the agent
            // profile behind an admin who lists properties. Only where the
            // list loaded the agent with its listings count.
            'agent_id' => $this->when(
                $this->resource->relationLoaded('agent') && $this->resource->agent !== null
                    && isset($this->resource->agent->listings_count),
                fn () => $this->resource->agent->id,
            ),
            'agent_listings_count' => $this->when(
                $this->resource->relationLoaded('agent') && $this->resource->agent !== null
                    && isset($this->resource->agent->listings_count),
                fn () => (int) $this->resource->agent->listings_count,
            ),
            // Gets no email from FH (LeftCompanyMailGate) — same rows.
            'left_company' => $this->when(
                $this->resource->relationLoaded('agentRecord'),
                fn () => \App\Support\LeftCompany::hasLeft($this->resource, $this->resource->agent ?? $this->resource->agentRecord),
            ),
            // Admin-only "appear offline" switch — drives the Profile toggle.
            'hide_online_presence' => (bool) $this->hide_online_presence,
            // Office region (from the agent profile) — lets the frontend show a
            // secretary's region and gate region-scoped UI. Null for users with
            // no agent profile / no region.
            'region'       => $this->agent?->region,
            'region_label' => $this->agent?->region ? OfficeRegionMap::label($this->agent->region) : null,
            // Every region a secretary oversees: the Leuterio Realty one (source "lr") and the ones an
            // admin added (source "admin"). Empty for everyone else.
            'regions'      => $this->role?->name === 'secretary'
                ? SecretaryRegions::describe($this->agent?->region, SecretaryRegions::extrasFor((int) $this->id))
                : [],
            'is_team_leader' => $isTeamLeader,
            'led_member_user_ids' => $isTeamLeader ? $teamService->getLedTeamMemberUserIds($this->id) : [],
            // Team IDs the user leads — used client-side to filter /agents
            // (and similar list endpoints) to "my team only" for the leader
            // sidebar entries. Empty for non-leaders.
            'led_team_ids' => $isTeamLeader ? $teamService->getLedTeamIds($this->id) : [],
            // The same teams with their names, for the "Team Leader · <team>" label in the dashboard header.
            'led_teams' => $isTeamLeader ? $teamService->getLedTeams($this->id) : [],
            // A team leader may add secretaries to their team while the admin switch is on: shows their page in the menu.
            'can_manage_team_secretaries' => $isTeamLeader && TeamSecretaries::enabled(),
            // Set only on a team secretary: their team, who invited them, and `block` when they may not work right now.
            'team_secretary' => $this->role?->name === 'secretary' ? TeamSecretaries::describe($this->resource) : null,
            'active_at' => $lastSeen,
            'last_online_at' => $this->last_online_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($this->pivot) {
            $data['last_read_at'] = $this->pivot->last_read_at;
        }

        // True only when THIS resource is the current request's authenticated
        // user AND that session is an admin-impersonation token — lets the
        // frontend show the "Return to admin" banner and hide presence UI.
        $currentUser = $request->user();
        $data['is_impersonated'] = $currentUser
            && (int) $currentUser->id === (int) $this->id
            && Impersonation::isImpersonated($currentUser);

        return $data;
    }
}
