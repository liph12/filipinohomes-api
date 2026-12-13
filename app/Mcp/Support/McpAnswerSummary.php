<?php

namespace App\Mcp\Support;

use Illuminate\Support\Str;

/**
 * The one line Recent activity (System Settings) shows for what a tool answered: "25 rows, 1,784 in all". Made from the
 * sizes of the lists in the answer and its numbers only, so it holds no names and no text, and is kept for every tool
 * (McpAudit), even one that keeps no text of its answers (McpTool::keepsAnswer).
 */
final class McpAnswerSummary
{
    /**
     * "25 rows, 1,784 in all" from the lists in an answer (and its `total`, at the top or one level down, as McpPage
     * puts it), "no rows" when they are empty, "value 1,204" for a single number; null when it is none of these.
     * Only sizes and numbers: no names, no text.
     *
     * @param  array<string, mixed>  $answer
     */
    public static function of(array $answer): ?string
    {
        $lists = [];

        foreach ($answer as $key => $value) {
            if (is_string($key) && is_array($value) && array_is_list($value)) {
                $lists[$key] = count($value);
            }
        }

        if ($lists === []) {
            $value = $answer['value'] ?? null;

            return is_int($value) || is_float($value) ? 'value '.self::number($value) : null;
        }

        $parts = [];

        foreach ($lists as $key => $count) {
            $noun = str_replace('_', ' ', $key);
            $parts[] = $count === 0 ? "no {$noun}" : number_format($count).' '.($count === 1 ? Str::singular($noun) : $noun);
        }

        $total = self::total($answer);
        $shown = array_sum($lists);

        if ($total !== null && $total > $shown && $shown > 0) {
            $parts[] = number_format($total).' in all';
        }

        return Str::limit(implode(', ', $parts), 300, '…');
    }

    /** @param  array<string, mixed>  $answer */
    private static function total(array $answer): ?int
    {
        if (is_int($answer['total'] ?? null)) {
            return $answer['total'];
        }

        foreach ($answer as $value) {
            if (is_array($value) && ! array_is_list($value) && is_int($value['total'] ?? null)) {
                return $value['total'];
            }
        }

        return null;
    }

    private static function number(int|float $value): string
    {
        return is_int($value) || floor($value) === $value ? number_format($value) : number_format($value, 2);
    }
}
