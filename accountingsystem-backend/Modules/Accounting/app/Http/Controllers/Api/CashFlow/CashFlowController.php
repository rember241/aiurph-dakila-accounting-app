<?php

namespace Modules\Accounting\Http\Controllers\Api\CashFlow;

use App\Http\Controllers\Controller;
use Illuminate\Support\Collection;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Http\Requests\CashFlow\GenerateCashFlowRequest;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Services\CashFlow\CashAccountTypes;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Modules\Accounting\Services\Reports\ReportAmount;
use Modules\Accounting\Services\Reports\ReportComparison;

class CashFlowController extends Controller
{
    public function __construct(
        private readonly CurrentTenantContext $currentTenantContext
    ) {}

    /**
     * Generate a Cash Flow statement with the requested date range
     */
    public function generate(GenerateCashFlowRequest $request)
    {
        $params = $request->validated();
        $startDate = $params['startDate'];
        $endDate = $params['endDate'];
        $companyId = $this->currentTenantContext->companyId();
        $cashAccountIds = $this->cashAccountIds($companyId);
        $current = $this->generatePeriodReport($companyId, $cashAccountIds, $startDate, $endDate);
        $comparisonPeriod = $this->resolveComparisonPeriod($params);
        $comparison = null;

        if ($comparisonPeriod !== null) {
            $comparison = $this->generatePeriodReport(
                $companyId,
                $cashAccountIds,
                $comparisonPeriod['startDate'],
                $comparisonPeriod['endDate']
            );
        }

        // A custom comparison can end later than the primary period.
        $params['endDate'] = max($endDate, $comparisonPeriod['endDate'] ?? $endDate);

        return ReportSnapshot::response(self::class, $params, [
            // Backward-compatible fields used by the current frontend.
            ...$this->wirePeriod($current),

            // Structured fields for comparison-capable clients.
            'period' => [
                'startDate' => $startDate,
                'endDate' => $endDate,
            ],
            'comparisonPeriod' => $comparisonPeriod,
            'comparison' => $comparison === null ? null : $this->wirePeriod($comparison),
            'sections' => $this->buildSections($current, $comparison),
            'summary' => $this->buildSummary($current, $comparison),
            'basis' => 'direct_cash_account_movement',
        ]);
    }

    private function wirePeriod(array $period): array
    {
        foreach (['openingBalance', 'endingBalance', 'operatingTotal', 'investingTotal', 'financingTotal', 'netChange', 'reconciliationDifference'] as $key) {
            $period[$key] = ReportAmount::wire($period[$key]);
        }
        $period['items'] = $period['items']->map(static fn (array $item) => [
            ...$item,
            'total' => ReportAmount::wire($item['total']),
        ]);

        return $period;
    }

    /**
     * Generate cash flow amounts for one date range.
     */
    private function generatePeriodReport(string $companyId, array $cashAccountIds, string $startDate, string $endDate): array
    {
        if ($cashAccountIds === []) {
            return [
                'openingBalance' => '0.00',
                'endingBalance' => '0.00',
                'operatingTotal' => '0.00',
                'investingTotal' => '0.00',
                'financingTotal' => '0.00',
                'netChange' => '0.00',
                'items' => collect(),
                'unmappedTransactions' => [],
                'unmappedAccounts' => [],
                'warnings' => ['No cash or cash equivalent posting accounts were found.'],
                'reconciliationDifference' => '0.00',
            ];
        }

        $openingBalance = $this->computeCashBalance($companyId, $cashAccountIds, '<', $startDate);
        $actualEndingBalance = $this->computeCashBalance($companyId, $cashAccountIds, '<=', $endDate);
        $journalRows = $this->cashMovementJournalRows($companyId, $cashAccountIds, $startDate, $endDate);
        $movement = $this->buildCashMovementLines($journalRows, $cashAccountIds);
        $items = collect($movement['items'])->values();

        $sum = fn (string $category) => $items->where('type', $category)
            ->reduce(fn (string $total, array $item) => bcadd($total, $item['total'], 2), '0.00');
        $operatingTotal = $sum('operating');
        $investingTotal = $sum('investing');
        $financingTotal = $sum('financing');
        $netChange = bcadd(bcadd($operatingTotal, $investingTotal, 2), $financingTotal, 2);
        $expectedEndingBalance = bcadd($openingBalance, $netChange, 2);
        $reconciliationDifference = bcsub($actualEndingBalance, $expectedEndingBalance, 2);
        $warnings = $movement['warnings'];

        if (bccomp($reconciliationDifference, '0', 2) !== 0) {
            $warnings[] = sprintf(
                'Cash Flow Statement is out of balance by %s because some cash movements need classification review.',
                $reconciliationDifference
            );
        }

        return [
            'openingBalance' => $openingBalance,
            'endingBalance' => $actualEndingBalance,
            'operatingTotal' => $operatingTotal,
            'investingTotal' => $investingTotal,
            'financingTotal' => $financingTotal,
            'netChange' => $netChange,
            'items' => $items,
            'unmappedTransactions' => $movement['unmappedTransactions'],
            'unmappedAccounts' => $movement['unmappedAccounts'],
            'warnings' => array_values(array_unique($warnings)),
            'reconciliationDifference' => $reconciliationDifference,
        ];
    }

    /**
     * Computes the opening cash balance by summing all cash transactions before the start date
     */
    private function computeCashBalance(string $companyId, array $cashAccountIds, string $operator, string $date): string
    {
        $cents = PostedReportLines::query($companyId, $cashAccountIds)
            ->where(AccountingDay::column('journal_entries.entry_date'), $operator, $date)
            ->selectRaw('SUM('.PostedReportLines::NET_DEBIT_CENTS.') AS cents')->value('cents');

        return PostedReportLines::fromCents($cents);
    }

    private function cashMovementJournalRows(string $companyId, array $cashAccountIds, string $startDate, string $endDate): Collection
    {
        return JournalItem::query()
            ->join('journal_entries', 'journal_items.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_items.account_id', '=', 'accounts.id')
            ->leftJoin('account_types', 'account_types.id', '=', 'accounts.account_type_id')
            ->leftJoin('detail_types', 'detail_types.id', '=', 'accounts.detail_type_id')
            ->where('accounts.company_id', $companyId)
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->whereBetween(AccountingDay::column('journal_entries.entry_date'), [$startDate, $endDate])
            ->whereIn('journal_entries.id', function ($query) use ($companyId, $cashAccountIds, $startDate, $endDate) {
                $query->select('cash_items.journal_entry_id')
                    ->from('journal_items as cash_items')
                    ->join('journal_entries as cash_entries', 'cash_items.journal_entry_id', '=', 'cash_entries.id')
                    ->where('cash_entries.company_id', $companyId)
                    ->where('cash_entries.status', 'posted')
                    ->whereBetween(AccountingDay::column('cash_entries.entry_date'), [$startDate, $endDate])
                    ->whereIn('cash_items.account_id', $cashAccountIds);
            })
            ->select([
                'journal_entries.id as journal_entry_id',
                'journal_entries.entry_date',
                'journal_entries.prefix',
                'journal_entries.entry_number',
                'journal_entries.reference_number',
                'journal_items.id as journal_item_id',
                'journal_items.account_id',
                'journal_items.type as journal_item_type',
                'journal_items.amount',
                'journal_items.description',
                'accounts.name as account_name',
                'accounts.type as account_type',
                'account_types.code as account_type_code',
                'account_types.name as account_type_name',
                'detail_types.code as detail_type_code',
                'detail_types.name as detail_type_name',
            ])
            ->orderBy(AccountingDay::column('journal_entries.entry_date'))
            ->orderBy('journal_entries.created_at')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_items.created_at')
            ->orderBy('journal_items.id')
            ->get();
    }

    /**
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     unmappedTransactions: array<int, array<string, mixed>>,
     *     unmappedAccounts: array<int, array<string, mixed>>,
     *     warnings: array<int, string>
     * }
     */
    private function buildCashMovementLines(Collection $journalRows, array $cashAccountIds): array
    {
        $itemsByKey = [];
        $unmappedTransactions = [];
        $unmappedAccounts = [];
        $warnings = [];

        $cash = array_flip($cashAccountIds);
        foreach ($journalRows->groupBy('journal_entry_id') as $rows) {
            $cashRows = $rows->filter(fn (object $row): bool => isset($cash[$row->account_id]));
            $cashChange = $cashRows
                ->reduce(fn (string $sum, object $row) => bcadd($sum,
                    PostedReportLines::signed(PostedReportLines::decimal($row->amount), $row->journal_item_type === 'debit'), 2), '0.00');

            // Pure cash transfers cancel. With non-cash counterparts the net
            // alone cannot establish which receipts and payments belong together.
            if ($cashRows->count() < $rows->count() && $cashRows->pluck('journal_item_type')->unique()->count() > 1) {
                $unmappedTransactions[] = $this->unmappedTransactionPayload($rows, $cashChange,
                    'Cash receipts and payments share one journal. Review their classifications separately.');

                continue;
            }

            if ($cashChange === '0.00') {
                continue;
            }

            $inflow = bccomp($cashChange, '0', 2) > 0;
            $oppositeLineType = $inflow ? 'credit' : 'debit';
            $oppositeRows = $rows
                ->reject(fn (object $row): bool => isset($cash[$row->account_id]))
                ->filter(fn (object $row): bool => $row->journal_item_type === $oppositeLineType
                    && bccomp(PostedReportLines::decimal($row->amount), '0', 2) > 0)
                ->values();

            if ($oppositeRows->isEmpty()) {
                $unmappedTransactions[] = $this->unmappedTransactionPayload($rows, $cashChange, 'No opposite non-cash line was found for the cash movement.');

                continue;
            }

            $oppositeTotal = $oppositeRows->reduce(fn (string $sum, object $row) => bcadd($sum, PostedReportLines::decimal($row->amount), 2), '0.00');

            if (bccomp($oppositeTotal, '0', 2) <= 0) {
                $unmappedTransactions[] = $this->unmappedTransactionPayload($rows, $cashChange, 'Opposite non-cash lines have no positive amount.');

                continue;
            }

            $absoluteCashChange = ltrim($cashChange, '-');
            $categories = $oppositeRows->map(fn (object $row) => $this->determineCashFlowCategory(
                (string) $row->account_type,
                $row->account_type_code,
                $row->account_type_name,
                $row->detail_type_code,
                $row->detail_type_name
            ));
            // Even a balanced journal can contain a non-cash gain alongside
            // investing proceeds. A split across categories needs evidence
            // beyond this journal; leave the entire movement for review.
            if ($categories->uniqueStrict()->count() > 1
                || (bccomp($oppositeTotal, $absoluteCashChange, 2) !== 0 && $oppositeRows->pluck('account_id')->unique()->count() > 1)) {
                $unmappedTransactions[] = $this->unmappedTransactionPayload($rows, $cashChange,
                    'The journal does not establish how to split this movement. Review the cash allocation.');

                continue;
            }

            // Round the cumulative share, then take its difference. Independent
            // rounding can exhaust the cash and make the last allocation negative.
            $cumulative = $allocated = '0.00';
            foreach ($oppositeRows as $index => $row) {
                $cumulative = bcadd($cumulative, PostedReportLines::decimal($row->amount), 2);
                $share = bcdiv(bcmul($absoluteCashChange, $cumulative, 4), $oppositeTotal, 3);
                $next = bcadd($share, '0.005', 2);
                $signedAmount = PostedReportLines::signed(bcsub($next, $allocated, 2), $inflow);
                $allocated = $next;
                if ($signedAmount === '0.00') {
                    continue;
                }

                $category = $categories[$index];

                if ($category === null) {
                    $unmappedTransactions[] = $this->unmappedTransactionPayload($rows, $signedAmount, 'Opposite account could not be classified.');
                    $unmappedAccounts[(string) $row->account_id] = [
                        'accountId' => (string) $row->account_id,
                        'accountName' => (string) $row->account_name,
                        'accountType' => (string) $row->account_type,
                        'accountTypeCode' => $row->account_type_code,
                        'detailTypeCode' => $row->detail_type_code,
                    ];

                    continue;
                }

                $key = $category.'|'.(string) $row->account_id;
                $itemsByKey[$key] ??= [
                    'accountId' => (string) $row->account_id,
                    'accountName' => (string) $row->account_name,
                    'total' => '0.00',
                    'type' => $category,
                    'transactions' => [],
                ];
                $itemsByKey[$key]['total'] = bcadd($itemsByKey[$key]['total'], $signedAmount, 2);
                $itemsByKey[$key]['transactions'][] = [
                    'id' => (string) $row->journal_item_id,
                    'journalEntryId' => (string) $row->journal_entry_id,
                    'journalNumber' => (string) $row->prefix.'-'.str_pad((string) $row->entry_number, 4, '0', STR_PAD_LEFT),
                    'date' => AccountingDay::stored($row->entry_date),
                    'description' => (string) ($row->description ?? ''),
                    'amount' => ReportAmount::wire($signedAmount),
                ];
            }
        }

        if ($unmappedTransactions !== []) {
            $warnings[] = 'Some cash movements could not be classified and need review.';
        }

        $items = collect($itemsByKey)
            ->filter(fn (array $item) => bccomp($item['total'], '0', 2) !== 0)
            ->values()
            ->all();

        return [
            'items' => $items,
            'unmappedTransactions' => array_values($unmappedTransactions),
            'unmappedAccounts' => array_values($unmappedAccounts),
            'warnings' => $warnings,
        ];
    }

    private function unmappedTransactionPayload(Collection $rows, string $amount, string $reason): array
    {
        $first = $rows->first();

        return [
            'journalEntryId' => (string) $first->journal_entry_id,
            'journalNumber' => (string) $first->prefix.'-'.str_pad((string) $first->entry_number, 4, '0', STR_PAD_LEFT),
            'entryDate' => AccountingDay::stored($first->entry_date),
            'referenceNumber' => $first->reference_number,
            'amount' => ReportAmount::wire($amount),
            'reason' => $reason,
            'accounts' => $rows
                ->map(fn (object $row): array => [
                    'accountId' => (string) $row->account_id,
                    'accountName' => (string) $row->account_name,
                    'lineType' => (string) $row->journal_item_type,
                    'amount' => ReportAmount::wire(PostedReportLines::decimal($row->amount)),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Resolve posting cash/bank accounts under the existing cash account groups.
     */
    private function cashAccountIds(string $companyId): array
    {
        return CashAccountTypes::cashAccountIds(CashAccountTypes::chart($companyId));
    }

    private function resolveComparisonPeriod(array $params): ?array
    {
        if (! filter_var($params['compareEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $mode = $params['comparisonMode'] ?? 'previous_period';

        $period = match ($mode) {
            'previous_year' => ReportComparison::previousYear($params['startDate'], $params['endDate']),
            'custom' => [
                'startDate' => (string) $params['comparisonStartDate'],
                'endDate' => (string) $params['comparisonEndDate'],
            ],
            default => ReportComparison::previousPeriod($params['startDate'], $params['endDate']),
        };

        return [
            ...$period,
            'mode' => $mode,
        ];
    }

    private function buildSections(array $current, ?array $comparison): array
    {
        return collect([
            ['key' => 'operating', 'label' => 'Operating Activities', 'totalKey' => 'operatingTotal'],
            ['key' => 'investing', 'label' => 'Investing Activities', 'totalKey' => 'investingTotal'],
            ['key' => 'financing', 'label' => 'Financing Activities', 'totalKey' => 'financingTotal'],
        ])->map(function (array $section) use ($current, $comparison) {
            $lines = $this->buildSectionLines($section['key'], $current, $comparison);
            $currentTotal = $current[$section['totalKey']];
            $previousTotal = $comparison[$section['totalKey']] ?? null;

            return [
                'key' => $section['key'],
                'label' => $section['label'],
                'lines' => $lines,
                'currentTotal' => ReportAmount::wire($currentTotal),
                'previousTotal' => $previousTotal === null ? null : ReportAmount::wire($previousTotal),
                'varianceAmount' => $previousTotal === null ? null : ReportAmount::wire(bcsub($currentTotal, $previousTotal, 2)),
                'variancePercent' => $previousTotal === null ? null : $this->variancePercent($currentTotal, $previousTotal),
            ];
        })->all();
    }

    private function buildSectionLines(string $type, array $current, ?array $comparison): array
    {
        $currentLines = collect($current['items'])->where('type', $type);
        $comparisonLines = collect($comparison['items'] ?? [])->where('type', $type);

        return $currentLines
            ->concat($comparisonLines)
            ->map(fn (array $item) => (string) ($item['accountId'] ?? $item['accountName']))
            ->unique()
            ->map(function (string $key) use ($currentLines, $comparisonLines) {
                $currentItem = $currentLines->first(fn (array $item) => (string) ($item['accountId'] ?? $item['accountName']) === $key);
                $previousItem = $comparisonLines->first(fn (array $item) => (string) ($item['accountId'] ?? $item['accountName']) === $key);
                $currentAmount = $currentItem['total'] ?? '0.00';
                $previousAmount = $previousItem['total'] ?? '0.00';

                return [
                    'accountId' => $currentItem['accountId'] ?? $previousItem['accountId'] ?? null,
                    'accountName' => $currentItem['accountName'] ?? $previousItem['accountName'] ?? '',
                    'currentAmount' => ReportAmount::wire($currentAmount),
                    'previousAmount' => ReportAmount::wire($previousAmount),
                    'varianceAmount' => ReportAmount::wire(bcsub($currentAmount, $previousAmount, 2)),
                    'variancePercent' => $this->variancePercent($currentAmount, $previousAmount),
                    'transactions' => $currentItem['transactions'] ?? [],
                ];
            })
            ->values()
            ->all();
    }

    private function buildSummary(array $current, ?array $comparison): array
    {
        $summary = [
            'openingCashCurrent' => $current['openingBalance'],
            'netCashFlowCurrent' => $current['netChange'],
            'endingCashCurrent' => $current['endingBalance'],
            'openingCashPrevious' => $comparison['openingBalance'] ?? null,
            'netCashFlowPrevious' => $comparison['netChange'] ?? null,
            'endingCashPrevious' => $comparison['endingBalance'] ?? null,
            'reconciliationDifferenceCurrent' => $current['reconciliationDifference'],
            'reconciliationDifferencePrevious' => $comparison['reconciliationDifference'] ?? null,
        ];

        $summary['netCashFlowVariance'] = $comparison === null
            ? null
            : bcsub($summary['netCashFlowCurrent'], $summary['netCashFlowPrevious'], 2);
        $summary['endingCashVariance'] = $comparison === null
            ? null
            : bcsub($summary['endingCashCurrent'], $summary['endingCashPrevious'], 2);

        return array_map(static fn (?string $amount) => $amount === null ? null : ReportAmount::wire($amount), $summary);
    }

    private function variancePercent(string $current, string $previous): ?float
    {
        if (bccomp($previous, '0', 2) === 0) {
            return null;
        }

        $delta = bcmul(bcsub($current, $previous, 2), '100', 2);
        $percent = bcdiv($delta, ltrim($previous, '-'), 3);

        return (float) bcadd($percent, str_starts_with($percent, '-') ? '-0.005' : '0.005', 2);
    }

    /**
     * Determines the cash flow category based on the account taxonomy
     * of the non-cash accounts involved in the journal entry.
     *
     * This system already models business intent through account types and
     * detail types, so cash-flow classification should use those instead of
     * guessing from the five core types alone.
     */
    private function determineCashFlowCategory(
        string $accountType,
        ?string $accountTypeCode = null,
        ?string $accountTypeName = null,
        ?string $detailTypeCode = null,
        ?string $detailTypeName = null
    ): ?string {
        $normalizedType = strtolower(trim($accountType));
        $normalizedAccountTypeCode = strtolower(trim((string) $accountTypeCode));
        $normalizedAccountTypeName = strtolower(trim((string) $accountTypeName));
        $normalizedDetailTypeCode = strtolower(trim((string) $detailTypeCode));
        $normalizedDetailTypeName = strtolower(trim((string) $detailTypeName));

        if (in_array($normalizedType, ['revenue', 'expense'], true)) {
            return 'operating';
        }

        if ($normalizedType === 'equity') {
            return 'financing';
        }

        $operatingDetailTypes = [
            'receivables',
            'payables',
            'prepayments-and-other-current-assets',
            'accounts-receivable',
            'stock-assets',
            'tax-assets',
            'loans-and-advances-assets',
            'prepaid-expenses',
            'accounts-payable',
            'accrued-expenses',
            'customer-advances',
            'stock-liabilities',
            'duties-and-taxes',
            'short-term-provisions',
            'long-term-provisions',
            'employee-benefits-obligation',
        ];

        $investingDetailTypes = [
            'property-plant-and-equipment',
            'capital-equipment',
            'electronic-equipment',
            'furniture-and-fixtures',
            'office-equipment',
            'plants-and-machineries',
            'buildings',
            'software',
            'accumulated-depreciation',
            'cwip-account',
            'investments',
            'securities-and-deposits',
            'short-term-investments',
        ];

        $financingDetailTypes = [
            'loans-liabilities',
            'capital-stock',
            'dividends-paid',
            'opening-balance-equity',
            'retained-earnings',
            'revaluation-surplus',
            'temporary-opening',
        ];

        if (in_array($normalizedDetailTypeCode, $operatingDetailTypes, true)) {
            return 'operating';
        }

        if (in_array($normalizedDetailTypeCode, $investingDetailTypes, true)) {
            return 'investing';
        }

        if (in_array($normalizedDetailTypeCode, $financingDetailTypes, true)) {
            return 'financing';
        }

        if ($normalizedType === 'asset') {
            if (in_array($normalizedAccountTypeCode, ['current-assets', 'temporary-accounts'], true)) {
                return 'operating';
            }

            if (in_array($normalizedAccountTypeCode, ['fixed-assets', 'investments'], true)) {
                return 'investing';
            }

            if (in_array($normalizedAccountTypeName, ['current assets', 'temporary accounts'], true)) {
                return 'operating';
            }

            if (in_array($normalizedAccountTypeName, ['fixed assets', 'investments'], true)) {
                return 'investing';
            }
        }

        if ($normalizedType === 'liability') {
            if (in_array($normalizedAccountTypeCode, ['current-liabilities'], true)) {
                return 'operating';
            }

            if (in_array($normalizedAccountTypeCode, ['non-current-liabilities'], true)) {
                return 'financing';
            }

            if (in_array($normalizedAccountTypeName, ['current liabilities'], true)) {
                return 'operating';
            }

            if (in_array($normalizedAccountTypeName, ['non-current liabilities'], true)) {
                return 'financing';
            }

            return 'financing';
        }

        return null;
    }
}
