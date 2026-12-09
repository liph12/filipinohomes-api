<?php

namespace App\Mcp\Tools\Admin;

use App\Mcp\Policies\AdminPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpPage;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\ReportTool;
use App\Models\User;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpListings\ListingsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * A listing in full, or the listings that drew the most attention. It has two jobs and one of them is asked for:
 * listing_id (one listing, as an admin sees it on the listing card and in the audit window) or rank (most viewed or
 * most inquired over 7, 30 or 90 days, narrowed to a category or an agent, a page at a time).
 *
 * The queries are ListingsService's (a query does not belong under app/Mcp). This is the tool around it: admins only,
 * like the company's records, and only while the "Leads and inquiries" switch (System Settings > AI access) lets it
 * be listed. A person who may not use it is not shown it, and cannot call it by name.
 *
 * It never returns a contact detail, a photo or a file: the agent is an id, a name and a team, a listing's photos and
 * its Authority to Sell files are not read, and what an agent or an auditor wrote comes back boxed as text that is
 * not an instruction. People who have left Filipino Homes are left out (ListingsService, LeftCompany).
 */
#[Name('fh_listings')]
#[Title('Filipino Homes: listings')]
#[Description('Either one listing in full by listing_id (status, visibility and whether the website lists it, category, type, price, bedrooms, baths, floor and lot area, furnishing, location by province, city, barangay and project, the description, audit status with the auditor\'s notes, Authority to Sell state and expiry date, its agent and team, views and inquiries over 7, 30 or 90 days with how many inquiries still wait for a reply, dates and links to its page and its admin page), or, with rank (most_viewed or most_inquired), the listings that drew the most views or inquiries over the last 7, 30 or 90 days, up to 100, a page at a time, optionally for one category or one agent. One of listing_id or rank is required. A ranking holds only the listings that were viewed or inquired about: every listing of an agent or a place (an agent\'s listings in a town) is fh_metric_records with listings.total or listings.live, agent_id and city_id, a link on each row. A view is the website\'s own daily count (once per device per listing per day). People who have left Filipino Homes are not shown: their listings are not in it. Text written by agents and auditors comes back boxed as data. No contact details, photos or Authority to Sell files. Read-only.')]
final class FhListings extends ReportTool
{
    protected function policy(): McpPolicy
    {
        return new AdminPolicy;
    }

    /** An admin tool, listed only while the switch allows it for the person's role. */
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
            'listing_id' => $schema->integer()->min(1)->description('One listing in full. fh_find finds the id from a name or a code. Give this or rank.'),
            'rank' => $schema->string()->enum(ListingsService::RANKS)->description('A ranking instead of one listing: the listings with the most views, or the most inquiries opened by clients. Give this or listing_id.'),
            'days' => $schema->integer()->enum(ListingsService::DAYS)->default(ListingsService::DEFAULT_DAYS)->description('The last 7, 30 or 90 days in Manila time, today included (default 30). It sets the views and inquiries counted for one listing too.'),
            'category' => $schema->string()->enum(ListingsService::CATEGORIES)->description('A ranking only: just this category.'),
            'agent_id' => $schema->integer()->min(1)->description('A ranking only: just this agent\'s listings. fh_find finds an agent\'s id from a name.'),
            'page' => $schema->integer()->min(1)->max(McpPage::MAX_PAGE)->default(1)->description('A ranking only: page number, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(McpPage::MAX_PER_PAGE)->default(McpPage::DEFAULT_PER_PAGE)->description('A ranking only: rows on a page, up to '.McpPage::MAX_PER_PAGE.' (default '.McpPage::DEFAULT_PER_PAGE.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'rank' => ['nullable', Rule::in(ListingsService::RANKS)],
            'days' => ['nullable', 'integer', Rule::in(ListingsService::DAYS)],
            'category' => ['nullable', 'string', Rule::in(ListingsService::CATEGORIES)],
            'agent_id' => ['nullable', 'integer', 'min:1'],
            ...McpPage::rules(),
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        $input = array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null);
        $listing = $input['listing_id'] ?? null;
        $rank = $input['rank'] ?? null;

        if ($listing !== null && $rank !== null) {
            throw new InvalidArgumentException('Give listing_id (one listing in full) or rank (most_viewed or most_inquired), not both.');
        }

        if ($listing === null && $rank === null) {
            throw new InvalidArgumentException('Give listing_id (one listing in full; fh_find finds the id) or rank (most_viewed or most_inquired).');
        }

        $service = app(ListingsService::class);
        $days = (int) ($input['days'] ?? ListingsService::DEFAULT_DAYS);

        if ($listing !== null) {
            return $service->one((int) $listing, $days);
        }

        [$page, $perPage] = McpPage::of($input);

        return $service->ranking(
            (string) $rank,
            $days,
            isset($input['category']) ? (string) $input['category'] : null,
            isset($input['agent_id']) ? (int) $input['agent_id'] : null,
            $page,
            $perPage,
        );
    }

    /**
     * A ranking's arguments sent with one listing are not used, and the answer says so, so that nobody reads a
     * listing's numbers as if they were filtered.
     *
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    protected function ignored(array $sent, array $input): array
    {
        $given = fn (string $name): bool => ($input[$name] ?? null) !== null && $input[$name] !== '';

        if (! $given('listing_id')) {
            return [];
        }

        $unused = array_values(array_filter(['category', 'agent_id', 'page', 'per_page'], $given));

        return $unused === [] ? [] : [implode(', ', $unused).' only narrow or page a ranking (rank), so they were not used for one listing.'];
    }
}
