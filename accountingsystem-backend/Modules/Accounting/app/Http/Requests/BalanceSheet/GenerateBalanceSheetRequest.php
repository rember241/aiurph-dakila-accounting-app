<?php

namespace Modules\Accounting\Http\Requests\BalanceSheet;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Http\Requests\Reports\ValidatesReportAccounts;

class GenerateBalanceSheetRequest extends FormRequest
{
    use ValidatesReportAccounts;

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'date' =>  ['required', 'date_format:Y-m-d'],
            'compareWith' => ['nullable', 'in:period,fiscalYear,specific'],
            'numberOfPeriods' => ['nullable', 'integer', 'min:1', 'max:36'],
            'compareDate' => ['required_if:compareWith,specific', 'nullable', 'date_format:Y-m-d', 'before:date'],
            'accountIds' => ['required', 'array', 'min:3'],

            'accountIds.*' => [
                'required',
                'uuid',
            ],
        ];
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Checks if at least 1 asset, 1 liability, and 1 equity account have been requested
     */
    public function withValidator($validator)
    {
        $this->validateReportAccounts($validator, ['asset', 'liability', 'equity'],
            'Select at least 1 asset, 1 liability, and 1 equity account.');
    }
}
