<?php

namespace App\Services\AiActions\Kinds;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpUrl;
use App\Models\CompanyEvent;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\Preview;
use LogicException;

/**
 * The cover photo the person chose in the "Add cover photo" box in the chat, saved at once for an event that is not public yet
 * (EventPreparer::coverFromBox): not confirmed, because the public cannot see such an event, and the person chose
 * the photo and pressed "Save as cover" themselves. The row is kept as done, so it shows on the list of what Claude did, the
 * photo's audit rows say it was done through an AI, and the limit on how many a person may add in a day is counted from rows.
 * The photo itself is never kept in the row.
 */
final class EventCoverAction implements ActionKind
{
    public const KEY = 'event_cover';

    public static function key(): string
    {
        return self::KEY;
    }

    public function confirmable(): bool
    {
        return false;
    }

    public function title(McpPendingAction $action): string
    {
        $title = $action->record_id === null ? null : CompanyEvent::query()->whereKey($action->record_id)->value('title');

        return 'Cover photo added: '.($title ?? 'an event');
    }

    /** The event's editor on the person's own events page, at its photos. */
    public function openPath(McpPendingAction $action): string
    {
        if ($action->record_id === null) {
            return '/';
        }

        $role = McpRole::tryFrom($action->role) ?? McpRole::Agent;

        return substr(McpLinks::eventPhotos($role, (int) $action->record_id), strlen(McpUrl::site()));
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        return new Preview(
            $this->title($action),
            ['type' => 'event', 'label' => $this->title($action), 'link' => null],
            [],
            ['The event is not visible to the public yet. Make it public on the Events page when it is ready.'],
            'Open the event',
            'It is saved already: there is nothing to confirm.',
        );
    }

    public function fingerprint(McpPendingAction $action): string
    {
        return hash('sha256', 'event_cover|'.$action->record_id);
    }

    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return true;
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        throw new LogicException('A cover photo chosen in the box is saved at once, and is never confirmed.');
    }
}
