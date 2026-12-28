<?php

namespace Modules\Accounting\Services\PeriodManagement\Commands;

use App\Services\Audit\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\DTO\PeriodManagement\TransitionPeriodStatusData;
use Modules\Accounting\Enums\PeriodManagement\FiscalYearStatus;
use Modules\Accounting\Enums\PeriodManagement\PeriodStatus;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Repositories\PeriodManagement\FiscalYearRepository;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\PeriodManagement\CalendarBounds;

final class TransitionPeriodStatusHandler
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly FiscalYearRepository $years,
        private readonly CurrentTenantContext $currentTenantContext
    ) {}

    public function handle(TransitionPeriodStatusData $data): AccountingPeriod
    {
        return DB::transaction(function () use ($data) {
            // Use the same company, period, year lock order as other calendar writers.
            $this->years->lockCalendar();
            $tenantId = $this->currentTenantContext->id();

            $period = AccountingPeriod::query()
                ->forTenant($tenantId)
                ->lockForUpdate()
                ->findOrFail($data->periodId);
            // Serialize transitions within a year before counting open periods.
            // Otherwise two simultaneous final closes can each miss the other.
            $year = FiscalYear::query()->forCompany($tenantId)->lockForUpdate()->find($period->fiscal_year_id);
            CalendarBounds::assertPeriod($tenantId, $period->id, 'status');
            $period->setRelation('fiscalYear', $year);
            $before = $this->snapshotPeriod($period);

            $current = $period->status;
            $target = $data->targetStatus;

            if ($target !== PeriodStatus::CLOSED) {
                if ($year->status !== FiscalYearStatus::OPEN || ! $year->is_current) {
                    throw ValidationException::withMessages([
                        'status' => 'Only the current open fiscal year allows reopening or soft-closing periods.',
                    ]);
                }
            }

            if (! $current->canTransitionTo($target)) {
                throw ValidationException::withMessages([
                    'status' => "Cannot transition from {$current->value} to {$target->value}.",
                ]);
            }

            $period->status = $target->value;

            match ($target) {
                PeriodStatus::OPEN => $this->applyOpen($period),
                PeriodStatus::SOFT_CLOSED => $this->applySoftClose($period),
                PeriodStatus::CLOSED => $this->applyClose($period),
            };

            $period->save();

            if ($target === PeriodStatus::CLOSED) {
                $this->autoCloseFiscalYearWhenAllPeriodsClosed($period, $data->reason);
            }

            $fresh = $period->refresh()->load('fiscalYear');

            $this->auditLogService->recordTenantScoped(
                'accounting_period.status_transitioned',
                $fresh,
                $before,
                $this->snapshotPeriod($fresh),
                [
                    'request_id' => request()->header('X-Request-ID'),
                    'target_status' => $target->value,
                    'reason' => $data->reason,
                ]
            );

            return $fresh;
        });
    }

    private function applyOpen(AccountingPeriod $period): void
    {
        $period->lock_ap = false;
        $period->lock_ar = false;
        $period->lock_inventory = false;
        $period->closed_at = null;
    }

    private function applySoftClose(AccountingPeriod $period): void
    {
        $period->lock_ap = true;
        $period->lock_ar = true;
        $period->lock_inventory = true;
        $period->closed_at = null;
    }

    private function applyClose(AccountingPeriod $period): void
    {
        $period->lock_ap = true;
        $period->lock_ar = true;
        $period->lock_inventory = true;
        $period->closed_at = now();
    }

    private function autoCloseFiscalYearWhenAllPeriodsClosed(AccountingPeriod $period, ?string $reason): void
    {
        $hasNonClosedPeriods = AccountingPeriod::query()
            ->forTenant($this->currentTenantContext->id())
            ->where('fiscal_year_id', $period->fiscal_year_id)
            ->where('status', '!=', PeriodStatus::CLOSED->value)
            ->exists();

        if ($hasNonClosedPeriods) {
            return;
        }

        $fiscalYear = $period->fiscalYear;
        $this->years->assertEarningsClosed($fiscalYear, 'status');
        if ($fiscalYear->status === FiscalYearStatus::CLOSED) {
            return;
        }

        $before = $this->snapshotFiscalYear($fiscalYear);
        $fiscalYear->status = FiscalYearStatus::CLOSED->value;
        $fiscalYear->is_current = false;
        $fiscalYear->closed_at = now();
        $fiscalYear->save();

        $this->auditLogService->recordTenantScoped(
            'fiscal_year.auto_closed',
            $fiscalYear,
            $before,
            $this->snapshotFiscalYear($fiscalYear),
            [
                'request_id' => request()->header('X-Request-ID'),
                'trigger_period_id' => (string) $period->getKey(),
                'reason' => $reason,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotPeriod(AccountingPeriod $period): array
    {
        return [
            'id' => (string) $period->getKey(),
            'tenant_id' => (string) $period->tenant_id,
            'fiscal_year_id' => (string) $period->fiscal_year_id,
            'start_date' => $period->start_date->toDateString(),
            'end_date' => $period->end_date->toDateString(),
            'period_number' => (int) $period->period_number,
            'name' => (string) $period->name,
            'status' => $period->status->value,
            'lock_ap' => (bool) $period->lock_ap,
            'lock_ar' => (bool) $period->lock_ar,
            'lock_inventory' => (bool) $period->lock_inventory,
            'closed_at' => $period->closed_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotFiscalYear(FiscalYear $fiscalYear): array
    {
        return [
            'id' => (string) $fiscalYear->getKey(),
            'tenant_id' => (string) $fiscalYear->tenant_id,
            'code' => (string) $fiscalYear->code,
            'name' => (string) $fiscalYear->name,
            'start_date' => $fiscalYear->start_date->toDateString(),
            'end_date' => $fiscalYear->end_date->toDateString(),
            'status' => $fiscalYear->status->value,
            'is_current' => (bool) $fiscalYear->is_current,
            'closed_at' => $fiscalYear->closed_at?->toISOString(),
        ];
    }
}
