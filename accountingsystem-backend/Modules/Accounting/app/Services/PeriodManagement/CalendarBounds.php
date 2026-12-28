<?php

namespace Modules\Accounting\Services\PeriodManagement;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\Reconciliation\AccountingDay;

/** Inclusive calendar days. Only pass fixed SQL aliases, never request values. */
final class CalendarBounds
{
    public static function validSql(string $period = 'p', string $year = 'fy'): string
    {
        $start = AccountingDay::sql("$period.start_date");
        $end = AccountingDay::sql("$period.end_date");
        $first = AccountingDay::sql("$year.start_date");
        $last = AccountingDay::sql("$year.end_date");
        $periodRange = self::rangeSql('accounting_periods', $period, $start, $end);
        $yearRange = self::rangeSql('fiscal_years', $year, $first, $last);

        return "($period.company_id = $year.company_id and $period.fiscal_year_id = $year.id
            and $periodRange and $yearRange and $start >= $first and $end <= $last)";
    }

    private static function rangeSql(string $table, string $alias, string $start, string $end): string
    {
        $otherStart = AccountingDay::sql('peer.start_date');
        $otherEnd = AccountingDay::sql('peer.end_date');

        // Closed peers still compete. An unreadable endpoint cannot prove separation.
        return "($start <= $end and not exists (select 1 from $table peer
            where peer.company_id = $alias.company_id and peer.id <> $alias.id
            and ($otherStart > $end or $otherEnd < $start) is not true))";
    }

    /** Validate the raw page before Eloquent serializes date casts, without extra queries. */
    public static function assertReadable(AccountingPeriod|FiscalYear $row): void
    {
        $start = AccountingDay::stored($row->getRawOriginal('start_date'));
        $end = AccountingDay::stored($row->getRawOriginal('end_date'));
        if (! $start || ! $end || $start > $end) {
            self::reject('date_range');
        }
        if ($row instanceof AccountingPeriod && $row->relationLoaded('fiscalYear')) {
            if (! $row->fiscalYear || $row->fiscalYear->company_id !== $row->company_id) {
                self::reject('fiscal_year_id');
            }
            self::assertReadable($row->fiscalYear);
        }
    }

    /** Recheck after locking the period and its year, without locking a second period out of order. */
    public static function assertPeriod(string $company, string $period, string $field): void
    {
        $valid = DB::table('accounting_periods as p')->join('fiscal_years as fy', 'fy.id', 'p.fiscal_year_id')
            ->where('p.company_id', $company)->where('p.id', $period)->whereRaw(self::validSql())->exists();
        if (! $valid) {
            self::reject($field);
        }
    }

    /** Check all affected years, including any final periods retained during activation. */
    public static function assertYears(string $company, array $ids, string $field): void
    {
        $year = self::rangeSql('fiscal_years', 'fy', AccountingDay::sql('fy.start_date'), AccountingDay::sql('fy.end_date'));
        $period = self::validSql();
        if (DB::table('fiscal_years as fy')->where('fy.company_id', $company)->whereIn('fy.id', $ids)
            ->whereRaw("($year is not true or exists (select 1 from accounting_periods p
                where p.fiscal_year_id = fy.id and p.company_id = fy.company_id and $period is not true))")->exists()) {
            self::reject($field);
        }
    }

    private static function reject(string $field): never
    {
        throw ValidationException::withMessages([
            $field => 'Check the calendar. Each period must fall within its fiscal year and ranges must not overlap.',
        ]);
    }
}
