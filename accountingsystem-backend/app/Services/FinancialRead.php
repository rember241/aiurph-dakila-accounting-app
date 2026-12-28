<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;

final class FinancialRead
{
    /**
     * A multi-query result needs the same committed data for totals, drill-through,
     * comparisons and export verification. Never change the session's isolation level.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public static function snapshot(Closure $read): mixed
    {
        return DB::transaction(static function () use ($read) {
            // Only an outer transaction can choose isolation. Nested callers
            // (including RefreshDatabase) inherit their enclosing snapshot.
            if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }

            return $read();
        });
    }
}
