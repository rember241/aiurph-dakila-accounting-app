<?php

namespace Modules\Accounting\Http\Requests\IncomeStatement;

class DownloadIncomeStatementRequest extends GenerateIncomeStatementRequest
{
    public function rules(): array
    {
        return parent::rules() + ['fileType' => ['required', 'in:csv,pdf,xlsx']];
    }

    public function withValidator($validator): void
    {
        // Downloads also allow selections from only one of the two sections.
        $this->validateReportAccounts($validator, ['revenue', 'expense']);
    }
}
