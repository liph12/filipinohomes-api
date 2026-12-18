<?php

namespace App\Http\Controllers;

use App\Models\TeamSecretary;
use App\Services\TeamSecretary\TeamSecretaryService;
use App\Support\TeamSecretaries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A team leader's own page for the secretaries of the team they lead: who is invited, who is working, and the
 * invite / resend / cancel / remove actions. An admin may use the same calls for any team.
 *
 * Until the migration has run on a server the whole controller answers 404, as the other not-yet-set-up pages do.
 */
class TeamSecretaryController extends Controller
{
    public function __construct(private readonly TeamSecretaryService $service)
    {
    }

    /** GET /team-secretaries: the seats of the teams this leader leads (an admin: every team, or ?team_id=). */
    public function index(Request $request): JsonResponse
    {
        $this->requireReady();
        $user = $request->user();
        $teamIds = TeamSecretaries::ledTeamIds($user);

        abort_unless($user->isAdmin() || $teamIds !== [], 403, 'Only a team leader can manage team secretaries.');

        $query = TeamSecretary::query()
            ->with(['team:id,name', 'inviter:id,name', 'user:id,last_online_at'])
            ->where('status', '!=', TeamSecretary::CANCELLED)
            ->orderByDesc('id');

        if ($user->isAdmin()) {
            $query->when($request->filled('team_id'), fn ($q) => $q->where('team_id', (int) $request->input('team_id')));
        } else {
            $query->whereIn('team_id', $teamIds);
        }

        $teams = $user->isAdmin()
            ? []
            : \DB::table('teams')->whereIn('id', $teamIds)->orderBy('id')->get(['id', 'name'])
                ->map(fn ($t) => ['id' => (int) $t->id, 'name' => (string) $t->name])->all();

        return response()->json([
            'enabled' => TeamSecretaries::enabled(),
            'teams' => $teams,
            'data' => $query->get()->map(fn (TeamSecretary $s) => $this->present($s))->values(),
        ]);
    }

    /**
     * GET /team-secretaries/activity?team_id=: what the team's secretaries did and what was done to their seats, newest first:
     * invited, sent again, cancelled, accepted, removed, every reply to a client and every inquiry they handed over. A leader sees
     * their own teams; an admin any team (and the whole of it in System Logs).
     */
    public function activity(Request $request): JsonResponse
    {
        $this->requireReady();
        $user = $request->user();
        $teamIds = TeamSecretaries::ledTeamIds($user);

        abort_unless($user->isAdmin() || $teamIds !== [], 403, 'Only a team leader can see this.');

        $seats = TeamSecretary::query()
            ->when(! $user->isAdmin(), fn ($q) => $q->whereIn('team_id', $teamIds))
            ->when($request->filled('team_id'), fn ($q) => $q->where('team_id', (int) $request->input('team_id')))
            ->get(['id', 'user_id', 'name', 'team_id']);

        $seatIds = $seats->pluck('id')->all();
        $userIds = $seats->pluck('user_id')->filter()->unique()->values()->all();

        $rows = \App\Models\Audit::query()
            ->where(function ($q) use ($seatIds, $userIds) {
                $q->where(fn ($w) => $w->where('category', \App\Services\TeamSecretary\TeamSecretaryAudit::CATEGORY)
                    ->where('auditable_type', TeamSecretary::class)
                    ->whereIn('auditable_id', $seatIds === [] ? [0] : $seatIds))
                    // A hand-over a team secretary made is logged under the inquiry, with them as the actor.
                    ->orWhere(fn ($w) => $w->where('source', 'team_secretary_reassign')->whereIn('user_id', $userIds === [] ? [0] : $userIds));
            })
            ->orderByDesc('id')
            ->limit(1000)
            ->get(['id', 'event', 'description', 'user_name', 'user_role', 'auditable_id', 'auditable_type', 'source', 'created_at']);

        $names = $seats->keyBy('id');

        return response()->json([
            'data' => $rows->map(function ($a) use ($names) {
                $seat = $a->auditable_type === TeamSecretary::class ? $names->get($a->auditable_id) : null;

                return [
                    'id' => (int) $a->id,
                    'at' => $a->created_at?->toISOString(),
                    'event' => $a->source === 'team_secretary_reassign' ? 'handed_over' : $a->event,
                    'description' => $a->description,
                    'by' => $a->user_name,
                    'by_role' => $a->user_role,
                    // A hand-over is logged under the inquiry, with the secretary as the actor.
                    'secretary' => $seat?->name ?? ($a->source === 'team_secretary_reassign' ? $a->user_name : null),
                ];
            })->values(),
        ]);
    }

    /**
     * GET /admin/team-secretaries/teams?q=: the teams an admin may add a secretary to (any active team, led or not: a team may
     * have no leader, or the leader may be someone who should not manage it). Each with its leader and how many secretaries it has.
     */
    public function teams(Request $request): JsonResponse
    {
        $this->requireReady();
        abort_unless($request->user()->isAdmin(), 403);

        $q = trim((string) $request->query('q', ''));

        $teams = \DB::table('teams as t')
            ->where('t.status', 'active')
            ->when($q !== '', fn ($w) => $w->where('t.name', 'like', '%'.$q.'%'))
            ->orderBy('t.name')
            ->limit(50)
            ->get(['t.id', 't.name']);

        $ids = $teams->pluck('id')->all();

        $leaders = \DB::table('team_agents as ta')
            ->join('agents as a', 'a.id', '=', 'ta.agent_id')
            ->whereIn('ta.team_id', $ids === [] ? [0] : $ids)
            ->where('ta.is_leader', true)->where('ta.status', 'active')->whereNull('a.deleted_at')
            ->get(['ta.team_id', 'a.first_name', 'a.last_name'])
            ->groupBy('team_id');

        $counts = TeamSecretary::query()->whereIn('team_id', $ids === [] ? [0] : $ids)
            ->whereIn('status', TeamSecretary::LIVE)->selectRaw('team_id, COUNT(*) as n')->groupBy('team_id')->pluck('n', 'team_id');

        return response()->json(['data' => $teams->map(fn ($t) => [
            'id' => (int) $t->id,
            'name' => $t->name,
            'leader' => optional($leaders->get($t->id)?->first(), fn ($l) => trim($l->first_name.' '.$l->last_name)),
            'secretaries' => (int) ($counts[$t->id] ?? 0),
        ])->values()]);
    }

    /** POST /team-secretaries {team_id, name, email} */
    public function store(Request $request): JsonResponse
    {
        $this->requireReady();

        $data = $request->validate([
            'team_id' => 'required|integer|min:1',
            'name' => 'required|string|min:2|max:120',
            'email' => 'required|email:rfc|max:191',
        ]);

        $result = $this->service->invite($request->user(), (int) $data['team_id'], $data['name'], $data['email']);

        return response()->json([
            'seat' => $this->present($result['seat']->load(['team:id,name', 'inviter:id,name'])),
            'mail_sent' => $result['mailed'],
        ], 201);
    }

    public function resend(Request $request, int $id): JsonResponse
    {
        $this->requireReady();
        $result = $this->service->resend($request->user(), TeamSecretary::query()->findOrFail($id));

        return response()->json([
            'seat' => $this->present($result['seat']->load(['team:id,name', 'inviter:id,name'])),
            'mail_sent' => $result['mailed'],
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $this->requireReady();
        $seat = $this->service->cancel($request->user(), TeamSecretary::query()->findOrFail($id));

        return response()->json(['seat' => $this->present($seat->load(['team:id,name', 'inviter:id,name']))]);
    }

    public function remove(Request $request, int $id): JsonResponse
    {
        $this->requireReady();
        $seat = $this->service->remove($request->user(), TeamSecretary::query()->findOrFail($id));

        return response()->json(['seat' => $this->present($seat->load(['team:id,name', 'inviter:id,name', 'user:id,last_online_at']))]);
    }

    /** One seat as the page shows it. An invitation whose link ran out reads as expired. */
    private function present(TeamSecretary $s): array
    {
        $status = $s->status === TeamSecretary::INVITED && $s->token_expires_at !== null && $s->token_expires_at->lt(now())
            ? TeamSecretary::EXPIRED
            : $s->status;

        return [
            'id' => (int) $s->id,
            'team_id' => (int) $s->team_id,
            'team_name' => $s->team?->name,
            'name' => $s->name,
            'email' => $s->email,
            'status' => $status,
            'invited_by' => $s->invited_by ? (int) $s->invited_by : null,
            'invited_by_name' => $s->inviter?->name,
            'invited_at' => $s->created_at?->toISOString(),
            'expires_at' => $status === TeamSecretary::INVITED ? $s->token_expires_at?->toISOString() : null,
            'accepted_at' => $s->accepted_at?->toISOString(),
            'ended_at' => $s->ended_at?->toISOString(),
            'last_seen_at' => $s->user?->last_online_at?->toISOString(),
            'send_count' => (int) $s->send_count,
            'can_resend' => in_array($status, [TeamSecretary::INVITED, TeamSecretary::EXPIRED], true) && $s->send_count < 5,
            'can_cancel' => in_array($status, [TeamSecretary::INVITED, TeamSecretary::EXPIRED], true),
            'can_remove' => $status === TeamSecretary::ACTIVE,
        ];
    }

    private function requireReady(): void
    {
        abort_unless(TeamSecretaries::ready(), 404, 'Team secretaries are not set up on this server yet.');
    }
}
