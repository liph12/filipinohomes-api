<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\ReactivationRequest;
use App\Services\Agent\ReactivationDecider;
use App\Services\Agent\ReactivationRefused;
use App\Support\AvatarUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A deactivated agent asks to be switched back on; an admin accepts or declines.
 *
 * The two agent routes sit in EnsureAgentActive::ALLOWED, because the agent
 * asking is by definition blocked. The admin routes are behind the admin role.
 * What accepting and declining do is Agent\ReactivationDecider's, which a change
 * Claude prepared and an admin confirmed runs too; this only validates and answers.
 */
class ReactivationRequestController extends Controller
{
    /** Relations the admin payload reads (user columns kept narrow; avatar is the photo fallback). */
    private const WITH = ['agent', 'user:id,name,email,avatar,last_online_at', 'reviewer:id,name'];

    /** The agent's most recent request, so the blocked modal can show where it stands. */
    public function mine(Request $request): JsonResponse
    {
        $latest = ReactivationRequest::where('user_id', $request->user()->id)
            ->latest('id')
            ->first();

        return response()->json(['data' => $latest ? $this->agentPayload($latest) : null]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:10|max:2000',
        ]);

        $user = $request->user();
        $agent = $user->agent;

        // Only the 45-day dormancy lockout is requestable. Terminated / resigned
        // / inactive accounts are handled by an admin directly.
        if (! $agent || $agent->status !== 'deactivated') {
            return response()->json([
                'message' => 'Only deactivated accounts can request reactivation.',
            ], 422);
        }

        // Lock the agent row so two quick submits can't both pass the check.
        $created = DB::transaction(function () use ($agent, $user, $validated) {
            Agent::whereKey($agent->id)->lockForUpdate()->first();

            if (ReactivationRequest::where('agent_id', $agent->id)->where('status', ReactivationRequest::PENDING)->exists()) {
                return null;
            }

            return ReactivationRequest::create([
                'agent_id' => $agent->id,
                'user_id' => $user->id,
                'reason' => trim($validated['reason']),
                'status' => ReactivationRequest::PENDING,
            ]);
        });

        if ($created === null) {
            return response()->json([
                'message' => 'You already have a reactivation request waiting for review.',
            ], 422);
        }

        return response()->json(['data' => $this->agentPayload($created)], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', ReactivationRequest::PENDING);

        $requests = ReactivationRequest::with(self::WITH)
            ->when(
                in_array($status, [ReactivationRequest::PENDING, ReactivationRequest::APPROVED, ReactivationRequest::DECLINED], true),
                fn ($q) => $q->where('status', $status),
            )
            // Oldest pending first so nobody waits behind newer requests; the
            // handled lists read newest first.
            ->orderBy('created_at', $status === ReactivationRequest::PENDING ? 'asc' : 'desc')
            ->paginate(20)
            ->through(fn (ReactivationRequest $r) => $this->adminPayload($r));

        return response()->json($requests);
    }

    public function pendingCount(): JsonResponse
    {
        return response()->json([
            'count' => ReactivationRequest::where('status', ReactivationRequest::PENDING)->count(),
        ]);
    }

    public function approve(Request $request, int $id, ReactivationDecider $decider): JsonResponse
    {
        try {
            $result = $decider->approve($id, $request->user());
        } catch (ReactivationRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->adminPayload($result['request']->fresh(self::WITH))]);
    }

    public function decline(Request $request, int $id, ReactivationDecider $decider): JsonResponse
    {
        $validated = $request->validate([
            'admin_note' => 'nullable|string|max:1000',
        ]);

        try {
            $req = $decider->decline($id, $request->user(), $validated['admin_note'] ?? null);
        } catch (ReactivationRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->adminPayload($req->fresh(self::WITH))]);
    }

    /** The agent's own photo (an array cast), else the user's, as one clean URL string. */
    private function avatarFor(?Agent $agent, mixed $user): ?string
    {
        $own = is_array($agent?->avatar) ? $agent->avatar : [$agent?->avatar];
        foreach ([...$own, $user?->avatar] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return AvatarUrl::clean($candidate);
            }
        }

        return null;
    }

    private function agentPayload(ReactivationRequest $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'reason' => $r->reason,
            'admin_note' => $r->admin_note,
            'created_at' => $r->created_at,
            'reviewed_at' => $r->reviewed_at,
        ];
    }

    private function adminPayload(ReactivationRequest $r): array
    {
        $agent = $r->agent;

        return [
            'id' => $r->id,
            'status' => $r->status,
            'reason' => $r->reason,
            'admin_note' => $r->admin_note,
            'created_at' => $r->created_at,
            'reviewed_at' => $r->reviewed_at,
            'reviewed_by' => $r->reviewer?->name,
            'agent' => [
                'id' => $agent?->id,
                'name' => $agent ? trim($agent->first_name.' '.$agent->last_name) : null,
                'avatar' => $this->avatarFor($agent, $r->user),
                'status' => $agent?->status,
                'email' => $r->user?->email,
                'last_online_at' => $r->user?->last_online_at,
            ],
        ];
    }
}
