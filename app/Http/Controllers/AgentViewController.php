<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Services\Dashboard\AgentViewDays;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /agents/{id}/view — the public agent profile page says it was opened. Counted once per visitor
 * per day into agent_view_days (AgentViewDays), which the agent's own dashboard reads; the agent's
 * website does the same through its existing impression ping (PageBuilderController).
 */
class AgentViewController extends Controller
{
    public function __invoke(Request $request, int $id, AgentViewDays $views): JsonResponse
    {
        if (! Agent::query()->whereKey($id)->exists()) {
            return response()->json(['message' => 'Agent not found'], 404);
        }

        $views->recordOncePerDay($request, $id, AgentViewDays::PROFILE);

        return response()->json(['success' => true]);
    }
}
