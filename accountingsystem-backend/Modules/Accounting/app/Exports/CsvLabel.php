<?php

namespace Modules\Accounting\Exports;

final class CsvLabel
{
    public static function escape(string $text): string
    {
        // Spreadsheet applications may skip whitespace and invisible characters.
        return preg_match('/^[\p{Z}\p{C}]*[=+@\x2d＝＋－＠]/u', $text) ? "'".$text : $text;
    }
}
