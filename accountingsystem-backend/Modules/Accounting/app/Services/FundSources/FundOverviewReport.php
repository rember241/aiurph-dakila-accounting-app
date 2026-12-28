<?php

namespace Modules\Accounting\Services\FundSources;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Services\LedgerCurrency;
use Modules\Accounting\Services\Reconciliation\AccountingDay;

/** Only posted journal lines contribute to each fund's position. */
final readonly class FundOverviewReport
{
    public function __construct(private FundOverviewQuery $positions) {}

    public function report(string $companyId, string $from, string $to): array
    {
        $report = $this->positions->report($companyId, $from, $to);
        $report['companyId'] = $companyId;
        $report['ledgerRevision'] = $this->ledgerRevision($companyId, $to);
        $code = LedgerCurrency::confirmedCode($companyId);
        $report['currency'] = $code ?? 'Ledger units';
        if ($code === null) {
            $report['issues'][] = ReportSnapshot::UNCONFIRMED;
        }
        if ($report['unassigned'] !== null) {
            $report['unassigned']['id'] = 'unassigned';
        }

        return $report;
    }

    // Equal and opposite postings may preserve every aggregate but change the
    // lines on a page. Bind the snapshot to the ordered drill-through inputs.
    private function ledgerRevision(string $companyId, string $to): string
    {
        $rows = DB::table('journal_entries as j')
            ->join('journal_items as l', 'l.journal_entry_id', '=', 'j.id')
            ->where('j.company_id', $companyId)->where('j.status', 'posted')->where(AccountingDay::column('j.entry_date'), '<=', $to)
            ->orderBy('j.id')->orderBy('l.id')
            ->select('j.id', 'j.entry_date', 'j.type', 'j.prefix', 'j.entry_number', 'j.fund_source_id',
                'l.id as line_id', 'l.account_id', 'l.type as side', 'l.amount')->cursor();
        $digest = hash_init('sha256');
        foreach ($rows as $row) {
            hash_update($digest, json_encode($row, JSON_THROW_ON_ERROR)."\n");
        }

        return hash_final($digest);
    }
}
