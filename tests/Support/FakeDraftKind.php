<?php

namespace Tests\Support;

use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\Preview;
use App\Services\AiActions\ProvidesDraft;

/** A kind the website's own form finishes (like a reply draft): kept for the person, never confirmed on the confirm page. */
class FakeDraftKind implements ActionKind, ProvidesDraft
{
    public static function key(): string
    {
        return 'fake_draft';
    }

    public function confirmable(): bool
    {
        return false;
    }

    public function title(McpPendingAction $action): string
    {
        return 'A draft';
    }

    public function openPath(McpPendingAction $action): string
    {
        return '/connect/reply?draft='.$action->public_id;
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        return new Preview('A draft', ['type' => 'draft', 'label' => 'Draft', 'link' => null], [], [], 'Open');
    }

    public function fingerprint(McpPendingAction $action): string
    {
        return hash('sha256', 'draft');
    }

    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return true;
    }

    public function draft(McpPendingAction $action, User $person): ?array
    {
        return ['text' => (string) ($action->payload['note'] ?? ''), 'open_path' => '/agent/listing-inquiries?chat='.$action->record_id.'&reply='.$action->public_id];
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        throw new \LogicException('A draft is never confirmed.');
    }
}
