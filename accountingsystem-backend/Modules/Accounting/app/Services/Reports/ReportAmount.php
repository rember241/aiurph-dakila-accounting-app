<?php

namespace Modules\Accounting\Services\Reports;

final class ReportAmount
{
    /** Canonical two-place decimals in; only for historically numeric response fields. */
    public static function wire(string $amount): float|string
    {
        if (bccomp(ltrim($amount, '-'), '10000000000000', 2) >= 0) {
            return $amount;
        }

        $number = (float) $amount;
        $json = json_encode($number, JSON_THROW_ON_ERROR);

        // Respect the runtime's serialize_precision, not PHP's float-to-string cast.
        return $json === rtrim(rtrim($amount, '0'), '.') ? $number : $amount;
    }
}
