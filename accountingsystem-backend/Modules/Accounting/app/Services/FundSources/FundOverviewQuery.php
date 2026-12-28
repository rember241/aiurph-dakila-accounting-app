<?php

namespace Modules\Accounting\Services\FundSources;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;

/** Posted ledger only. The caller supplies an authorized company and a financial read snapshot. */
final class FundOverviewQuery
{
    private const AMOUNTS = [
        'opening', 'operating', 'other', 'change', 'closing', 'assets',
        'liabilities', 'income', 'expenses', 'difference',
    ];

    private const LEGACY_NAMES = ['sales invoices', 'sales receipts', 'accounts payable'];

    public function report(string $companyId, string $from, string $to): array
    {
        $funds = [];
        $issues = [];
        $totals = array_fill_keys(self::AMOUNTS, '0.00');

        // Include unused, inactive and soft-deleted funds, even with a zero position.
        $sources = DB::table('fund_sources')->where('company_id', $companyId)
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'status', 'deleted_at']);
        foreach ($sources as $source) {
            $funds[$source->id] = [
                'id' => $source->id,
                'name' => $source->name,
                'status' => $source->deleted_at === null ? $source->status : 'archived',
                'issues' => in_array(strtolower(trim($source->name)), self::LEGACY_NAMES, true)
                    ? ['Review this legacy automatic fund name and its allocations.'] : [],
                'accounts' => [],
            ];
        }

        $years = DB::table('fiscal_years')->where('company_id', $companyId)
            ->where(AccountingDay::column('start_date'), '<=', $to)
            ->select('status')->selectRaw(AccountingDay::sql('start_date').' as start_date, '.AccountingDay::sql('end_date').' as end_date')
            ->get();
        $matching = $years->where('end_date', '>=', $to);
        $yearStart = $matching->count() === 1 ? $matching->first()->start_date : null;
        if ($years->where('end_date', '<', $to)->where('status', 'open')->isNotEmpty()) {
            $issues[] = 'A prior fiscal year is still open.';
        }

        $incomplete = false;
        foreach ($this->balances($companyId, $from, $to, $yearStart) as $balance) {
            // Null, missing and out-of-company references share one bucket, never a foreign ID.
            $key = $balance->fund_id ?? '';
            $funds[$key] ??= [
                'id' => null,
                'name' => 'Unassigned',
                'status' => 'unassigned',
                'issues' => ['A posted journal has no valid fund in this company.'],
                'accounts' => [],
            ];
            $this->addAccount($funds[$key], $balance, $yearStart);
            $incomplete = $incomplete || $balance->account_id === null;
        }

        foreach ($funds as $key => $fund) {
            $this->reconcile($fund);
            foreach (self::AMOUNTS as $field) {
                $totals[$field] = bcadd($totals[$field], $fund[$field], 2);
            }
            // Opposite discrepancies in different funds must not clear the company warning.
            $issues = array_unique([...$issues, ...$fund['issues']]);
            $funds[$key] = $fund;
        }

        $unassigned = $funds[''] ?? null;
        unset($funds['']);

        return [
            'funds' => array_values($funds),
            'totals' => $totals,
            'unassigned' => $unassigned,
            'incomplete' => $incomplete,
            'issues' => array_values($issues),
        ];
    }

    private function balances(string $companyId, string $from, string $to, ?string $yearStart): iterable
    {
        // Check each journal before grouping by account: offsetting errors must remain visible.
        // Round each DECIMAL(14,2) line to integer cents before any SQLite aggregation.
        $net = PostedReportLines::NET_DEBIT_CENTS;
        $lines = DB::table('journal_entries as j')
            ->where('j.company_id', $companyId)->where('j.status', 'posted')->where(AccountingDay::column('j.entry_date'), '<=', $to)
            ->leftJoin('journal_items', 'journal_items.journal_entry_id', '=', 'j.id')
            ->leftJoin('fund_sources as f', fn ($join) => $join->on('f.id', '=', 'j.fund_source_id')
                ->on('f.company_id', '=', 'j.company_id'))
            ->leftJoin('accounts as a', fn ($join) => $join->on('a.id', '=', 'journal_items.account_id')
                ->on('a.company_id', '=', 'j.company_id'))
            ->leftJoin('taxes as t', fn ($join) => $join->on('t.id', '=', 'journal_items.tax_id')
                ->on('t.company_id', '=', 'j.company_id'))
            ->leftJoin('org_units as u', fn ($join) => $join->on('u.id', '=', 'j.org_unit_id')
                ->on('u.company_id', '=', 'j.company_id'))
            ->select('f.id as fund_id', 'a.id as account_id', 'a.code', 'a.name', 'a.type', 'a.is_posting',
                'j.type as journal_type')
            ->selectRaw(AccountingDay::sql('j.entry_date').' as entry_date')
            ->selectRaw("$net AS cents,
                SUM($net) OVER (PARTITION BY j.id) AS imbalance,
                SUM(CASE WHEN journal_items.type = 'debit' THEN $net ELSE 0 END) OVER (PARTITION BY j.id)
                    - CAST(ROUND(j.amount * 100) AS BIGINT) AS header_difference,
                CASE WHEN j.type = 'closing' AND a.type IN ('asset', 'liability') THEN 1 ELSE 0 END AS bad_close,
                CASE WHEN journal_items.id IS NULL OR journal_items.amount <= 0 THEN 1 ELSE 0 END AS bad_line,
                CASE WHEN (journal_items.id IS NOT NULL AND a.id IS NULL)
                    OR (journal_items.tax_id IS NOT NULL AND t.id IS NULL)
                    OR (j.org_unit_id IS NOT NULL AND u.id IS NULL) THEN 1 ELSE 0 END AS bad_reference");

        $columns = ['fund_id', 'account_id', 'code', 'name', 'type', 'is_posting'];

        return DB::query()->fromSub($lines, 'lines')->select($columns)->groupBy(...$columns)
            ->selectRaw("SUM(CASE WHEN entry_date < ? THEN cents ELSE 0 END) AS opening,
                SUM(CASE WHEN entry_date >= ? AND (journal_type <> 'closing' OR type IN ('asset', 'liability'))
                    THEN cents ELSE 0 END) AS period,
                SUM(cents) AS closing,
                SUM(CASE WHEN cents > 0 THEN cents ELSE 0 END) AS debits,
                SUM(CASE WHEN cents < 0 THEN -cents ELSE 0 END) AS credits,
                SUM(CASE WHEN entry_date < ? THEN cents ELSE 0 END) AS prior,
                MAX(CASE WHEN imbalance <> 0 THEN 1 ELSE 0 END) AS unbalanced,
                MAX(CASE WHEN header_difference <> 0 THEN 1 ELSE 0 END) AS header_mismatch,
                MAX(bad_close) AS invalid_close,
                MAX(bad_line) AS invalid_line, MAX(bad_reference) AS invalid_reference", [$from, $from, $yearStart])
            ->orderBy('code')->orderBy('account_id')->cursor();
    }

    private function addAccount(array &$fund, object $balance, ?string $yearStart): void
    {
        foreach ([
            'unbalanced' => 'A posted journal is unbalanced.',
            'header_mismatch' => 'A journal amount does not match its posted debits.',
            'invalid_close' => 'A closing journal includes an asset or liability. Review the operating result and other changes.',
            'invalid_line' => 'A posted journal is empty or has a nonpositive line.',
            'invalid_reference' => 'A posted account, tax or organizational unit reference is missing or outside this company.',
        ] as $flag => $message) {
            if ($balance->$flag) {
                $fund['issues'][] = $message;
            }
        }

        if ($balance->account_id === null) {
            $debits = PostedReportLines::fromCents($balance->debits);
            $credits = PostedReportLines::fromCents($balance->credits);
            $fund['issues'][] = "Incomplete position. Classified amounts exclude debits of $debits and credits of $credits through cutoff.";

            return; // No safe classification or account detail for this line.
        }
        if (! $balance->is_posting) {
            $fund['issues'][] = 'A posted line uses a non-posting account.';
        }
        if (in_array($balance->type, ['revenue', 'expense'], true)) {
            if ($yearStart === null) {
                $fund['issues'][] = 'No unique fiscal year covers the report date. Prior earnings could not be checked.';
            } elseif (bccomp((string) $balance->prior, '0', 0) !== 0) {
                $fund['issues'][] = 'Prior fiscal year income or expenses remain unclosed.';
            }
        }

        // Class signs, not normal balance, make contra accounts reduce their class.
        $debitPositive = in_array($balance->type, ['asset', 'expense'], true);
        $signed = static fn ($cents) => PostedReportLines::signed(PostedReportLines::fromCents($cents), $debitPositive);
        $fund['accounts'][] = [
            'id' => $balance->account_id, 'code' => $balance->code, 'name' => $balance->name,
            'type' => $balance->type, 'opening' => $signed($balance->opening),
            'period' => $signed($balance->period), 'closing' => $signed($balance->closing),
        ];
    }

    private function reconcile(array &$fund): void
    {
        $opening = $period = $closing = array_fill_keys(['asset', 'liability', 'equity', 'revenue', 'expense'], '0.00');
        foreach ($fund['accounts'] as $account) {
            $type = $account['type'];
            $opening[$type] = bcadd($opening[$type], $account['opening'], 2);
            $period[$type] = bcadd($period[$type], $account['period'], 2);
            $closing[$type] = bcadd($closing[$type], $account['closing'], 2);
        }

        $fund['opening'] = bcsub($opening['asset'], $opening['liability'], 2);
        $fund['assets'] = $closing['asset'];
        $fund['liabilities'] = $closing['liability'];
        $fund['closing'] = bcsub($fund['assets'], $fund['liabilities'], 2);
        $fund['change'] = bcsub($fund['closing'], $fund['opening'], 2);
        $fund['income'] = $period['revenue'];
        $fund['expenses'] = $period['expense'];
        $fund['operating'] = bcsub($fund['income'], $fund['expenses'], 2);
        // No transfer identifier exists. Never infer a transfer from labels, amounts or dates.
        $fund['other'] = $period['equity'];
        $fund['difference'] = bcsub($fund['closing'], $this->equityWithEarnings($closing), 2);

        if ($fund['opening'] !== $this->equityWithEarnings($opening)) {
            $fund['issues'][] = 'Opening position differs from equity plus unclosed earnings.';
        }
        if ($fund['change'] !== bcadd($fund['operating'], $fund['other'], 2)) {
            $fund['issues'][] = 'Operating result and other changes do not explain the change in position.';
        }
        if ($fund['difference'] !== '0.00') {
            $fund['issues'][] = 'Closing position differs from equity plus unclosed earnings.';
        }
        $fund['issues'] = array_values(array_unique($fund['issues']));
    }

    private function equityWithEarnings(array $balances): string
    {
        return bcadd($balances['equity'], bcsub($balances['revenue'], $balances['expense'], 2), 2);
    }
}
