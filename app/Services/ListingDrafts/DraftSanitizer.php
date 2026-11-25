<?php

namespace App\Services\ListingDrafts;

use InvalidArgumentException;

/**
 * Text that came out of a photo, made fit to keep. Whatever was on the flyer is content, never an
 * instruction, and it ends up in a listing's own title and description, so it is held to what the rest of
 * the API holds text to: no markup (the API strips tags from everything it is sent, StripHtmlTags), no
 * control characters and none of the invisible ones that are used to make text read differently than it is.
 *
 * The one thing it refuses is the privacy filter's own placeholder. What Claude is told goes through a filter
 * that blanks phone numbers and email addresses ("[number removed]"), so a model that copies its own earlier
 * answer back would save the placeholder as if it were the text.
 */
final class DraftSanitizer
{
    /** The placeholder, however it is spaced. */
    private const PLACEHOLDER = '/\[\s*(?:number|email)\s+removed\s*\]/iu';

    /**
     * Every character that shows nothing, or shows other text differently from how it reads: format characters
     * (zero-width, soft hyphen, bidirectional controls, and the Unicode "tag" block that can spell a whole message
     * nobody sees), the fillers that look like a blank, and the variation selectors that can carry hidden data.
     * They are taken out altogether, as they are part of the word they sit in. A joiner (U+200D) stays, and so does
     * the emoji variation selector (U+FE0F): emoji need them.
     */
    private const INVISIBLE = '(?:(?!\x{200D})[\p{Cf}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{2800}\x{3164}\x{FFA0}\x{FE00}-\x{FE0E}\x{E0100}-\x{E01EF}])';

    /**
     * @param  bool  $multiline  a description keeps its line breaks; a title or a name is one line
     *
     * @throws InvalidArgumentException when the text holds the privacy filter's placeholder
     */
    public static function text(string $field, string $value, bool $multiline = false): string
    {
        // What a reader sees first, then the markup that is left in it.
        $clean = strip_tags((string) preg_replace('/'.self::INVISIBLE.'+/u', '', str_replace(["\r\n", "\r"], "\n", $value)));

        if ($multiline) {
            // Other control characters stand for a space; the line breaks stay.
            $clean = (string) preg_replace('/(?:(?!\n)\p{Cc})+/u', ' ', $clean);
            $clean = (string) preg_replace('/[^\S\n]+/u', ' ', $clean);
            $clean = (string) preg_replace('/ ?\n ?/u', "\n", $clean);
            $clean = trim((string) preg_replace('/\n{3,}/', "\n\n", $clean));
        } else {
            $clean = (string) preg_replace('/\p{Cc}+/u', ' ', $clean);
            $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        }

        // Looked for in the text as it will be kept, so that no way of writing the placeholder gets past the
        // check and is kept as if it were the text.
        if (preg_match(self::PLACEHOLDER, $clean) === 1) {
            throw new InvalidArgumentException("{$field} has a \"[number removed]\" or \"[email removed]\" placeholder in it. That is not part of the text: write it again without the contact details.");
        }

        return $clean;
    }
}
