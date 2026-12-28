<?php

namespace Modules\Accounting\Http\Controllers\Api\IncomeStatement;

use App\Http\Controllers\Controller;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Http\Requests\IncomeStatement\DownloadIncomeStatementRequest;
use Modules\Accounting\Http\Requests\IncomeStatement\GenerateIncomeStatementRequest;
use Modules\Accounting\Services\IncomeStatement\IncomeStatementQueryService;

class IncomeStatementController extends Controller
{
    public function __construct(
        private readonly IncomeStatementQueryService $incomeStatementService
    )
    {
    }

    /**
     * Generate an income statement report with the given account IDs and date ranges
     */
    public function generate(GenerateIncomeStatementRequest $request)
    {
        $params = $request->validated();
        $accounts = $this->incomeStatementService->generateReport($params);

        return ReportSnapshot::response(IncomeStatementQueryService::class, $params, $accounts);
    }

    /**
     * Download an income statement report with the given file type, account IDs, and date ranges
     */
    public function download(DownloadIncomeStatementRequest $request)
    {
        $params = $request->validated();
        return ReportSnapshot::download($this->incomeStatementService->downloadReport($params));
    }
}
