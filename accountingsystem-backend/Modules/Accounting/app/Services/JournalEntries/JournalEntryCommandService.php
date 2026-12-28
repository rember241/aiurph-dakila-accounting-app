<?php

namespace Modules\Accounting\Services\JournalEntries;

use App\Services\Audit\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\TransactionSeriesDocumentType;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalNumber;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\PeriodManagement\PostingPeriodGuard;
use Modules\Accounting\Services\TransactionSeriesAllocatorService;
use Modules\Users\Models\OrgUnit;

final class JournalEntryCommandService
{
    public function __construct(
        private readonly AuditLogService $audit,
        private readonly CurrentTenantContext $context,
        private readonly JournalDistribution $distribution,
        private readonly PostingPeriodGuard $periods,
        private readonly TransactionSeriesAllocatorService $numbers,
    ) {}

    public function create(array $payload): JournalEntry
    {
        return DB::transaction(function () use ($payload) {
            $company = $this->context->companyId();
            $this->periods->lock($company, $payload['date']);
            $number = $this->numbers->allocate($payload['journalNumberId']);
            $this->lockSetup($company, $payload['fundSourceId'], $payload['org_unit_id'] ?? null);
            $distribution = $this->distribution->prepare($company, $payload['journalItems'], $payload['type']);

            $entry = JournalEntry::query()->create([
                'company_id' => $company,
                'org_unit_id' => $payload['org_unit_id'] ?? null,
                'prefix' => $number['prefix'],
                'entry_number' => $number['sequence_number'],
            ] + $this->header($payload, $distribution['amount']));
            $entry->setRelation('journalItems', $entry->journalItems()->createMany($distribution['lines']));
            $this->record('created', $entry);

            return $entry->load(['journalItems.account', 'orgUnit']);
        });
    }

    public function update(array $payload, JournalEntry $journalEntry, ?string $version = null): JournalEntry
    {
        return DB::transaction(function () use ($payload, $journalEntry, $version) {
            $entry = $this->locked($journalEntry, $version);
            abort_unless($entry->status === 'draft', 409, 'Only draft entries can be edited.');
            $this->lockDraftSetup($entry, $payload['date'], $payload['fundSourceId']);
            $distribution = $this->distribution->prepare($entry->company_id, $payload['journalItems'], $payload['type']);
            $before = $this->snapshot($entry);
            $entry->update($this->header($payload, $distribution['amount']));
            $entry->journalItems()->delete();
            $entry->setRelation('journalItems', $entry->journalItems()->createMany($distribution['lines']));
            $this->record('updated', $entry, $before);

            return $entry->load(['journalItems.account', 'orgUnit']);
        });
    }

    public function post(JournalEntry $journalEntry, ?string $version = null): JournalEntry
    {
        return DB::transaction(function () use ($journalEntry, $version) {
            $entry = $this->locked($journalEntry, $version);
            if ($entry->status === 'posted') {
                return $entry;
            }
            abort_unless($entry->status === 'draft', 409, 'A void journal entry cannot be posted again.');
            $this->lockDraftSetup($entry, $entry->requirePostingDay(), $entry->fund_source_id);
            $this->distribution->verifyDraft($entry);
            $before = $this->snapshot($entry);
            $entry->update(['status' => 'posted']);
            $this->record('posted', $entry, $before);

            return $entry;
        });
    }

    public function void(JournalEntry $journalEntry, ?string $version = null): JournalEntry
    {
        return DB::transaction(function () use ($journalEntry, $version) {
            $entry = $this->locked($journalEntry, $version);
            if ($entry->status === 'void') {
                return $entry;
            }
            $this->periods->lock($entry->company_id, $entry->requirePostingDay());
            $before = $this->snapshot($entry);
            $entry->update(['status' => 'void']);
            $this->record('voided', $entry, $before);

            return $entry;
        });
    }

    private function locked(JournalEntry $entry, ?string $version): JournalEntry
    {
        $current = JournalEntry::query()->forCompany($this->context->companyId())->lockForUpdate()->findOrFail($entry->id);
        $lines = $current->journalItems()->lockForUpdate();
        JournalEntryQueryService::orderedLines($lines);
        $current->setRelation('journalItems', $lines->get());
        if ($version !== null) {
            abort_unless(hash_equals(JournalVersion::of($current), $version), 409,
                'This journal entry changed. Reload and review it before continuing.');
        }
        // The version header is optional for older clients. Ownership is mandatory.
        abort_if(JournalSourceLinks::linked($current->company_id, [$current->id]) !== [], 409,
            'This journal entry is linked to an archived transaction and cannot be changed.');
        $current->requirePostingDay();
        $current->requireValidAmounts();

        return $current;
    }

    private function lockDraftSetup(JournalEntry $entry, string $date, ?string $fundId): void
    {
        $this->periods->lock($entry->company_id, $date);
        $matches = JournalNumber::withTrashed()->where('company_id', $entry->company_id)
            ->where('document_type', TransactionSeriesDocumentType::JOURNAL_ENTRY->value)
            ->whereRaw('UPPER(TRIM(prefix)) = UPPER(?)', [trim($entry->prefix)])
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        $series = $matches->first();
        if ($matches->count() !== 1 || $series->trashed() || $series->status !== 'active' || $entry->entry_number < 1
            || JournalEntry::query()->forCompany($entry->company_id)->whereRaw('UPPER(TRIM(prefix)) = UPPER(?)', [trim($entry->prefix)])
                ->where('entry_number', $entry->entry_number)->whereKeyNot($entry->id)->exists()) {
            throw ValidationException::withMessages(['journalNumberId' => 'Check the draft number and activate its journal series before posting.']);
        }
        if (! $series->is_used) {
            $series->forceFill(['is_used' => true])->save();
        }
        $this->lockSetup($entry->company_id, $fundId, $entry->org_unit_id);
    }

    private function lockSetup(string $company, ?string $fundId, ?string $unitId): void
    {
        $fund = FundSource::query()->where('company_id', $company)->where('status', 'active')
            ->lockForUpdate()->find($fundId);
        if (! $fund) {
            throw ValidationException::withMessages(['fundSourceId' => 'Select an active fund source from this company.']);
        }
        if (! $fund->is_used) {
            $fund->forceFill(['is_used' => true])->save();
        }
        if ($unitId !== null && ! OrgUnit::query()->where('company_id', $company)->where('status', 'active')->sharedLock()->find($unitId)) {
            throw ValidationException::withMessages(['org_unit_id' => 'Select an active organizational unit from this company.']);
        }
    }

    private function header(array $payload, string $amount): array
    {
        return [
            'entry_date' => $payload['date'],
            'type' => $payload['type'],
            'fund_source_id' => $payload['fundSourceId'],
            'reference_number' => $payload['referenceNumber'] ?? null,
            'notes' => $payload['note'] ?? null,
            'amount' => $amount,
            'status' => $payload['status'],
        ];
    }

    private function snapshot(JournalEntry $entry): array
    {
        return $entry->except(['id', 'created_at', 'updated_at']) + [
            'journal_item_count' => $entry->journalItems->count(),
            'journal_item_account_ids' => $entry->journalItems->pluck('account_id')->all(),
        ];
    }

    private function record(string $action, JournalEntry $entry, ?array $before = null): void
    {
        $this->audit->recordCompanyScoped("journal_entry.$action", $entry, $before, $this->snapshot($entry), [
            'request_id' => request()->header('X-Request-ID'),
        ]);
    }
}
