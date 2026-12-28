<?php

namespace Modules\Accounting\Services\IncomeStatement;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Accounting\Exports\IncomeStatementExport;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Modules\Accounting\Services\Reports\ReportComparison;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final readonly class IncomeStatementQueryService
{
    public function __construct(
        private CurrentTenantContext $currentTenantContext
    ) {}

    /**
     * Returns revenue and expenses with their
     * transaction data for the income statement report
     *
     * @param array $params The validated parameters from GenerateIncomeStatementRequest
     */
    public function generateReport(array $params): array
    {
        return $this->buildReport($params, withHistory: true);
    }

    private function buildReport(array $params, bool $withHistory): array
    {
        $companyId = $this->currentTenantContext->companyId();
        $isComparingSpecificPeriod = isset($params['compareWith']) && $params['compareWith'] === 'specific';

        // If client is comparing a specific period, no need to call resolveComparisonPeriods
        // since the comparison period is already defined in the params
        $comparisonPeriods = $isComparingSpecificPeriod
            ? [[
                    'label'     => $this->formatPeriodLabel($params['compareStartDate'], $params['compareEndDate']),
                    'startDate' => $params['compareStartDate'],
                    'endDate'   => $params['compareEndDate'],
                ]]
            : $this->resolveComparisonPeriods($params);
        $numberOfPeriods   = (int) ($params['numberOfPeriods'] ?? 1);
        $accounts          = $this->getAccountLedgerData($params, $companyId, $comparisonPeriods, $numberOfPeriods, $withHistory);

        // Separate accounts
        $revenueAccounts = $accounts->where('type', 'revenue');
        $expenseAccounts = $accounts->where('type', 'expense');

        // Compute totals
        $totalRevenue = $this->computeTotalsArray($revenueAccounts, $comparisonPeriods, $numberOfPeriods, $isComparingSpecificPeriod);
        $totalExpense = $this->computeTotalsArray($expenseAccounts, $comparisonPeriods, $numberOfPeriods, $isComparingSpecificPeriod);
        $netTotal = collect($totalRevenue)
            ->map(fn ($value, $index) => bcsub($value, $totalExpense[$index], 2))
            ->values()
            ->all();

        // Build date labels array
        $labels = $this->buildLabels($params, $comparisonPeriods, $numberOfPeriods, $isComparingSpecificPeriod);

        return [
            'isPartial' => Account::query()->forCompany($companyId)
                ->where('is_posting', true)->whereIn('type', ['revenue', 'expense'])
                ->whereNotIn('id', $params['accountIds'])->exists(),
            'labels'       => $labels,
            'accounts'     => $accounts->values(),
            'totalRevenue' => $totalRevenue,
            'totalExpense' => $totalExpense,
            'netTotal'     => $netTotal,
        ];
    }

    /**
     * Returns a chosen file representation of the Income Statement report
     *
     * @param array $params The validated parameters from DownloadIncomeStatementRequest
     * @return Response|BinaryFileResponse
     */
    public function downloadReport(array $params): Response|BinaryFileResponse
    {
        $report = $this->buildReport($params, withHistory: ReportSnapshot::requested());
        $snapshot = ReportSnapshot::verify(self::class, $params, $report);
        $labels = $report['labels'];
        $labels[0] .= " ({$params['startDate']} to {$params['endDate']})";
        if ($report['isPartial']) {
            $labels[0] .= ' (Partial - selected accounts)';
        }
        $revenueAccounts = $report['accounts']->where('type', 'revenue')->values()->toArray();
        $expenseAccounts = $report['accounts']->where('type', 'expense')->values()->toArray();

        return match ($params['fileType']) {
            'pdf' => Pdf::loadView('accounting::income-statement.pdf', [
                'companyName'      => $snapshot->companyName,
                'currencyReview'   => $snapshot->currencyReview,
                'labels'           => $labels,
                'revenueAccounts'  => $revenueAccounts,
                'expenseAccounts'  => $expenseAccounts,
                'totalRevenue'     => $report['totalRevenue'],
                'totalExpense'     => $report['totalExpense'],
                'netTotal'         => $report['netTotal'],
            ])
                ->setPaper('a4', count($labels) <= 3 ? 'portrait' : 'landscape')
                ->setOptions(['enable_php' => true])
                ->download(),

            'csv', 'xlsx' => Excel::download(new IncomeStatementExport(
                $params['fileType'],
                $snapshot->companyName,
                $labels,
                $revenueAccounts,
                $expenseAccounts,
                $report['totalRevenue'],
                $report['totalExpense'],
                $report['netTotal'],
                currencyReview: $snapshot->currencyReview,
            ), "income-statement.{$params['fileType']}"),
        };
    }

    /**
     * Resolves comparison periods based on compareWith and numberOfPeriods params.
     * Returns an empty array if compareWith is null.
     *
     * Each entry contains:
     * - label: Human-readable period label e.g. "March 2026"
     * - startDate: Start date of the comparison period
     * - endDate: End date of the comparison period
     */
    private function resolveComparisonPeriods(array $params): array
    {
        $compareWith     = $params['compareWith'] ?? null;
        $numberOfPeriods = (int) ($params['numberOfPeriods'] ?? 1);

        if (!$compareWith) return [];

        $periods    = [];
        $startDate  = $params['startDate'];
        $endDate    = $params['endDate'];

        for ($i = 1; $i <= $numberOfPeriods; $i++) {
            $period = match ($compareWith) {
                'period' => ReportComparison::previousPeriod($startDate, $endDate, $i),
                'fiscalYear' => ReportComparison::previousYear($startDate, $endDate, $i),
            };

            $periods[] = [
                'label'     => $this->formatPeriodLabel($period['startDate'], $period['endDate']),
                'startDate' => $period['startDate'],
                'endDate'   => $period['endDate'],
            ];
        }

        return $periods;
    }

    /**
     * Formats a date range into a human-readable label
     */
    private function formatPeriodLabel(string $startDate, string $endDate): string
    {
        $start = Carbon::parse($startDate);
        $end   = Carbon::parse($endDate);

        // Full month e.g. "April 2026"
        if ($start->isStartOfMonth() && $end->isEndOfMonth() && $start->isSameMonth($end)) {
            return $start->format('F Y');
        }

        // Full year e.g. "2026"
        if ($start->isStartOfYear() && $end->isEndOfYear() && $start->isSameYear($end)) {
            return $start->format('Y');
        }

        // Custom range e.g. "Apr 1, 2026 - Apr 15, 2026"
        return $start->toFormattedDateString() . ' - ' . $end->toFormattedDateString();
    }

    /**
     * Retrieves the transaction data of all accounts within the specified date range
     */
    private function getAccountLedgerData(array $params, string $companyId, array $comparisonPeriods, int $numberOfPeriods, bool $withHistory): Collection
    {
        $accounts = Account::query()->where('company_id', $companyId)
            ->whereIn('id', $params['accountIds'])->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'code', 'normal_balance', 'type', 'is_contra']);
        $ids = $accounts->pluck('id')->all();
        $query = $this->postedLines($companyId, $ids, $params['startDate'], $params['endDate']);
        $transactions = $withHistory ? PostedReportLines::histories($query) : collect();
        $balances = $withHistory ? collect() : PostedReportLines::balances($query);

        $comparisonBalances = collect($comparisonPeriods)->map(function ($period) use ($companyId, $ids) {
            return PostedReportLines::balances(
                $this->postedLines($companyId, $ids, $period['startDate'], $period['endDate'])
            );
        });

        $rows = collect();
        foreach ($accounts as $account) {
            $key = $account->id;
            // Statement signs follow core type so contra accounts reduce the section total.
            $debitPositive = $account->type === 'expense';
            $entries = PostedReportLines::running($transactions->pull($key, collect()), $debitPositive);
            $balance = $entries->last()['balance'] ?? PostedReportLines::signed($balances->get($key, '0.00'), $debitPositive);
            $previous = $comparisonBalances->map(fn ($period) => PostedReportLines::signed($period->get($key, '0.00'), $debitPositive));
            if (bccomp($balance, '0', 2) === 0 && ! $previous->contains(fn ($value) => bccomp($value, '0', 2) !== 0)) {
                continue;
            }

            $row = [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'normalBalance' => $account->normal_balance,
                'isContra' => $account->is_contra,
                'balance' => $balance,
                'transactions' => $entries,
            ];
            if ($previous->isNotEmpty()) {
                if ($numberOfPeriods === 1 || ($params['compareWith'] ?? null) === 'specific') {
                    $previous->push(bcsub($balance, $previous->first(), 2));
                }
                $row['previousBalances'] = $previous->all();
            }
            $rows->push($row);
        }

        return $rows;
    }

    private function postedLines(string $companyId, array $ids, string $startDate, string $endDate): Builder
    {
        return PostedReportLines::query($companyId, $ids)
            ->where('journal_entries.type', '<>', 'closing')
            ->whereBetween(AccountingDay::column('journal_entries.entry_date'), [$startDate, $endDate]);
    }

    /**
     * Builds the labels array for the response
     * Index 0 is always the current period, followed by comparison periods,
     * with Variance appended last if numberOfPeriods === 1 or if
     * comparing with a specific period
     */
    private function buildLabels(
        array $params,
        array $comparisonPeriods,
        int $numberOfPeriods,
        bool $isComparingSpecificPeriod
    ): array
    {
        $labels = [
            $this->formatPeriodLabel($params['startDate'], $params['endDate']),
            ...array_column($comparisonPeriods, 'label'),
        ];

        if (($numberOfPeriods === 1 || $isComparingSpecificPeriod) && !empty($comparisonPeriods))
            $labels[] = 'Variance';

        return $labels;
    }

    /**
     * Computes the totals array for a group of income statement accounts
     * Index 0 is the current period total, followed by previous period totals,
     * with variance appended last if numberOfPeriods === 1 or if comparing
     * with a specific period
     */
    private function computeTotalsArray(
        Collection $accounts,
        array $comparisonPeriods,
        int $numberOfPeriods,
        bool $isComparingSpecificPeriod
    ): array
    {
        // Current period total
        $currentTotal = $accounts->reduce(
            fn ($sum, $account) => bcadd($sum, $account['balance'], 2),
            '0.00'
        );

        $totals = [$currentTotal];

        // Previous period totals — one entry per comparison period
        $numberOfComparisons = count($comparisonPeriods);
        for ($i = 0; $i < $numberOfComparisons; $i++) {
            $periodTotal = $accounts->reduce(function ($sum, $account) use ($i) {
                $previousBalance = $account['previousBalances'][$i] ?? '0.0';

                // Exclude variance from the sum — it's always the last element when numberOfPeriods === 1
                return bcadd($sum, $previousBalance, 2);
            }, '0.00');

            $totals[] = $periodTotal;
        }

        // Append variance if numberOfPeriods === 1
        if (($numberOfPeriods === 1 || $isComparingSpecificPeriod) && !empty($comparisonPeriods))
            $totals[] = bcsub($currentTotal, $totals[1], 2);

        return $totals;
    }
}
