<?php

namespace Modules\Users\Services\Settings;

use App\Models\User;
use Modules\Users\Models\Company;
use Modules\Users\Services\Companies\CompanyContextService;

/**
 * Resolves current-company settings reads.
 */
final class CompanySettingsQueryService
{
    public function __construct(
        private readonly CompanyContextService $companyContextService
    ) {
    }

    public function current(User $user): ?Company
    {
        $company = $this->companyContextService->resolveCurrentCompany($user);
        if (!$company instanceof Company) {
            return null;
        }

        $account = static fn ($query) => $query->where('company_id', $company->getKey())
            ->select(['id', 'company_id', 'code', 'name', 'type', 'status', 'is_posting']);

        return Company::query()
            ->with([
                'owner:id,name,email',
                'defaultAccountsReceivableAccount' => $account,
                'defaultSalesIncomeAccount' => $account,
                'defaultInventoryAssetAccount' => $account,
                'defaultCogsAccount' => $account,
                'defaultSalesTaxPayableAccount' => $account,
                'defaultCheckReceiptAccount' => $account,
                'defaultBankReceiptAccount' => $account,
                'defaultOnlineReceiptAccount' => $account,
            ])
            ->find($company->getKey());
    }
}
