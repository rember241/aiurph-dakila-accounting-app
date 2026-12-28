<?php

namespace Modules\Accounting\Http\Requests\Reports;

use Illuminate\Validation\Validator;
use Modules\Accounting\Models\ChartOfAccounts\Account;

trait ValidatesReportAccounts
{
    /** Validate only well-formed UUIDs, in one company-scoped query rather than one exists per ID. */
    protected function validateReportAccounts(Validator $validator, array $allowedTypes = [], ?string $missingTypeMessage = null): void
    {
        $validator->after(function (Validator $validator) use ($allowedTypes, $missingTypeMessage) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $ids = $this->input('accountIds');
            $companyId = $this->attributes->get('company_id') ?? $this->attributes->get('tenant_id');
            $accounts = Account::query()->forCompany($companyId)
                ->where('is_posting', true)->whereIn('id', $ids)
                ->when($allowedTypes, fn ($query) => $query->whereIn('type', $allowedTypes))
                ->pluck('type', 'id');
            foreach ($ids as $index => $id) {
                if (! $accounts->has(strtolower($id))) {
                    $validator->errors()->add("accountIds.$index", 'The selected account is invalid.');
                }
            }
            if ($missingTypeMessage !== null && array_diff($allowedTypes, $accounts->all())) {
                $validator->errors()->add('accountIds', $missingTypeMessage);
            }
        });
    }
}
