<?php

namespace Modules\Accounting\Services\PeriodManagement\Commands;

use App\Services\Audit\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Repositories\PeriodManagement\FiscalYearRepository;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\PeriodManagement\CalendarBounds;
use Modules\Accounting\Services\Reconciliation\AccountingDay;

/**
 * Handles fiscal-year deletion with shared-db audit logging.
 */
final class DeleteFiscalYearHandler
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly FiscalYearRepository $fiscalYears,
        private readonly CurrentTenantContext $currentTenantContext
    ) {}

    public function handle(string $fiscalYearId): void
    {
        DB::transaction(function () use ($fiscalYearId): void {
            $this->fiscalYears->lockCalendar();
            $companyId = $this->currentTenantContext->companyId();
            $periodIds = AccountingPeriod::query()->forCompany($companyId)
                ->where('fiscal_year_id', $fiscalYearId)->orderBy('id')->lockForUpdate()->pluck('id');
            $fiscalYear = FiscalYear::query()
                ->forCompany($companyId)
                ->lockForUpdate()
                ->findOrFail($fiscalYearId);
            $fiscalYear->setAttribute('periods_count', $periodIds->count());
            CalendarBounds::assertYears($companyId, [$fiscalYear->id], 'fiscal_year_id');

            if ($this->hasActivity($fiscalYear)) {
                throw ValidationException::withMessages([
                    'fiscal_year_id' => 'This fiscal year has accounting activity. Keep the year and its periods for reporting.',
                ]);
            }
            $before = $this->snapshotFiscalYear($fiscalYear);

            $this->auditLogService->recordTenantScoped(
                'fiscal_year.deleted',
                $fiscalYear,
                $before,
                [],
                [
                    'request_id' => request()->header('X-Request-ID'),
                ]
            );

            $fiscalYear->delete();
        });
    }

    private function hasActivity(FiscalYear $year): bool
    {
        $start = $year->start_date->toDateString();
        $end = $year->end_date->toDateString();
        // An undatable source cannot establish that this year is empty.
        $day = AccountingDay::sql('entry_date');
        if (DB::table('journal_entries')->where('company_id', $year->company_id)
            ->whereRaw("($day between ? and ?) is not false", [$start, $end])->exists()) {
            return true;
        }
        // Also preserve historical documents that may have lost their journal link.
        foreach ([
            'cheque_disbursements' => 'cheque_date',
            'sales_invoices' => 'invoice_date',
            'sales_invoice_payments' => 'payment_date',
            'expenses' => 'date',
            'expense_settlements' => 'date',
            'purchase_receipts' => 'date',
            'inventory_movements' => 'movement_date',
        ] as $table => $date) {
            $columns = Schema::getColumnListing($table);
            if (! in_array('company_id', $columns, true)) {
                continue;
            }
            $query = DB::table($table)->where('company_id', $year->company_id);
            if (in_array($date, $columns, true)) {
                $day = AccountingDay::sql($date);
                $query->whereRaw("($day between ? and ?) is not false", [$start, $end]);
            }
            if ($query->exists()) {
                return true;
            }
        }

        return false;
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
            'start_date' => $fiscalYear->start_date?->toDateString(),
            'end_date' => $fiscalYear->end_date?->toDateString(),
            'status' => $fiscalYear->status->value,
            'is_current' => (bool) $fiscalYear->is_current,
            'closed_at' => $fiscalYear->closed_at?->toISOString(),
            'periods_count' => (int) $fiscalYear->periods_count,
        ];
    }
}
