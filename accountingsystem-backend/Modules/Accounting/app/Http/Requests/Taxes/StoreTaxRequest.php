<?php

namespace Modules\Accounting\Http\Requests\Taxes;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Models\Taxes\Tax;

class StoreTaxRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'rate' => ['required', 'numeric', 'between:0.01,100.00', 'decimal:0,2'],
            'status' => ['required', 'string', 'in:active,inactive'],
            'journalInputVat' => ['sometimes', 'boolean:strict'],
        ];
    }

    public function taxValues(): array
    {
        $values = $this->validated();
        $input = $values['journalInputVat'] ?? false;
        if ($input && ! Tax::compatibleInputLabel($values['name'], (string) $values['rate'])) {
            throw ValidationException::withMessages([
                'journalInputVat' => 'Use an input VAT label such as Input VAT or VAT with the matching percentage.',
            ]);
        }
        unset($values['journalInputVat']);

        return $values + ['journal_input_vat' => $input];
    }
}
