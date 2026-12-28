<?php

namespace Modules\Accounting\Services\CashFlow;

use Illuminate\Support\Collection;
use Modules\Accounting\Enums\AccountCategory;
use Modules\Accounting\Models\ChartOfAccounts\Account;

final class CashAccountTypes
{
    private const ACCOUNT_NAMES = ['Cash In Hand', 'Cash on Hand', 'Petty Cash', 'Bank Accounts', 'Cash in Bank', 'Cash and Cash Equivalents'];

    public const DETAIL_CODES = [
        'cash-in-hand', 'cash-on-hand', 'petty-cash', 'bank-accounts', 'bank-account',
        'cash-and-cash-equivalents', 'cash-on-hand-and-in-banks', 'cash-in-bank', 'cash-in-banks',
    ];

    // Physical cash awaiting deposit is in the cash statement. Keep the existing
    // narrower list for accounts allowed to fund purchases and asset disposals.
    public const REPORT_DETAIL_CODES = [...self::DETAIL_CODES, 'undeposited-cash'];

    public const CURRENT_NON_CASH = [
        'accounts-receivable', 'receivables', 'inventory', 'inventories', 'inventory-asset', 'inventory-assets',
        'stock-assets', 'advances', 'prepayments-and-other-current-assets', 'tax-assets', 'input-vat', 'recoverable-input-vat',
    ];

    public const NON_CURRENT = [
        'property-plant-and-equipment', 'accumulated-depreciation', 'office-equipment', 'land', 'software',
        'intangible-assets', 'cwip-account', 'construction-in-progress', 'capital-work-in-progress',
    ];

    public static function isNonCurrent(string $code): bool
    {
        return in_array($code, self::NON_CURRENT, true)
            || str_contains($code, 'non-current') || str_contains($code, 'noncurrent') || str_contains($code, 'fixed');
    }

    public static function matchesName(string $name): bool
    {
        return in_array($name, self::ACCOUNT_NAMES, true);
    }

    // Reporting aliases do not authorize legacy purchases.
    public static function matchesReportName(string $name): bool
    {
        return self::matchesName($name)
            || in_array(strtolower($name), AccountCategory::Bank->legacyNames(), true);
    }

    public static function chart(string $companyId): Collection
    {
        return Account::query()
            ->from('accounts as a')
            ->leftJoin('account_types as t', 't.id', '=', 'a.account_type_id')
            ->leftJoin('detail_types as dt', 'dt.id', '=', 'a.detail_type_id')
            ->leftJoin('account_types as owner', 'owner.id', '=', 'dt.account_type_id')
            ->where('a.company_id', $companyId)
            ->get([
                'a.id', 'a.name', 'a.parent_id', 'a.type', 'a.is_posting', 'a.normal_balance',
                't.code as account_type_code', 't.core_type as account_core_type',
                'owner.code as detail_owner_code', 'owner.core_type as detail_core_type',
                'dt.code as detail_type_code', 'dt.name as detail_type_name',
            ])->toBase()->keyBy('id');
    }

    public static function cashAccountIds(Collection $chart): array
    {
        // Removing an incompatible node breaks inheritance through it, without
        // suppressing an independent cash designation further down the chart.
        $chart = $chart->filter(static function (Account $account): bool {
            if ($account->type !== 'asset' || ($account->account_core_type ?? 'asset') !== 'asset'
                || ($account->detail_core_type ?? 'asset') !== 'asset') {
                return false;
            }
            foreach ([$account->account_type_code, $account->detail_owner_code, $account->detail_type_code] as $value) {
                $code = strtolower(trim((string) $value));
                if (self::isNonCurrent($code) || in_array($code, self::CURRENT_NON_CASH, true)) {
                    return false;
                }
            }

            return true;
        });
        $roots = $chart->filter(fn (Account $account) => self::matchesReportName((string) $account->name)
            || in_array($account->detail_type_code, self::REPORT_DETAIL_CODES, true)
            || $account->detail_type_name === 'Undeposited Cash'
            || self::matchesReportName((string) $account->detail_type_name));

        return $chart->only(self::subtreeIds($chart, $roots->keys()->all()))
            ->filter(fn (Account $account) => $account->is_posting === true)
            ->keys()->all();
    }

    /** Include the roots, visiting even overlapping branches only once. */
    public static function subtreeIds(Collection $chart, array $roots): array
    {
        $children = [];
        foreach ($chart as $account) {
            $children[$account->parent_id][] = $account->id;
        }

        $seen = [];
        while ($roots !== []) {
            $id = array_pop($roots);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($children[$id] ?? [] as $child) {
                $roots[] = $child;
            }
        }

        return array_keys($seen);
    }
}
