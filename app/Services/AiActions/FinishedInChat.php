<?php

namespace App\Services\AiActions;

use App\Models\McpPendingAction;
use App\Models\User;

/**
 * A kind the person finishes from a box in the Claude chat (a reply to an inquiry): the box shows what will happen, the
 * person may edit it, and one press on its Send button does it. It is the chat's own twin of the website's confirm button:
 * what is done is only ever what the person saw (the version, below), one press does it once, and the person, their role
 * and the switches are checked again at that moment. PendingActions::finishInChat() runs it.
 */
interface FinishedInChat
{
    /** Whether this person may finish it from the chat now: their role, the switches, and the record itself (as they are now). */
    public function mayFinishInChat(McpPendingAction $action, User $person): bool;

    /**
     * What the person is shown, as a version: it changes when the record moves (a client wrote again), so a press that carries
     * an older version is not done and the box shows the new state. Null when it cannot be shown any more.
     */
    public function chatVersion(McpPendingAction $action, User $person): ?string;

    /**
     * Does it, as the person, inside the transaction PendingActions holds (mail, push and queued jobs go in DB::afterCommit).
     * Throws ActionRefused, InvalidArgumentException or ValidationException when it cannot be done, and nothing is kept.
     *
     * @param  array<string, mixed>  $with  what the box sent besides the version (the words, as edited)
     * @return array<string, mixed> what was done: `message`, and what else the kind keeps of it
     */
    public function finishInChat(McpPendingAction $action, User $person, array $with): array;
}
