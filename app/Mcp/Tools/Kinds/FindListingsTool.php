<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpListingSearch\ListingFinder;
use App\Services\McpListingSearch\Places;
use App\Services\McpListingSearch\PublicListings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/**
 * Live listings that fit what a client wants, for an agent to forward: the public page of each, and nothing of its
 * agent but whether it is the caller's own. By the filters, or from one of the caller's own buyer leads (`lead_id`).
 *
 * The query is ListingFinder's (a query does not belong under app/Mcp). This is the tool around it: it is listed,
 * and callable, only while the "Leads and inquiries" switch lets the person's role in (agents when it is Everyone),
 * and, like every records tool, only for Claude. It reads public listings, so nothing in an answer is private, but
 * no argument can name another person's private data: a lead is the caller's own or it is unknown.
 */
abstract class FindListingsTool extends ReportTool
{
    /** The records switch, like the other tools that read what clients and agents wrote; admins do not have this tool. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    /** What a person may use depends on who they are, so a client that has not signed in is shown none of it. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'lead_id' => $schema->integer()->min(1)->description('One of YOUR buyer leads (from your Buyers & Sellers Link): fills the rest from its budget, property types, bedrooms and areas. Anything else you give replaces that part of it.'),
            'category' => $schema->string()->enum(PublicListings::CATEGORIES)->description('For Sale, For Rent, Foreclosed or Assume Balance (its price is only the cash-out). Needed with a price range, unless lead_id is given (then For Sale and Foreclosed).'),
            'type' => $schema->string()->enum(PublicListings::TYPES)->description('House, Condominium, Land or Commercial.'),
            'province' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A province by name, for example "Cebu" or "Metro Manila".'),
            'city' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A city by name, for example "Cebu City". Give the province too when more than one city has the name.'),
            'barangay' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A barangay by name; needs its city.'),
            'min_price' => $schema->integer()->min(0)->description('Lowest price in pesos (a month for rent). Not for Assume Balance unless you mean its cash-out.'),
            'max_price' => $schema->integer()->min(0)->description('Highest price in pesos (a month for rent).'),
            'bedrooms' => $schema->integer()->min(0)->max(10)->description('Bedrooms in a house or condominium: exactly this many (0 is a studio), or this many or more with bedrooms_or_more.'),
            'bedrooms_or_more' => $schema->boolean()->default(false)->description('With bedrooms: that many or more.'),
            'project' => $schema->string()->min(2)->max(Places::MAX_CHARS)->description('A development by name, for example "Mantra".'),
            'limit' => $schema->integer()->min(1)->max(ListingFinder::MAX_LIMIT)->default(ListingFinder::DEFAULT_LIMIT)->description('Rows to return, up to '.ListingFinder::MAX_LIMIT.' (default '.ListingFinder::DEFAULT_LIMIT.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'lead_id' => ['nullable', 'integer', 'min:1'],
            'category' => ['nullable', 'string', Rule::in(PublicListings::CATEGORIES)],
            'type' => ['nullable', 'string', Rule::in(PublicListings::TYPES)],
            'province' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'city' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'barangay' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'min_price' => ['nullable', 'integer', 'min:0', 'max:5000000000'],
            'max_price' => ['nullable', 'integer', 'min:0', 'max:5000000000'],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:10'],
            'bedrooms_or_more' => ['nullable', 'boolean'],
            'project' => ['nullable', 'string', 'min:2', 'max:'.Places::MAX_CHARS],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.ListingFinder::MAX_LIMIT],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        $input = array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null);

        // The caller's own agent row is who `yours` and the lead are about, never an argument.
        return app(ListingFinder::class)->find($input, $actor->user->id, $actor->agentId);
    }
}
