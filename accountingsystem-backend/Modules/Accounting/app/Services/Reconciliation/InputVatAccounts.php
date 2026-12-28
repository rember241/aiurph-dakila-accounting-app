<?php

namespace Modules\Accounting\Services\Reconciliation;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InputVatAccounts
{
    /** The two shipped charts put Input VAT under Tax Assets or Prepayments. */
    private static function validSql(): string
    {
        // Aliases: a (account), t (its type), d (detail), parent_type (detail owner), tenant.
        // Account activation is a posting restriction, not a historical one.
        return <<<'SQL'
            a.type = 'asset' and a.normal_balance = 'debit' and a.is_posting and not a.is_contra
            and (a.tenant_id is null or a.tenant_id = a.company_id)
            and (a.account_type_id is null or (t.core_type = 'asset' and t.code in ('assets','current-assets','tax-assets','input-vat','recoverable-input-vat')))
            and parent_type.core_type = 'asset' and parent_type.code in ('assets','current-assets','tax-assets','input-vat','recoverable-input-vat')
            and (d.code in ('input-vat','recoverable-input-vat') or
                (d.code in ('tax-assets','prepayments-and-other-current-assets') and lower(trim(a.name)) = 'input vat'))
            SQL;
    }

    public static function eligible(string $company): Builder
    {
        $query = DB::table('accounts as a')->where('a.company_id', $company)->where('a.status', 'active')
            ->join('tenants as tenant', 'tenant.id', 'a.company_id')
            ->leftJoin('account_types as t', 't.id', 'a.account_type_id')
            ->join('detail_types as d', 'd.id', 'a.detail_type_id')
            ->join('account_types as parent_type', 'parent_type.id', 'd.account_type_id')
            ->whereRaw(self::validSql())->select('a.id');

        // Older books can have conflicting designations. A missing column on
        // a Free installation is different from a conflicting stored value.
        $legacy = array_intersect([
            'default_inventory_asset_account_id', 'default_accounts_receivable_account_id',
            'default_sales_tax_payable_account_id', 'default_cash_receipt_account_id',
            'default_bank_receipt_account_id', 'default_online_receipt_account_id',
            'default_check_receipt_account_id',
        ], Schema::getColumnListing('tenants'));
        foreach ($legacy as $column) {
            $query->where(fn (Builder $q) => $q->whereNull("tenant.$column")
                ->orWhereColumn('a.id', '<>', "tenant.$column"));
        }

        return $query;
    }
}
