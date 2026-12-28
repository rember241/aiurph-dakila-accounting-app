<?php

namespace Modules\Accounting\Http\Requests\FundSources;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Models\FundSources\FundSource;

class FundSourceActivityRequest extends FormRequest
{
    /**
     * Get the company ID of the user hitting this form request.
     */
    private function companyId(): string
    {
        return (string) ($this->attributes->get('company_id') ?? $this->attributes->get('tenant_id', ''));
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($this->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'line_account_id' => ['nullable', 'uuid'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'in:5,10,20,30,50'],
        ];
    }

    /**
     * Only allow activity for a fund source owned by the current company.
     */
    public function authorize(): bool
    {
        $fundSource = $this->route('fundSource');

        return $fundSource instanceof FundSource
            && $fundSource->company_id === $this->companyId();
    }
}
