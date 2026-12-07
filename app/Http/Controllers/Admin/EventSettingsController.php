<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Events\AgentEventPlacement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin: where agents' events appear (System Settings > "Agents' events"). One rule for the whole site:
 *
 *  - `own_page` (the default): an agent's events appear on their own page only.
 *  - `choose`: each event appears where its agent chose: their own page, the Filipino Homes events page, or both.
 *
 * It is read when the public pages are read, not when an event is saved, so changing it moves every agent's events at once and
 * each agent's own choice is kept for when it is changed back (AgentEventPlacement). Company events are not affected. Every
 * change is in System Logs (category `system`, source `event_settings`) and refreshes the public events pages.
 *
 * GET and PUT answer a bare `{agent_placement}` object. Admin role only, see routes/api.php.
 */
class EventSettingsController extends Controller
{
    public function __construct(private readonly AgentEventPlacement $placement) {}

    /** GET /admin/event-settings */
    public function show(): JsonResponse
    {
        return response()->json(['agent_placement' => $this->placement->mode()]);
    }

    /** PUT /admin/event-settings — the saved rule comes back. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['agent_placement' => ['required', 'string', Rule::in(AgentEventPlacement::MODES)]]);

        $this->placement->set($data['agent_placement'], $request->user());

        return response()->json(['agent_placement' => $this->placement->mode()]);
    }
}
