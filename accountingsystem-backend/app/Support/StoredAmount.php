<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Exact stored cents. Validate before applying a model cast, arithmetic or aggregation. */
abstract class StoredAmount
{
    /** Number of digits to the left of the decimal point in this column family. */
    protected const WHOLE_DIGITS = 12;

    final public static function stored(mixed $amount, bool $allowZero = false): ?string
    {
        // SQLite can return numeric columns as floats. A PHP string cast may drop cents.
        if (is_float($amount) && is_finite($amount)) {
            $amount = json_encode($amount, JSON_THROW_ON_ERROR);
        }
        if ((! is_string($amount) && ! is_int($amount))
            || ! preg_match('/\A\d{1,'.static::WHOLE_DIGITS.'}(?:\.\d{1,2})?\z/', (string) $amount)
            || (! $allowZero && bccomp((string) $amount, '0', 2) <= 0)) {
            return null;
        }

        return bcadd((string) $amount, '0', 2);
    }

    /** Use only fixed column names. A lower bound alone permits PostgreSQL numeric NaN. */
    final public static function validSql(string $field, bool $allowZero = false): string
    {
        $numeric = DB::getDriverName() === 'sqlite' ? "typeof($field) in ('integer','real') and " : '';
        $min = $allowZero ? '0' : '0.01';
        $max = str_repeat('9', static::WHOLE_DIGITS).'.99';

        return "($numeric$field between $min and $max and $field = round($field, 2)) is true";
    }

    /** A WHERE clause alone cannot guarantee evaluation order before a bigint cast. */
    final public static function centsSql(string $field, bool $allowZero = false): string
    {
        return '(case when '.static::validSql($field, $allowZero)." then cast(round($field * 100) as bigint) end)";
    }
}
