<?php

namespace Modules\Accounting\Services\TrialBalance;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Exports\TrialBalanceExport;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Modules\Accounting\Services\Reports\ReportAmount;

final readonly class TrialBalanceQueryService
{
    public function __construct(
        private CurrentTenantContext $currentTenantContext
    ) {}

    /**
     * Returns all posting accounts with their transaction data for the trial balance report
     *
     * @param  array  $params  The validated parameters from GenerateTrialBalanceRequest
     * @return Collection Account transaction data with their debit/credit balances
     */
    public function generateReport(array $params): Collection
    {
        $companyId = $this->currentTenantContext->companyId();

        return $this->wireAccounts($this->getAccountLedgerData($params, $companyId));
    }

    private function wireAccounts(Collection $accounts): Collection
    {
        return $accounts->map(static fn (array $row) => [
            ...$row,
            'debit' => ReportAmount::wire($row['debit']),
            'credit' => ReportAmount::wire($row['credit']),
        ]);
    }

    public function downloadReport(array $params)
    {
        $companyId = $this->currentTenantContext->companyId();
        $verifyHistory = ReportSnapshot::requested();
        $accounts = $this->getAccountLedgerData($params, $companyId, withHistory: $verifyHistory);
        // Verify the API representation, but export the original decimals.
        $snapshot = ReportSnapshot::verify(self::class, $params, $verifyHistory ? $this->wireAccounts($accounts) : $accounts);
        $accounts = $accounts->map(static function (array $row) {
            unset($row['transactions']);

            return $row;
        });

        // For the date on the report
        $date = Carbon::parse($params['date'])->format('F d, Y');
        $dateText = "As of $date";

        // Separate Accounts
        $assetAccounts = $accounts->where('type', 'asset');
        $liabilityAccounts = $accounts->where('type', 'liability');
        $equityAccounts = $accounts->where('type', 'equity');
        $revenueAccounts = $accounts->where('type', 'revenue');
        $expenseAccounts = $accounts->where('type', 'expense');

        // Sum account debits/credits (Commented for now; not used)
        // $totalAssetDebit  = $this->sumAccount($assetAccounts, 'debit');
        // $totalAssetCredit = $this->sumAccount($assetAccounts, 'credit');

        // $totalLiabilityDebit  = $this->sumAccount($liabilityAccounts, 'debit');
        // $totalLiabilityCredit = $this->sumAccount($liabilityAccounts, 'credit');

        // $totalEquityDebit  = $this->sumAccount($equityAccounts, 'debit');
        // $totalEquityCredit = $this->sumAccount($equityAccounts, 'credit');

        // $totalRevenueDebit  = $this->sumAccount($revenueAccounts, 'debit');
        // $totalRevenueCredit = $this->sumAccount($revenueAccounts, 'credit');

        // $totalExpenseDebit  = $this->sumAccount($expenseAccounts, 'debit');
        // $totalExpenseCredit = $this->sumAccount($expenseAccounts, 'credit');

        // Debit and credit grand totals
        $totalDebit = $this->sumAccount($accounts, 'debit');
        $totalCredit = $this->sumAccount($accounts, 'credit');

        return match ($params['fileType']) {
            'pdf' => Pdf::loadView('accounting::trial-balance.pdf', [
                'companyName' => $snapshot->companyName,
                'currencyReview' => $snapshot->currencyReview,
                'dateText' => $dateText,
                'assetAccounts' => $assetAccounts->toArray(),
                'liabilityAccounts' => $liabilityAccounts->toArray(),
                'equityAccounts' => $equityAccounts->toArray(),
                'revenueAccounts' => $revenueAccounts->toArray(),
                'expenseAccounts' => $expenseAccounts->toArray(),
                'totalDebit' => $totalDebit,
                'totalCredit' => $totalCredit,
            ])
                ->setPaper('a4')
                ->setOptions(['enable_php' => true])
                ->download(),

            'csv', 'xlsx' => Excel::download(new TrialBalanceExport(
                $params['fileType'],
                $snapshot->companyName,
                $dateText,
                $assetAccounts->toArray(),
                $liabilityAccounts->toArray(),
                $equityAccounts->toArray(),
                $revenueAccounts->toArray(),
                $expenseAccounts->toArray(),
                $totalDebit,
                $totalCredit,
                currencyReview: $snapshot->currencyReview,
            ), "trial-balance.{$params['fileType']}")
        };
    }

    private function getAccountLedgerData(array $params, string $companyId, bool $withHistory = true): Collection
    {
        $accounts = Account::query()
            ->where('accounts.company_id', $companyId)
            ->where('accounts.is_posting', true)
            ->select('accounts.id', 'accounts.code', 'accounts.name',
                'accounts.type', 'accounts.is_contra', 'accounts.normal_balance')
            ->orderBy('accounts.name')
            ->orderBy('accounts.id')->get();
        $query = PostedReportLines::query($companyId, $accounts->pluck('id')->all())
            ->where(AccountingDay::column('journal_entries.entry_date'), '<=', $params['date']);
        $balances = PostedReportLines::balances($query)->reject(fn ($net) => bccomp($net, '0', 2) === 0);
        $histories = $withHistory && $balances->isNotEmpty()
            ? PostedReportLines::histories(PostedReportLines::query($companyId, $balances->keys()->all())
                ->where(AccountingDay::column('journal_entries.entry_date'), '<=', $params['date']))
            : collect();

        return $accounts->filter(fn ($account) => $balances->has($account->id))
            ->map(function ($account) use ($balances, $histories) {
                $net = $balances->get($account->id);
                $zero = '0.00';
                $amount = ltrim($net, '-');

                return [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'isContra' => $account->is_contra,
                    'normalBalance' => $account->normal_balance,
                    'debit' => bccomp($net, '0', 2) > 0 ? $amount : $zero,
                    'credit' => bccomp($net, '0', 2) < 0 ? $amount : $zero,
                    'transactions' => PostedReportLines::running(
                        $histories->pull($account->id, collect()), $account->normal_balance === 'debit', numeric: true
                    ),
                ];
            })
            ->values();
    }

    /**
     * Helper function to sum account debits and credits
     */
    private function sumAccount($accounts, $key)
    {
        return $accounts->reduce(function ($sum, $account) use ($key) {
            return bcadd($sum, (string) ($account[$key]), 2);
        }, '0.00');
    }
}
