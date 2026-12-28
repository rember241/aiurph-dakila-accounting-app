<?php

namespace Modules\Accounting\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\FundSources\FundAssignment;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reconciliation\JournalAmount;
use Symfony\Component\HttpFoundation\Response;

/** Validate the posted ledger inside the same read snapshot used to produce the report. */
final readonly class EnsureReportableLedger
{
    public function __construct(private CurrentTenantContext $context) {}

    public function handle(Request $request, Closure $next, string $cutoffField): Response
    {
        $company = $this->context->companyId();
        $entries = DB::table('journal_entries')->where('company_id', $company)->where('status', 'posted');
        $fund = $request->route('fundSource');
        if ($fund instanceof FundSource) {
            abort_unless($fund->company_id === $company, 403);
            // The drawer also reports unassigned legacy activity. The accounts CSV does not.
            $entries->where(function ($query) use ($request, $fund) {
                $query->where('fund_source_id', $fund->getKey());
                if (! $request->routeIs('fund-sources.activity.csv')) {
                    $query->orWhereNotExists(FundAssignment::valid(...));
                }
            });
        }

        // On PostgreSQL use the native indexed DATE column, including both infinities.
        if ((clone $entries)->where(AccountingDay::invalid('entry_date'))->exists()) {
            return response()->json([
                'code' => 'financial_report_date_review',
                'message' => 'A posted journal has an invalid date. Review journal dates before generating reports.',
            ], 409);
        }

        // An undatable posting could affect any opening. Amount problems with a known
        // date only affect reports through that date or later. Fund activity has no opening.
        $day = AccountingDay::column('entry_date');
        $cutoff = $this->date($request, $cutoffField);
        if ($cutoffField === 'endDate' && $request->boolean('compareEnabled') && $request->input('comparisonMode') === 'custom') {
            $cutoff = max($cutoff, $this->date($request, 'comparisonEndDate'));
        }
        if ($cutoff !== null) {
            $entries->where($day, '<=', $cutoff);
        }
        if ($fund instanceof FundSource && ($from = $this->date($request, 'date_from'))) {
            $entries->where($day, '>=', $from);
        }
        if ((clone $entries)->where(JournalAmount::invalid())->exists()) {
            return response()->json([
                'code' => 'financial_report_amount_review',
                'message' => 'A posted journal has an invalid amount. Review journal amounts before generating reports.',
            ], 409);
        }

        // Never silently exclude an operating receipt or payment because a
        // historical journal was entered under the wrong closing type.
        if ($request->is('api/v1/income-statement*', 'api/v1/accounting/dashboard')
            && $entries->where('journal_entries.type', 'closing')->whereExists(fn ($query) => $query
                ->selectRaw('1')->from('journal_items as leg')
                ->join('accounts as a', 'a.id', '=', 'leg.account_id')
                ->whereColumn('leg.journal_entry_id', 'journal_entries.id')
                ->whereIn('a.type', ['asset', 'liability']))->exists()) {
            return response()->json([
                'code' => 'financial_report_closing_review',
                'message' => 'Review closing journals involving assets or liabilities before reporting operating results.',
            ], 409);
        }

        return $next($request);
    }

    private function date(Request $request, string $field): ?string
    {
        // Route middleware runs before each report's own FormRequest validation.
        $value = $request->input($field);

        return is_string($value) ? AccountingDay::stored($value) : null;
    }
}
