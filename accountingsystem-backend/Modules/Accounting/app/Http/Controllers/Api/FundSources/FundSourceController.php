<?php

namespace Modules\Accounting\Http\Controllers\Api\FundSources;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLogService;
use Modules\Accounting\Exports\FundActivityCsv;
use Modules\Accounting\Exports\ReportSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Http\Requests\FundSources\IndexFundSourceRequest;
use Modules\Accounting\Http\Requests\FundSources\FundSourceActivityRequest;
use Modules\Accounting\Http\Requests\FundSources\FundActivityCsvRequest;
use Modules\Accounting\Http\Requests\FundSources\StoreFundSourceRequest;
use Modules\Accounting\Http\Requests\FundSources\UpdateFundSourceRequest;
use Modules\Accounting\Http\Resources\FundSources\IndexFundSourceResource;
use Modules\Accounting\Http\Resources\FundSources\StoreFundSourceResource;
use Modules\Accounting\Http\Resources\FundSources\UpdateFundSourceResource;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\FundSources\FundSourceActivityQueryService;

class FundSourceController extends Controller
{
    public function __construct(
        private readonly CurrentTenantContext $currentTenantContext,
        private readonly AuditLogService $audit,
        private readonly FundSourceActivityQueryService $activityQuery,
    )
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index(IndexFundSourceRequest $request)
    {
        // Ensure that no malicious URL query parameter gets picked up
        $parameters = $request->validated();
        $companyId = $this->currentTenantContext->companyId();

        /*
         * Return unpaginated data if is_paginated is set to false.
         * Because unpaginated fund source data is used for creating journal entries,
         * it should only return fund sources that have an 'active' status
         */
        if (isset($parameters['is_paginated']) && !$parameters['is_paginated']) {
            return IndexFundSourceResource::collection(
                FundSource::where('company_id', $companyId)
                    ->where('status', 'active')
                    ->withCount(['journalEntries' => fn ($q) => $q->where('company_id', $companyId)])
                    ->orderBy('name', 'asc')
                    ->get()
            );
        }

        // Returns paginated data that is filtered based on the received parameters
        $fundSources = FundSource::where('company_id', $companyId)
            ->withCount(['journalEntries' => fn ($q) => $q->where('company_id', $companyId)])
            ->when(filled($parameters['search'] ?? null), function ($query) use ($parameters) {
                $query->whereLike('name', '%'.$parameters['search'].'%');
            })
            ->when($parameters['status'] ?? null, function ($query, $status) {
                $query->where('status', $status);
            })
            ->orderBy($parameters['sort'] ?? 'name', $parameters['order'] ?? 'asc')
            ->orderBy('id')
            ->paginate($parameters['per_page'] ?? 10);

        return IndexFundSourceResource::collection($fundSources);
    }

    /**
     * Read-only posted activity for one fund source.
     */
    public function activity(FundSourceActivityRequest $request, FundSource $fundSource)
    {
        $fund = $this->readFund($fundSource);
        $filters = $request->validated();
        $data = $this->activityQuery->forFund($fund, $filters);

        return ReportSnapshot::response(FundActivityCsv::class, $this->exportFilters($fund, $filters), $data, $data['accounts']);
    }

    public function activityCsv(FundActivityCsvRequest $request, FundSource $fundSource, FundActivityCsv $csv)
    {
        $fund = $this->readFund($fundSource);
        $filters = $this->exportFilters($fund, $request->validated());
        $accounts = $this->activityQuery->byAccount($fund, $filters);
        $snapshot = ReportSnapshot::verify(FundActivityCsv::class, $filters, $accounts);

        return ReportSnapshot::download($csv->download($fund->name, $filters, $accounts, $snapshot->currencyReview));
    }

    private function readFund(FundSource $bound): FundSource
    {
        // The route model may have been bound before the read-only snapshot.
        return FundSource::withTrashed()->where('company_id', $this->currentTenantContext->companyId())
            ->findOrFail($bound->getKey());
    }

    private function exportFilters(FundSource $fund, array $filters): array
    {
        return [
            'fundSourceId' => $fund->getKey(),
            'fundName' => $fund->name,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
        ];
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreFundSourceRequest $request)
    {
        // Ensure that the payload meets all validation rules
        $newFundSource = $request->validated();
        $companyId = $this->currentTenantContext->companyId();

        return DB::transaction(function () use ($newFundSource, $companyId)
        {
            $createdFundSource = FundSource::create([
                'company_id' => $companyId,
                'name' => $newFundSource['name'],
                'status' => $newFundSource['status'],
            ]);

            $this->audit->recordCompanyScoped(
                'fund_source.created',
                $createdFundSource,
                null,
                $createdFundSource->only(['name', 'status']),
                ['company_id' => $companyId]
            );

            return (new StoreFundSourceResource($createdFundSource))
                ->response()
                ->setStatusCode(201);
        });
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateFundSourceRequest $request, FundSource $fundSource)
    {
        // Ensure that no malicious payload is accepted
        $updatedValues = $request->validated();
        $companyId = $this->currentTenantContext->companyId();

        /*
         * Rename in place. Journal entries reference the fund source by ID, so
         * editing keeps every historical entry linked to the same record while
         * the audit log preserves the previous name.
         */
        return DB::transaction(function () use ($fundSource, $updatedValues, $companyId) {
            $fundSource = FundSource::where('company_id', $companyId)->lockForUpdate()->findOrFail($fundSource->id);
            $before = $fundSource->only(['name', 'status']);

            $fundSource->update([
                'name' => $updatedValues['name'],
                'status' => $updatedValues['status'],
            ]);

            $this->audit->recordCompanyScoped(
                'fund_source.updated',
                $fundSource,
                $before,
                $fundSource->only(['name', 'status']),
                ['company_id' => $companyId]
            );

            return (new UpdateFundSourceResource($fundSource))
                ->response()
                ->setStatusCode(200);
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(FundSource $fundSource)
    {
        // Verify if the fund source's company ID is the same with the user's company ID
        $companyId = $this->currentTenantContext->companyId();
        if ($fundSource->company_id !== $companyId)
            abort(403, 'Unauthorized');

        /*
         * A fund source referenced by journal entries is part of the audit
         * trail and must not be deleted. Deactivating it removes it from the
         * pickers while keeping history intact.
         */
        return DB::transaction(function () use ($fundSource, $companyId) {
            $fundSource = FundSource::where('company_id', $companyId)->lockForUpdate()->findOrFail($fundSource->id);
            $usageCount = $fundSource->journalEntries()->where('company_id', $companyId)->count();

            if ($usageCount > 0) {
                throw ValidationException::withMessages([
                    'fund_source' => "This fund source is used in {$usageCount} journal entries. Set it to inactive instead of deleting it.",
                ]);
            }

            if ($fundSource->journalEntries()->exists()) {
                throw ValidationException::withMessages(['fund_source' => 'This fund has a historical link that requires review.']);
            }

            $before = $fundSource->only(['name', 'status']);

            $fundSource->forceDelete();

            $this->audit->recordCompanyScoped(
                'fund_source.deleted',
                $fundSource,
                $before,
                null,
                ['company_id' => $companyId]
            );

            return response()
                ->json([
                    'message' => 'Fund source deleted successfully'
                ])
                ->setStatusCode(200);
        });
    }
}
