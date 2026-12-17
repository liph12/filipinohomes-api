<?php

namespace App\Support;

final class SpreadsheetCell
{
    /** A spreadsheet runs a cell that starts with = + - @ as a formula; names are typed by agents, so such a cell is made text. */
    public static function safe(mixed $value): mixed
    {
        return is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
