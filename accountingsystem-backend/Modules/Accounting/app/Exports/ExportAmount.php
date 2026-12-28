<?php

namespace Modules\Accounting\Exports;

use Illuminate\Support\HtmlString;

final class ExportAmount
{
    /** Report amounts arrive as signed, two-decimal strings. */
    public static function ledgerUnits(string $amount): string
    {
        [$whole, $cents] = explode('.', ltrim($amount, '-'));
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));
        $formatted = "{$grouped}.{$cents}";

        return str_starts_with($amount, '-') ? "({$formatted})" : $formatted;
    }

    public static function excelAttributes(string $amount, bool $grouped = true): HtmlString
    {
        // Excel has 15 significant digits; reserve two for cents.
        if (strlen(ltrim(strstr($amount, '.', true), '-')) > 13) {
            return new HtmlString('data-type="s"');
        }

        return new HtmlString($grouped ? 'data-format="#,##0.00;(#,##0.00)"' : 'data-format="0.00"');
    }
}
