<?php

namespace App\Services\McpListingSearch;

/**
 * One kind of property a search asks for, already looked up: a type (or some of its subtypes) as the ids of the
 * website's own property subtypes.
 */
final class TypeClause
{
    /**
     * @param  string  $label  what it is called ("Condominium", "House and Lot")
     * @param  string  $type  the property type it belongs to ("House")
     * @param  list<int>  $subtypeIds  the subtypes it covers (never empty)
     * @param  bool  $buildings  whether a bedroom count means something for it (a house, a condominium)
     */
    public function __construct(
        public readonly string $label,
        public readonly string $type,
        public readonly array $subtypeIds,
        public readonly bool $buildings,
    ) {}
}
