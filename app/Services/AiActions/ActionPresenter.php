<?php

namespace App\Services\AiActions;

use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\McpOAuth\OAuthClients;

/**
 * A prepared change as the website is told it: a row for the list, and the whole of one for the confirm page.
 * Everything on the confirm page comes from the record as it is now (the kind's preview), never from what Claude said
 * when it prepared it; the only words of Claude's own that can reach a person are none.
 */
final class ActionPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function row(McpPendingAction $action): array
    {
        $kind = ActionKinds::for($action->kind);

        return [
            'id' => $action->public_id,
            'kind' => $action->kind,
            'title' => $kind?->title($action) ?? 'A change Claude prepared',
            'status' => $action->status === McpPendingAction::EXECUTING ? McpPendingAction::PENDING : $action->status,
            'confirmable' => $kind?->confirmable() ?? false,
            'ai' => ['id' => $action->ai, 'name' => OAuthClients::providerName((string) $action->ai)],
            'prepared_at' => $action->created_at?->toIso8601String(),
            'expires_at' => $action->expires_at?->toIso8601String(),
            'open_path' => $kind?->openPath($action),
        ];
    }

    /**
     * One action, whatever its state. While it waits (and is the confirm page's kind) it carries the preview and the
     * version the confirm is made against; once it is done, what was done.
     *
     * @param  array{preview: Preview|null, version: string|null, can_confirm: bool, changed: bool}  $detail
     * @return array<string, mixed>
     */
    public static function one(McpPendingAction $action, array $detail, ?User $person = null): array
    {
        $kind = ActionKinds::for($action->kind);

        return self::row($action) + [
            'draft' => $person !== null && $action->isWaiting() && $kind instanceof ProvidesDraft ? $kind->draft($action, $person) : null,
            'preview' => $detail['preview']?->toArray(),
            'version' => $detail['version'],
            'can_confirm' => $detail['can_confirm'],
            'changed_since_prepared' => $detail['changed'],
            'result' => $action->status === McpPendingAction::DONE ? self::result($action) : null,
            'error' => $action->status === McpPendingAction::FAILED ? $action->error : null,
            'decided_at' => $action->decided_at?->toIso8601String(),
        ];
    }

    /** @return array{message: string, link: string|null, link_label: string|null}|null */
    private static function result(McpPendingAction $action): ?array
    {
        $result = (array) $action->result;

        return isset($result['message']) ? ['message' => (string) $result['message'], 'link' => isset($result['link']) ? (string) $result['link'] : null, 'link_label' => isset($result['link_label']) ? (string) $result['link_label'] : null] : null;
    }

    /** What the person is told about one that cannot be worked on any more. */
    public static function overMessage(string $status): string
    {
        return match ($status) {
            McpPendingAction::DONE => 'This change was already made.',
            McpPendingAction::DECLINED => 'This change was cancelled.',
            McpPendingAction::SUPERSEDED => 'A newer change was prepared for the same record, so this one is no longer open.',
            McpPendingAction::FAILED => 'This change could not be made.',
            default => 'This change has expired. Ask Claude to prepare it again.',
        };
    }
}
