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
 * A new company event saved at once (EventPreparer::saveNew): the one kind that is not confirmed, because the public cannot see
 * what it made. It is not public yet, not taking sign-ups yet, and theirs; making it public and opening sign-ups is a
 * change they make on the website (or a prepared change they confirm there). The row is kept as
 * done, so it shows on the list of what Claude did and its audit rows say so, and so the limit on how many a person
 * may save in a day is counted from rows, not from a cache.
 */
final class EventCreateAction implements ActionKind
{
    public const KEY = 'event_create';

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

        return 'Event saved: '.($title ?? (string) ($action->payload['title'] ?? 'an event'));
    }

    /** The event's editor on the person's own events page, at its photos: what is left to do is there. */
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
            ['type' => 'event', 'label' => (string) ($action->payload['title'] ?? 'An event'), 'link' => null],
            [],
            ['It is not visible to the public yet and is not taking sign-ups yet. Add its photo and make it public on the Events page.'],
            'Open the event',
            'It is saved already: there is nothing to confirm.',
        );
    }

    public function fingerprint(McpPendingAction $action): string
    {
        return hash('sha256', 'event_create|'.$action->record_id);
    }

    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return true;
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        throw new LogicException('A new event is saved at once, and is never confirmed.');
    }
}
