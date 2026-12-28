<?php

namespace Modules\Accounting\Http\Requests\FundSources;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Models\FundSources\FundSource;

class StoreFundSourceRequest extends FormRequest
{
    /**
     * Grab the company ID of the user hitting this form request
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
            'name' => [
                'required',
                'string',
                'max:120',
                function (string $attribute, mixed $value, \Closure $fail) {
                    $exists = FundSource::query()
                        ->where('company_id', $this->companyId())
                        ->whereRaw('lower(name) = ?', [mb_strtolower((string) $value)])
                        ->exists();

                    if ($exists) {
                        $fail('A fund source with this name already exists.');
                    }
                },
            ],
            'status' => ['required', 'string', 'in:active,inactive'],
        ];
    }

    /**
     * Normalize the name before validation so trailing or repeated
     * whitespace cannot create near-duplicate fund sources.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->name)) {
            $this->merge([
                'name' => preg_replace('/\s+/', ' ', trim($this->name)),
            ]);
        }
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }
}
