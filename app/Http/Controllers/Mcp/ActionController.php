<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpPendingAction;
use App\Services\AiActions\ActionPresenter;
use App\Services\AiActions\PendingActions;
use App\Support\Impersonation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the website needs to let a person confirm a change Claude prepared (docs/mcp.md, "Changes"): the ones waiting for
 * them, one to read on the confirm page, and the two buttons, confirm and cancel. Everything here is the signed-in
 * person's own, and only theirs: someone else's looks exactly like one that is not there.
 *
 * The website signs a person out when the API answers 401, so nothing here ever does for an action that is missing, over
 * or not theirs to confirm: that is 404, 409, 410, 403 or 422.
 */
class ActionController extends Controller
{
    public function __construct(private readonly PendingActions $actions) {}

    /** GET /api/mcp/actions: the ones waiting for the person, the newest first. */
    public function index(Request $request): JsonResponse
    {
        $waiting = $this->actions->waiting($request->user());

        return response()->json([
            'data' => $waiting->map(fn (McpPendingAction $action): array => ActionPresenter::row($action))->values(),
            'waiting' => $waiting->count(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /** GET /api/mcp/actions/{id}: one of theirs, in any state; while it waits, the preview from the record as it is now. */
    public function show(Request $request, string $id): JsonResponse
    {
        $action = $this->actions->find($request->user(), $id);

        if ($action === null) {
            return response()->json(['message' => 'There is no such change.'], 404);
        }

        // One still waiting for a person whose role or switch no longer lets them have it is not there for them (the preview names records).
        if ($action->isWaiting() && ! $this->actions->mayStillSee($action, $request->user())) {
            return response()->json(['message' => 'There is no such change.'], 404);
        }

        return response()->json(['data' => ActionPresenter::one($action, $this->actions->detail($action, $request->user()), $request->user())], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * POST /api/mcp/actions/{id}/confirm: the person pressed the button. `version` is the version the page showed them
     * (from show); a record that moved since is answered 409 with the fresh preview and nothing is done.
     */
    public function confirm(Request $request, string $id): JsonResponse
    {
        if (Impersonation::isImpersonated($request->user())) {
            return $this->impersonated();
        }

        $data = $request->validate(['version' => ['nullable', 'string', 'size:64']]);
        $outcome = $this->actions->confirm($request->user(), $id, $data['version'] ?? null);
        $action = $outcome['action'];

        return match ($outcome['state']) {
            PendingActions::DONE => response()->json(['data' => ['id' => $action?->public_id, 'status' => McpPendingAction::DONE, 'result' => $outcome['result']]]),
            PendingActions::CHANGED => response()->json([
                'message' => 'This has changed since you looked at it. Read it again before you confirm.',
                'status' => 'changed',
                'data' => ActionPresenter::one($action, [
                    'preview' => $outcome['preview'],
                    'version' => $outcome['version'],
                    'can_confirm' => $outcome['preview'] !== null && $outcome['preview']->blocked === null,
                    'changed' => true,
                ]),
            ], 409),
            PendingActions::BUSY => response()->json(['message' => 'This is being made right now. Check again in a moment.', 'status' => 'busy'], 409),
            PendingActions::OVER => $this->over($action),
            PendingActions::NOT_ALLOWED => response()->json(['message' => $outcome['message'], 'status' => 'not_allowed'], 403),
            PendingActions::NOT_CONFIRMABLE => response()->json(['message' => 'This one is finished on the website\'s own page, not here.', 'status' => 'not_confirmable'], 422),
            PendingActions::FAILED => response()->json(['message' => $outcome['message'], 'status' => McpPendingAction::FAILED], 422),
            PendingActions::ERROR => response()->json(['message' => $outcome['message'], 'status' => 'error'], 500),
            default => response()->json(['message' => 'There is no such change.'], 404),
        };
    }

    /** POST /api/mcp/actions/{id}/decline: the person cancels it. */
    public function decline(Request $request, string $id): JsonResponse
    {
        if (Impersonation::isImpersonated($request->user())) {
            return $this->impersonated();
        }

        $action = $this->actions->find($request->user(), $id);

        if ($action === null) {
            return response()->json(['message' => 'There is no such change.'], 404);
        }

        if (! $this->actions->decline($request->user(), $action)) {
            return $this->over($action->fresh() ?? $action);
        }

        return response()->json(['data' => ['id' => $action->public_id, 'status' => McpPendingAction::DECLINED]]);
    }

    /** POST /api/mcp/actions/{id}/used: the page that finishes it (a reply draft's composer) tells the API it was sent. */
    public function used(Request $request, string $id): JsonResponse
    {
        if (Impersonation::isImpersonated($request->user())) {
            return $this->impersonated();
        }

        $action = $this->actions->find($request->user(), $id);

        if ($action === null) {
            return response()->json(['message' => 'There is no such change.'], 404);
        }

        if (! $this->actions->used($request->user(), $action)) {
            $action = $action->fresh() ?? $action;

            // Still waiting, and so a change the confirm page makes: it is never "used".
            return $action->isWaiting()
                ? response()->json(['message' => 'This one is made on the confirm page, not used.', 'status' => 'not_confirmable'], 422)
                : $this->over($action);
        }

        return response()->json(['data' => ['id' => $action->public_id, 'status' => McpPendingAction::DONE]]);
    }

    /** An admin signed in as this person (impersonation) reads what they see, and does not press their buttons: a change is theirs to confirm. */
    private function impersonated(): JsonResponse
    {
        return response()->json(['message' => 'You are signed in as this person. A change they asked an AI for is confirmed by them, from their own sign-in.', 'status' => 'not_allowed'], 403);
    }

    /** One that cannot be worked on any more (or that a request is making right now). */
    private function over(?McpPendingAction $action): JsonResponse
    {
        if ($action?->status === McpPendingAction::EXECUTING) {
            return response()->json(['message' => 'This is being made right now. Check again in a moment.', 'status' => 'busy'], 409);
        }

        $status = $action === null || $action->status === McpPendingAction::PENDING ? McpPendingAction::EXPIRED : $action->status;

        return response()->json(['message' => ActionPresenter::overMessage($status), 'status' => $status], 410);
    }
}
