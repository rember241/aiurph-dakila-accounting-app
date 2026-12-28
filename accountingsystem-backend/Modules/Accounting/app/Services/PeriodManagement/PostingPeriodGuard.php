<?php

namespace Modules\Accounting\Services\PeriodManagement;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Accounting\Enums\PeriodManagement\FiscalYearStatus;
use Modules\Accounting\Models\PeriodManagement\AccountingPeriod;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Users\Models\Company;

final class PostingPeriodGuard
{
    /**
     * Hold both rows until the document commits. Period transitions use the
     * same period-first order, with exclusive locks. Other postings can share.
     */
    public function lock(string $companyId, string $date): AccountingPeriod
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Posting period checks require a transaction.');
        }

        $date = AccountingDay::stored($date);
        if ($date === null) {
            throw ValidationException::withMessages(['date' => 'Use a valid posting date.']);
        }

        // Key share is compatible with the calendar writer's NO KEY UPDATE lock.
        // The period and year shared locks below serialize the actual changes.
        Company::query()->lock(DB::getDriverName() === 'pgsql' ? 'for key share' : false)->findOrFail($companyId, ['id']);
        $matches = AccountingPeriod::query()->forCompany($companyId)
            ->where(AccountingDay::column('start_date'), '<=', $date)->where(AccountingDay::column('end_date'), '>=', $date)
            ->orderBy('id')->limit(2)->sharedLock()->get();
        if ($matches->count() !== 1) {
            throw ValidationException::withMessages(['date' => $matches->isEmpty()
                ? 'This date falls outside the configured accounting periods.'
                : 'This date belongs to overlapping accounting periods. Resolve the overlap before posting.']);
        }

        $period = $matches->first();
        $year = FiscalYear::query()->forCompany($companyId)->sharedLock()->find($period->fiscal_year_id);
        if (! $year || $year->status !== FiscalYearStatus::OPEN) {
            throw ValidationException::withMessages(['date' => 'The posting date must belong to an open fiscal year for this company.']);
        }

        CalendarBounds::assertPeriod($companyId, $period->id, 'date');
        $period->setRelation('fiscalYear', $year);
        if (! $period->canAcceptPosting('general')) {
            throw ValidationException::withMessages(['date' => 'Posting is not allowed in this accounting period.']);
        }

        return $period;
    }
}
