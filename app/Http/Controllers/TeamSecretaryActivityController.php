<?php

namespace App\Http\Controllers;

use App\Services\Inquiry\AgentSideReply;
use App\Services\Inquiry\StaleInquiryService;
use App\Support\TeamSecretaries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Team Activity page of a team secretary: numbers only, no client names and no message text. How many inquiries each
 * agent of the team holds, how many of them nobody has answered, and how many are stale. What a team leader sees on Team
 * Activity is wider (every active inquiry); a team secretary works the stale queue, so this is the overview around it.
 *
 *   GET /team-secretary/activity
 */
class TeamSecretaryActivityController extends Controller
{
    public function __construct(private readonly StaleInquiryService $stale)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isTeamSecretary(), 403);

        $scope = TeamSecretaries::scopeFor($user);
        abort_if($scope === null, 403);

        $ids = $scope->agentUserIds === [] ? [0] : $scope->agentUserIds;

        // Open (approved) listing inquiries per holder, and how many nobody on our side has answered.
        $open = DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->where('ch.type', 'listing')
            ->whereNull('ch.deleted_at')
            ->whereNull('c.deleted_at')
            ->where('c.status', 'accepted')
            ->whereIn('c.agent_user_id', $ids)
            ->selectRaw('c.agent_user_id, COUNT(*) as open_total, SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = c.id AND m.user_id <> ch.user_id AND '.AgentSideReply::sql('m').') THEN 1 ELSE 0 END) as waiting')
            ->groupBy('c.agent_user_id')
            ->get()
            ->keyBy('agent_user_id');

        $listings = DB::table('listings')->whereIn('agent_id', $scope->agentIds === [] ? [0] : $scope->agentIds)
            ->selectRaw('agent_id, COUNT(*) as n')->groupBy('agent_id')->pluck('n', 'agent_id');

        $members = DB::table('agents as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('a.id', $scope->agentIds === [] ? [0] : $scope->agentIds)
            ->orderBy('a.first_name')
            ->get(['a.id as agent_id', 'a.user_id', 'a.first_name', 'a.last_name', 'a.status', 'u.name', 'u.avatar', 'u.last_online_at'])
            ->map(function ($a) use ($open, $listings) {
                $row = $open[$a->user_id] ?? null;

                return [
                    'agent_id' => (int) $a->agent_id,
                    'name' => trim(trim((string) $a->first_name).' '.trim((string) $a->last_name)) ?: $a->name,
                    'avatar' => $a->avatar,
                    'status' => $a->status,
                    'last_online_at' => $a->last_online_at ? \Illuminate\Support\Carbon::parse($a->last_online_at)->toIso8601String() : null,
                    'listings' => (int) ($listings[$a->agent_id] ?? 0),
                    'open_inquiries' => (int) ($row->open_total ?? 0),
                    'waiting' => (int) ($row->waiting ?? 0),
                ];
            })->values();

        return response()->json([
            'team' => ['id' => $scope->teamId, 'name' => $scope->teamName],
            'totals' => [
                'agents' => $members->count(),
                'open_inquiries' => (int) $members->sum('open_inquiries'),
                'waiting' => (int) $members->sum('waiting'),
                'stale' => $this->stale->toReassignCount($scope),
                'listings' => (int) $members->sum('listings'),
            ],
            'members' => $members,
        ]);
    }
}
