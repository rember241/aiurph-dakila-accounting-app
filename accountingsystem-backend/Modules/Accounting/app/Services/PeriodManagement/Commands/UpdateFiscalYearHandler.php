<?php

namespace Modules\Accounting\Services\PeriodManagement\Commands;

use App\Services\Audit\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\DTO\PeriodManagement\UpdateFiscalYearData;
use Modules\Accounting\Enums\PeriodManagement\FiscalYearStatus;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Repositories\PeriodManagement\FiscalYearRepository;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\PeriodManagement\CalendarBounds;

final class UpdateFiscalYearHandler
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly FiscalYearRepository $years,
        private readonly CurrentTenantContext $currentTenantContext
    ) {}

    public function handle(UpdateFiscalYearData $data): FiscalYear
    {
        return DB::transaction(function () use ($data) {
            $this->years->lockCalendar();
            $tenantId = $this->currentTenantContext->id();

            $periods = AccountingPeriod::query()->forCompany($tenantId)->where('fiscal_year_id', $data->fiscalYearId)
                ->orderBy('id')->lockForUpdate()->get();
            $fiscalYear = FiscalYear::query()
                ->forTenant($tenantId)
                ->lockForUpdate()
                ->findOrFail($data->fiscalYearId);
            CalendarBounds::assertYears($tenantId, [$fiscalYear->id], 'status');
            $fiscalYear->setRelation('periods', $periods);
            $before = $this->snapshotFiscalYear($fiscalYear);

            $isStatusChanged = $fiscalYear->status !== $data->targetStatus;

            if ($isStatusChanged && $data->targetStatus === FiscalYearStatus::OPEN) {
                throw ValidationException::withMessages([
                    'status' => 'Use Set current fiscal year to open this year and review which periods will close.',
                ]);
            }

            if ($isStatusChanged && $data->targetStatus === FiscalYearStatus::CLOSED) {
                $hasOpenPeriods = $fiscalYear->periods
                    ->contains(fn ($period) => $period->status->value !== 'closed');

                if ($hasOpenPeriods) {
                    throw ValidationException::withMessages([
                        'status' => 'Fiscal year status can only be changed when all periods are closed.',
                    ]);
                }
                $this->years->assertEarningsClosed($fiscalYear, 'status');
            }

            $fiscalYear->code = $data->code;
            $fiscalYear->name = $data->name;

            if ($isStatusChanged && $data->targetStatus === FiscalYearStatus::CLOSED) {
                $fiscalYear->status = FiscalYearStatus::CLOSED->value;
                $fiscalYear->is_current = false;
                $fiscalYear->closed_at = now();
            }

            $fiscalYear->save();

            $fresh = $fiscalYear->fresh()->loadCount([
                'periods',
                'periods as closed_periods_count' => fn ($periodQuery) => $periodQuery->where('status', 'closed'),
            ]);

            $this->auditLogService->recordTenantScoped(
                'fiscal_year.updated',
                $fresh,
                $before,
                $this->snapshotFiscalYear($fresh),
                [
                    'request_id' => request()->header('X-Request-ID'),
                    'reason' => $data->reason,
                ]
            );

            return $fresh;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotFiscalYear(FiscalYear $fiscalYear): array
    {
        return [
            'id' => (string) $fiscalYear->getKey(),
            'company_id' => (string) ($fiscalYear->company_id ?? $fiscalYear->tenant_id),
            'tenant_id' => (string) $fiscalYear->tenant_id,
            'code' => (string) $fiscalYear->code,
            'name' => (string) $fiscalYear->name,
            'start_date' => $fiscalYear->start_date->toDateString(),
            'end_date' => $fiscalYear->end_date->toDateString(),
            'status' => $fiscalYear->status->value,
            'is_current' => (bool) $fiscalYear->is_current,
            'closed_at' => $fiscalYear->closed_at?->toISOString(),
            'periods_count' => (int) ($fiscalYear->periods_count ?? $fiscalYear->periods->count()),
            'closed_periods_count' => (int) ($fiscalYear->closed_periods_count
                ?? $fiscalYear->periods->filter(static fn ($period) => $period->status->value === 'closed')->count()),
        ];
    }
}
