<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Models\User;
use App\Services\AiActions\Kinds\ListingChangeAction;
use App\Services\AiActions\ListingChangePreparer;
use App\Services\Listing\ListingStatusChanger;
use App\Services\Listing\ListingVisibilityChanger;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Preparing one change to one of the agent's own listings for them to confirm on the website (docs/mcp.md, "Changes"): the
 * status (sold, rented, leased, or active again), public or private, or the price. It changes nothing: it checks what the
 * website's own button would check, saves the change as a waiting one and answers with the link where the agent reads what
 * will happen, from the listing as it is then, and presses the button. The change itself is ListingChangeAction's, which
 * runs that button's own service.
 *
 * This class says what the tool is and takes what it is given. Whose listing it may be, what the website would refuse and
 * what the page will say are ListingChangePreparer's and the kind's (outside app/Mcp: a query does not belong in a tool).
 * For an agent, and for a team leader's own listings.
 */
#[Name('my_listing_change_prepare')]
#[Title('My listings: prepare a status, visibility or price change (you confirm it on the website)')]
#[Description('Prepares ONE change to one of YOUR listings (the listing_id comes from my_listings): its status (sold, rented, leased, or active again, with the day it happened and an optional remark), whether it is public or private, or its price. It only prepares: nothing changes until the agent opens the link in the answer, reads what will happen as the website shows it (before and after, and what follows, such as the listing leaving the public site or a Verified listing going back to review) and presses the button there. One change per call: a status, or a visibility, or a price, never two together. A newer call of the same kind for the same listing replaces the earlier one. It is refused for a listing that is not the agent\'s own (answered as if there were no such listing), for a change that would change nothing, and for a price the website\'s price rule refuses. Returns the link to give the agent, what the page will say, and when it expires.')]
final class MyListingChangePrepare extends ActionTool
{
    protected function audience(): McpRole
    {
        return McpRole::Agent;
    }

    /** Offered where my_listings is too: it is where the agent's listings, and the listing_id this takes, come from. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'listing_id' => $schema->integer()->min(1)->required()->description('The listing, by the id my_listings gives. It has to be the agent\'s own.'),
            'status' => $schema->string()->enum(ListingStatusChanger::STATUSES)->description('Mark the listing as: '.implode(', ', ListingStatusChanger::STATUSES).'. Needs status_change_date. Give this, or visibility, or price: only one.'),
            'status_change_date' => $schema->string()->description('The day it happened, YYYY-MM-DD, such as 2026-12-01. Needed with status.'),
            'status_remark' => $schema->string()->max(1000)->description('A short note about the deal. Optional, only with status.'),
            'visibility' => $schema->string()->enum(ListingVisibilityChanger::VISIBILITIES)->description('Make the listing public or private. Give this, or status, or price: only one.'),
            'price' => $schema->number()->min(1)->max(1000000000000)->description('The new price in pesos (a monthly rent for a rental), for example 4800000. Give this, or status, or visibility: only one.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'listing_id' => ['required', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:'.implode(',', ListingStatusChanger::STATUSES)],
            'status_change_date' => ['required_with:status', 'nullable', 'date_format:Y-m-d'],
            'status_remark' => ['nullable', 'string', 'max:1000'],
            'visibility' => ['nullable', 'string', 'in:'.implode(',', ListingVisibilityChanger::VISIBILITIES)],
            'price' => ['nullable', 'numeric', 'min:1', 'max:1000000000000'],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $prepared = app(ListingChangePreparer::class)->propose($actor, (int) $input['listing_id'], Arr::except($input, ['listing_id']));
        $preview = $prepared['preview'];

        return $this->waiting($prepared['action'], $preview->summary, array_filter([
            'listing' => array_filter($prepared['listing'], fn (mixed $value): bool => $value !== null),
            // What the agent wrote as a remark is theirs to read in full on the website; it is not handed back to the AI.
            'changes' => array_map(fn (array $row): string => $row['label'] === ListingChangeAction::REMARK ? $row['label'].': changed (the agent reads it in full on the website)' : $row['label'].': '.$row['before'].' → '.$row['after'], $preview->changes),
            'what_follows' => $preview->consequences,
            'the_button_says' => $preview->confirmLabel,
        ], fn (mixed $value): bool => $value !== [] && $value !== null));
    }
}
