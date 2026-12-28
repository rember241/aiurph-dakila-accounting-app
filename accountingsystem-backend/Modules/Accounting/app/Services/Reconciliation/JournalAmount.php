<?php

namespace Modules\Accounting\Services\Reconciliation;

use App\Support\StoredAmount;
use Closure;
use Illuminate\Support\Facades\DB;

/** Persisted journal headers and lines must be positive decimal(14,2) amounts. */
final class JournalAmount extends StoredAmount
{
    /** Both sides must equal the header using only this company's accounts, including inactive ones. */
    public static function validEntrySql(string $entry): string
    {
        $header = self::validSql("$entry.amount");
        $line = self::validSql('leg.amount');
        // PostgreSQL sums NUMERIC exactly. SQLite must first convert each
        // valid line to integer cents to avoid a floating-point comparison.
        $sqlite = DB::getDriverName() === 'sqlite';
        $amount = $sqlite ? self::centsSql('leg.amount') : 'leg.amount';
        $expected = $sqlite ? self::centsSql("$entry.amount") : "$entry.amount";

        return "($header and exists (
            select 1 from journal_items leg
            left join accounts owner_account on owner_account.id = leg.account_id
                and owner_account.company_id = $entry.company_id
            where leg.journal_entry_id = $entry.id
            group by leg.journal_entry_id
            having count(*) = count(owner_account.id)
                and count(*) = count(case when leg.type in ('debit', 'credit') and $line then 1 end)
                and sum(case when leg.type = 'debit' then $amount end) = $expected
                and sum(case when leg.type = 'credit' then $amount end) = $expected
        ))";
    }

    /** Keep invalid representations separate from the reconciliation's balance checks. */
    public static function malformedSql(string $entry): string
    {
        $header = self::validSql("$entry.amount");
        $line = self::validSql('leg.amount');

        return "(not $header or exists (select 1 from journal_items leg
            where leg.journal_entry_id = $entry.id and not $line))";
    }

    /** Posted journals alone enter reports. Numeric drafts may still be corrected before posting. */
    public static function invalid(string $entry = 'journal_entries'): Closure
    {
        $valid = self::validEntrySql($entry);
        $malformed = self::malformedSql($entry);

        return fn ($q) => $q->whereRaw("(case when $entry.status = 'posted' then not $valid else $malformed end)");
    }
}
