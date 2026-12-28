<?php

namespace Modules\Accounting\Services\FundSources;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Modules\Accounting\Services\Reports\ReportAmount;

/**
 * Read-only activity for one fund source.
 *
 * This reports posted journal movement only. It deliberately does not compute
 * a fund balance, fund equity, or available cash.
 */
final class FundSourceActivityQueryService
{
    public function __construct(
        private readonly CurrentTenantContext $currentTenantContext
    )
    {
    }

    private function postedLines(?FundSource $fundSource, array $filters): Builder
    {
        $companyId = $this->currentTenantContext->companyId();
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;
        return JournalItem::query()
            ->join('accounts', 'journal_items.account_id', '=', 'accounts.id')
            ->where('accounts.company_id', $companyId)
            ->join('journal_entries', 'journal_items.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.company_id', $companyId)
            ->when($fundSource,
                fn ($query) => $query->where('journal_entries.fund_source_id', $fundSource->getKey()),
                fn ($query) => $query->whereNotExists(FundAssignment::valid(...)))
            ->where('journal_entries.status', 'posted')
            ->when($dateFrom, fn ($query) => $query->where(AccountingDay::column('journal_entries.entry_date'), '>=', $dateFrom))
            ->when($dateTo, fn ($query) => $query->where(AccountingDay::column('journal_entries.entry_date'), '<=', $dateTo))
            ->toBase();
    }

    public function byAccount(FundSource $fundSource, array $filters): array
    {
        $lines = $this->postedLines($fundSource, $filters)->select('accounts.id', 'accounts.code', 'accounts.name');

        return $this->amounts($lines)
            ->groupBy('accounts.id', 'accounts.code', 'accounts.name')
            ->orderBy('accounts.code')->orderBy('accounts.id')
            ->get()->map(fn ($row) => [
                'id' => $row->id,
                'code' => $row->code,
                'name' => $row->name,
                'debit' => PostedReportLines::fromCents($row->debit),
                'credit' => PostedReportLines::fromCents($row->credit),
            ])->all();
    }

    private function amounts(Builder $query): Builder
    {
        $cents = 'cast(round(journal_items.amount * 100) as bigint)';

        return $query->selectRaw("sum(case when journal_items.type = 'debit' then $cents else 0 end) as debit")
            ->selectRaw("sum(case when journal_items.type = 'credit' then $cents else 0 end) as credit");
    }

    public function forFund(FundSource $fundSource, array $filters): array
    {
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;
        $perPage = (int) ($filters['per_page'] ?? 10);
        $base = $this->postedLines($fundSource, $filters);

        $totals = $this->totals(clone $base);

        /** @var LengthAwarePaginator $lines */
        $lines = $base
            ->when($filters['line_account_id'] ?? null, fn ($q, $id) => $q->where('accounts.id', $id))
            ->select([
                'journal_items.id as line_id',
                'journal_entries.id as entry_id',
                'journal_entries.entry_date',
                'journal_entries.prefix',
                'journal_entries.entry_number',
                'journal_entries.reference_number',
                'journal_items.description',
                'journal_items.type',
                'journal_items.amount',
                'accounts.code as account_code',
                'accounts.name as account_name',
            ])
            ->orderBy(AccountingDay::column('journal_entries.entry_date'))
            ->orderBy('journal_entries.created_at')
            ->orderBy('journal_items.id')
            ->paginate($perPage);

        return [
            'fundSource' => [
                'id' => $fundSource->getKey(),
                'name' => $fundSource->name,
                'status' => $fundSource->status,
                'archived' => $fundSource->trashed(),
            ],
            'period' => [
                'from' => $dateFrom,
                'to' => $dateTo,
            ],
            'basis' => 'posted_journal_activity',
            'notice' => 'Activity only. This is not available cash, fund equity, a fund balance, or a statutory report.',
            'totals' => $totals,
            'accounts' => $dateFrom && $dateTo ? $this->byAccount($fundSource, $filters) : null,
            // A legacy unassigned entry never contributes to the selected fund.
            'unassigned' => $this->totals($this->postedLines(null, $filters), false),
            'lines' => [
                'data' => collect($lines->items())->map(fn ($line) => [
                    'lineId' => $line->line_id,
                    'entryId' => $line->entry_id,
                    'date' => AccountingDay::stored($line->entry_date),
                    'journalNumber' => $line->prefix.'-'.str_pad((string) $line->entry_number, 4, '0', STR_PAD_LEFT),
                    'referenceNumber' => $line->reference_number ?? '',
                    'accountCode' => $line->account_code,
                    'accountName' => $line->account_name,
                    'description' => $line->description ?? '',
                    'type' => $line->type,
                    'amount' => ReportAmount::wire(PostedReportLines::decimal($line->amount)),
                ])->values(),
                'meta' => [
                    'total' => $lines->total(),
                    'per_page' => $lines->perPage(),
                    'current_page' => $lines->currentPage(),
                    'last_page' => $lines->lastPage(),
                ],
            ],
        ];
    }

    private function totals(Builder $query, bool $includeLines = true): array
    {
        $row = $this->amounts($query)
            ->selectRaw('COUNT(DISTINCT journal_entries.id) as entry_count')
            ->selectRaw('COUNT(journal_items.id) as line_count')
            ->first();

        $debit = PostedReportLines::fromCents($row->debit);
        $credit = PostedReportLines::fromCents($row->credit);

        return [
            'debit' => ReportAmount::wire($debit),
            'credit' => ReportAmount::wire($credit),
            'netActivity' => ReportAmount::wire(bcsub($debit, $credit, 2)),
            'entryCount' => (int) ($row->entry_count ?? 0),
            ...($includeLines ? ['lineCount' => (int) $row->line_count] : []),
        ];
    }
}
