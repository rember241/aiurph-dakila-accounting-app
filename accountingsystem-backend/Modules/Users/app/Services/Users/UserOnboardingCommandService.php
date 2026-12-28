<?php

namespace Modules\Users\Services\Users;

use App\Models\User;
use App\Services\Audit\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Accounting\DTO\PeriodManagement\CreateFiscalYearData;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\ChartOfAccounts\BootstrapStarterChartOfAccountsService;
use Modules\Accounting\Services\LedgerCurrency;
use Modules\Accounting\Services\PeriodManagement\Commands\CreateFiscalYearHandler;
use Modules\Users\DTO\Tenants\CreateTenantData;
use Modules\Users\Models\OrgUnit;
use Modules\Users\Models\Tenant;
use Modules\Users\Services\Tenants\TenantCommandService;
use RuntimeException;

final class UserOnboardingCommandService
{
    public function __construct(
        private readonly TenantCommandService $tenantCommandService,
        private readonly CreateFiscalYearHandler $createFiscalYearHandler,
        private readonly BootstrapStarterChartOfAccountsService $starterChart,
        private readonly LedgerCurrency $currency,
        private readonly AuditLogService $audit,
        private readonly Request $request,
    ) {}

    /** @return array{tenant: Tenant, organization: array{root_org_unit: ?OrgUnit}, fiscal_year: FiscalYear, accounts_setup: array} */
    public function completeCompanySetup(User $user, array $payload): array
    {
        return DB::transaction(function () use ($user, $payload) {
            $tenant = $this->tenantCommandService->create(
                CreateTenantData::fromArray($payload['company'], (int) $user->getKey())
            );
            $root = $this->createOwnerRoot($user, $tenant, $payload['organization'] ?? []);

            return $this->runInTenantContext($tenant, function () use ($tenant, $root, $payload, $user) {
                $year = $this->createInitialFiscalYearForTenant($tenant, $payload['fiscal_year']);
                $mode = $payload['accounts_setup']['mode'] ?? 'empty';
                $count = $mode === 'generated' ? $this->starterChart->createStarterAccounts() : 0;
                if (($payload['ledger_currency'] ?? null) === 'PHP') {
                    $this->currency->confirmForSetup($user, $tenant);
                }

                return [
                    'tenant' => $tenant,
                    'organization' => ['root_org_unit' => $root],
                    'fiscal_year' => $year,
                    'accounts_setup' => ['mode' => $mode, 'created_count' => $count],
                ];
            });
        });
    }

    /** The new company's optional head office is the only structure created by onboarding. */
    private function createOwnerRoot(User $owner, Tenant $tenant, array $options): ?OrgUnit
    {
        if (! ($options['create_root_org_unit'] ?? true)) {
            return null;
        }

        $name = $options['root_org_unit_name'] ?? 'Head Office';
        $code = Str::of($name)->upper()->replaceMatches('/[^A-Z0-9]+/', '-')->trim('-')->limit(24, '');
        $root = OrgUnit::create([
            'company_id' => $tenant->getKey(),
            'type' => 'head_office',
            'name' => $name,
            'code' => $code->isEmpty() ? 'ORG-UNIT' : $code->value(),
            'status' => 'active',
            'is_root' => true,
        ]);
        $owner->orgUnits()->attach($root->getKey(), ['company_id' => $tenant->getKey()]);
        $owner->primary_org_unit_id = $root->getKey();
        $owner->save();
        $this->audit->recordCompanyScoped('org_unit.created', $root, null,
            $root->only(['company_id', 'type', 'name', 'code', 'status', 'is_root']),
            ['company_id' => $tenant->getKey()]
        );

        return $root;
    }

    private function createInitialFiscalYearForTenant(Tenant $tenant, array $payload): FiscalYear
    {
        $year = $this->createFiscalYearHandler->handle(
            CreateFiscalYearData::fromArray([...$payload, 'is_current' => true])
        );

        $tenantId = (string) $tenant->getKey();
        if ((string) $year->tenant_id !== $tenantId || $year->periods->count() !== 12) {
            throw new RuntimeException('Expected an initial company fiscal year with twelve periods.');
        }

        $invalidPeriods = AccountingPeriod::query()
            ->where('fiscal_year_id', $year->getKey())
            ->where(fn ($query) => $query->where('tenant_id', '!=', $tenantId)->orWhereNull('tenant_id'))
            ->exists();
        if ($invalidPeriods) {
            throw new RuntimeException('Initial accounting periods were created with an invalid tenant scope.');
        }

        return $year;
    }

    private function runInTenantContext(Tenant $tenant, callable $callback): array
    {
        $attributes = $this->request->attributes;
        $previous = $attributes->all();
        $attributes->add([
            'company_id' => (string) $tenant->getKey(),
            'company' => $tenant,
            'tenant_id' => (string) $tenant->getKey(),
            'tenant' => $tenant,
        ]);

        try {
            return $callback();
        } finally {
            $attributes->replace($previous);
        }
    }
}
