<?php

namespace App\Services\AiActions;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\Refusal;
use App\Models\McpPendingAction;
use App\Services\AiActions\Kinds\ListingChangeAction;
use App\Services\ListingDrafts\DraftSanitizer;
use InvalidArgumentException;

/**
 * What my_listing_change_prepare does, kept out of app/Mcp because it reads the database and saves a waiting change: a tool
 * only hands over what it was asked and tells the answer. It saves nothing but the waiting change (PendingActions::propose);
 * the listing is changed only when its agent presses the button on the website (ListingChangeAction).
 *
 * One change at a time: the status (with the day it happened and a remark), the visibility, or the price. A listing that is
 * not the person's is answered as one that does not exist, so nobody learns of other people's listings.
 */
final class ListingChangePreparer
{
    public function __construct(private readonly PendingActions $actions, private readonly ListingChangeReader $reader) {}

    /**
     * Prepares one change to one of the person's own listings for them to confirm. Nothing is changed.
     *
     * @param  array<string, mixed>  $input  the tool's validated arguments after `listing_id`: status (with status_change_date and
     *                                       status_remark), visibility or price
     * @return array{action: McpPendingAction, preview: Preview, listing: array<string, mixed>}
     *
     * @throws Refusal when it is not the person's listing, more than one change is asked for, or the website would refuse it
     */
    public function propose(McpActor $actor, int $listingId, array $input): array
    {
        $facts = $this->reader->facts($listingId);

        // Not theirs, and not there, are the same answer.
        if ($facts === null || ! $this->reader->owns($facts, $actor->user)) {
            throw new Refusal("There is no listing with id {$listingId} among yours. my_listings lists them.");
        }

        $payload = $this->payload($input);
        $refusal = $this->reader->refusal($facts, $payload, $actor->user);

        if ($refusal !== null) {
            throw new Refusal($refusal.' Nothing was prepared.');
        }

        // What the answer says is worked out before the change is saved, so that a failure here leaves nothing waiting that the
        // caller was told was not prepared.
        $kind = ActionKinds::for(ListingChangeAction::KEY);
        $preview = $kind->preview(new McpPendingAction(['user_id' => $actor->user->id, 'role' => $actor->role->value, 'kind' => ListingChangeAction::KEY, 'record_type' => ListingChangeReader::recordType($payload['change']), 'record_id' => $listingId, 'payload' => $payload]), $actor->user);
        $listing = [
            'id' => (int) $facts->id,
            'name' => (string) $facts->name,
            'code' => $facts->code,
            'status' => $facts->status,
            'visibility' => $facts->visibility,
            'page' => $this->reader->listed($facts) ? McpLinks::listing((string) $facts->slug) : null,
        ];

        $action = $this->actions->propose($actor->user, $actor->role, ListingChangeAction::KEY, $payload, ListingChangeReader::recordType($payload['change']), $listingId, $actor->key, $actor->connection);

        return ['action' => $action, 'preview' => $preview, 'listing' => $listing];
    }

    /**
     * What was asked for as the kind's payload.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws Refusal when nothing, or more than one thing, is asked for
     */
    private function payload(array $input): array
    {
        // A model that has nothing for a field often sends "" for it: a field sent empty is a field not sent.
        $input = array_filter($input, fn (mixed $value): bool => $value !== null && $value !== '');

        $asked = array_values(array_filter(ListingChangeReader::CHANGES, fn (string $name): bool => isset($input[$name])));

        if (count($asked) > 1) {
            throw new Refusal('One change at a time: give only one of status, visibility or price, and ask for the next once the person has confirmed this one. Nothing was prepared.');
        }

        if ($asked === []) {
            throw new Refusal('Say what to change: a status (with the day it happened), the visibility, or the price. Nothing was prepared.');
        }

        $change = $asked[0];

        if ($change !== ListingChangeReader::STATUS && (isset($input['status_change_date']) || isset($input['status_remark']))) {
            throw new Refusal('status_change_date and status_remark go with a status change only. Nothing was prepared.');
        }

        if ($change === ListingChangeReader::STATUS) {
            $remark = trim($this->plain('status_remark', (string) ($input['status_remark'] ?? '')));

            return ['change' => $change, 'status' => (string) $input['status'], 'status_change_date' => (string) $input['status_change_date']]
                + ($remark === '' ? [] : ['status_remark' => $remark]);
        }

        return $change === ListingChangeReader::VISIBILITY
            ? ['change' => $change, 'visibility' => (string) $input['visibility']]
            : ['change' => $change, 'price' => $input['price'] + 0];
    }

    /**
     * Plain text, as the website's own endpoint makes what it is given (its middleware strips markup; this path has none):
     * no markup and no characters that show nothing or reverse the order of what is shown.
     *
     * @throws Refusal
     */
    private function plain(string $field, string $text): string
    {
        try {
            return DraftSanitizer::text($field, $text, true);
        } catch (InvalidArgumentException $e) {
            throw new Refusal($e->getMessage().' Nothing was prepared.');
        }
    }
}
