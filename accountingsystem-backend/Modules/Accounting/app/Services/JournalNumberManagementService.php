<?php

namespace Modules\Accounting\Services;

use App\Services\Audit\AuditLogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Enums\TransactionSeriesDocumentType;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalNumber;

final class JournalNumberManagementService
{
    private const AUDIT_FIELDS = ['id', 'name', 'prefix', 'reset_interval', 'status', 'starting_number', 'is_used'];

    public function __construct(private readonly CurrentTenantContext $context, private readonly AuditLogService $audit) {}

    private function series(): Builder
    {
        return JournalNumber::query()->where('company_id', $this->context->companyId())
            ->where('document_type', TransactionSeriesDocumentType::JOURNAL_ENTRY->value);
    }

    /** First use has no series row to lock. Serialize competing case variants too. */
    private function lockNamespace(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtext(?), hashtext(?))', [
                'accounting.journal-series', $this->context->companyId(),
            ]);
        }
    }

    public function listing(): Builder
    {
        // Journal entries store prefix snapshots, not a foreign key to the series.
        return $this->series()->select('journal_numbers.*')
            ->selectRaw('is_used OR starting_number <> 1 OR EXISTS (
                SELECT 1 FROM journal_entries
                WHERE journal_entries.company_id = journal_numbers.company_id
                AND UPPER(TRIM(journal_entries.prefix)) = UPPER(TRIM(journal_numbers.prefix))
            ) AS effective_usage');
    }

    public function save(array $payload, ?string $id = null): JournalNumber
    {
        try {
            return DB::transaction(function () use ($payload, $id) {
                $company = $this->context->companyId();
                $this->lockNamespace();
                $series = $id === null ? new JournalNumber : $this->locked($id);
                $before = $series->exists ? $series->only(self::AUDIT_FIELDS) : null;
                if ($series->exists && $this->used($series)) {
                    if ($series->prefix !== $payload['prefix']) {
                        throw ValidationException::withMessages(['prefix' => 'A used prefix cannot change. Deactivate this series and create another.']);
                    }
                    $series->is_used = true;
                }
                if ($series->prefix !== $payload['prefix']) {
                    if ($this->series()->withTrashed()->when($id, fn ($query) => $query->whereKeyNot($id))
                        ->whereRaw('UPPER(TRIM(prefix)) = UPPER(?)', [trim($payload['prefix'])])->exists()
                        || $this->hasHistory($payload['prefix'])) {
                        throw $this->unavailable();
                    }
                }

                $series->forceFill([
                    'company_id' => $company,
                    'document_type' => TransactionSeriesDocumentType::JOURNAL_ENTRY->value,
                    'name' => $payload['name'],
                    'prefix' => $payload['prefix'],
                    'reset_interval' => $payload['resetInterval'],
                    'status' => $payload['status'],
                ])->save();
                $this->audit->recordCompanyScoped(
                    $before === null ? 'journal_number.created' : 'journal_number.updated',
                    $series, $before, $series->refresh()->only(self::AUDIT_FIELDS)
                );

                return $series;
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->unavailable();
        }
    }

    public function delete(string $id): void
    {
        DB::transaction(function () use ($id) {
            $series = $this->locked($id);
            if ($this->used($series)) {
                throw ValidationException::withMessages(['journalNumber' => 'Used series cannot be deleted. Set the status to inactive instead.']);
            }
            $this->audit->recordCompanyScoped('journal_number.deleted', $series, $series->only(self::AUDIT_FIELDS));
            $series->forceDelete();
        });
    }

    private function locked(string $id): JournalNumber
    {
        abort_unless(Str::isUuid($id), 404);

        return $this->series()->lockForUpdate()->findOrFail($id);
    }

    private function used(JournalNumber $series): bool
    {
        return $series->is_used || (int) $series->starting_number !== 1 || $this->hasHistory($series->prefix);
    }

    private function hasHistory(string $prefix): bool
    {
        return JournalEntry::query()->forCompany($this->context->companyId())
            ->whereRaw('UPPER(TRIM(prefix)) = UPPER(?)', [trim($prefix)])->exists();
    }

    private function unavailable(): ValidationException
    {
        return ValidationException::withMessages(['prefix' => 'This prefix is already reserved by a series or historical journal.']);
    }
}
