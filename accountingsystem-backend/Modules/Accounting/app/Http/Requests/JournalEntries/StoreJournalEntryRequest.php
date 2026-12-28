<?php

namespace Modules\Accounting\Http\Requests\JournalEntries;

use Modules\Accounting\Support\AccountingCreateAccess;

final class StoreJournalEntryRequest extends WriteJournalEntryRequest
{
    public function authorize(AccountingCreateAccess $access): bool
    {
        return $this->input('status') !== 'posted'
            || $access->allows($this, 'journal.create', 'journal.write', 'accounting.write');
    }

    public function rules(): array
    {
        return parent::rules() + [
            'journalNumberId' => ['required', 'uuid'],
            'org_unit_id' => ['nullable', 'uuid'],
        ];
    }
}
