<?php

namespace App\Services\McpListingSearch;

/**
 * A search ready to run: what is wanted (Wish), what was understood on the way (notes), and, when it came from
 * a buyer lead, what the lead asked and which of its answers are still in force (an argument given next to the
 * lead replaces the lead's answer for that part).
 */
final class Search
{
    /**
     * @param  list<string>  $notes  what the caller should know about how the ask was read
     * @param  array<string, mixed>|null  $lead  the lead as it goes into the answer: id, link, what it asked for, what was not searched
     * @param  list<'budget'|'types'|'bedrooms'|'areas'>  $fromLead  the parts of the search that are the lead's
     * @param  string|null  $project  the development asked for, by its own name
     * @param  string|null  $budget  the lead's budget as the form says it ("₱3M – 5M")
     */
    public function __construct(
        public readonly Wish $wish,
        public readonly array $notes = [],
        public readonly ?array $lead = null,
        public readonly array $fromLead = [],
        public readonly ?string $project = null,
        public readonly ?string $budget = null,
    ) {}
}
