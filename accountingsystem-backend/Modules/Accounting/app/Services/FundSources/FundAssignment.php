<?php

namespace Modules\Accounting\Services\FundSources;

use Illuminate\Database\Query\Builder;

final class FundAssignment
{
    // Archived funds retain their history. Null, missing and foreign links
    // all belong in the one unassigned total, without returning a foreign ID.
    public static function valid(Builder $query): void
    {
        $query->selectRaw('1')->from('fund_sources')
            ->whereColumn('fund_sources.id', 'journal_entries.fund_source_id')
            ->whereColumn('fund_sources.company_id', 'journal_entries.company_id');
    }
}
