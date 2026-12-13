<?php

namespace App\Mcp\Tools\Drafts;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\ListingDrafts\DraftOwner;
use App\Services\ListingDrafts\DraftPresenter;
use App\Services\ListingDrafts\DraftReader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * The agent's own prepared listings, so that Claude can find the one to change and say what is still needed.
 * Read-only, and only ever the caller's own: there is no argument that names another person.
 */
#[Name('my_listing_drafts')]
#[Title('Filipino Homes: my prepared listings')]
#[Description('Lists the prepared listings this agent has saved and not yet finished on the Filipino Homes website, each with the link to open it and what it still needs. With draft_id, what one holds, to read before changing it with save_listing_draft. Read-only.')]
final class MyListingDrafts extends FhTool
{
    protected function open(User $user, McpRole $role): bool
    {
        return DraftOwner::mayPrepare($user, $role);
    }

    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->string()->min(32)->max(32)->description('One prepared listing, by the draft_id it was saved with. Leave out to list them all.'),
        ];
    }

    protected function rules(): array
    {
        return ['draft_id' => ['nullable', 'string', 'regex:/^[A-Za-z]{32}$/']];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $id = (string) ($input['draft_id'] ?? '');

        if ($id !== '') {
            $draft = DraftReader::open($actor->user, $id);

            if ($draft === null) {
                throw new InvalidArgumentException('There is no open prepared listing with that draft_id. It may have been finished, dropped or expired: list them without draft_id.');
            }

            return [
                'draft_id' => $draft->public_id,
                'link' => DraftPresenter::link($draft),
                'expires_on' => $draft->expires_at->toDateString(),
                'summary' => DraftPresenter::summary($draft),
                'notes' => $draft->notes,
                'missing' => $draft->missing,
            ];
        }

        $drafts = DraftReader::mine($actor->user);

        return [
            'count' => $drafts->count(),
            'prepared_listings' => $drafts->map(fn ($draft): array => [
                'draft_id' => $draft->public_id,
                'title' => DraftPresenter::titleFor($draft),
                'summary' => DraftPresenter::summary($draft),
                'still_needed' => (array) (($draft->missing ?? [])['ask_the_agent'] ?? []),
                'link' => DraftPresenter::link($draft),
                'expires_on' => $draft->expires_at->toDateString(),
            ])->values()->all(),
        ];
    }

    /** What a flyer says is not kept: only the size of the answer is. */
    protected function keepsAnswer(): bool
    {
        return false;
    }
}
