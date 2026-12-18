<?php

namespace App\Http\Controllers;

use App\Services\TeamSecretary\TeamSecretaryService;
use App\Support\TeamSecretaries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The two public calls behind the accept page of a team secretary invitation. The secret travels in the request body
 * (the link keeps it after a `#`, so it never reaches a log). Looking up is repeatable and uses nothing up; accepting
 * uses the link up and signs the person in.
 */
class TeamSecretaryInviteController extends Controller
{
    public function __construct(private readonly TeamSecretaryService $service)
    {
    }

    public function lookup(Request $request): JsonResponse
    {
        $this->requireReady();
        $data = $request->validate(['token' => 'required|string|max:128']);

        return response()->json($this->service->lookup($data['token']));
    }

    public function accept(Request $request): JsonResponse
    {
        $this->requireReady();
        $data = $request->validate(['token' => 'required|string|max:128']);

        $result = $this->service->accept($data['token'], $request);

        // The same shape a login answers with, so the site signs the person in the way it always does.
        return response()->json([
            'message' => 'Welcome aboard.',
            'user' => $result['user'],
            'token' => $result['token'],
        ]);
    }

    private function requireReady(): void
    {
        abort_unless(TeamSecretaries::ready(), 404, 'This invitation link is no longer valid.');
    }
}
