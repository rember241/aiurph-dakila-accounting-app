<?php

namespace Modules\Accounting\Http\Resources\JournalEntries;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Accounting\Services\JournalEntries\JournalVersion;
use Modules\Accounting\Services\Reconciliation\JournalAmount;

class IndexJournalEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $date = $this->resource->postingDay();
        $amount = JournalAmount::stored($this->resource->getRawOriginal('amount'));
        $items = $this->journalItems->map(function ($item) {
            $value = $this->status === 'posted' && ! $item->account
                ? null : JournalAmount::stored($item->getRawOriginal('amount'));

            return [
                'accountCode' => $item->account?->code ?? '',
                'accountName' => $item->account?->name ?? 'Invalid account',
                'taxName' => $item->tax?->name ?? '',
                'taxRate' => $item->tax?->rate ?? 0.0,
                'isGeneratedInputVat' => (bool) $item->is_generated_input_vat,
                'description' => $item->description ?? '',
                'type' => $item->type,
                'amount' => $value === null ? null : (float) $value,
            ];
        });

        return [
            'id' => $this->id,
            'version' => JournalVersion::of($this->resource),
            'sourceLinked' => (bool) $this->source_linked,
            'prefix' => $this->prefix,
            'journalNumber' => $this->entry_number,
            'date' => $date,
            'dateReviewRequired' => $date === null,
            'type' => $this->type,
            'fundSource' => $this->fundSource?->name ?? 'Invalid fund source',
            'referenceNumber' => $this->reference_number ?? '',
            'note' => $this->notes ?? '',
            'amount' => $amount === null ? null : (float) $amount,
            'amountReviewRequired' => $this->resource->needsAmountReview(),
            'status' => $this->status,
            'journalItems' => $items,
        ];
    }
}
