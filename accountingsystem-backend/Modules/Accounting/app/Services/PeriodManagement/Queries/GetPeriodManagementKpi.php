<?php

namespace Modules\Accounting\Services\PeriodManagement\Queries;

use Carbon\Carbon;
use Modules\Accounting\Enums\PeriodManagement\PeriodStatus;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\PeriodManagement\CalendarBounds;

final class GetPeriodManagementKpi
{
    public function __construct(
        private readonly CurrentTenantContext $currentTenantContext
    )
    {
    }

    public function run(): array
    {
        $tenantId = $this->currentTenantContext->id();

        $currentFiscalYear = FiscalYear::query()
            ->forTenant($tenantId)
            ->where('is_current', true)
            ->first();

        if ($currentFiscalYear === null) {
            return [
                'current_fiscal_year' => null,
                'days_left_in_current_year' => 0,
                'closing_progress' => [
                    'closed_periods' => 0,
                    'soft_closed_periods' => 0,
                    'total_periods' => 0,
                    'percentage' => 0.0,
                ],
            ];
        }

        CalendarBounds::assertReadable($currentFiscalYear);
        $daysLeft = max(
            0,
            Carbon::today()->diffInDays($currentFiscalYear->end_date, false)
        );

        $counts = AccountingPeriod::query()
            ->forTenant($tenantId)
            ->where('fiscal_year_id', $currentFiscalYear->id)
            ->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->pluck('total', 'status');

        $totalPeriods = $counts->sum();
        $closedPeriods = (int) $counts->get(PeriodStatus::CLOSED->value, 0);

        $percentage = $totalPeriods > 0
            ? round(($closedPeriods / $totalPeriods) * 100, 2)
            : 0.0;

        return [
            'current_fiscal_year' => $currentFiscalYear,
            'days_left_in_current_year' => (int)$daysLeft,
            'closing_progress' => [
                'closed_periods' => $closedPeriods,
                'soft_closed_periods' => (int) $counts->get(PeriodStatus::SOFT_CLOSED->value, 0),
                'total_periods' => $totalPeriods,
                'percentage' => $percentage,
            ],
        ];
    }
}
