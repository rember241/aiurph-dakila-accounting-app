<?php

namespace Modules\Accounting\Http\Requests\FundSources;

final class FundOverviewLinesRequest extends FundOverviewRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'fund_id' => ['required', 'uuid'],
            'account_id' => ['required', 'uuid'],
            'scope' => ['required', 'in:opening,period,closing'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
        ];
    }
}
