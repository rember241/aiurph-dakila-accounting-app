<?php

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Users\Models\Tenant;

trait CreatesAccountingPeriods
{
    private function openPeriod(Tenant $company, string $date): void
    {
        $day = Carbon::parse($date);
        $year = FiscalYear::create([
            'company_id' => $company->id,
            'tenant_id' => $company->id,
            'code' => 'FY'.$day->year,
            'name' => 'Fiscal year '.$day->year,
            'start_date' => $day->copy()->startOfYear()->toDateString(),
            'end_date' => $day->copy()->endOfYear()->toDateString(),
            'status' => 'open',
            'is_current' => true,
        ]);
        AccountingPeriod::create([
            'company_id' => $company->id,
            'tenant_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'period_number' => $day->month,
            'name' => $day->format('F'),
            'start_date' => $day->copy()->startOfMonth()->toDateString(),
            'end_date' => $day->copy()->endOfMonth()->toDateString(),
            'status' => 'open',
        ]);
    }
}
