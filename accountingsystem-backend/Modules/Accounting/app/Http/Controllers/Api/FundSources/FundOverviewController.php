<?php

namespace Modules\Accounting\Http\Controllers\Api\FundSources;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Exports\FundOverviewCsv;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Http\Requests\FundSources\FundOverviewLinesRequest;
use Modules\Accounting\Http\Requests\FundSources\FundOverviewRequest;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\FundSources\FundOverviewReport;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Symfony\Component\HttpFoundation\Response;

final class FundOverviewController extends Controller
{
    public function __construct(
        private readonly CurrentTenantContext $tenant,
        private readonly FundOverviewReport $overview,
    ) {}

    public function generate(FundOverviewRequest $request): JsonResponse
    {
        $period = $request->period();

        return ReportSnapshot::response(FundOverviewReport::class, $period, $this->report($period));
    }

    public function download(FundOverviewRequest $request, FundOverviewCsv $csv): Response
    {
        $report = $this->verifiedReport($request);

        return ReportSnapshot::download($csv->download($request->period(), $report));
    }

    public function lines(FundOverviewLinesRequest $request): JsonResponse
    {
        $report = $this->verifiedReport($request);
        $filters = $request->validated();
        $fund = collect($report['funds'])->firstWhere('id', '===', $filters['fund_id']);
        $account = collect($fund['accounts'] ?? [])->firstWhere('id', '===', $filters['account_id']);
        abort_if($account === null, 404);

        $companyId = $this->tenant->companyId();
        $query = JournalItem::query()
            ->join('journal_entries as e', 'e.id', '=', 'journal_items.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'journal_items.account_id')
            ->where('e.company_id', $companyId)
            ->where('a.company_id', $companyId)
            ->where('e.status', 'posted')
            ->where('e.fund_source_id', $fund['id'])
            ->where('a.id', $account['id'])
            ->toBase();

        $day = AccountingDay::column('e.entry_date');
        match ($filters['scope']) {
            'opening' => $query->where($day, '<', $filters['date_from']),
            'closing' => $query->where($day, '<=', $filters['date_to']),
            'period' => $query->whereBetween($day, [$filters['date_from'], $filters['date_to']])
                ->when(in_array($account['type'], ['revenue', 'expense', 'equity'], true),
                    fn ($q) => $q->where('e.type', '<>', 'closing')),
        };

        $lines = $query->select([
            'e.id as entry_id', 'e.entry_date', 'e.prefix', 'e.entry_number',
            'journal_items.id as line_id', 'journal_items.type', 'journal_items.amount',
        ])->orderBy($day)->orderBy('e.id')->orderBy('journal_items.id')
            ->paginate(20, page: (int) ($filters['page'] ?? 1));

        return response()->json([
            'data' => $lines->getCollection()->map(function ($line) {
                $amount = PostedReportLines::decimal($line->amount);

                return [
                    'entryId' => $line->entry_id,
                    'lineId' => $line->line_id,
                    'date' => AccountingDay::stored($line->entry_date),
                    'journalNumber' => $line->prefix.'-'.str_pad((string) $line->entry_number, 4, '0', STR_PAD_LEFT),
                    'debit' => $line->type === 'debit' ? $amount : '0.00',
                    'credit' => $line->type === 'credit' ? $amount : '0.00',
                ];
            }),
            'total' => $lines->total(),
        ], headers: ['X-Report-Version' => $request->header('X-Report-Version')]);
    }

    private function report(array $period): array
    {
        return $this->overview->report($this->tenant->companyId(), $period['date_from'], $period['date_to']);
    }

    private function verifiedReport(FundOverviewRequest $request): array
    {
        if (blank($request->header('X-Report-Version'))) {
            throw ValidationException::withMessages(['X-Report-Version' => 'Generate the report first.']);
        }

        // Page and drill-through selections are not part of the snapshot identity.
        $period = $request->period();
        $report = $this->report($period);
        ReportSnapshot::verify(FundOverviewReport::class, $period, $report);

        return $report;
    }
}
