<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Add the general Digital Wallet account. Retain older wallet rows:
 * deleting even a system account can clear archived foreign keys.
 */
return new class extends Migration {
    public function up(): void
    {
        $currentAssetsTypeId = DB::table('account_types')
            ->where('name', 'Current Assets')
            ->value('id');

        $bankAccountsDetailTypeId = $currentAssetsTypeId
            ? DB::table('detail_types')
                ->where('account_type_id', $currentAssetsTypeId)
                ->where('name', 'Bank Accounts')
                ->value('id')
            : null;

        if (!$currentAssetsTypeId || !$bankAccountsDetailTypeId) {
            // Lookup tables aren't seeded yet — fresh-install seeders will
            // create the row from CanonicalChartOfAccountsTemplate instead.
            return;
        }

        $parents = DB::table('accounts')
            ->where('code', '1200')
            ->whereNotNull('company_id')
            ->get(['id', 'company_id', 'tenant_id']);

        $now = now();

        foreach ($parents as $parent) {
            // Skip if 1230 is already present (any name) for this company.
            $codeTaken = DB::table('accounts')
                ->where('company_id', $parent->company_id)
                ->where('code', '1230')
                ->exists();

            if ($codeTaken) {
                continue;
            }

            // Skip if a row already named "Digital Wallet" sits under 1200.
            $nameTaken = DB::table('accounts')
                ->where('company_id', $parent->company_id)
                ->where('parent_id', $parent->id)
                ->whereRaw('LOWER(name) = ?', ['digital wallet'])
                ->exists();

            if ($nameTaken) {
                continue;
            }

            DB::table('accounts')->insert([
                'id' => (string) Str::uuid(),
                'company_id' => $parent->company_id,
                'tenant_id' => $parent->tenant_id ?? $parent->company_id,
                'code' => '1230',
                'name' => 'Digital Wallet',
                'type' => 'asset',
                'normal_balance' => 'debit',
                'parent_id' => $parent->id,
                'is_posting' => true,
                'is_contra' => false,
                'status' => 'active',
                'account_type_id' => $currentAssetsTypeId,
                'detail_type_id' => $bankAccountsDetailTypeId,
                'is_system' => true,
                'description' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // A previous installation may already have used this account.
    }
};
