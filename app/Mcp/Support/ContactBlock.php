<?php

namespace App\Mcp\Support;

/**
 * What an answer says about how to reach a person, in place of the details themselves: whether anything is on file,
 * by which ways, and the best time they gave. The mobile number and the email address never leave FH through an
 * AI; the link on the record opens the page where an admin sees them. No key here is named like a contact detail
 * (McpOutput would drop it), and "reach_by" holds ways, never numbers.
 */
final class ContactBlock
{
    /**
     * @param  array<string, bool>  $ways  way => whether it is on file, e.g. ['mobile' => true, 'email' => false, 'whatsapp' => true]
     * @return array{on_file: bool, reach_by: list<string>, best_time: string|null}
     */
    public static function of(array $ways, ?string $bestTime = null): array
    {
        $reachBy = array_values(array_keys(array_filter($ways)));

        return [
            'on_file' => $reachBy !== [],
            'reach_by' => $reachBy,
            'best_time' => $bestTime === null || trim($bestTime) === '' ? null : mb_substr(trim($bestTime), 0, 60),
        ];
    }
}
