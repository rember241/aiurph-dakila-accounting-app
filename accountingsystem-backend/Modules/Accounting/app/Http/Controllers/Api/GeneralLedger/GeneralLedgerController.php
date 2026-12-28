<?php

namespace Modules\Accounting\Http\Controllers\Api\GeneralLedger;

use App\Http\Controllers\Controller;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Http\Requests\GeneralLedger\FetchAccountsRequest;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Modules\Accounting\Services\Reports\ReportAmount;

class GeneralLedgerController extends Controller
{
    public function __construct(
        private readonly CurrentTenantContext $currentTenantContext,
    ) {}

    /**
     * Retrieves the total debits, total credits, and
     * transactions of each account within the specified date range
     */
    public function fetchAccounts(FetchAccountsRequest $request)
    {
        $params = $request->validated();
        $companyId = $this->currentTenantContext->companyId();
        $accounts = Account::query()
            ->where('accounts.company_id', $companyId)
            ->whereIn('accounts.id', $params['accountIds'])
            ->select('accounts.id', 'accounts.name', 'accounts.code', 'accounts.normal_balance', 'accounts.type')
            ->orderBy('accounts.code')
            ->orderBy('accounts.id')->get();
        $query = PostedReportLines::query($companyId, $accounts->pluck('id')->all());
        $day = AccountingDay::column('journal_entries.entry_date');
        $openings = PostedReportLines::balances((clone $query)->where($day, '<', $params['startDate']));
        $histories = PostedReportLines::histories($query->whereBetween($day, [$params['startDate'], $params['endDate']]));
        $accounts = $accounts
            ->map(function ($account) use ($openings, $histories) {
                $debitPositive = $account->normal_balance === 'debit';
                $opening = PostedReportLines::signed($openings->get($account->id, '0.00'), $debitPositive);
                $lines = $histories->pull($account->id, collect());
                $debit = $credit = '0.00';
                foreach ($lines as $line) {
                    if ($line->type === 'debit') {
                        $debit = bcadd($debit, PostedReportLines::decimal($line->amount), 2);
                    } else {
                        $credit = bcadd($credit, PostedReportLines::decimal($line->amount), 2);
                    }
                }
                $transactions = PostedReportLines::running($lines, $debitPositive, $opening, numeric: true, includeLineId: true);

                return [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'normalBalance' => $account->normal_balance,
                    'openingBalance' => ReportAmount::wire($opening),
                    'debit' => ReportAmount::wire($debit),
                    'credit' => ReportAmount::wire($credit),
                    'balance' => $transactions->last()['balance'] ?? ReportAmount::wire($opening),
                    'transactions' => $transactions,
                ];
            });

        return ReportSnapshot::response(self::class, $params, $accounts);
    }
}
