<?php

namespace Modules\Accounting\Http\Controllers\Api\BalanceSheet;

use App\Http\Controllers\Controller;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Http\Requests\BalanceSheet\DownloadBalanceSheetRequest;
use Modules\Accounting\Http\Requests\BalanceSheet\GenerateBalanceSheetRequest;
use Modules\Accounting\Services\BalanceSheet\BalanceSheetQueryService;

class BalanceSheetController extends Controller
{
    public function __construct(
        private readonly BalanceSheetQueryService $balanceSheetService,
    )
    {
    }

    /**
     * Generate a Balance Sheet report with the given account IDs and date
     */
    public function generate(GenerateBalanceSheetRequest $request)
    {
        $params = $request->validated();
        $accounts = $this->balanceSheetService->generateReport($params);

        return ReportSnapshot::response(BalanceSheetQueryService::class, $params, $accounts);
    }

    public function download(DownloadBalanceSheetRequest $request)
    {
        $params = $request->validated();
        return ReportSnapshot::download($this->balanceSheetService->downloadReport($params));
    }
}
