<?php

namespace App\Policies;

use App\Models\Chat;
use App\Models\User;
use App\Services\Inquiry\InquiryExpiry;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class ChatPolicy
{
    use HandlesAuthorization;

    public function before(User $user, string $ability): ?bool
    {
        if ($user->role?->name === 'admin') {
            return true;
        }

        return null;
    }

    public function view(User $user, Chat $chat): bool|Response
    {
        if ($chat->user_id === $user->id) {
            return true;
        }

        $expiry = app(InquiryExpiry::class);

        // An inquiry the assigned agent let sit for 24 hours is no longer theirs to open (see InquiryExpiry).
        $active = $chat->activeConversation;
        if ($active && $expiry->expired($active, $user)) {
            return Response::denyWithStatus(410, InquiryExpiry::EXPIRED_MESSAGE);
        }

        $allowed = $chat->conversations()
            ->whereHas('users', fn ($q) => $q->where('users.id', $user->id))
            ->exists();

        if ($allowed) {
            return true;
        }

        // The agent it was handed over from is told so, rather than "not allowed".
        return $expiry->chatMovedFrom($chat, $user)
            ? Response::denyWithStatus(410, InquiryExpiry::MOVED_MESSAGE)
            : false;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function delete(User $user, Chat $chat): bool
    {
        return $chat->user_id === $user->id;
    }

    /**
     * Admin-only access to the chat/inquiry statistics aggregate endpoint.
     * The `before()` hook above grants admins access globally, so this
     * method only fires for non-admins — denying them by default.
     * Team-leader scoping is a follow-up.
     */
    public function viewStats(User $user): bool
    {
        return false;
    }
}
