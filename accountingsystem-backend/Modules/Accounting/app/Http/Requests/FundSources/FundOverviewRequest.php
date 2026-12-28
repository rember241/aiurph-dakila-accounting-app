<?php

namespace Modules\Accounting\Http\Requests\FundSources;

use Illuminate\Foundation\Http\FormRequest;

class FundOverviewRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'date_from' => ['bail', 'required', 'date_format:Y-m-d', 'date'],
            'date_to' => ['bail', 'required', 'date_format:Y-m-d', 'date', 'after_or_equal:date_from'],
        ];
    }

    public function period(): array
    {
        return $this->safe()->only(['date_from', 'date_to']);
    }
}
