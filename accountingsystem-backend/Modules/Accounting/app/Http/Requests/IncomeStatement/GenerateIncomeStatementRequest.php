<?php

namespace Modules\Accounting\Http\Requests\IncomeStatement;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Http\Requests\Reports\ValidatesReportAccounts;

class GenerateIncomeStatementRequest extends FormRequest
{
    use ValidatesReportAccounts;

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'startDate' =>  ['required', 'date_format:Y-m-d', 'before_or_equal:endDate'],
            'endDate'   =>  ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'compareWith' => ['nullable', 'in:period,fiscalYear,specific'],
            'numberOfPeriods' => ['nullable', 'integer', 'min:1', 'max:36'],
            'compareStartDate' => ['required_if:compareWith,specific', 'nullable', 'date_format:Y-m-d', 'before:startDate', 'before_or_equal:compareEndDate'],
            'compareEndDate' => ['required_if:compareWith,specific', 'nullable', 'date_format:Y-m-d', 'before:startDate', 'after_or_equal:compareStartDate'],
            'accountIds' => ['required', 'array', 'min:2'],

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
     * Checks if at least 1 revenue account and 1 expense account have been requested
     */
    public function withValidator($validator)
    {
        $this->validateReportAccounts($validator, ['revenue', 'expense'],
            'Select at least 1 revenue and 1 expense account.');
    }
}
