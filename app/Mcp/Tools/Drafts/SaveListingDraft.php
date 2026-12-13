<?php

namespace App\Mcp\Tools\Drafts;

use App\Http\Requests\StoreListingRequest;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Mcp\Tools\McpTool;
use App\Models\User;
use App\Services\ListingDrafts\DraftCatalog;
use App\Services\ListingDrafts\DraftComposer;
use App\Services\ListingDrafts\DraftOwner;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * The one tool of FH's MCP server that writes, and the reason it is allowed to: it saves a prepared listing,
 * which is not a listing. It has no page, no slug and no code, nothing public shows it, and only the agent it
 * is saved for can see it; the agent opens it on the website, adds what a flyer never has (photos, the ATS
 * file, the map pin) and presses Create there. Claude can never publish, change or delete a listing.
 *
 * This class only says what the tool is and takes what it is given. What is done with it is DraftComposer's,
 * and the only code that writes is DraftWriter (a test holds the tools to that). docs/mcp.md, "Prepared listings".
 */
#[Name('save_listing_draft')]
#[Title('Filipino Homes: save a prepared listing (not public)')]
#[Description('Saves a prepared listing from details the agent gave you, usually read from a flyer or photo they attached, for the agent to finish on the Filipino Homes website. It is NOT a listing: nothing is public, it has no page, and only this agent can see it. The agent adds the photos, the ATS file and the map pin and presses Create on the website; you cannot publish, change or delete a listing. Send what you are sure of, as names, and leave out what you do not know: never guess a price, an area, a place, a project or a date. Call again with draft_id to change what was saved. To start from one of the agent\'s own seller leads, give its lead_id (from my_leads or fh_leads): Filipino Homes copies the lead\'s details, photos and map pin on its side and never shows them to you, and anything else you send in the same call is laid over it. Returns the link to give the agent, what was saved, and what is still missing.')]
final class SaveListingDraft extends McpTool
{
    /**
     * Names an agent might reasonably expect this tool to take, and what to say about each: they are done on
     * the website, so a model that sends one is told rather than believed.
     */
    private const ELSEWHERE = [
        'photos' => 'photos are added on the website',
        'photo' => 'photos are added on the website',
        'images' => 'photos are added on the website',
        'featured_photo' => 'photos are added on the website',
        'pin' => 'the map pin is set on the website',
        'latitude' => 'the map pin is set on the website',
        'longitude' => 'the map pin is set on the website',
        'geo_coordinates' => 'the map pin is set on the website',
        'ats_remarks' => 'ATS remarks are written on the website',
        'agent_ats_remarks' => 'ATS remarks are written on the website',
        'ats_attachments' => 'the ATS file is added on the website',
        'visibility' => 'public or private is chosen on the website',
        'status' => 'the status is set on the website',
        'is_featured' => 'a listing is featured by an admin',
        'featured' => 'a listing is featured by an admin',
        'slug' => 'the address of the listing is made from its title when it is created',
        'url' => 'the address of the listing is made from its title when it is created',
        'agent' => 'a prepared listing is always the signed-in agent\'s',
        'agent_id' => 'a prepared listing is always the signed-in agent\'s',
        'user_id' => 'a prepared listing is always the signed-in agent\'s',
        'owner' => 'a prepared listing is always the signed-in agent\'s',
    ];

    /** The most a sum of money can be: what the price is held to too (a listing's money columns hold far more). */
    private const MONEY_MAX = 99999999999;

    protected function open(User $user, McpRole $role): bool
    {
        return DraftOwner::mayPrepare($user, $role);
    }

    /** Not before sign-in: whether this is offered at all depends on who is asking. */
    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /**
     * Not read-only (it saves), not destructive (it only adds, or revises one of the caller's own that nobody
     * else sees), and not open-world (nothing leaves FH).
     *
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        $assume = $schema->object([
            'stage' => $schema->string()->enum(['equity', 'loan'])->description('Is the seller still paying equity to the developer, or already on a loan.'),
            'loan_balance' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('Stage "loan": the balance the buyer takes over, in pesos.'),
            'remaining_equity_monthly' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('Stage "equity": the monthly equity payment still to be made, in pesos.'),
            'remaining_equity_months' => $schema->integer()->min(0)->max(120)->description('Stage "equity": how many months of equity are left.'),
            'existing_monthly_amortization' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('The monthly amortization of the existing loan, in pesos.'),
            'total_contract_price' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('The total contract price of the unit, in pesos.'),
            'amount_paid_to_date' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('What the seller has paid so far (never more than the total contract price).'),
            'transfer_fee' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('The transfer fee, in pesos.'),
            'reservation_fee' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('The reservation fee, in pesos.'),
            'other_fees' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('Other fees the buyer pays, in pesos.'),
            'lender_type' => $schema->string()->enum(['bank', 'pag_ibig', 'in_house', 'not_yet'])->description('Who the loan is with.'),
            'lender_name' => $schema->string()->max(255)->description('The lender or bank, as named.'),
            'loan_status' => $schema->string()->enum(['not_applied', 'in_process', 'approved', 'released'])->description('Where the loan is.'),
            'arrears_status' => $schema->string()->enum(['none', '1_2_months', '3_plus_months'])->description('Whether payments are behind.'),
            'arrears_amount' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('How much is behind, in pesos.'),
            'developer_allows_transfer' => $schema->string()->enum(['yes_written', 'pending', 'no'])->description('Whether the developer allows the transfer.'),
            'developer_name' => $schema->string()->max(255)->description('The developer, as named.'),
            'turnover_status' => $schema->string()->enum(['rfo', 'under_construction'])->description('Ready for occupancy, or under construction.'),
            'turnover_date' => $schema->string()->min(10)->max(10)->description('The expected turnover, as YYYY-MM-DD.'),
        ])->description('Assume Balance (pasalo) terms. Only for the Assume Balance category.');

        return [
            'draft_id' => $schema->string()->min(32)->max(32)->description('The draft_id of a prepared listing saved earlier, to change it. Leave out to start a new one.'),
            'lead_id' => $schema->integer()->min(1)->description('One of the agent\'s own seller leads, by its number, to start the prepared listing from it. Not with draft_id.'),
            'category' => $schema->string()->enum(DraftCatalog::categoryNames())->description('The category.'),
            'property_type' => $schema->string()->enum(DraftCatalog::typeNames())->description('The type of property.'),
            'property_subtype' => $schema->string()->max(60)->description('The subtype, as the flyer says it (Studio, 2 Bedrooms, Townhouse, Residential Lot...). FH matches it inside the type; when it is unsure it offers choices.'),
            'furnishing' => $schema->string()->enum(DraftCatalog::furnishingNames())->description('How furnished it is.'),
            'project' => $schema->string()->max(120)->description('The development or condominium, as named. FH matches it to one of its projects; it never adds one.'),
            'project_id' => $schema->integer()->min(1)->description('A project id from "choices" in an earlier answer.'),
            'title' => $schema->string()->min(10)->max(255)->description('The listing title, written as the instructions say.'),
            'description' => $schema->string()->max(3000)->description('The description, only from what the flyer says.'),
            'price' => $schema->number()->min(0)->max(self::MONEY_MAX)->description('The price in pesos. For Assume Balance, only the cash-out the buyer pays up front. Never guess it.'),
            'bedroom_count' => $schema->integer()->min(0)->max(50)->description('Bedrooms.'),
            'bathroom_count' => $schema->integer()->min(0)->max(50)->description('Bathrooms.'),
            'garage_count' => $schema->integer()->min(0)->max(50)->description('Parking slots.'),
            'lot_area' => $schema->number()->min(0)->max(9999999)->description('Lot area in square metres.'),
            'floor_area' => $schema->number()->min(0)->max(9999999)->description('Floor area in square metres.'),
            'turnover_status' => $schema->string()->enum(['pre_selling', 'under_construction', 'rfo'])->description('Not for Assume Balance (put it in assume).'),
            'amenities' => $schema->array()->items($schema->string()->enum(DraftCatalog::amenityNames()))->max(40)->description('The amenities, from the list. This is the whole list: it replaces what was saved.'),
            'barangay' => $schema->string()->max(120)->description('The barangay, as named. Give its city (or province) too.'),
            'city' => $schema->string()->max(120)->description('The city or municipality.'),
            'province' => $schema->string()->max(120)->description('The province.'),
            'barangay_id' => $schema->integer()->min(1)->description('A barangay id from "choices" in an earlier answer.'),
            'street' => $schema->string()->max(200)->description('The street or the unit and building, as written.'),
            'ats_expiration_date' => $schema->string()->description('When the ATS expires, as YYYY-MM-DD. Only if the agent says so.'),
            'assume' => $assume,
            'notes' => $schema->string()->max(1000)->description('Anything the agent should double-check on the website, like "price read from a handwritten flyer".'),
            'clear' => $schema->array()->items($schema->string()->enum(array_keys(DraftComposer::CLEARABLE)))->max(25)->description('Things saved earlier to take out again.'),
        ];
    }

    protected function rules(): array
    {
        // The pasalo terms are held to the same rules as the create form's (StoreListingRequest), by reading them from it.
        // The form lets a number be any size and a date be however it is written; a prepared listing is held to what a
        // listing keeps: money up to MONEY_MAX, and the date as YYYY-MM-DD.
        $assume = [];

        foreach ((new StoreListingRequest)->rules() as $field => $rule) {
            if (! str_starts_with($field, 'assume.')) {
                continue;
            }

            $rule = is_string($rule) ? explode('|', $rule) : $rule;

            if ($field === 'assume.turnover_date') {
                $rule = array_map(fn (mixed $each): mixed => $each === 'date' ? 'date_format:Y-m-d' : $each, $rule);
            } elseif (in_array('numeric', $rule, true) && preg_grep('/^max:/', array_filter($rule, 'is_string')) === []) {
                $rule[] = 'max:'.self::MONEY_MAX;
            }

            $assume[$field] = $rule;
        }

        return [
            'draft_id' => ['nullable', 'string', 'regex:/^[A-Za-z]{32}$/'],
            'lead_id' => ['nullable', 'integer', 'min:1'],
            'category' => ['nullable', 'string', 'max:40'],
            'property_type' => ['nullable', 'string', 'max:40'],
            'property_subtype' => ['nullable', 'string', 'max:60'],
            'furnishing' => ['nullable', 'string', 'max:40'],
            'project' => ['nullable', 'string', 'max:120'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:3000'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:'.self::MONEY_MAX],
            'bedroom_count' => ['nullable', 'integer', 'min:0', 'max:50'],
            'bathroom_count' => ['nullable', 'integer', 'min:0', 'max:50'],
            'garage_count' => ['nullable', 'integer', 'min:0', 'max:50'],
            'lot_area' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'floor_area' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'turnover_status' => ['nullable', Rule::in(['pre_selling', 'under_construction', 'rfo'])],
            'amenities' => ['nullable', 'array', 'max:40'],
            'amenities.*' => ['string', 'max:60'],
            'barangay' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'province' => ['nullable', 'string', 'max:120'],
            'barangay_id' => ['nullable', 'integer', 'min:1'],
            'street' => ['nullable', 'string', 'max:200'],
            'ats_expiration_date' => ['nullable', 'date_format:Y-m-d'],
            'assume' => ['nullable', 'array'],
            ...$assume,
            'notes' => ['nullable', 'string', 'max:1000'],
            'clear' => ['nullable', 'array', 'max:25'],
            'clear.*' => ['string', Rule::in(array_keys(DraftComposer::CLEARABLE))],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // A field sent empty is a field not sent: a model that has nothing for one often says so with "".
        $input = array_filter($input, fn (mixed $value): bool => $value !== null && $value !== '');

        // A lead's answers are read on the server and put in the prepared listing: that is leads, and it is open only where
        // the Leads and inquiries switch is (as my_listing_change_prepare and my_save_reply_draft are).
        if (isset($input['lead_id']) && ! CapabilitySwitch::allows(Capability::Records, $actor->role)) {
            throw new Refusal('Starting a prepared listing from a lead is not available right now.');
        }

        return DraftComposer::save($actor->user, $input, $actor->key, $actor->connection);
    }

    /**
     * Which fields were given, never what they said: what is written on a flyer (names, an owner's number) does
     * not belong in the record of who asked what.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function kept(array $arguments): array
    {
        $fields = array_keys(array_filter($arguments, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []));
        sort($fields);

        return ['fields' => implode(',', $fields)];
    }

    /** The refusals name what was sent ("the category 'X' is not one FH has"), which is the flyer's text: not kept. */
    protected function keptError(string $message): string
    {
        return 'refused, nothing saved';
    }

    protected function invalid(ValidationException $e): string
    {
        $mistakes = collect($e->errors())->flatten()->unique()->values();

        return $mistakes->count() === 1
            ? 'Nothing was saved. '.$mistakes[0]
            : 'Nothing was saved. Fix these, then save again: '.$mistakes->map(fn (string $mistake, int $i): string => ($i + 1).') '.$mistake)->implode(' ');
    }

    protected function ignored(array $sent, array $input): array
    {
        $notes = [];

        foreach (array_keys($sent) as $name) {
            if (! array_key_exists($name, $input)) {
                $notes[] = $name.': '.(self::ELSEWHERE[$name] ?? 'this tool does not take it').' (not saved)';
            }
        }

        return $notes;
    }

    protected function mishap(): string
    {
        return 'Something went wrong on our side, and the prepared listing may not have been saved. Check with my_listing_drafts before saving again; if it keeps happening, tell the FH team.';
    }

    /** What a flyer says is not kept: only the size of the answer is. */
    protected function keepsAnswer(): bool
    {
        return false;
    }
}
