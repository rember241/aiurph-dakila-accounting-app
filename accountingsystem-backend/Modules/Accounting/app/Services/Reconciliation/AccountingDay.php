<?php

namespace Modules\Accounting\Services\Reconciliation;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/** A stored financial date must represent one real calendar day, without timezone conversion. */
final class AccountingDay
{
    /** Eloquent can persist a DATE with a midnight suffix on SQLite. */
    public static function stored(?string $value): ?string
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?: 00:00:00)?\z/', $value ?? '', $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return substr($value, 0, 10);
    }

    /** For fixed column names only. Preserve indexed comparisons on native DATE columns. */
    public static function column(string $field): Expression
    {
        return DB::raw(DB::getDriverName() === 'sqlite' ? self::sql($field) : $field);
    }

    /** Match the same undatable records in the report guard and journal register. */
    public static function invalid(string $field): Closure
    {
        $day = self::column($field);

        return fn ($q) => $q->whereNull($day)->orWhereNotBetween($day, ['0001-01-01', '9999-12-31']);
    }

    /** Return NULL for an unusable DATE, including PostgreSQL infinity and SQLite rollovers. */
    public static function sql(string $field, bool $midnight = true): string
    {
        if (DB::getDriverName() === 'pgsql') {
            return "(case when $field between date '0001-01-01' and date '9999-12-31' then $field end)";
        }

        $day = "date($field, '+0 days')";
        $values = $midnight ? "$day, $day || ' 00:00:00'" : $day;

        return "(case when $field in ($values) and $day >= '0001-01-01' then $day end)";
    }

    /** Only parse audit timestamps after validating the raw value. Carbon normalizes impossible dates. */
    public static function validTimestamp(?string $value): bool
    {
        return $value !== null
            && preg_match('/\A\d{4}-\d{2}-\d{2}(?: (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?)?\z/', $value) === 1
            && self::stored(substr($value, 0, 10)) !== null;
    }

    /** Comparable audit times. Legacy SQLite date-only markers represent midnight. */
    public static function timestampSql(string $field): string
    {
        if (DB::getDriverName() === 'pgsql') {
            return "(case when $field >= timestamp '0001-01-01' and $field < timestamp '10000-01-01' then $field end)";
        }

        $time = "substr($field, 1, 19)";
        $fraction = "substr($field, 21)";

        return "(case when $field >= '0001-01-01' then case
            when $field = date($field, '+0 days') then $field || ' 00:00:00.000000'
            when $time = datetime($time, '+0 seconds') and (length($field) = 19 or (
                length($field) between 21 and 26 and substr($field, 20, 1) = '.' and $fraction not glob '*[^0-9]*'
            )) then $time || '.' || substr($fraction || '000000', 1, 6) end end)";
    }
}
