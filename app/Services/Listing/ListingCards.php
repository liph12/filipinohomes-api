<?php

namespace App\Services\Listing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a listing's card on the website shows beyond its facts, for the MCP server's listing cards (find_listings):
 * its main photo (the first of featured_photo) and the agent who listed it, by name with their public profile. No
 * contact detail. A plain read on the listings and agents tables: the Listing model saves when it is read.
 */
final class ListingCards
{
    /**
     * @param  list<int>  $ids
     * @return array<int, array{photo: ?string, agent: ?array{id: int, name: string, slug: string}}> by listing id
     */
    public function of(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('listings')
            ->leftJoin('agents as a', 'a.id', '=', 'listings.agent_id')
            ->whereIn('listings.id', $ids)
            ->get(['listings.id', 'listings.featured_photo', 'a.id as agent_id', 'a.first_name', 'a.last_name']);
        $out = [];
        foreach ($rows as $row) {
            $name = trim(preg_replace('/\s+/u', ' ', $row->first_name.' '.$row->last_name) ?? '');
            $out[(int) $row->id] = [
                'photo' => self::firstPhoto($row->featured_photo),
                'agent' => $row->agent_id !== null && $name !== '' ? ['id' => (int) $row->agent_id, 'name' => $name, 'slug' => (Str::slug($name) !== '' ? Str::slug($name).'-' : '').$row->agent_id] : null,
            ];
        }

        return $out;
    }

    /** The first https address of a photo column (a JSON list or one address), as a card shows it. */
    public static function firstPhoto(mixed $value): ?string
    {
        if (is_string($value) && str_starts_with(ltrim($value), '[')) {
            $value = json_decode($value, true);
        }
        $url = is_array($value) ? ($value[0] ?? null) : $value;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }
}
