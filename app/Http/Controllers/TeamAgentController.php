<?php

namespace App\Http\Controllers;

use App\Http\Resources\TeamAgentResource;
use App\Http\Resources\TeamAgentResourceCollection;
use App\Models\TeamAgent;
use App\Services\LeuterioreRealty\LrTeamReconciler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeamAgentController extends Controller
{
    public function index(Request $request)
    {
        $query = TeamAgent::query()
            ->select([
                'team_agents.*',
                DB::raw("(SELECT COUNT(*) FROM login_logs ll
                          JOIN agents a ON a.id = team_agents.agent_id
                          WHERE ll.user_id = a.user_id) as agent_login_count"),
                DB::raw("(SELECT COUNT(*) FROM listings l
                          WHERE l.agent_id = team_agents.agent_id) as agent_listings_count"),
                DB::raw("(SELECT COUNT(*) FROM conversations c
                          JOIN agents a ON a.id = team_agents.agent_id
                          WHERE c.agent_user_id = a.user_id) as agent_inquiries_count"),
            ])
            ->with(['agent.user', 'team']);

        if ($teamId = $request->input('team_id')) {
            $query->where('team_id', $teamId);
        }

        if ($agentId = $request->input('agent_id')) {
            $query->where('agent_id', $agentId);
        }

        if (($isLeader = $request->input('is_leader')) !== null && $isLeader !== '') {
            $query->where('is_leader', filter_var($isLeader, FILTER_VALIDATE_BOOLEAN));
        }

        return new TeamAgentResourceCollection(
            $query->orderBy('team_id')->orderBy('id')->get()
        );
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'team_id' => 'required|integer|exists:teams,id',
            'agent_id' => 'required|integer|exists:agents,id',
            'is_leader' => 'nullable|boolean',
            'status' => 'nullable|in:active,inactive',
        ]);

        $teamAgent = DB::transaction(function () use ($validated) {
            $teamAgent = TeamAgent::create($validated);

            if ($teamAgent->is_leader) {
                TeamAgent::where('team_id', $teamAgent->team_id)
                    ->where('id', '!=', $teamAgent->id)
                    ->update(['is_leader' => false]);
            }

            return $teamAgent;
        });

        $this->heldForAdmin($teamAgent->agent_id);

        return new TeamAgentResource(
            $teamAgent->load(['agent.user', 'team'])
        );
    }

    public function show($id)
    {
        $teamAgent = TeamAgent::with(['agent.user', 'team'])->findOrFail($id);

        return new TeamAgentResource($teamAgent);
    }

    public function update(Request $request, $id)
    {
        $teamAgent = TeamAgent::findOrFail($id);

        $validated = $request->validate([
            'team_id' => 'sometimes|integer|exists:teams,id',
            'agent_id' => 'sometimes|integer|exists:agents,id',
            'is_leader' => 'sometimes|boolean',
            'status' => 'sometimes|in:active,inactive',
        ]);

        $before = $teamAgent->agent_id;

        DB::transaction(function () use ($teamAgent, $validated) {
            $teamAgent->update($validated);

            if ($teamAgent->is_leader) {
                TeamAgent::where('team_id', $teamAgent->team_id)
                    ->where('id', '!=', $teamAgent->id)
                    ->update(['is_leader' => false]);
            }
        });

        // The row can be handed to another agent: both had their team set by hand.
        $this->heldForAdmin($before, $teamAgent->agent_id);

        return new TeamAgentResource(
            $teamAgent->fresh()->load(['agent.user', 'team'])
        );
    }

    public function destroy($id)
    {
        $teamAgent = TeamAgent::findOrFail($id);
        $teamAgent->delete();

        // Removing someone from a team is a choice too, and the row that could have carried it is gone.
        $this->heldForAdmin($teamAgent->agent_id);

        return response()->json([
            'message' => 'Team member deleted successfully.',
            'id' => $teamAgent->id,
        ]);
    }

    /**
     * An admin set these agents' team by hand (this controller is admin-only): the Leuterio Realty team sync leaves them
     * as they are until LR's own answer changes (LrTeamReconciler's hold rule). Without it the next sign-in or apply would
     * put back what the admin just changed.
     */
    private function heldForAdmin(?int ...$agentIds): void
    {
        $reconciler = app(LrTeamReconciler::class);

        foreach (array_unique(array_filter($agentIds)) as $agentId) {
            $reconciler->markAdminSet((int) $agentId);
        }
    }
}
