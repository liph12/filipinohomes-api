<?php

namespace App\Http\Controllers;

use App\Services\Dashboard\AgentPulseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The agent main dashboard's cards (AgentPulseService):
 *
 *  - GET /user/dashboard/pulse/{section}  one card (AgentPulseService::SECTIONS), live
 *
 * Always the caller's OWN listings and inquiries, whatever their role — there is nothing here to
 * scope by role, so an admin previewing the agent dashboard sees their own account's figures.
 */
class AgentPulseController extends Controller
{
    public function __invoke(Request $request, AgentPulseService $pulse, string $section): JsonResponse
    {
        $user = $request->user();

        return response()->json($pulse->section($section, $user->agent?->id, (int) $user->id));
    }
}
