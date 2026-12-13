<?php

namespace App\Http\Controllers;

use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\BlockedUser;
use App\Models\Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Inquiry\InquiryModerationService;
use App\Services\ReviewEligibilityService;
use App\Services\TeamLeadershipService;
use App\Support\ContactNote;
use App\Support\Impersonation;
use App\Support\RolePreview;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class ConversationController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'chat_id' => 'required|exists:chats,id',
        ]);

        $chat = Chat::findOrFail($validated['chat_id']);
        $this->authorize('view', $chat);

        $user = Auth::user();
        $query = Conversation::where('chat_id', $validated['chat_id']);

        // Agents should only see accepted/closed conversations, not pending ones.
        // Team leaders are an exception: they need to see pending inquiries for
        // their team members so they can moderate them. Scoped through
        // RolePreview so an admin previewing the agent view gets the agent's
        // filter (narrowing only — the policy check above stays real).
        if (RolePreview::scopeRole($request) === 'agent') {
            $ledIds = app(TeamLeadershipService::class)->getLedTeamMemberUserIds($user->id);

            $query->where(function ($q) use ($ledIds) {
                $q->whereIn('status', ['accepted', 'closed']);
                if (!empty($ledIds)) {
                    $q->orWhereIn('agent_user_id', $ledIds);
                }
            });
        }

        $conversations = $query->with(['latestMessage.user', 'users'])
            ->latest()
            ->paginate(20);

        return ConversationResource::collection($conversations);
    }

    public function show(Conversation $conversation)
    {
        $this->authorize('view', $conversation);

        $conversation->load(['messages.user', 'users']);

        $user = Auth::user();
        $conversation->users()->updateExistingPivot($user->id, [
            'last_read_at' => now(),
        ]);

        return new ConversationResource($conversation);
    }

    public function accept(Conversation $conversation)
    {
        $this->authorize('moderate', $conversation);

        if ($conversation->status !== 'pending') {
            return response()->json(['message' => 'Only pending conversations can be accepted.'], 422);
        }

        $this->applyAccept($conversation, Auth::user());

        return new ConversationResource($conversation->fresh([
            'latestMessage.user', 'users', 'reviewedBy',
        ]));
    }

    public function reject(Conversation $conversation)
    {
        $this->authorize('moderate', $conversation);

        if ($conversation->status !== 'pending') {
            return response()->json(['message' => 'Only pending conversations can be rejected.'], 422);
        }

        $this->applyReject($conversation, Auth::user());

        return new ConversationResource($conversation->fresh([
            'latestMessage.user', 'users', 'reviewedBy',
        ]));
    }

    /**
     * Per-conversation accept/reject logic — shared between the single-row
     * accept()/reject() endpoints, bulkAction(), and the scheduled
     * auto-approver (App\Console\Commands\AutoApproveInquiries). Caller is
     * responsible for authorization + the status === 'pending' check; the
     * service assumes both have already passed. See
     * App\Services\Inquiry\InquiryModerationService for the mutation + side
     * effects (status write, agent attach, acceptance email/push, audit).
     */
    private function applyAccept(Conversation $conversation, $user): void
    {
        app(InquiryModerationService::class)->accept($conversation, $user);
    }

    private function applyReject(Conversation $conversation, $user): void
    {
        app(InquiryModerationService::class)->reject($conversation, $user);
    }

    /**
     * Moderator-only bulk Accept / Reject endpoint. Validates the
     * payload, then loops the conversation_ids array applying the
     * same per-row authorization + status check that the single-row
     * endpoints do. Each conversation gets its own audit row via
     * the existing LogsActivity trait — no separate bulk-audit
     * write needed.
     *
     * Returns a per-batch breakdown:
     *   { accepted: int, rejected: int,
     *     skipped: [{id, reason: 'not_pending'|'unauthorized'|'not_found'}, ...],
     *     errors:  [{id, message}, ...] }
     *
     * The endpoint NEVER aborts the whole batch — if one item is
     * unauthorized or non-pending, the others continue. The
     * frontend surfaces the skipped/errors counts in its toast.
     */
    public function bulkAction(Request $request)
    {
        $validated = $request->validate([
            'action' => 'required|in:accept,reject',
            'conversation_ids' => 'required|array|min:1|max:100',
            'conversation_ids.*' => 'integer|exists:conversations,id',
        ]);

        $action = $validated['action'];
        $user = Auth::user();

        $results = [
            'accepted' => 0,
            'rejected' => 0,
            'skipped'  => [],
            'errors'   => [],
        ];

        foreach ($validated['conversation_ids'] as $convId) {
            try {
                $conv = Conversation::find($convId);
                if (!$conv) {
                    $results['skipped'][] = ['id' => $convId, 'reason' => 'not_found'];
                    continue;
                }
                // Per-conversation authorization — same Policy gate
                // the single-row endpoints use. A TL trying to bulk
                // moderate a chat outside their team lands here as
                // 'unauthorized' instead of throwing 403.
                try {
                    $this->authorize('moderate', $conv);
                } catch (Throwable $e) {
                    $results['skipped'][] = ['id' => $convId, 'reason' => 'unauthorized'];
                    continue;
                }
                if ($conv->status !== 'pending') {
                    $results['skipped'][] = ['id' => $convId, 'reason' => 'not_pending'];
                    continue;
                }
                if ($action === 'accept') {
                    $this->applyAccept($conv, $user);
                    $results['accepted']++;
                } else {
                    $this->applyReject($conv, $user);
                    $results['rejected']++;
                }
            } catch (Throwable $e) {
                Log::warning('bulkAction item failed', [
                    'conversation_id' => $convId,
                    'action' => $action,
                    'error' => $e->getMessage(),
                ]);
                $results['errors'][] = ['id' => $convId, 'message' => $e->getMessage()];
            }
        }

        return response()->json($results);
    }

    public function close(Conversation $conversation)
    {
        $this->authorize('close', $conversation);

        if ($conversation->status !== 'accepted') {
            return response()->json(['message' => 'Only accepted conversations can be closed.'], 422);
        }

        $user = Auth::user();
        $listingName = $conversation->chat?->listing?->name;
        $conversation->auditSource = 'inquiry_close';
        $conversation->auditDescription = sprintf(
            '%s closed the inquiry%s',
            $user?->name ?? 'Someone',
            $listingName ? " on {$listingName}" : '',
        );

        $conversation->update([
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by' => Auth::id(),
        ]);

        $conversation->load(['latestMessage.user', 'users', 'closedBy']);

        return new ConversationResource($conversation);
    }

    /**
     * "Contacted client": the agent (or a team leader or admin) says they reached the client another way. It is saved as a normal
     * message from our side with a fixed sentence, so the unanswered and stale lists, the assistant's chasing and the agent's
     * response time all count it as a reply, and the client sees it in their chat.
     *
     * POST /conversations/{conversation}/contacted  {method: call|whatsapp|sms|email|in_person}
     * 201 the message; 403 not allowed or the client; 422 not an accepted inquiry; 429 too many; 503 database not updated yet.
     */
    public function contacted(Request $request, Conversation $conversation)
    {
        $validated = $request->validate([
            'method' => ['required', 'string', Rule::in(ContactNote::methods())],
        ]);

        // Same rule as reading or sending in the thread: someone in it, the assigned agent, their team leader, or an admin.
        $this->authorize('view', $conversation);

        $conversation->loadMissing('chat');
        $chat = $conversation->chat;
        $user = Auth::user();

        // The person who made the inquiry cannot report that "we" contacted them.
        if (! $chat || (int) $chat->user_id === (int) $user->id) {
            abort(403, 'Only the agent handling this inquiry can mark it as contacted.');
        }

        if (! in_array($chat->type, ['listing', 'agent'], true)) {
            abort(422, 'This conversation is not an inquiry.');
        }

        if ($conversation->status !== 'accepted') {
            return response()->json(['message' => 'Only an accepted inquiry can be marked as contacted.'], 422);
        }

        // A person blocked from this agent is refused as in MessageController::store (listing chats name the agent on the
        // conversation; "Message me" chats have none and the agent is the chat's target).
        $agentUserId = (int) ($conversation->agent_user_id ?? 0);
        if (! $agentUserId && $chat->type === 'agent') {
            $agentUserId = (int) $chat->type_id;
        }
        if ($agentUserId && BlockedUser::isBlocking((int) $user->id, $agentUserId)) {
            abort(403, 'You have been blocked from this conversation.');
        }

        if (! ContactNote::columnExists()) {
            return response()->json(['message' => 'This is not available yet. It needs a database update first.'], 503);
        }

        // The limits are counted from the notes themselves: a cache counter is per server and leaked on production.
        $now = Carbon::now();
        $recent = Message::query()->whereNotNull('contact_method');

        if ((clone $recent)->where('conversation_id', $conversation->id)
            ->where('created_at', '>', $now->copy()->subMinutes(ContactNote::CONVERSATION_COOLDOWN_MINUTES))->exists()) {
            return response()->json(['message' => 'This inquiry was just marked as contacted. Please wait a few minutes before marking it again.'], 429);
        }

        if ((clone $recent)->where('user_id', $user->id)
            ->where('created_at', '>', $now->copy()->subHour())->count() >= ContactNote::PER_PERSON_PER_HOUR) {
            return response()->json(['message' => 'You have marked many inquiries as contacted in the last hour. Please try again later.'], 429);
        }

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'body' => ContactNote::bodyFor($validated['method']),
            'type' => 'text',
            'contact_method' => $validated['method'],
        ]);

        // Same housekeeping as a normal send (MessageController::store) ...
        $chat->touch();

        $conversation->users()->syncWithoutDetaching([
            $user->id => ['last_read_at' => $now],
        ]);

        $conversation->users()
            ->newPivotStatement()
            ->where('conversation_id', $conversation->id)
            ->where('user_id', '!=', $user->id)
            ->whereNotNull('archived_at')
            ->whereNull('removed_at')
            ->whereNull('purged_at')
            ->update(['archived_at' => null]);

        // ... but no e-mail and no push: the agent already spoke to the client, and a "new message" ping for a canned line would
        // only be noise. The client sees the note when they open their chat.

        $message->load(['user', 'replyTo.user', 'reactions.user']);

        return (new MessageResource($message))->response()->setStatusCode(201);
    }

    public function reopen(Conversation $conversation)
    {
        $this->authorize('reopen', $conversation);

        if ($conversation->status !== 'closed') {
            return response()->json(['message' => 'Only closed conversations can be reopened.'], 422);
        }

        $user = Auth::user();
        $listingName = $conversation->chat?->listing?->name;
        $conversation->auditSource = 'inquiry_reopen';
        $conversation->auditDescription = sprintf(
            '%s reopened the inquiry%s',
            $user?->name ?? 'Someone',
            $listingName ? " on {$listingName}" : '',
        );

        $conversation->update([
            'status' => 'accepted',
            'closed_at' => null,
            'closed_by' => null,
        ]);

        $conversation->load(['latestMessage.user', 'users']);

        return new ConversationResource($conversation);
    }

    /**
     * Rate-prompt eligibility probe. The frontend hits this whenever
     * the client opens a conversation; the response decides whether
     * the inline RateAgentInlineCard renders (and in Add vs. Edit
     * mode). Server-side enforcement also runs in
     * AgentReviewController::store so the answer here is advisory.
     */
    public function ratePromptEligibility(Conversation $conversation)
    {
        $this->authorize('view', $conversation);
        $service = app(ReviewEligibilityService::class);
        $clientId = (int) Auth::id();
        $eligibility = $service->check($clientId, $conversation);
        $submission = $service->canSubmit($clientId, $conversation);
        $thread = $service->threadVisibility($clientId, $conversation);

        // Additive — keeps every existing field intact so older
        // frontend callers keep working unchanged. can_submit / submit_reason
        // power the always-available rate surfaces (details-panel card,
        // chat-header kebab, agent profile hero button); show_in_thread /
        // agent_requested drive the narrow in-thread nudge.
        return response()->json(array_merge($eligibility, [
            'can_submit' => $submission['can_submit'],
            'submit_reason' => $submission['reason'],
            'show_in_thread' => $thread['show_in_thread'],
            'agent_requested' => $thread['agent_requested'],
        ]));
    }

    public function markRead(Conversation $conversation)
    {
        $this->authorize('view', $conversation);

        $user = Auth::user();

        // Admin-impersonation sessions are read-only for "seen" purposes: an
        // admin reading along as the agent must NOT clear the real agent's
        // unread badge (last_read_at) or flip messages.read_at — that would
        // send the client a false "Seen" and make the agent think they'd
        // already read it. Only the real agent (or client) marks a thread read.
        // The admin can still view the messages; this just skips the write.
        if (Impersonation::isImpersonated($user)) {
            return response()->json([
                'message' => 'Impersonation session — not marked as read.',
                'read_at' => null,
            ]);
        }

        $now = now();

        $conversation->loadMissing('chat');
        $isChatOwner = (int) $conversation->chat?->user_id === (int) $user->id;
        $isAssignedAgent = (int) $conversation->agent_user_id === (int) $user->id;
        $isAgentDirectPeer = $conversation->chat?->type === 'agent'
            && (int) $conversation->chat?->type_id === (int) $user->id;

        // Stamp last_read_at. First-class participants (chat owner / assigned
        // agent / agent-direct peer) are attached if not already present.
        // Moderators (admin, team leader, browsing agent) are stamped ONLY
        // when they're already a participant (e.g. they once sent a message) —
        // we no longer auto-attach observers. syncWithoutDetaching had been
        // adding everyone who ever opened a thread, bloating conversation_users
        // to dozens of "participants" and fanning every realtime event out to
        // all of them. updateExistingPivot no-ops when there's no row.
        if ($isChatOwner || $isAssignedAgent || $isAgentDirectPeer) {
            $conversation->users()->syncWithoutDetaching([
                $user->id => ['last_read_at' => $now],
            ]);
        } else {
            $conversation->users()->updateExistingPivot($user->id, [
                'last_read_at' => $now,
            ]);
        }

        // messages.read_at is the public "seen" signal — visible to the
        // other party as the seen-receipt + avatar at the bottom of the
        // bubble. Only the two first-class participants (the chat-owning
        // client and the conversation's assigned agent) can flip it.
        // Admins, team leaders, and anyone else who happens to be in the
        // pivot stay invisible in the seen system so a client never
        // learns from the UI that a moderator is reading along.
        if ($isChatOwner || $isAssignedAgent) {
            $conversation->messages()
                ->where('user_id', '!=', $user->id)
                ->whereNull('read_at')
                ->update(['read_at' => $now]);
        }

        return response()->json([
            'message' => 'Marked as read.',
            'read_at' => $now->toISOString(),
        ]);
    }
}
