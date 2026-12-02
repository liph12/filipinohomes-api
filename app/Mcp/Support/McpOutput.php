<?php

namespace App\Mcp\Support;

use RuntimeException;

/**
 * What leaves the MCP server, last check before it does.
 *
 * The numbers and records come from FH One's own services, which already leave
 * out every phone number and email address. This is the second lock on that
 * door, so a mistake in one tool cannot become a leak: fields that carry
 * contact details or secrets are dropped wherever they sit, an email address
 * or a phone number written inside a text (a Philippine mobile, a landline, or
 * one with a country code, in any of the ways people write them) is blanked,
 * characters that show nothing are taken out of every text, and an answer too
 * big to be useful is refused rather than sent. A `contact` block that only
 * says what is on file and how to reach someone has no such key or number in
 * it, and passes.
 */
final class McpOutput
{
    /**
     * Words that, as a whole word of a field's name ("phone", "phoneNumber", "client_mobile", "mobileNo"), mean the
     * field holds a contact detail or a secret. Whole words, so that "footprint" is not "otp".
     */
    private const NEVER_WORDS = [
        'email', 'emails', 'mail', 'phone', 'phones', 'telephone', 'mobile', 'msisdn', 'whatsapp', 'viber', 'telegram',
        'password', 'passwords', 'passwd', 'secret', 'secrets', 'token', 'tokens', 'otp', 'apikey', 'authorization', 'dob', 'birthday', 'birthdate',
    ];

    /** The same, when it takes two or three words: "api_key", "date_of_birth", "contact_number", "cellPhone". */
    private const NEVER_PHRASES = [
        'api key', 'whats app', 'birth date', 'date of birth', 'contact number', 'contact no', 'contact num', 'cell phone', 'cell number', 'e mail',
    ];

    /**
     * Every character that shows nothing, or shows other text differently from how it reads: format characters
     * (zero-width, soft hyphen, bidirectional controls, and the Unicode "tag" block that can spell a whole message
     * nobody sees), the fillers that look like a blank, and the variation selectors that can carry hidden data. A
     * joiner (U+200D) stays, and so does the emoji variation selector (U+FE0F): emoji need them. The text a person
     * wrote is kept to what a reader sees (DraftSanitizer holds a prepared listing to the same).
     */
    public const INVISIBLE = '(?:(?!\x{200D})[\p{Cf}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{2800}\x{3164}\x{FFA0}\x{FE00}-\x{FE0E}\x{E0100}-\x{E01EF}])';

    /** More than this is cut before it is looked at: it would be refused as too big anyway, and should not be worked on first. */
    private const TEXT_MAX = 200000;

    /**
     * What may stand between the groups of digits of a number: spaces, dots, dashes, slashes. (Other spaces and
     * dashes, and the full-width and non-Latin digits, are written the plain way first: see fold().)
     */
    private const SEP = '[\s.\-\/]';

    /** An email address. Every part is bounded or cannot be split two ways, so a long text cannot make it slow. */
    private const EMAIL = '/[A-Z0-9._%+\-]{1,64}@+[A-Z0-9\-]+(?:\.[A-Z0-9\-]+)*\.[A-Z]{2,24}/i';

    /** The (at) of an address written out. */
    private const AT_SPELLED = '/[\(\[\{]\s{0,3}at\s{0,3}[\)\]\}]/i';

    /** An address written to dodge a filter: name (at) example (dot) com, name [at] example [dot] com. */
    private const EMAIL_SPELLED = '/[A-Z0-9._%+\-]{1,64}\s{0,3}[\(\[\{]\s{0,3}at\s{0,3}[\)\]\}]\s{0,3}[A-Z0-9\-]+(?:\s{0,3}[\(\[\{]\s{0,3}dot\s{0,3}[\)\]\}]\s{0,3}[A-Z0-9\-]+){1,3}/i';

    /**
     * A Philippine mobile: +63 9xx xxx xxxx, 63 9xx..., 09xx xxx xxxx, (0917) 123-4567, 0917.123.4567,
     * 0917 123 45 67, 0917 - 123 - 4567, +63(917)1234567. The 9xx and then seven digits, with any of the separators
     * between them. Not a longer run of digits, and not one with decimals after it.
     */
    private const MOBILE = '/(?<![\d.])\(?(?:\+\s?63|63|0)'.self::MOBILE_SEP.'*\(?9\d{2}\)?(?:'.self::MOBILE_SEP.'*\d){7}(?!\d|\.\d)/';

    /** What may stand between the groups of a mobile number: as SEP, and the commas, colons, underscores, stars and dots people also use. */
    private const MOBILE_SEP = '[\s.\-\/,:_*]';

    /** The same without the 0 or the 63 in front: 917 123 4567. Only a space or a dash between the groups. */
    private const MOBILE_PLAIN = '/(?<![\d.])9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}(?!\d|\.\d)/';

    /**
     * A number with a country code: +44 20 7946 0958, +1 (415) 555-2671, +1/415/555/2671, +971-50-123-4567, and the
     * 00 that stands for the plus in 0044 20 7946 0958. Nine to fifteen digits, with any separators or brackets
     * between them. The plus (or the 00) is what makes it a number to blank: nothing in an FH answer has one in
     * front of a long run of digits.
     */
    private const INTERNATIONAL = '/(?<![\d.])(?:\+\s?|00)\d{1,3}(?:[\s.\-().\/]*\d){8,14}(?!\d|\.\d)/';

    /**
     * A Philippine landline written in groups: (02) 8123 4567, 02-8123-4567, 02.8123.4567, (032) 123 4567. The groups
     * and the separators between them are what tell it from other numbers, so a long plain run of digits is left
     * alone, and so is a price with decimals.
     */
    private const LANDLINE = '/(?<![\d.])\(?0\d{1,2}\)?'.self::SEP.'*\d{3,4}'.self::SEP.'+\d{4}(?!\d|\.\d)/';

    /** @return mixed the same thing with those fields and details taken out */
    public static function clean(mixed $value): mixed
    {
        if (is_array($value)) {
            $clean = [];

            foreach ($value as $key => $item) {
                if (is_string($key) && self::never($key)) {
                    continue;
                }

                $clean[$key] = self::clean($item);
            }

            return $clean;
        }

        return is_string($value) ? self::text($value) : $value;
    }

    /** One text, made fit to hand over: nothing invisible in it, and no email address or phone number. */
    public static function text(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        if (strlen($text) > self::TEXT_MAX) {
            $text = mb_strcut($text, 0, self::TEXT_MAX, 'UTF-8');
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        $ascii = preg_match('/[^\x00-\x7F]/', $text) !== 1;

        if (! $ascii) {
            $text = preg_replace('/'.self::INVISIBLE.'+/u', '', $text) ?? $text;
        }

        return self::blank($text);
    }

    /** Whether a field of this name carries a contact detail or a secret, however its name is written. */
    private static function never(string $key): bool
    {
        // "phoneNumber" and "phone_number" and "Phone-Number" are the same words.
        $words = preg_split('/[^a-z0-9]+/', strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $key)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (array_intersect($words, self::NEVER_WORDS) !== []) {
            return true;
        }

        $joined = ' '.implode(' ', $words).' ';

        foreach (self::NEVER_PHRASES as $phrase) {
            if (str_contains($joined, ' '.$phrase.' ')) {
                return true;
            }
        }

        return false;
    }

    /** The text with every email address and phone number in it replaced, as they were written or not. */
    private static function blank(string $text): string
    {
        $ascii = preg_match('/[^\x00-\x7F]/', $text) !== 1;

        // Nothing to find without a digit or an @: most text goes no further.
        if (preg_match($ascii ? '/[0-9@]/' : '/[0-9@\p{Nd}\x{FF20}]/u', $text) !== 1 && preg_match(self::AT_SPELLED, $text) !== 1) {
            return $text;
        }

        // The text with every character written the plain way, to look in; for a text that is plain already, it is the text.
        [$plain, $plainAt, $textAt] = $ascii ? [$text, [], []] : self::fold($text);

        $spans = self::spans($plain);

        if ($spans === []) {
            return $text;
        }

        $clean = '';
        $from = 0;

        foreach ($spans as [$start, $end, $label]) {
            // Where the span is in the text as it was written (the same place, unless it was folded).
            if (! $ascii) {
                $start = $textAt[$plainAt[$start]];
                $end = $textAt[$plainAt[$end]];
            }

            $clean .= substr($text, $from, $start - $from).$label;
            $from = $end;
        }

        return $clean.substr($text, $from);
    }

    /**
     * Where in the plain text an email address or a phone number is: [start, end, what replaces it], in order, with
     * the ones that overlap made one.
     *
     * @return list<array{0: int, 1: int, 2: string}>
     */
    private static function spans(string $plain): array
    {
        $found = [];

        $patterns = [self::MOBILE => '[number removed]', self::MOBILE_PLAIN => '[number removed]', self::INTERNATIONAL => '[number removed]', self::LANDLINE => '[number removed]'];

        if (preg_match(self::AT_SPELLED, $plain) === 1) {
            $patterns = [self::EMAIL_SPELLED => '[email removed]'] + $patterns;
        }

        if (str_contains($plain, '@')) {
            $patterns = [self::EMAIL => '[email removed]'] + $patterns;
        }

        foreach ($patterns as $pattern => $label) {
            if (preg_match_all($pattern, $plain, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$match, $offset]) {
                    $found[] = [$offset, $offset + strlen($match), $label];
                }
            }
        }

        // By where they start, the longer first when two start together.
        usort($found, fn (array $a, array $b): int => [$a[0], $b[1]] <=> [$b[0], $a[1]]);

        $spans = [];

        foreach ($found as $span) {
            $last = count($spans) - 1;

            if ($last >= 0 && $span[0] < $spans[$last][1]) {
                $spans[$last][1] = max($spans[$last][1], $span[1]);

                continue;
            }

            $spans[] = $span;
        }

        return $spans;
    }

    /**
     * A text with every character written the plain way, one character for one: the digits of other scripts and the
     * full-width ones as 0-9, every kind of space as a space, every kind of dash as a hyphen, the full-width
     * punctuation (＋ ＠ （ ） ．) as it is on a keyboard. A number typed with those is the same number, and is
     * looked for in this form.
     *
     * @return array{0: string, 1: array<int, int>, 2: array<int, int>} the plain text; for each byte where a plain character starts, which character it is; for each character, the byte where it starts in the text (and one past the last)
     */
    private static function fold(string $text): array
    {
        $plain = '';
        $plainAt = [];
        $textAt = [];
        $byte = 0;

        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $index => $char) {
            $textAt[$index] = $byte;
            $plainAt[strlen($plain)] = $index;
            $plain .= strlen($char) === 1 ? $char : self::plain($char);
            $byte += strlen($char);
        }

        $count = count($textAt);
        $textAt[$count] = $byte;
        $plainAt[strlen($plain)] = $count;

        return [$plain, $plainAt, $textAt];
    }

    /** One character, written the plain way (itself, when there is nothing plainer). */
    private static function plain(string $char): string
    {
        $code = (int) mb_ord($char, 'UTF-8');

        // The full-width forms of ! to ~ (digits, letters, ＋ ＠ （ ） ． ／) are the ASCII ones, 0xFEE0 higher.
        if ($code >= 0xFF01 && $code <= 0xFF5E) {
            return chr($code - 0xFEE0);
        }

        if (preg_match('/^\p{Nd}$/u', $char) === 1) {
            return (string) self::digit($code);
        }

        if (preg_match('/^[\p{Zs}\p{Zl}\p{Zp}]$/u', $char) === 1) {
            return ' ';
        }

        if ($code === 0x2212 || preg_match('/^\p{Pd}$/u', $char) === 1) {
            return '-';
        }

        // The dots people put between the groups of a number (middle dot, bullet) are a hyphen to look through.
        if (in_array($code, [0x00B7, 0x2022, 0x2027, 0x2219, 0x22C5], true)) {
            return '-';
        }

        // The ideographic and half-width full stops are a full stop.
        if ($code === 0x3002 || $code === 0xFF61) {
            return '.';
        }

        return $char;
    }

    /** What a decimal digit of any script is worth: its place in its run of ten, which begins where the run of digits does. */
    private static function digit(int $code): int
    {
        $first = $code;

        while ($code - $first < 60 && preg_match('/^\p{Nd}$/u', (string) mb_chr($first - 1, 'UTF-8')) === 1) {
            $first--;
        }

        return ($code - $first) % 10;
    }

    /**
     * The JSON that goes to Claude.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws RuntimeException when it is bigger than config('fhmcp.max_result_bytes')
     */
    public static function json(array $payload): string
    {
        $json = json_encode(self::clean($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $max = (int) config('fhmcp.max_result_bytes', 60000);

        if (strlen($json) > $max) {
            throw new RuntimeException('That answer is too big to send ('.number_format(strlen($json)).' bytes). Ask for fewer rows, a shorter period or a narrower filter.');
        }

        return $json;
    }
}
