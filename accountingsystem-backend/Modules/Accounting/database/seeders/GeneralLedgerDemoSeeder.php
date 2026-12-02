<?php

declare(strict_types=1);

namespace Modules\Accounting\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Users\Models\Company;
use RuntimeException;

final class GeneralLedgerDemoSeeder extends Seeder
{
    public function run(?string $companySlug = null): void
    {
        $companySlugs = Company::query()->orderBy('slug')->pluck('slug')->all();

        if ($companySlugs === []) {
            throw new RuntimeException('No companies exist in this database. Create a demo company before running the seeder.');
        }

        $companySlug = trim($companySlug ?? (string) env('LEDGER_DEMO_COMPANY_SLUG'));

        if ($companySlug === '') {
            $companySlug = $this->command?->choice('Choose the company to receive posted demo journal entries', $companySlugs);
        }

        if (! in_array($companySlug, $companySlugs, true)) {
            throw new RuntimeException(
                'Set LEDGER_DEMO_COMPANY_SLUG to an existing company. Available slugs: '.implode(', ', $companySlugs).'.'
            );
        }

        DB::transaction(function () use ($companySlug): void {
            $company = Company::query()->where('slug', $companySlug)->lockForUpdate()->first()
                ?? throw new RuntimeException('The selected company no longer exists. Run the seeder again to choose another.');
            $companyId = $company->getKey();
            $today = now($company->timezone);
            $month = $today->copy()->startOfMonth();
            $fund = FundSource::query()->firstOrCreate(
                ['company_id' => $companyId, 'name' => 'Ledger Demo Fund'],
                ['status' => 'active'],
            );

            $accounts = [];

            foreach ([
                'BANK' => ['Bank Account', 'asset', 'bank-accounts'],
                'CARD' => ['Credit Card', 'liability', 'credit-card'],
                'CASH' => ['Undeposited Cash', 'asset', 'undeposited-cash'],
                'EQUITY' => ['Demo Owner Capital', 'equity', null],
                'SALES' => ['Demo Service Revenue', 'revenue', null],
                'EXPENSE' => ['Demo Office Expense', 'expense', null],
            ] as $suffix => [$name, $type, $detailCode]) {
                $detail = $detailCode ? DB::table('detail_types as detail')
                    ->join('account_types as account_type', 'account_type.id', '=', 'detail.account_type_id')
                    ->where('detail.code', $detailCode)
                    ->where('detail.is_active', true)
                    ->where('account_type.is_active', true)
                    ->where('account_type.core_type', $type)
                    ->orderBy('detail.id')
                    ->first(['detail.id', 'detail.account_type_id']) : null;

                $accounts[$suffix] = Account::query()->firstOrCreate(
                    ['company_id' => $companyId, 'code' => 'GL-DEMO-'.$suffix],
                    [
                        'name' => $name,
                        'type' => $type,
                        'account_type_id' => $detail?->account_type_id,
                        'detail_type_id' => $detail?->id,
                        'is_posting' => true,
                        'status' => 'active',
                        'description' => 'General Ledger demo account',
                    ],
                );
            }

            $entries = [
                ['BANK', 'EQUITY', 25000, 'Demo capital contribution'],
                ['CASH', 'SALES', 4800, 'Demo customer cash receipt'],
                ['BANK', 'CASH', 3000, 'Demo cash deposited to bank'],
                ['EXPENSE', 'CARD', 1850, 'Demo office supplies purchased by credit card'],
                ['CARD', 'BANK', 1000, 'Demo partial credit card payment'],
            ];

            foreach ($entries as $index => [$debit, $credit, $amount, $description]) {
                $journal = JournalEntry::query()->firstOrCreate(
                    [
                        'company_id' => $companyId,
                        'prefix' => 'GL-DEMO',
                        'entry_number' => (int) $month->format('Ym') * 10 + $index + 1,
                    ],
                    [
                        'entry_date' => $month->copy()->addDays(min($index, $today->day - 1))->toDateString(),
                        'type' => 'general',
                        'fund_source_id' => $fund->getKey(),
                        'notes' => $description,
                        'amount' => $amount,
                        'status' => 'posted',
                    ],
                );

                if ($journal->wasRecentlyCreated) {
                    $journal->journalItems()->createMany([
                        ['account_id' => $accounts[$debit]->getKey(), 'description' => $description, 'type' => 'debit', 'amount' => $amount],
                        ['account_id' => $accounts[$credit]->getKey(), 'description' => $description, 'type' => 'credit', 'amount' => $amount],
                    ]);
                }
            }
        });
    }
}
