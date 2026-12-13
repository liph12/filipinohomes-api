<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Inquiry\InquiryExpiry;
use App\Services\TeamLeadershipService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class ConversationPolicy
{
    use HandlesAuthorization;

    public function before(User $user, string $ability): ?bool
    {
        if ($user->role?->name === 'admin') {
            return true;
        }

        return null;
    }

    public function view(User $user, Conversation $conversation): bool|Response
    {
        // An inquiry the assigned agent let sit for 24 hours is no longer theirs to open (see InquiryExpiry).
        if ($gone = $this->unavailable($user, $conversation)) {
            return $gone;
        }

        // Standard path — anyone already in the conversation pivot can
        // view it. Covers clients (always attached on store), admins
        // (always attached), and the assigned agent / team leader once
        // an inquiry is accepted (attached by ConversationController::accept).
        if ($conversation->users()->where('users.id', $user->id)->exists()) {
            return true;
        }

        // Pending-inquiry escape hatch — the assigned agent and any
        // team leader of that agent need to view the thread BEFORE
        // they accept, otherwise the message list won't render and
        // they can't read the inquiry to decide. Mirrors the
        // moderate() permission so view ⊇ moderate.
        if ($this->canModerateForAgent($user, $conversation)) {
            return true;
        }

        // The agent it was handed over from is told so, rather than "not allowed".
        return app(InquiryExpiry::class)->movedFrom($conversation, $user)
            ? Response::denyWithStatus(410, InquiryExpiry::MOVED_MESSAGE)
            : false;
    }

    public function moderate(User $user, Conversation $conversation): bool|Response
    {
        return $this->unavailable($user, $conversation) ?? $this->canModerateForAgent($user, $conversation);
    }

    public function close(User $user, Conversation $conversation): bool|Response
    {
        return $this->unavailable($user, $conversation) ?? $this->canModerateForAgent($user, $conversation);
    }

    public function reopen(User $user, Conversation $conversation): bool|Response
    {
        return $this->unavailable($user, $conversation) ?? $this->canModerateForAgent($user, $conversation);
    }

    /** 410 "no longer available" for the agent an expired inquiry is assigned to; null for everyone else. */
    private function unavailable(User $user, Conversation $conversation): ?Response
    {
        return app(InquiryExpiry::class)->expired($conversation, $user)
            ? Response::denyWithStatus(410, InquiryExpiry::EXPIRED_MESSAGE)
            : null;
    }

    /**
     * Shared predicate for moderate / close / reopen: the assigned agent
     * themselves, OR a team leader of that agent. Admins bypass via
     * before() so they're never tested here.
     */
    private function canModerateForAgent(User $user, Conversation $conversation): bool
    {
        if ($conversation->agent_user_id === null) {
            return false;
        }

        if ($conversation->agent_user_id === $user->id) {
            return true;
        }

        $ledIds = app(TeamLeadershipService::class)->getLedTeamMemberUserIds($user->id);

        return ! empty($ledIds) && in_array($conversation->agent_user_id, $ledIds, true);
    }
}
