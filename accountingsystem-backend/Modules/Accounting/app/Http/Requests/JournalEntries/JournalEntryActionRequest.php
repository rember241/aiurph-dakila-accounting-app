<?php

namespace Modules\Accounting\Http\Requests\JournalEntries;

use Illuminate\Foundation\Http\FormRequest;

/** Mutable entry and period state is checked against locked records in the command. */
final class JournalEntryActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('journalEntry')->company_id === $this->attributes->get('company_id');
    }

    public function rules(): array
    {
        return [];
    }
}
