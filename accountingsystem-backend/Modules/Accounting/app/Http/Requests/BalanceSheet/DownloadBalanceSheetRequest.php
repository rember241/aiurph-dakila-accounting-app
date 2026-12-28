<?php

namespace Modules\Accounting\Http\Requests\BalanceSheet;

class DownloadBalanceSheetRequest extends GenerateBalanceSheetRequest
{
    public function rules(): array
    {
        return parent::rules() + ['fileType' => ['required', 'in:csv,pdf,xlsx']];
    }
}
