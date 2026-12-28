<?php

namespace Modules\Accounting\Http\Controllers\Api\Settings;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Http\Requests\Settings\UpdateAccountingDefaultsRequest;
use Modules\Accounting\Http\Resources\Settings\AccountingDefaultsResource;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Users\Models\Company;

class AccountingDefaultsController extends Controller
{
    public function __construct(private readonly CurrentTenantContext $context) {}

    public function index(): JsonResponse
    {
        $company = Company::query()->findOrFail($this->context->companyId());

        return response()->json(['data' => new AccountingDefaultsResource($company)]);
    }

    public function update(UpdateAccountingDefaultsRequest $request, AuditLogService $audit): JsonResponse
    {
        $companyId = $this->context->companyId();
        $values = $request->validated();

        return DB::transaction(function () use ($values, $companyId, $audit) {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $accounts = Account::query()->where('company_id', $companyId)
                ->where('status', 'active')->where('is_posting', true)
                ->whereIn('id', array_filter($values))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $changes = [];
            foreach ($values as $key => $id) {
                if ($id !== null && $accounts->get($id)?->type !== UpdateAccountingDefaultsRequest::TYPES[$key]) {
                    throw ValidationException::withMessages([$key => 'Select an active posting account of the correct type for this company.']);
                }
                $changes['default_'.$key] = $id;
            }
            $fields = array_keys($changes);
            $before = $company->only($fields);
            $company->fill($changes);
            if ($company->isDirty($fields)) {
                $company->save();
                $audit->recordCompanyScoped('accounting_defaults.updated', $company, $before, $company->only($fields), ['company_id' => $companyId]);
            }

            return response()->json([
                'data' => new AccountingDefaultsResource($company),
                'message' => 'Accounting defaults updated successfully.',
            ]);
        });
    }
}
