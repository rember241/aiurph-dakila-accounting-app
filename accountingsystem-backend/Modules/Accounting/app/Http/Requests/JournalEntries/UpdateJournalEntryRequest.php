<?php

namespace Modules\Accounting\Http\Requests\JournalEntries;

final class UpdateJournalEntryRequest extends WriteJournalEntryRequest
{
    public function authorize(): bool
    {
        return $this->route('journalEntry')->company_id === $this->attributes->get('company_id');
    }
}
