<?php

namespace App\Services\ListingDrafts;

use App\Models\Amenity;
use App\Models\Category;
use App\Models\Furnishing;
use App\Models\PropertySubtype;
use App\Models\PropertyType;
use Illuminate\Support\Facades\Cache;

/**
 * The words a listing is made of, as FH has them: categories, property types and their subtypes, furnishings
 * and amenities. Claude writes names (what a flyer says), the form stores ids, and this is where one becomes the
 * other. The names a tool offers are read from here too, so what Claude is told it may say is what FH has.
 *
 * Read from the database and kept for a few minutes: these tables change a few times a year.
 */
final class DraftCatalog
{
    private const KEY = 'listing-drafts:catalog:v1';

    private const SECONDS = 600;

    /** What people call a category, said another way. Keys are simplified (see simple()). */
    private const CATEGORY_WORDS = [
        'sale' => 'For Sale',
        'buy' => 'For Sale',
        'rent' => 'For Rent',
        'lease' => 'For Rent',
        'foreclosure' => 'Foreclosed',
        'assume' => 'Assume Balance',
        'forassume' => 'Assume Balance',
        'pasalo' => 'Assume Balance',
    ];

    /**
     * @return array{categories: array<int, string>, types: array<int, string>, subtypes: array<int, array{type_id: int, name: string}>, furnishings: array<int, string>, amenities: list<string>}
     */
    public static function all(): array
    {
        return Cache::remember(self::KEY, self::SECONDS, fn (): array => [
            'categories' => Category::query()->orderBy('id')->pluck('name', 'id')->all(),
            'types' => PropertyType::query()->orderBy('id')->pluck('name', 'id')->all(),
            'subtypes' => PropertySubtype::query()->orderBy('id')->get(['id', 'name', 'property_type_id'])
                ->mapWithKeys(fn ($row): array => [(int) $row->id => ['type_id' => (int) $row->property_type_id, 'name' => (string) $row->name]])
                ->all(),
            'furnishings' => Furnishing::query()->orderBy('id')->pluck('name', 'id')->all(),
            'amenities' => Amenity::query()->orderBy('name')->pluck('name')->map(fn ($name): string => (string) $name)->all(),
        ]);
    }

    public static function flush(): void
    {
        Cache::forget(self::KEY);
    }

    /** @return list<string> */
    public static function categoryNames(): array
    {
        return array_values(self::all()['categories']);
    }

    /** @return list<string> */
    public static function typeNames(): array
    {
        return array_values(self::all()['types']);
    }

    /** @return list<string> */
    public static function furnishingNames(): array
    {
        return array_values(self::all()['furnishings']);
    }

    /** @return list<string> */
    public static function amenityNames(): array
    {
        return self::all()['amenities'];
    }

    public static function categoryId(string $name): ?int
    {
        // An old name first ("For Assume" is "Assume Balance" now), then a way of saying it ("pasalo", "rent").
        $name = Category::currentName($name);

        return self::idByName(self::all()['categories'], self::CATEGORY_WORDS[self::simple($name)] ?? $name);
    }

    public static function typeId(string $name): ?int
    {
        return self::idByName(self::all()['types'], $name);
    }

    public static function furnishingId(string $name): ?int
    {
        return self::idByName(self::all()['furnishings'], $name);
    }

    public static function categoryName(?int $id): ?string
    {
        return $id === null ? null : (self::all()['categories'][$id] ?? null);
    }

    public static function typeName(?int $id): ?string
    {
        return $id === null ? null : (self::all()['types'][$id] ?? null);
    }

    public static function furnishingName(?int $id): ?string
    {
        return $id === null ? null : (self::all()['furnishings'][$id] ?? null);
    }

    public static function subtypeName(?int $id): ?string
    {
        return $id === null ? null : (self::all()['subtypes'][$id]['name'] ?? null);
    }

    public static function subtypeTypeId(?int $id): ?int
    {
        return $id === null ? null : (self::all()['subtypes'][$id]['type_id'] ?? null);
    }

    /** Whether this is Assume Balance (pasalo): its price is the cash-out only, and it has its own terms. */
    public static function isAssume(?int $categoryId): bool
    {
        return $categoryId !== null && self::categoryName($categoryId) === 'Assume Balance';
    }

    /**
     * Which subtype a name means, inside one property type when it is known (the subtype is how a type is
     * known when it is not). Said the way FH has it, or plainly one of them ("2 Bedroom" for "2 Bedrooms",
     * "Beach House" for "Beach House / Resort"). When it is more than one, the ones it could be.
     *
     * @return array{id: int|null, type_id: int|null, choices: list<array{id: int, name: string, type: string}>}
     */
    public static function subtype(?int $typeId, string $name): array
    {
        $want = self::simple($name);
        $pool = [];

        foreach (self::all()['subtypes'] as $id => $row) {
            if ($typeId === null || $row['type_id'] === $typeId) {
                $pool[$id] = $row;
            }
        }

        $exact = array_filter($pool, fn (array $row): bool => self::simple($row['name']) === $want);
        $near = $exact !== [] ? $exact : array_filter($pool, function (array $row) use ($want): bool {
            $have = self::simple($row['name']);

            return $want !== '' && (str_contains($have, $want) || str_contains($want, $have));
        });

        $choices = array_map(fn (int $id, array $row): array => ['id' => $id, 'name' => $row['name'], 'type' => (string) self::typeName($row['type_id'])], array_keys($near), array_values($near));

        if (count($choices) === 1) {
            return ['id' => $choices[0]['id'], 'type_id' => self::subtypeTypeId($choices[0]['id']), 'choices' => []];
        }

        return ['id' => null, 'type_id' => null, 'choices' => array_slice($choices, 0, 8)];
    }

    /**
     * Amenity names said however, as FH's own.
     *
     * @param  list<string>  $names
     * @return array{matched: list<string>, unknown: list<string>}
     */
    public static function amenities(array $names): array
    {
        $byKey = [];

        foreach (self::amenityNames() as $name) {
            $byKey[self::simple($name)] = $name;
        }

        $matched = [];
        $unknown = [];

        foreach ($names as $name) {
            $own = $byKey[self::simple($name)] ?? null;

            if ($own === null) {
                $unknown[] = $name;
            } elseif (! in_array($own, $matched, true)) {
                $matched[] = $own;
            }
        }

        return ['matched' => $matched, 'unknown' => $unknown];
    }

    /** A name as it is compared: lowercase letters and digits, and a plural "s" at the end ignored. */
    public static function simple(string $name): string
    {
        $key = (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($name));

        return strlen($key) > 3 ? rtrim($key, 's') : $key;
    }

    /** @param  array<int, string>  $names */
    private static function idByName(array $names, string $name): ?int
    {
        $want = self::simple($name);

        foreach ($names as $id => $own) {
            if (self::simple($own) === $want) {
                return (int) $id;
            }
        }

        return null;
    }
}
