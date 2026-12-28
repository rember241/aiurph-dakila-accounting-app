<?php

namespace Modules\Users\Services\Settings;

use App\Models\User;
use App\Services\Audit\AuditLogService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Users\Models\Company;
use Modules\Users\Services\Companies\CompanyContextService;

final class CompanySettingsCommandService
{
    public function __construct(
        private readonly CompanyContextService $context,
        private readonly AuditLogService $audit,
    ) {}

    /** @param array<string, string|null> $changes */
    public function update(User $actor, string $companyId, string $version, array $changes): Company
    {
        return DB::transaction(function () use ($actor, $companyId, $version, $changes) {
            $currentActor = User::query()->lockForUpdate()->findOrFail($actor->getKey());
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            abort_unless($this->context->userHasFullAccess($currentActor, $company), 403);
            abort_unless(hash_equals(CompanySettingsQueryService::version($company), $version), 409,
                'Company settings changed. Reload before saving.');

            $company->fill(Arr::only($changes, CompanySettingsQueryService::EDITABLE));
            $fields = array_keys($company->getDirty());
            if ($fields !== []) {
                $company->save();
                $this->audit->recordCompanyScoped('company_settings.updated', $company, meta: [
                    'company_id' => $companyId,
                    'changed_fields' => $fields,
                ]);
            }

            return $company->refresh();
        });
    }
}
