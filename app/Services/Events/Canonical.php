<?php

namespace App\Services\Events;

/**
 * A value written one way whichever way it was built: keyed arrays with their keys in order, lists in the order they
 * have. Two payloads that mean the same thing compare equal as this text, which `===` on arrays does not do: it
 * is sensitive to the order of the keys, and a JSON column (MySQL's) hands them back in an order of its own.
 */
final class Canonical
{
    public static function form(mixed $value): string
    {
        return (string) json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function same(mixed $a, mixed $b): bool
    {
        return self::form($a) === self::form($b);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $sorted = array_map(fn (mixed $item): mixed => self::sorted($item), $value);

        if (! array_is_list($sorted)) {
            ksort($sorted, SORT_STRING);
        }

        return $sorted;
    }
}
