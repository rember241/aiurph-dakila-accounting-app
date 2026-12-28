<?php

namespace Modules\Accounting\Http\Requests\GeneralLedger;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Http\Requests\Reports\ValidatesReportAccounts;

class FetchAccountsRequest extends FormRequest
{
    use ValidatesReportAccounts;

    public function withValidator($validator): void
    {
        $this->validateReportAccounts($validator);
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'startDate' =>  ['required', 'date_format:Y-m-d', 'before_or_equal:endDate'],
            'endDate'   =>  ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'accountIds' => ['required', 'array', 'min:1'],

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
}
