<?php

namespace Modules\Accounting\Http\Requests\FundSources;

final class FundActivityCsvRequest extends FundSourceActivityRequest
{
    public function rules(): array
    {
        return [
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'line_account_id' => ['prohibited'],
        ];
    }
}
