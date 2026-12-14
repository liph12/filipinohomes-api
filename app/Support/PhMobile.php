<?php

namespace App\Support;

/**
 * A Philippine mobile number, however it was typed, as the digits a text is addressed to.
 *
 * Agents' numbers are kept as they were typed: "09171234567", "+639171234567", "9171234567", "(+63) 917-123-4567".
 * All of those are one number. Anything else (a landline, a number of another country, a word) is not one a text can
 * be sent to from here, and gives null: the caller leaves the text out and says why, never guesses.
 */
final class PhMobile
{
    /** "639171234567", or null when this is not a Philippine mobile number. */
    public static function msisdn(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';

        // 9XXXXXXXXX on its own, after the trunk 0, after the country code, or after both ("+63 (0)917…").
        return preg_match('/^(?:63|0|630)?(9\d{9})$/', $digits, $m) === 1 ? '63'.$m[1] : null;
    }

    /** "639171234567" → "0917 123 4567", for a log line or a screen. */
    public static function display(string $msisdn): string
    {
        $national = '0'.substr($msisdn, -10);

        return substr($national, 0, 4).' '.substr($national, 4, 3).' '.substr($national, 7);
    }
}
