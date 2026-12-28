<?php

namespace Modules\Accounting\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Accounting\Http\Requests\ConfirmLedgerCurrencyRequest;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\LedgerCurrency;

final class LedgerCurrencyController extends Controller
{
    public function __construct(
        private readonly CurrentTenantContext $context,
        private readonly LedgerCurrency $currency,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $request->validate(['summary' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->currency->review(
            $request->user(), $this->context->companyId(), $request->boolean('summary'),
        )]);
    }

    public function confirm(ConfirmLedgerCurrencyRequest $request): JsonResponse
    {
        $result = $this->currency->confirm(
            $request->user(),
            $this->context->companyId(),
            $request->header('X-Ledger-Version'),
            $request->validated('qualified_review', false),
        );

        return response()->json(['data' => $result], headers: ['Cache-Control' => 'private, no-store']);
    }
}
