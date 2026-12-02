<?php

namespace App\Services\McpListingSearch;

/**
 * What a client wants, in the website's own terms: the whole of a search, already looked up. Built from the
 * arguments of the tool, or from a buyer lead (Wishes), and read by the finder; nothing in it is text that
 * somebody wrote.
 *
 * Every part is optional, and an empty part asks for nothing: no categories is every category, no types every
 * type, no places anywhere.
 */
final class Wish
{
    /**
     * @param  list<string>  $categories  category names
     * @param  list<TypeClause>  $types
     * @param  list<int>  $bedrooms  exact bedroom counts (0 is a studio)
     * @param  int|null  $bedroomsFrom  this many bedrooms or more
     * @param  list<Place>  $places
     * @param  list<int>  $projectIds
     */
    public function __construct(
        public readonly array $categories = [],
        public readonly array $types = [],
        public readonly ?int $minPrice = null,
        public readonly ?int $maxPrice = null,
        public readonly array $bedrooms = [],
        public readonly ?int $bedroomsFrom = null,
        public readonly array $places = [],
        public readonly array $projectIds = [],
    ) {}

    public function asksForBedrooms(): bool
    {
        return $this->bedrooms !== [] || $this->bedroomsFrom !== null;
    }

    /** Whether the price is held to a range (what an Assume Balance listing's price cannot be compared in). */
    public function asksForPrice(): bool
    {
        return $this->minPrice !== null || $this->maxPrice !== null;
    }
}
