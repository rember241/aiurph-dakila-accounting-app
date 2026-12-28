<?php

namespace Modules\Accounting\Http\Requests\JournalEntries;

use Illuminate\Foundation\Http\FormRequest;

class DestroyJournalNumberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return filled($this->attributes->get('company_id'));
    }

    public function rules(): array
    {
        return [];
    }
}
