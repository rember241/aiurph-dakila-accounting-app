<?php

namespace Modules\Accounting\Services\Reports;

use Carbon\CarbonImmutable;

final class ReportComparison
{
    /** Always step from the original range: a day-based window can land on a full month. */
    public static function previousPeriod(string $startDate, string $endDate, int $steps = 1): array
    {
        $start = CarbonImmutable::parse($startDate, 'UTC');
        $end = CarbonImmutable::parse($endDate, 'UTC');

        if ($start->isStartOfMonth() && $end->isEndOfMonth()) {
            $months = ($end->year - $start->year) * 12 + $end->month - $start->month + 1;
            $from = $start->subMonths($months * $steps);
            $until = $start->subMonths($months * ($steps - 1));
        } else {
            $days = (int) $start->diffInDays($end) + 1;
            $from = $start->subDays($days * $steps);
            $until = $start->subDays($days * ($steps - 1));
        }

        return ['startDate' => $from->toDateString(), 'endDate' => $until->subDay()->toDateString()];
    }

    public static function previousYear(string $startDate, string $endDate, int $years = 1): array
    {
        $end = self::previousYearEnd($endDate, $years);

        return [
            'startDate' => $startDate === $endDate ? $end : CarbonImmutable::parse($startDate, 'UTC')->subYearsNoOverflow($years)->toDateString(),
            'endDate' => $end,
        ];
    }

    public static function previousYearEnd(string $date, int $years): string
    {
        $original = CarbonImmutable::parse($date, 'UTC');
        $shifted = $original->subYearsNoOverflow($years);

        return ($original->isEndOfMonth() ? $shifted->endOfMonth() : $shifted)->toDateString();
    }
}
