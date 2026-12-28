<?php

namespace Modules\Accounting\Http\Resources\JournalEntries;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Accounting\Services\JournalEntries\JournalVersion;

class FetchEntryForEditResource extends JsonResource
{
    // Disable wrapping the response with a 'data' key
    public static $wrap = null;

    /**
     * Transform the resource into an array.
     * This Resource is only for requesting a single entry when editing
     * them. May need a separate resource for viewing purposes
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'version' => JournalVersion::of($this->resource),
            'sourceLinked' => (bool) $this->source_linked,
            'prefix' => $this->prefix,
            'journalNumber' => $this->entry_number,
            'date' => $this->resource->requirePostingDay(),
            'type' => $this->type,
            'fundSourceId' => $this->fund_source_id,
            'referenceNumber' => $this->reference_number ?? '',
            'note' => $this->notes ?? '',
            'status' => $this->status,

            'journalItems' => $this->journalItems->reject->is_generated_input_vat->values()->map(function ($item) {
                $isDebit = $item->type === 'debit';

                return [
                    'accountId' => $item->account_id,
                    'taxId' => $item->tax_id ?? '',
                    'description' => $item->description ?? '',
                    'debit' => $isDebit ? (float) $item->amount : 0.0,
                    'credit' => $isDebit ? 0.0 : (float) $item->amount,
                ];
            }),
        ];
    }
}
