<?php

namespace App\Support;

/**
 * What a text message can carry, and what it costs.
 *
 * A text is written in the GSM alphabet: 160 characters to a credit, 153 each once it runs over. One character from
 * outside it (the peso sign, an emoji, Word's curly quotes, an em dash) either stops the message arriving or turns the
 * whole of it into the 70-character kind, so everything sent is brought into the alphabet first. The same rules the
 * NATCON API keeps in App\Support\SmsMessage; "ñ", "é" and "à" are in the alphabet, so names are safe.
 */
final class SmsText
{
    private const BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡"
        .'ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';

    /** In the alphabet, but each takes two characters of the 160. */
    private const EXTENDED = '^{}\\[~]|€';

    private const SWAPS = [
        "\u{2019}" => "'", "\u{2018}" => "'", "\u{201A}" => "'", "\u{201B}" => "'", "\u{2032}" => "'",
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{201F}" => '"', "\u{2033}" => '"',
        "\u{2013}" => '-', "\u{2014}" => '-', "\u{2212}" => '-', "\u{2011}" => '-', "\u{2010}" => '-', "\u{00B7}" => '-',
        "\u{2026}" => '...', "\u{00A0}" => ' ', "\u{2022}" => '*', "\u{00D7}" => 'x', "\u{00F7}" => '/',
        // The peso sign is written PHP where the alphabet cannot hold it.
        "\u{20B1}" => 'PHP ',
    ];

    /** The text with everything a message cannot carry swapped for its plain spelling, or left out when it has none. */
    public static function toGsm(string $text): string
    {
        $kept = '';
        foreach (mb_str_split(strtr($text, self::SWAPS)) as $char) {
            if (self::carries($char)) {
                $kept .= $char;
            }
        }

        // A character left out can leave two spaces where it was.
        return trim((string) preg_replace('/ {2,}/', ' ', $kept));
    }

    /** How many of the 160 this text takes: one each, two for the few doubled characters. */
    public static function length(string $text): int
    {
        $length = 0;
        foreach (mb_str_split($text) as $char) {
            $length += str_contains(self::EXTENDED, $char) ? 2 : 1;
        }

        return $length;
    }

    /** Credits one copy of this text costs. For a text already in the alphabet (see toGsm). */
    public static function credits(string $text): int
    {
        $length = self::length($text);

        return $length <= 160 ? 1 : (int) ceil($length / 153);
    }

    /** The text cut to at most this many of the 160, ending "..." when anything was cut. */
    public static function limit(string $text, int $max): string
    {
        if (self::length($text) <= $max) {
            return $text;
        }

        $kept = '';
        foreach (mb_str_split($text) as $char) {
            if (self::length($kept.$char) > $max - 3) {
                break;
            }
            $kept .= $char;
        }

        // At the end of a word where one is near, so the cut does not fall inside it ("200 s...").
        $space = mb_strrpos($kept, ' ');
        if ($space !== false && mb_strlen($kept) - $space <= 12) {
            $kept = mb_substr($kept, 0, $space);
        }

        return rtrim($kept, ' ,;:-(').'...';
    }

    private static function carries(string $char): bool
    {
        return str_contains(self::BASIC, $char) || str_contains(self::EXTENDED, $char);
    }
}
