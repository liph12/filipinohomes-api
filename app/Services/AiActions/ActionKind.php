<?php

namespace App\Services\AiActions;

use App\Models\McpPendingAction;
use App\Models\User;

/**
 * One kind of change Claude can prepare (docs/mcp.md, "Changes"). A kind knows how to show the change from live data,
 * how to tell whether the record has moved since it was prepared, whether this person may confirm it, and how to do it:
 * by running the same service the website's own button runs, never new code of its own.
 *
 * Two shapes:
 *  - one the person CONFIRMS on the confirm page (confirmable() true): the page shows preview() and one button; the
 *    confirm runs execute() once.
 *  - one the website finishes itself (confirmable() false): a reply draft, opened in the composer the agent presses
 *    Send in; the row only keeps it for the agent until it is used or expires.
 */
interface ActionKind
{
    /** The kind's name, as kept in mcp_pending_actions.kind. */
    public static function key(): string;

    /** Whether the person presses the confirm page's button (false: the website's own form finishes it). */
    public function confirmable(): bool;

    /** A short line for lists ("Set Maria Santos to Inactive"). */
    public function title(McpPendingAction $action): string;

    /** The page of the website to open it on, as a path ("/connect/action?id=..."). */
    public function openPath(McpPendingAction $action): string;

    /** What the confirm page shows, from the record as it is now. */
    public function preview(McpPendingAction $action, User $person): Preview;

    /**
     * The state of the record now, as a hash: asked when the change is prepared and again when it is confirmed, so a
     * record that moved in between is shown again before anything is done.
     */
    public function fingerprint(McpPendingAction $action): string;

    /** Whether this person may confirm it now (their role and their rights over the record, as the website holds them). */
    public function mayConfirm(McpPendingAction $action, User $person): bool;

    /**
     * Does it, as the person (the website's own service, in their name). Called once, inside the transaction that marks
     * the action done. It refuses whatever preview() calls blocked, and anything else that is not true any more: the
     * confirm page's button is not the only thing standing between a person and a change.
     *
     * What came of it: a message, a link to what was decided (the page the person lands on next) and, optionally, the words on
     * the link's button on the confirm page ("Open the conversation"; "Open" when there are none).
     *
     * @return array{message: string, link: string|null, link_label?: string}
     *
     * @throws ActionRefused when it cannot be done now (told to the person)
     */
    public function execute(McpPendingAction $action, User $person): array;
}
