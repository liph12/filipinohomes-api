<?php

namespace App\Services\McpListingSearch;

/**
 * A place a search is held to, already looked up: the ids of the website's own places, never the words somebody
 * typed. A province is all its cities; a city is its rows (a few cities are listed twice in the registry);
 * a barangay is its rows inside one city.
 */
final class Place
{
    /**
     * @param  string  $label  how it is said back ("Lahug, Cebu City, Cebu"), made of the website's own names
     * @param  'province'|'city'|'barangay'  $level
     * @param  list<int>  $cityIds  the cities it covers
     * @param  list<int>  $barangayIds  only for a barangay: its ids
     * @param  list<int>  $provinceIds  the province(s) it is in, to widen to when it holds too little
     */
    public function __construct(
        public readonly string $label,
        public readonly string $level,
        public readonly array $cityIds,
        public readonly array $barangayIds = [],
        public readonly array $provinceIds = [],
        public readonly ?string $cityLabel = null,
    ) {}

    /** The same place under another name (a buyer's "Cebu" for the province of that name). */
    public function named(string $label): self
    {
        return new self($label, $this->level, $this->cityIds, $this->barangayIds, $this->provinceIds, $this->cityLabel);
    }
}
