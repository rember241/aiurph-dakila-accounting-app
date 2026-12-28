<?php

namespace Modules\Accounting\Repositories\PeriodManagement;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\PeriodManagement\FiscalYearStatus;
use Modules\Accounting\Enums\PeriodManagement\PeriodStatus;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\PeriodManagement\CalendarBounds;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reconciliation\JournalAmount;
use Modules\Accounting\Services\Reports\PostedReportLines;
use Modules\Users\Models\Company;

final class FiscalYearRepository
{
    public function __construct(
        private readonly CurrentTenantContext $currentTenantContext
    ) {}

    /** Serialize calendar changes, including the first year when there is no row to lock. */
    public function lockCalendar(): void
    {
        Company::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)
            ->findOrFail($this->currentTenantContext->companyId());
    }

    public function assertCanOpen(FiscalYear $year, string $field): void
    {
        $company = $this->currentTenantContext->companyId();
        $periods = $year->periods()->forCompany($company)->reorder('id')->lockForUpdate()->get(['id', 'status']);
        if (! $periods->contains(fn ($period) => $period->status !== PeriodStatus::CLOSED)) {
            throw ValidationException::withMessages([
                $field => 'This year has no periods available for posting. Final period closures cannot be undone.',
            ]);
        }

        CalendarBounds::assertYears($company, [$year->id], $field);
    }

    /** Call under calendar and posting locks before taking away the last posting period. */
    public function assertEarningsClosed(FiscalYear $year, string $field): void
    {
        $company = $this->currentTenantContext->companyId();
        $posted = DB::table('journal_entries')->where('journal_entries.company_id', $company)
            ->where('journal_entries.status', 'posted');
        if ((clone $posted)->where(AccountingDay::invalid('entry_date'))->exists()) {
            throw ValidationException::withMessages([$field => 'Review invalid posted journal dates before final closure.']);
        }
        $posted->whereBetween(AccountingDay::column('journal_entries.entry_date'), [
            $year->start_date->toDateString(), $year->end_date->toDateString(),
        ]);
        if ((clone $posted)->where(JournalAmount::invalid())->exists()) {
            throw ValidationException::withMessages([$field => 'Review invalid posted journal amounts before final closure.']);
        }

        // Opposite amounts in separate funds must not cancel each other.
        // Only the operator can decide how to distribute outstanding earnings.
        $outstanding = $posted->join('journal_items', 'journal_items.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'accounts.id', '=', 'journal_items.account_id')
            ->where('accounts.company_id', $company)->whereIn('accounts.type', ['revenue', 'expense'])
            ->select('journal_entries.fund_source_id')->groupBy('journal_entries.fund_source_id')
            ->havingRaw('SUM('.PostedReportLines::NET_DEBIT_CENTS.') <> 0')->exists();
        if ($outstanding) {
            throw ValidationException::withMessages([
                $field => "Review and close outstanding earnings for each fund in {$year->code} before final closure.",
            ]);
        }
    }

    public function closeActiveYears(?string $exceptFiscalYearId = null): array
    {
        $tenantId = $this->currentTenantContext->id();

        $query = FiscalYear::query()
            ->forTenant($tenantId)
            // Non-current years are prepared with a closed year and twelve
            // open periods. Closing those periods here would be irreversible.
            ->where(function ($query) {
                $query->where('is_current', true)->orWhere('status', FiscalYearStatus::OPEN->value);
            })
            ->when(
                $exceptFiscalYearId !== null,
                fn ($query) => $query->where('id', '!=', $exceptFiscalYearId)
            );

        $fiscalYearIds = (clone $query)->pluck('id');
        if ($fiscalYearIds->isEmpty()) {
            return [];
        }

        $periods = AccountingPeriod::query()->forCompany($tenantId)->whereIn('fiscal_year_id', $fiscalYearIds);
        // Lock in the same order as individual transitions and posting commands.
        $lockedPeriods = (clone $periods)->orderBy('id')->lockForUpdate()
            ->get(['id', 'fiscal_year_id', 'start_date', 'end_date', 'status']);
        $years = (clone $query)->orderBy('id')->lockForUpdate()->get(['id', 'code', 'start_date', 'end_date', 'status', 'is_current']);
        CalendarBounds::assertYears($tenantId, $fiscalYearIds->all(), 'fiscal_year_id');
        foreach ($years as $year) {
            $this->assertEarningsClosed($year, 'fiscal_year_id');
        }
        $now = now();
        $periods->where('status', '!=', PeriodStatus::CLOSED->value)->update([
            'status' => PeriodStatus::CLOSED->value,
            'lock_ap' => true,
            'lock_ar' => true,
            'lock_inventory' => true,
            'closed_at' => $now,
        ]);
        $query->update([
            'is_current' => false,
            'status' => FiscalYearStatus::CLOSED->value,
            'closed_at' => $now,
        ]);

        return [
            'years_closed' => $years->toArray(),
            'periods_closed' => $lockedPeriods->reject(fn ($period) => $period->status === PeriodStatus::CLOSED)->values()->toArray(),
        ];
    }

    public function findOrFail(string $id): FiscalYear
    {
        return FiscalYear::query()
            ->forTenant($this->currentTenantContext->id())
            ->findOrFail($id);
    }

    public function create(array $payload): FiscalYear
    {
        $companyId = $this->currentTenantContext->companyId();

        return FiscalYear::query()->create([
            ...$payload,
            'company_id' => $companyId,
            'tenant_id' => $companyId,
        ]);
    }

    public function markAsCurrentAndOpen(FiscalYear $year): FiscalYear
    {
        $year->update([
            'is_current' => true,
            'status' => FiscalYearStatus::OPEN->value,
            'closed_at' => null,
        ]);

        return $year;
    }
}
