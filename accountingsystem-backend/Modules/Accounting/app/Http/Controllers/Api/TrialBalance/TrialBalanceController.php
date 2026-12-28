<?php

namespace Modules\Accounting\Http\Controllers\Api\TrialBalance;

use App\Http\Controllers\Controller;
use Modules\Accounting\Exports\ReportSnapshot;
use Modules\Accounting\Http\Requests\TrialBalance\DownloadTrialBalanceRequest;
use Modules\Accounting\Http\Requests\TrialBalance\GenerateTrialBalanceRequest;
use Modules\Accounting\Services\TrialBalance\TrialBalanceQueryService;

class TrialBalanceController extends Controller
{
    public function __construct(
        private readonly TrialBalanceQueryService $trialBalanceService,
    )
    {
    }

    /**
     * Generate a Trial Balance report based on the date specified
     */
    public function generate(GenerateTrialBalanceRequest $request)
    {
        $params = $request->validated();
        $accounts = $this->trialBalanceService->generateReport($params);

        return ReportSnapshot::response(TrialBalanceQueryService::class, $params, $accounts);
    }

    public function download(DownloadTrialBalanceRequest $request)
    {
        $params = $request->validated();
        return ReportSnapshot::download($this->trialBalanceService->downloadReport($params));
    }
}
