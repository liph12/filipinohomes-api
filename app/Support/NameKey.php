<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The key two accounts share when they are probably the same person: first + last name, with case, accents, punctuation,
 * extra spaces, a middle initial typed into the first name and a trailing Jr/Sr/II/III/IV left out. The middle name is
 * never part of it ("Maria Santos" and "Maria Clara Santos" are different keys: the middle name can sit in either column).
 */
final class NameKey
{
    private const SUFFIXES = ['jr', 'sr', 'ii', 'iii', 'iv'];

    /** What a form gets filled with when nobody typed a name ("None None", "N/A"): sixteen of them are not one person. */
    private const PLACEHOLDERS = ['none', 'null', 'unknown', 'tbd', 'n a'];

    public static function of(?string $first, ?string $last): ?string
    {
        $first = self::tokens($first);
        $last = self::tokens($last);

        // Checked on the words as typed: "N/A" would otherwise lose its trailing letter as an initial.
        if (in_array(implode(' ', $first), self::PLACEHOLDERS, true) || in_array(implode(' ', $last), self::PLACEHOLDERS, true)) {
            return null;
        }

        // "Maria S." typed into the first name: a trailing single letter is an initial, not part of the name.
        while (count($first) > 1 && mb_strlen(end($first)) === 1) {
            array_pop($first);
        }
        while (count($last) > 1 && in_array(end($last), self::SUFFIXES, true)) {
            array_pop($last);
        }

        if ($first === [] || $last === []) {
            return null;
        }

        return implode(' ', $first).'|'.implode(' ', $last);
    }

    /** The key as words an admin can read ("maria santos"). */
    public static function label(string $key): string
    {
        return str_replace('|', ' ', $key);
    }

    /** @return list<string> */
    private static function tokens(?string $name): array
    {
        $ascii = Str::lower(Str::ascii((string) $name));
        $clean = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));

        return $clean === '' ? [] : explode(' ', $clean);
    }
}
