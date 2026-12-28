<?php

namespace Modules\Accounting\Http\Requests\JournalNumbers;

use Illuminate\Foundation\Http\FormRequest;

class StoreJournalNumberRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        // Availability depends on archived series and historical entries; check it under lock.
        return [
            'name' => ['required', 'string', 'max:255'],
            'prefix' => ['required', 'string', 'max:255'],
            'resetInterval' => ['required', 'string', 'in:daily,weekly,monthly,yearly'],
            'status' => ['required', 'string', 'in:active,inactive'],
        ];
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return filled($this->attributes->get('company_id'));
    }
}
