<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Accounting\Enums\TransactionSeriesDocumentType;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalNumber;

final class TransactionSeriesAllocatorService
{
    public function __construct(private readonly CurrentTenantContext $context) {}

    /** The document and its number must commit in the same transaction. Reset intervals remain metadata. */
    public function allocate(JournalNumber|string $transactionSeries, string $field = 'journalNumberId'): array
    {
        if (! DB::transactionLevel()) {
            throw new LogicException('Series allocation requires a document transaction.');
        }
        $company = $this->context->companyId();
        $type = TransactionSeriesDocumentType::JOURNAL_ENTRY->value;
        $series = JournalNumber::query()->where('company_id', $company)->where('document_type', $type)
            ->where('status', 'active')->lockForUpdate()
            ->find($transactionSeries instanceof JournalNumber ? $transactionSeries->getKey() : $transactionSeries);
        if (! $series) {
            throw ValidationException::withMessages([$field => 'Select an active transaction series for this company and document type.']);
        }
        $number = (int) $series->starting_number;
        if ($number < 1 || $number >= 2147483647 || blank($series->prefix)) {
            throw ValidationException::withMessages([$field => 'The transaction series has no valid next number.']);
        }
        $prefix = strtoupper(trim($series->prefix));
        if (JournalNumber::withTrashed()->where('company_id', $company)->where('document_type', $type)
            ->whereKeyNot($series->id)->whereRaw('UPPER(TRIM(prefix)) = UPPER(?)', [$prefix])->exists()) {
            throw ValidationException::withMessages([$field => 'Multiple series have this prefix. Reconcile them before posting.']);
        }
        if (JournalEntry::query()->forCompany($company)
            ->whereRaw('UPPER(TRIM(prefix)) = UPPER(?)', [$prefix])->where('entry_number', $number)->exists()) {
            throw ValidationException::withMessages([$field => 'This journal number already exists. Reconcile the series before posting.']);
        }
        $series->forceFill(['starting_number' => $number + 1, 'is_used' => true])->save();

        return [
            'series_id' => $series->id,
            'prefix' => $prefix,
            'sequence_number' => $number,
            'formatted_number' => sprintf('%s-%04d', $prefix, $number),
        ];
    }
}
