<?php

namespace App\Services\McpListingSearch;

use Illuminate\Support\Facades\DB;

/**
 * The website's own short lists a search is looked up in: the property types with their subtypes (27 rows in all)
 * and the categories (4 rows). Read once for a call, so a type is held to the ids of its subtypes, which the
 * property attributes have an index on, and never to a name matched in a join.
 */
final class Catalog
{
    /** @var list<object{id: int, name: string, type: string}>|null */
    private ?array $subtypes = null;

    /**
     * The subtypes of a type, or only the named ones. Null when the website has no such type, or none of those subtypes.
     *
     * @param  list<string>|null  $names  subtype names; null is the whole type
     */
    public function clause(string $label, string $type, ?array $names = null): ?TypeClause
    {
        $wanted = $names === null ? null : array_map('mb_strtolower', $names);
        $ids = [];
        $typeName = null;

        foreach ($this->subtypes() as $subtype) {
            if (mb_strtolower($subtype->type) !== mb_strtolower($type)) {
                continue;
            }

            if ($wanted === null || in_array(mb_strtolower($subtype->name), $wanted, true)) {
                $ids[] = (int) $subtype->id;
                $typeName = $subtype->type;
            }
        }

        return $ids === [] ? null : new TypeClause($label, (string) $typeName, $ids, in_array($typeName, PublicListings::BUILDINGS, true));
    }

    /**
     * The ids of the categories with these names (a name the website does not have is simply not there).
     *
     * @param  list<string>  $names
     * @return list<int>
     */
    public function categoryIds(array $names): array
    {
        return DB::table('categories')->whereIn('name', $names)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return list<object{id: int, name: string, type: string}> */
    private function subtypes(): array
    {
        return $this->subtypes ??= DB::table('property_subtypes')
            ->join('property_types', 'property_types.id', '=', 'property_subtypes.property_type_id')
            ->get(['property_subtypes.id', 'property_subtypes.name', 'property_types.name as type'])
            ->all();
    }
}
