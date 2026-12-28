<?php

namespace Modules\Accounting\Services\BalanceSheet;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Accounting\Exports\BalanceSheetExport;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\CashFlow\CashAccountTypes;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Modules\Accounting\Services\Reports\ReportComparison;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final readonly class BalanceSheetQueryService
{
    public function __construct(
        private CurrentTenantContext $currentTenantContext
    ) {}

    /**
     *  Returns asset, liability, and equity accounts with
     *  their transaction data for the balance sheet report
     *
     * @param array $params Validated query params from GenerateBalanceSheetRequest
     * @return array
     */
    public function generateReport(array $params): array
    {
        $companyId = $this->currentTenantContext->companyId();
        $isComparingSpecificDate = isset($params['compareWith']) && $params['compareWith'] === 'specific';

        // If client is comparing a specific date, no need to call resolveComparisonDates
        // since the comparison date is already defined in the params
        $comparisonDates   = $isComparingSpecificDate
            ? [[
                'label' => Carbon::parse($params['compareDate'])->format('F d, Y'),
                'date'  => $params['compareDate'],
            ]]
            : $this->resolveComparisonDates($params);
        $numberOfPeriods   = (int) ($params['numberOfPeriods'] ?? 1);
        $accounts          = $this->getAccountLedgerData($params, $companyId, $comparisonDates, $numberOfPeriods);

        return $this->buildResponse($params, $accounts, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate);
    }

    /**
     * Returns a chosen file representation of the Balance Sheet report
     *
     * @param array $params Validated parameters from DownloadBalanceSheetRequest
     * @return Response|BinaryFileResponse
     */
    public function downloadReport(array $params): Response|BinaryFileResponse
    {
        $companyId       = $this->currentTenantContext->companyId();
        $isComparingSpecificDate = isset($params['compareWith']) && $params['compareWith'] === 'specific';

        $comparisonDates   = $isComparingSpecificDate
            ? [[
                'label' => Carbon::parse($params['compareDate'])->format('F d, Y'),
                'date'  => $params['compareDate'],
            ]]
            : $this->resolveComparisonDates($params);
        $numberOfPeriods = (int) ($params['numberOfPeriods'] ?? 1);
        $accounts        = $this->getAccountLedgerData($params, $companyId, $comparisonDates, $numberOfPeriods, withHistory: ReportSnapshot::requested());
        $data            = $this->buildResponse($params, $accounts, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate);
        $snapshot = ReportSnapshot::verify(self::class, $params, $data);

        $dateText = 'As of ' . Carbon::parse($params['date'])->toFormattedDateString();
        if ($data['isPartial']) {
            $dateText .= ' (Partial - selected accounts)';
            if ($params['fileType'] === 'csv') {
                $data['labels'][0] .= ' (Partial - selected accounts)';
            }
        }

        $currentAssets          = collect($data['accounts'])->where('accountType', 'currentAsset');
        $nonCurrentAssets       = collect($data['accounts'])->where('accountType', 'nonCurrentAsset');
        $currentLiabilities     = collect($data['accounts'])->where('accountType', 'currentLiability');
        $nonCurrentLiabilities  = collect($data['accounts'])->where('accountType', 'nonCurrentLiability');
        $equityAccounts         = collect($data['accounts'])->where('coreType', 'equity');

        return match ($params['fileType']) {
            'pdf' => Pdf::loadView('accounting::balance-sheet.pdf', [
                'companyName'                => $snapshot->companyName,
                'currencyReview'             => $snapshot->currencyReview,
                'earningsComparison'         => $data['earningsComparison'],
                'isPartial'                  => $data['isPartial'],
                'dateText'                   => $dateText,
                'labels'                     => $data['labels'],
                'currentAssets'              => $currentAssets->toArray(),
                'nonCurrentAssets'           => $nonCurrentAssets->toArray(),
                'currentLiabilities'         => $currentLiabilities->toArray(),
                'nonCurrentLiabilities'      => $nonCurrentLiabilities->toArray(),
                'equityAccounts'             => $equityAccounts->toArray(),
                'totalCurrentAssets'         => $data['totalCurrentAssets'],
                'totalNonCurrentAssets'      => $data['totalNonCurrentAssets'],
                'totalCurrentLiabilities'    => $data['totalCurrentLiabilities'],
                'totalNonCurrentLiabilities' => $data['totalNonCurrentLiabilities'],
                'totalAssets'                => $data['totalAssets'],
                'totalLiabilities'           => $data['totalLiabilities'],
                'totalEquities'              => $data['totalEquities'],
                'totalLiabilitiesEquities'   => $data['totalLiabilitiesEquities'],
            ]) ->setPaper('a4', count($data['labels']) >= 3 ? 'landscape' : 'portrait')
                ->setOptions(['enable_php' => true])
                ->download(),

            'csv', 'xlsx' => Excel::download(new BalanceSheetExport(
                $params['fileType'],
                $snapshot->companyName,
                $dateText,
                $data['labels'],
                $currentAssets->toArray(),
                $nonCurrentAssets->toArray(),
                $currentLiabilities->toArray(),
                $nonCurrentLiabilities->toArray(),
                $equityAccounts->toArray(),
                $data['totalCurrentAssets'],
                $data['totalNonCurrentAssets'],
                $data['totalCurrentLiabilities'],
                $data['totalNonCurrentLiabilities'],
                $data['totalAssets'],
                $data['totalLiabilities'],
                $data['totalEquities'],
                $data['totalLiabilitiesEquities'],
                $data['earningsComparison'],
                $data['isPartial'],
                currencyReview: $snapshot->currencyReview,
            ), "balance-sheet.{$params['fileType']}"),
        };
    }

    /**
     * Resolves the comparison dates based on compareWith and numberOfPeriods params.
     * Returns an empty array if compareWith is null.
     *
     * Each entry contains:
     * - label: Human-readable date label e.g. "May 31, 2025"
     * - date: The comparison date string
     */
    private function resolveComparisonDates(array $params): array
    {
        $compareWith     = $params['compareWith'] ?? null;
        $numberOfPeriods = (int) ($params['numberOfPeriods'] ?? 1);

        if (!$compareWith) return [];

        $dates        = [];
        $originalDate = Carbon::parse($params['date']);

        for ($i = 1; $i <= $numberOfPeriods; $i++) {
            $comparisonDate = match ($compareWith) {
                'period'     => $this->getPreviousPeriodDate($originalDate, $i),
                'fiscalYear' => ReportComparison::previousYearEnd($params['date'], $i),
            };

            $dates[] = [
                'label' => Carbon::parse($comparisonDate)->format('F d, Y'),
                'date'  => $comparisonDate,
            ];
        }

        return $dates;
    }

    /**
     * Steps back N periods from the original date:
     * - End of year  (Dec 31) → N months back, end of that month
     * - End of month          → N months back, end of that month
     * - Sunday                → N weeks back, that Sunday
     * - Any other day         → N days back
     */
    private function getPreviousPeriodDate(Carbon $originalDate, int $steps): string
    {
        // End of year — December 31
        if ($originalDate->isEndOfYear()) {
            return $originalDate->copy()
                ->subMonthsNoOverflow($steps)
                ->endOfMonth()
                ->toDateString();
        }

        // End of month
        if ($originalDate->isEndOfMonth()) {
            return $originalDate->copy()
                ->subMonthsNoOverflow($steps)
                ->endOfMonth()
                ->toDateString();
        }

        // End of week - Sunday
        if ($originalDate->isSunday()) {
            return $originalDate->copy()
                ->subWeeks($steps)
                ->toDateString();
        }

        // Random day
        return $originalDate->copy()
            ->subDays($steps)
            ->toDateString();
    }

    private function getAccountLedgerData(array $params, string $companyId, array $comparisonDates, int $numberOfPeriods, bool $withHistory = true): Collection
    {
        $accounts = Account::query()
            ->where('accounts.company_id', $companyId)
            ->whereIn('accounts.id', $params['accountIds'])
            ->select('accounts.id', 'accounts.name', 'accounts.code', 'accounts.normal_balance',
                'accounts.type', 'accounts.parent_id', 'accounts.is_contra',
                'account_types.code as account_type_code', 'account_types.name as account_type_name',
                'owner.code as detail_owner_code',
                'detail_types.code as detail_type_code', 'detail_types.name as detail_type_name')
            ->leftJoin('account_types', 'account_types.id', '=', 'accounts.account_type_id')
            ->leftJoin('detail_types', 'detail_types.id', '=', 'accounts.detail_type_id')
            ->leftJoin('account_types as owner', 'owner.id', '=', 'detail_types.account_type_id')
            ->orderBy('accounts.name')
            ->orderBy('accounts.id')->get();
        $query = PostedReportLines::query($companyId, $accounts->pluck('id')->all());
        $comparisonBalances = collect($comparisonDates)->map(fn ($period) => PostedReportLines::balances(
            (clone $query)->where(AccountingDay::column('journal_entries.entry_date'), '<=', $period['date'])
        ));
        $query->where(AccountingDay::column('journal_entries.entry_date'), '<=', $params['date']);
        $histories = $withHistory ? PostedReportLines::histories($query) : collect();
        $balances = $withHistory ? collect() : PostedReportLines::balances($query);
        // A selected posting leaf may inherit its cash marker from an unselected ancestor.
        $cash = array_flip(CashAccountTypes::cashAccountIds(CashAccountTypes::chart($companyId)));

        return $accounts
            ->map(function ($account) use ($histories, $balances, $params, $comparisonDates, $comparisonBalances, $numberOfPeriods, $cash) {
                $debitPositive = $account->type === 'asset';
                $transactions = PostedReportLines::running($histories->pull($account->id, collect()), $debitPositive);

                $accountType = $this->resolveAccountType($account, isset($cash[$account->id]));

                $balance = $transactions->last()['balance']
                    ?? PostedReportLines::signed($balances->get($account->id, '0.00'), $debitPositive);

                // Build previousBalances from most recent to oldest
                $previousBalances = $comparisonBalances
                    ->map(fn ($period) => PostedReportLines::signed($period->get($account->id, '0.00'), $debitPositive))
                    ->values()
                    ->all();

                // Append variance if numberOfPeriods === 1 or if comparing with a specific date
                if (($numberOfPeriods === 1 || $params['compareWith'] === 'specific') && !empty($previousBalances))
                    $previousBalances[] = bcsub($balance, $previousBalances[0], 2);

                $result = [
                    'id'            => $account->id,
                    'code'          => $account->code,
                    'name'          => $account->name,
                    'coreType'      => $account->type,
                    'accountType'   => $accountType,
                    'isContra'      => $account->is_contra,
                    'normalBalance' => $account->normal_balance,
                    'balance'       => $balance,
                    'transactions'  => $transactions,
                ];

                if (!empty($comparisonDates))
                    $result['previousBalances'] = $previousBalances;

                return $result;
            })
            ->filter(function (array $account) {
                $hasBalance = abs((float) $account['balance']) >= 0.01;
                $hasPreviousBalance = collect($account['previousBalances'] ?? [])
                    ->contains(fn ($value) => abs((float) $value) >= 0.01);

                return $hasBalance || $hasPreviousBalance;
            })
            ->values();
    }

    /**
     * Resolves statement presentation groups from stable account lookup metadata.
     *
     * Explicit non-current metadata takes precedence over legacy cash markers.
     */
    private function resolveAccountType(Account $account, bool $cash): string
    {
        $accountType = strtolower(trim((string) ($account->account_type_code ?? $account->account_type_name ?? '')));
        $detailType = strtolower(trim((string) ($account->detail_type_code ?? $account->detail_type_name ?? '')));
        $detailOwner = strtolower(trim((string) $account->detail_owner_code));

        if ($account->type === 'asset') {
            foreach ([$accountType, $detailType, $detailOwner] as $code) {
                if (CashAccountTypes::isNonCurrent($code)) {
                    return 'nonCurrentAsset';
                }
            }
            $current = $cash || str_contains($accountType, 'current') || str_contains($detailType, 'current')
                || in_array($detailType, CashAccountTypes::REPORT_DETAIL_CODES, true)
                || array_intersect([$accountType, $detailType, $detailOwner], CashAccountTypes::CURRENT_NON_CASH);

            return $current ? 'currentAsset' : 'nonCurrentAsset';
        }

        if ($account->type === 'liability') {
            $isNonCurrent = str_contains($accountType, 'non-current')
                || str_contains($accountType, 'noncurrent')
                || str_contains($accountType, 'fixed')
                || in_array($detailType, ['property-plant-and-equipment', 'accumulated-depreciation'], true);

            return $isNonCurrent ? 'nonCurrentLiability' : 'currentLiability';
        }

        return 'equity';
    }

    /**
     * Builds the final response array
     */
    private function buildResponse(
        array $params,
        Collection $accounts,
        array $comparisonDates,
        int $numberOfPeriods,
        bool $isComparingSpecificDate
    ): array
    {
        $companyId = $this->currentTenantContext->companyId();
        $earnings = array_map(
            fn (string $date) => $this->earningsAsOf($companyId, $date),
            [$params['date'], ...array_column($comparisonDates, 'date')]
        );
        $currentEarningsTotals = array_column($earnings, 'currentEarnings');
        if (($numberOfPeriods === 1 || $isComparingSpecificDate) && !empty($comparisonDates)) {
            $currentEarningsTotals[] = bcsub($currentEarningsTotals[0], $currentEarningsTotals[1], 2);
        }
        $accounts = $accounts
            ->push($this->buildCurrentEarningsRow($currentEarningsTotals, !empty($comparisonDates)))
            ->values();

        $currentAssets         = $accounts->where('accountType', 'currentAsset');
        $nonCurrentAssets      = $accounts->where('accountType', 'nonCurrentAsset');
        $currentLiabilities    = $accounts->where('accountType', 'currentLiability');
        $nonCurrentLiabilities = $accounts->where('accountType', 'nonCurrentLiability');
        $equityAccounts        = $accounts->where('coreType', 'equity');

        $totalCurrentAssets         = $this->computeTotalsArray($currentAssets, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate);
        $totalNonCurrentAssets      = $this->computeTotalsArray($nonCurrentAssets, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate);
        $totalCurrentLiabilities    = $this->computeTotalsArray($currentLiabilities, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate);
        $totalNonCurrentLiabilities = $this->computeTotalsArray($nonCurrentLiabilities, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate);
        $totalEquities              = $this->computeTotalsArray($equityAccounts, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate);

        $totalAssets              = $this->addTotalsArrays($totalCurrentAssets, $totalNonCurrentAssets);
        $totalLiabilities         = $this->addTotalsArrays($totalCurrentLiabilities, $totalNonCurrentLiabilities);
        $totalLiabilitiesEquities = $this->addTotalsArrays($totalLiabilities, $totalEquities);

        // Posted closing entries already reduce prior P&L and increase posted equity.
        // Compare only the remaining net P&L, never add it to the statement itself.
        foreach ($earnings as $index => $period) {
            $earnings[$index]['reportedEquity'] = $totalEquities[$index];
            $earnings[$index]['equityIncludingUnclosedPrior'] = $period['unclosedPriorEarnings'] === null
                ? null
                : bcadd($totalEquities[$index], $period['unclosedPriorEarnings'], 2);
        }

        return [
            'isPartial' => Account::query()->forCompany($companyId)
                ->where('is_posting', true)->whereIn('type', ['asset', 'liability', 'equity'])
                ->whereNotIn('id', $params['accountIds'])->exists(),
            'earningsComparison' => $earnings,
            'labels'                     => $this->buildLabels($params, $comparisonDates, $numberOfPeriods, $isComparingSpecificDate),
            'accounts'                   => $accounts->values(),
            'totalCurrentAssets'         => $totalCurrentAssets,
            'totalNonCurrentAssets'      => $totalNonCurrentAssets,
            'totalCurrentLiabilities'    => $totalCurrentLiabilities,
            'totalNonCurrentLiabilities' => $totalNonCurrentLiabilities,
            'totalAssets'                => $totalAssets,
            'totalLiabilities'           => $totalLiabilities,
            'totalEquities'              => $totalEquities,
            'totalLiabilitiesEquities'   => $totalLiabilitiesEquities,
        ];
    }

    /**
     * Builds the Balance Sheet's temporary equity line for unclosed profit/loss.
     *
     * Revenue and expense accounts are normally closed into equity at period
     * end. Until that closing entry exists, the Balance Sheet still needs to
     * present current earnings as equity so assets equal liabilities + equity.
     *
     * @param array<int, string> $currentEarningsTotals
     * @return array<string, mixed>
     */
    private function buildCurrentEarningsRow(array $currentEarningsTotals, bool $hasComparisons): array
    {
        $row = [
            'id' => '__current_period_earnings',
            'code' => 'CURRENT-EARNINGS',
            'name' => 'Current Period Earnings',
            'coreType' => 'equity',
            'accountType' => 'equity',
            'isContra' => false,
            'normalBalance' => 'credit',
            'balance' => $currentEarningsTotals[0] ?? '0.00',
            'transactions' => collect(),
        ];

        if ($hasComparisons) {
            $row['previousBalances'] = array_slice($currentEarningsTotals, 1);
        }

        return $row;
    }

    private function earningsAsOf(string $companyId, string $date): array
    {
        $matches = FiscalYear::query()
            ->forCompany($companyId)
            ->where(AccountingDay::column('start_date'), '<=', $date)
            ->where(AccountingDay::column('end_date'), '>=', $date)
            ->toBase()->limit(2)->get(['start_date', 'end_date']);
        $year = $matches->count() === 1 ? $matches->first() : null;
        $fiscalYearStartDate = $year && AccountingDay::stored($year->end_date)
            ? AccountingDay::stored($year->start_date) : null;

        $net = '-('.PostedReportLines::NET_DEBIT_CENTS.')';
        $row = JournalItem::query()
            ->join('journal_entries', 'journal_items.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_items.account_id', '=', 'accounts.id')
            ->where('accounts.company_id', $companyId)
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->where(AccountingDay::column('journal_entries.entry_date'), '<=', $date)
            ->whereIn('accounts.type', ['revenue', 'expense'])
            ->selectRaw("SUM(CASE WHEN journal_entries.entry_date < ? THEN 0 ELSE $net END) AS current_earnings,
                         SUM(CASE WHEN journal_entries.entry_date < ? THEN $net ELSE 0 END) AS prior_earnings",
                [$fiscalYearStartDate, $fiscalYearStartDate])
            ->first();

        // Without a unique year, retain cumulative earnings and withhold the prior/current split.
        return [
            'date' => $date,
            'fiscalYearStart' => $fiscalYearStartDate,
            'currentEarnings' => PostedReportLines::fromCents($row->current_earnings),
            'unclosedPriorEarnings' => $fiscalYearStartDate === null ? null : PostedReportLines::fromCents($row->prior_earnings),
        ];
    }

    /**
     * Computes the totals array for a group of accounts.
     * Index 0 is the current total, followed by previous period totals,
     * with variance appended last if numberOfPeriods === 1 or when
     * comparing with a specific date
     */
    private function computeTotalsArray(
        Collection $accounts,
        array $comparisonDates,
        int $numberOfPeriods,
        bool $isComparingSpecificDate
    ): array
    {
        $currentTotal = $accounts->reduce(
            fn ($sum, $account) => bcadd($sum, $account['balance'], 2),
            '0.00'
        );

        $totals = [$currentTotal];

        $numberOfComparisons = count($comparisonDates);
        for ($i = 0; $i < $numberOfComparisons; $i++) {
            $periodTotal = $accounts->reduce(function ($sum, $account) use ($i) {
                $previousBalance = $account['previousBalances'][$i] ?? '0.0';
                return bcadd($sum, $previousBalance, 2);
            }, '0.00');

            $totals[] = $periodTotal;
        }

        if (($numberOfPeriods === 1 || $isComparingSpecificDate) && !empty($comparisonDates))
            $totals[] = bcsub($currentTotal, $totals[1], 2);

        return $totals;
    }

    /**
     * Adds two totals arrays element by element
     */
    private function addTotalsArrays(array $totalArray1, array $totalArray2): array
    {
        return collect($totalArray1)
            ->map(fn($value, $index) => bcadd($value, ($totalArray2[$index] ?? '0.0'), 2))
            ->values()
            ->all();
    }

    /**
     * Builds the labels array
     * Index 0 is always the current date, followed by comparison dates,
     * with Variance appended last if numberOfPeriods === 1 or when
     * comparing with a specific date
     */
    private function buildLabels(
        array $params,
        array $comparisonDates,
        int $numberOfPeriods,
        bool $isComparingSpecificDate
    ): array
    {
        $labels = [
            Carbon::parse($params['date'])->format('F d, Y'),
            ...array_column($comparisonDates, 'label'),
        ];

        if (($numberOfPeriods === 1 || $isComparingSpecificDate) && !empty($comparisonDates))
            $labels[] = 'Variance';

        return $labels;
    }
}
