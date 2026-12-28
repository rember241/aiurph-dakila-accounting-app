<?php

namespace Modules\Accounting\Services\JournalEntries;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Services\CurrentTenantContext;
use Modules\Accounting\Services\Reconciliation\AccountingDay;
use Modules\Accounting\Services\Reconciliation\JournalAmount;

/**
 * Handles journal-entry read queries in the shared-db company model.
 */
final class JournalEntryQueryService
{
    public function __construct(
        private readonly CurrentTenantContext $currentTenantContext
    ) {}

    public function find(string $id): JournalEntry
    {
        $company = $this->currentTenantContext->companyId();

        $entry = JournalEntry::query()->forCompany($company)->with($this->relations($company))->findOrFail($id);
        $entry->source_linked = isset(JournalSourceLinks::linked($company, [$entry->id])[$entry->id]);

        return $entry;
    }

    public function forEdit(JournalEntry $entry): JournalEntry
    {
        // Route binding may predate the read snapshot. Load the header and lines together.
        $entry = $this->find($entry->id);
        $entry->requirePostingDay();
        $entry->requireValidAmounts();
        if (! $entry->fundSource || $entry->journalItems->contains(
            fn ($line) => ! $line->account || ($line->tax_id && ! $line->tax)
        )) {
            throw ValidationException::withMessages(['journalItems' => 'Resolve invalid company links before editing this journal.']);
        }

        return $entry;
    }

    private function relations(string $company): array
    {
        $scope = fn ($q) => $q->where('company_id', $company);

        return [
            'fundSource' => $scope,
            'journalItems' => self::orderedLines(...),
            'journalItems.account' => $scope,
            'journalItems.tax' => $scope,
        ];
    }

    public static function orderedLines($query): void
    {
        $query->orderBy('created_at')->orderBy('id');
    }

    public function paginate(array $filters): LengthAwarePaginator
    {
        $companyId = $this->currentTenantContext->companyId();

        $columns = match ($filters['sort'] ?? 'date') {
            'journalNumber' => ['prefix', 'entry_number'],
            'referenceNumber' => ['reference_number'],
            'amount' => ['amount'],
            'status' => ['status'],
            default => [AccountingDay::column('entry_date')],
        };
        $search = trim($filters['search'] ?? '');

        $entries = JournalEntry::query()
            ->where('company_id', $companyId)
            ->with($this->relations($companyId))
            ->when($filters['date_review'] ?? false, fn ($q) => $q->where(AccountingDay::invalid('entry_date')))
            ->when($filters['amount_review'] ?? false, fn ($q) => $q->where(JournalAmount::invalid()))
            ->when($search !== '', function ($query) use ($search) {
                $driver = $query->getConnection()->getDriverName();
                $normalized = str_replace('-', '', (string) $search);

                $query->where(function ($searchQuery) use ($driver, $search, $normalized) {
                    if ($driver === 'pgsql') {
                        $searchQuery->whereAny(['prefix', 'reference_number', 'notes'],
                            'ilike',
                            "%$search%")
                            ->orWhereRaw('CAST(entry_number AS TEXT) ILIKE ?', ["%{$search}%"])
                            // Parses prefix and entry_number columns into a string representation of a
                            // journal number with the format: prefix-entry_number (e.g., GE-0001)
                            ->orWhereRaw(
                                "CONCAT(prefix, '-', LPAD(entry_number::text, GREATEST(4, LENGTH(entry_number::text)), '0')) ILIKE ?",
                                ["%{$search}%"]
                            )
                            // Fallback if entered journal number does not contain hyphen
                            ->orWhereRaw(
                                "REPLACE(CONCAT(prefix, '-', LPAD(entry_number::text, GREATEST(4, LENGTH(entry_number::text)), '0')), '-', '') ILIKE ?",
                                ["%{$normalized}%"]
                            );

                        return;
                    }

                    $like = '%'.strtolower((string) $search).'%';
                    $normalizedLike = '%'.strtolower($normalized).'%';

                    if ($driver === 'sqlite') {
                        $searchQuery->whereRaw('LOWER(prefix) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(CAST(entry_number AS TEXT)) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(reference_number) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(notes) LIKE ?', [$like])
                            ->orWhereRaw("LOWER(prefix || '-' || printf('%04d', entry_number)) LIKE ?", [$like])
                            ->orWhereRaw("LOWER(REPLACE(prefix || '-' || printf('%04d', entry_number), '-', '')) LIKE ?", [$normalizedLike]);

                        return;
                    }

                    $searchQuery->whereRaw('LOWER(prefix) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(CAST(entry_number AS CHAR)) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(reference_number) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(notes) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(CONCAT(prefix, '-', LPAD(entry_number, GREATEST(4, LENGTH(entry_number)), '0'))) LIKE ?", [$like])
                        ->orWhereRaw("LOWER(REPLACE(CONCAT(prefix, '-', LPAD(entry_number, GREATEST(4, LENGTH(entry_number)), '0')), '-', '')) LIKE ?", [$normalizedLike]);
                });
            })
            ->when($filters['type'] ?? null, function ($query, $type) {
                $query->where('type', $type);
            })
            ->when($filters['status'] ?? null, function ($query, $status) {
                $query->where('status', $status);
            });

        foreach ($columns as $column) {
            $entries->orderBy($column, $filters['order'] ?? 'desc');
        }

        $page = $entries->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate($filters['per_page'] ?? 10);
        $linked = JournalSourceLinks::linked($companyId, $page->getCollection()->pluck('id')->all());
        foreach ($page as $entry) {
            $entry->source_linked = isset($linked[$entry->id]);
        }

        return $page;
    }
}
