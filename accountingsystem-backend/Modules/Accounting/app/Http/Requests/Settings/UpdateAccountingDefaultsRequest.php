<?php

namespace Modules\Accounting\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAccountingDefaultsRequest extends FormRequest
{
    public const TYPES = [
        'accounts_receivable_account_id' => 'asset',
        'sales_income_account_id' => 'revenue',
        'inventory_asset_account_id' => 'asset',
        'cogs_account_id' => 'expense',
        'sales_tax_payable_account_id' => 'liability',
    ];

    public function rules(): array
    {
        // Recheck the selected accounts under the same lock as the update.
        return array_fill_keys(array_keys(self::TYPES), ['sometimes', 'nullable', 'uuid']);
    }
}
