<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The area a listing's own title (or, failing that, its project's name) names, when that is a different barangay of
 * the same city than the one saved on the listing.
 *
 * Why it exists: the title and description writers are told where a listing is from its saved barangay. The saved
 * barangay and the name people use for the place are often not the same name: "Apple One Banawa Heights" is saved
 * under Guadalupe, a "Mactan" resort under Maribago, "Camella Talamban" under Pit-os. Told only "Guadalupe", the
 * writer replaced the agent's "Banawa" with it, and the scorer marked the agent's own title down for naming the
 * "wrong" place, so the swapped title looked like the better one. When the title already names another barangay
 * of the same city, that is the name the writers keep.
 *
 * The address is never read: a street is often named after the barangay next door. Neither is the project's own
 * saved location: a listing's barangay is filled in from it, so it is where the saved name came from.
 */
class WrittenArea
{
    /** Shorter names ("Luz", "Apas" is 4 and stays) match too many ordinary words. */
    private const MIN_LENGTH = 4;

    /**
     * Barangay names that are ordinary words in a building's name: "Seda Central Bloc" and "Vertex Central" are
     * not in Cebu City's barangay Central, nor "Centro Spatial" in Davao's Centro. Measured on the listings and
     * projects of Dec 2026: these two were the only names that matched as a word and never as the place.
     */
    private const ORDINARY_WORDS = ['central', 'centro'];

    /**
     * Read in this order, stopping at the first text that names a barangay of the city: the title, then the
     * project's name ("Apple One Banawa Heights"). A text that names the saved barangay settles it: nothing to keep.
     *
     * @param  array<string, mixed>  $context  the writers' context: `barangay` and `city` names, optionally
     *                                         `province`, `project_name` and `address_id` (the saved barangay's id)
     * @return array{written: string, saved: string, source: string}|null `source` is "title" or "project name";
     *                                                                    null when nothing names another barangay
     *                                                                    of the city, or the city is unknown
     */
    public static function named(string $title, array $context): ?array
    {
        $texts = array_filter([
            'title' => trim($title),
            'project name' => is_string($context['project_name'] ?? null) ? trim($context['project_name']) : '',
        ], fn (string $text) => $text !== '');
        if ($texts === []) {
            return null;
        }

        $place = self::savedPlace($context);
        if ($place === null) {
            return null;
        }

        $siblings = DB::table('barangays')->where('city_id', $place['city_id'])->pluck('name')->all();
        $saved = self::bare($place['barangay']);

        foreach ($texts as $source => $text) {
            if (self::names($text, $saved)) {
                return null;
            }
            $written = self::pick($text, $saved, $siblings, [$place['city'], $place['province']]);
            if ($written !== null) {
                return ['written' => $written, 'saved' => $saved, 'source' => $source];
            }
        }

        return null;
    }

    /**
     * The barangay a text names instead of the saved one. Pure: no database.
     *
     * @param  list<string>  $siblings  every barangay name of the saved barangay's city
     * @param  list<string|null>  $wider  the city and province names: a barangay that is a word of one of them
     *                                    ("Princesa" in "Puerto Princesa City") is the city being named, not it
     */
    public static function pick(string $title, string $saved, array $siblings, array $wider = []): ?string
    {
        $saved = self::bare($saved);
        if ($saved === '' || self::names($title, $saved)) {
            return null;
        }

        $found = [];
        foreach ($siblings as $name) {
            $name = self::bare((string) $name);
            if (mb_strlen($name) < self::MIN_LENGTH || mb_strtolower($name) === mb_strtolower($saved)
                || in_array(mb_strtolower($name), self::ORDINARY_WORDS, true)) {
                continue;
            }
            foreach ($wider as $place) {
                if (is_string($place) && self::names($place, $name)) {
                    continue 2;
                }
            }
            if (self::names($title, $name)) {
                $found[] = $name;
            }
        }
        if ($found === []) {
            return null;
        }

        // "Basak San Nicolas" over "Basak": the longest name is the most specific one the title can mean.
        usort($found, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return $found[0];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{barangay: string, city_id: int, city: string, province: string|null}|null
     */
    private static function savedPlace(array $context): ?array
    {
        $query = DB::table('barangays as b')
            ->join('cities as c', 'c.id', '=', 'b.city_id')
            ->leftJoin('provinces as p', 'p.id', '=', 'c.province_id')
            ->select('b.name as barangay', 'c.id as city_id', 'c.name as city', 'p.name as province');

        $id = $context['address_id'] ?? null;
        $barangay = is_string($context['barangay'] ?? null) ? trim($context['barangay']) : '';
        $city = is_string($context['city'] ?? null) ? trim($context['city']) : '';

        if (is_numeric($id) && (int) $id > 0) {
            $rows = $query->where('b.id', (int) $id)->limit(2)->get();
        } elseif ($barangay !== '' && $city !== '') {
            $query->where('b.name', $barangay)->where('c.name', $city);
            $province = is_string($context['province'] ?? null) ? trim($context['province']) : '';
            if ($province !== '') {
                $query->where('p.name', $province);
            }
            $rows = $query->limit(2)->get();
        } else {
            return null;
        }

        // Two cities with this barangay and city name and no province to tell them apart: not safe to guess.
        if ($rows->count() !== 1) {
            return null;
        }
        $row = $rows->first();

        return [
            // The name the writers were given wins when there is one: it is what the title is compared with.
            'barangay' => $barangay !== '' ? $barangay : (string) $row->barangay,
            'city_id' => (int) $row->city_id,
            'city' => (string) $row->city,
            'province' => $row->province !== null ? (string) $row->province : null,
        ];
    }

    /** "Tejero (Villa Gonzalo)" → "Tejero": the name as a title would write it. */
    private static function bare(string $name): string
    {
        return trim((string) preg_replace('/\s*\(.*$/u', '', $name));
    }

    /** Whether the text names the place as whole words ("Banawa", never the "Banawa" inside "Banawan"). */
    private static function names(string $text, string $name): bool
    {
        return $name !== '' && preg_match('/(?<![\pL\pN])'.preg_quote($name, '/').'(?![\pL\pN])/iu', $text) === 1;
    }
}
