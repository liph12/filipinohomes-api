<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TeamSecretary;
use App\Services\TeamSecretary\TeamSecretaryAudit;
use App\Support\TeamSecretaries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin: the one switch for team secretaries (System Settings). Off by default. Switching it off pauses every team
 * secretary on their next call and stops invitations; switching it on brings them back. Nothing is deleted either way.
 */
class TeamSecretarySettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return $this->state() ?? $this->notReady();
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);

        if (! TeamSecretaries::ready()) {
            return $this->notReady();
        }

        $from = TeamSecretaries::enabled();
        $to = (bool) $data['enabled'];

        TeamSecretaries::setEnabled($to);

        if ($from !== $to) {
            TeamSecretaryAudit::record(
                $request->user(),
                'switch',
                null,
                $request->user()->name.' switched team secretaries '.($to ? 'on' : 'off').'.',
                ['enabled' => $to],
            );
        }

        return $this->state() ?? $this->notReady();
    }

    private function state(): ?JsonResponse
    {
        if (! TeamSecretaries::ready()) {
            return null;
        }

        return response()->json([
            'enabled' => TeamSecretaries::enabled(),
            'counts' => [
                'active' => TeamSecretary::query()->where('status', TeamSecretary::ACTIVE)->count(),
                'invited' => TeamSecretary::query()->where('status', TeamSecretary::INVITED)->where('token_expires_at', '>', now())->count(),
            ],
        ]);
    }

    private function notReady(): JsonResponse
    {
        return response()->json(['message' => 'Team secretaries are not set up on this server yet.'], 404);
    }
}
