<?php

namespace Modules\Accounting\Http\Controllers\Api\Taxes;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Http\Requests\Taxes\DestroyTaxRequest;
use Modules\Accounting\Http\Requests\Taxes\IndexTaxRequest;
use Modules\Accounting\Http\Requests\Taxes\StoreTaxRequest;
use Modules\Accounting\Http\Requests\Taxes\UpdateTaxRequest;
use Modules\Accounting\Http\Resources\Taxes\IndexTaxResource;
use Modules\Accounting\Http\Resources\Taxes\StoreTaxResource;
use Modules\Accounting\Http\Resources\Taxes\UpdateTaxResource;
use Modules\Accounting\Models\Taxes\Tax;
use Modules\Accounting\Services\CurrentTenantContext;

class TaxController extends Controller
{
    private const AUDIT_FIELDS = ['id', 'name', 'rate', 'status', 'journal_input_vat'];

    public function __construct(private readonly CurrentTenantContext $context, private readonly AuditLogService $audit) {}

    /**
     * Display a listing of the resource.
     */
    public function index(IndexTaxRequest $request)
    {
        // Ensure that the URL query parameters are valid
        $parameters = $request->validated();
        $companyId = $this->context->companyId();

        /*
         * Return unpaginated data if is_paginated is set to false.
         * Because unpaginated tax data is used for creating journal entries,
         * it should only return taxes that have an 'active' status
         */
        if (isset($parameters['is_paginated']) && ! $parameters['is_paginated']) {
            return IndexTaxResource::collection(
                Tax::where('company_id', $companyId)
                    ->where('status', 'active')
                    ->orderBy('name', 'asc')
                    ->orderBy('id')
                    ->get()
            );
        }

        // Returns paginated data that is filtered based on the received parameters
        $taxes = Tax::query()
            ->where('company_id', $companyId)
            ->when($parameters['search'] ?? null, function ($query, $search) {
                $query->whereLike('name', "%$search%");
            })
            ->when($parameters['status'] ?? null, function ($query, $status) {
                $query->where('status', $status);
            })
            ->orderBy($parameters['sort'] ?? 'name', $parameters['order'] ?? 'asc')
            ->orderBy('id')
            ->paginate($parameters['per_page'] ?? 10);

        return IndexTaxResource::collection($taxes);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreTaxRequest $request)
    {
        // Ensure that the payload meets set validation rules
        $newTaxRate = $request->taxValues();
        $companyId = $this->context->companyId();

        return DB::transaction(function () use ($newTaxRate, $companyId) {
            $createdTaxRate = Tax::create(['company_id' => $companyId] + $newTaxRate);
            $this->audit->recordCompanyScoped('tax.created', $createdTaxRate, null, $createdTaxRate->only(self::AUDIT_FIELDS));

            return (new StoreTaxResource($createdTaxRate))
                ->response()
                ->setStatusCode(201);
        });
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateTaxRequest $request, Tax $tax)
    {
        $updatedValues = $request->taxValues();
        $companyId = $this->context->companyId();

        return DB::transaction(function () use ($tax, $updatedValues, $companyId, $request) {
            $tax = $this->lockTax($companyId, $tax);
            if ($tax->journal_input_vat && ! $request->has('journalInputVat')) {
                throw ValidationException::withMessages(['journalInputVat' => 'Confirm the input VAT designation before updating this rate.']);
            }
            $before = $tax->only(self::AUDIT_FIELDS);
            if ($tax->hasUsage()) {
                // Preserve the original rate and ID on historical lines.
                $tax->delete();
                $createdTax = Tax::create(['company_id' => $companyId] + $updatedValues);
                $this->audit->recordCompanyScoped('tax.versioned', $createdTax, $before, $createdTax->only(self::AUDIT_FIELDS));

                return (new StoreTaxResource($createdTax))
                    ->response()
                    ->setStatusCode(201);
            }

            $tax->update($updatedValues);
            $this->audit->recordCompanyScoped('tax.updated', $tax, $before, $tax->only(self::AUDIT_FIELDS));

            return (new UpdateTaxResource($tax))
                ->response()
                ->setStatusCode(200);
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(DestroyTaxRequest $request, Tax $tax)
    {
        $companyId = $this->context->companyId();

        return DB::transaction(function () use ($tax, $companyId) {
            $tax = $this->lockTax($companyId, $tax);
            $before = $tax->only(self::AUDIT_FIELDS);
            $tax->hasUsage()
                ? $tax->delete()
                : $tax->forceDelete();
            $this->audit->recordCompanyScoped('tax.deleted', $tax, $before);

            return response()
                ->json([
                    'message' => 'Tax deleted successfully',
                ])
                ->setStatusCode(200);
        });
    }

    private function lockTax(string $companyId, Tax $tax): Tax
    {
        // Route binding predates the transaction. Serialize with posting and
        // new FK references before checking usage in a fresh statement.
        return Tax::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($tax->getKey());
    }
}
