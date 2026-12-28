<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Users\Models\Company;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FullAccountingCycleAccuracyAuditTest extends TestCase
{
    use RefreshDatabase;

    public static function rollovers(): array
    {
        return [
            'calendar' => ['2025-12-31', '2026-01-01', '2026-01-31', '2026-12-31'],
            'July fiscal year' => ['2026-06-30', '2026-07-01', '2026-07-31', '2027-06-30'],
        ];
    }

    #[DataProvider('rollovers')]
    public function test_read_only_rollover_comparison_before_and_after_posted_close(
        string $priorEnd, string $start, string $cutoff, string $yearEnd
    ): void {
        [$company, $headers] = $this->authenticateOwnerCompany();
        $types = $this->createAccountTypes();
        $a = $this->createChartOfAccounts($company, $types);
        $fund = $this->createFundSource($company);
        FiscalYear::query()->create([
            'company_id' => $company->id, 'code' => 'FY26', 'name' => 'Report year',
            'start_date' => $start, 'end_date' => $yearEnd, 'status' => 'open', 'is_current' => true,
        ]);
        $this->entry($company, $fund, $priorEnd, 'SALE', [[$a['cash'], 'debit', 1000], [$a['sales'], 'credit', 1000]]);
        $this->entry($company, $fund, $priorEnd, 'RENT', [[$a['rent'], 'debit', 300], [$a['cash'], 'credit', 300]]);
        $other = Company::query()->create([
            'name' => 'Other', 'slug' => 'other-report', 'timezone' => 'UTC',
            'owner_user_id' => User::factory()->create()->id, 'status' => 'active',
        ]);
        $foreign = $this->createChartOfAccounts($other, $types);
        $this->entry($other, $this->createFundSource($other), $priorEnd, 'SALE', [
            [$foreign['cash'], 'debit', 99], [$foreign['sales'], 'credit', 99],
        ]);
        $this->entry($company, $fund, $yearEnd, 'SALE', [[$a['cash'], 'debit', 50], [$a['sales'], 'credit', 50]]);
        $this->withHeaders($headers);
        $sheet = '/api/v1/balance-sheet?'.http_build_query([
            'date' => $cutoff, 'compareWith' => 'specific', 'compareDate' => $priorEnd,
            'accountIds' => collect($a)->where('is_posting', true)
                ->whereIn('type', ['asset', 'liability', 'equity'])->pluck('id')->all(),
        ]);

        foreach ([false, true] as $closed) {
            if ($closed) {
                $this->entry($company, $fund, $priorEnd, 'CLOSE', [
                    [$a['sales'], 'debit', 1000], [$a['rent'], 'credit', 300], [$a['equity'], 'credit', 700],
                ]);
            }
            Account::query()->whereIn('id', [$a['cash']->id, $a['sales']->id, $a['rent']->id])
                ->update(['status' => 'inactive']);
            $this->getJson($sheet)->assertOk()
                ->assertJsonPath('isPartial', false)
                ->assertJsonPath('totalAssets.0', '700.00')
                ->assertJsonPath('totalLiabilitiesEquities.0', $closed ? '700.00' : '0.00')
                ->assertJsonPath('earningsComparison.0.fiscalYearStart', $start)
                ->assertJsonPath('earningsComparison.0.currentEarnings', '0.00')
                ->assertJsonPath('earningsComparison.0.unclosedPriorEarnings', $closed ? '0.00' : '700.00')
                ->assertJsonPath('earningsComparison.0.reportedEquity', $closed ? '700.00' : '0.00')
                ->assertJsonPath('earningsComparison.0.equityIncludingUnclosedPrior', '700.00')
                ->assertJsonPath('earningsComparison.1.fiscalYearStart', null)
                ->assertJsonPath('earningsComparison.1.unclosedPriorEarnings', null)
                ->assertJsonPath('earningsComparison.1.currentEarnings', $closed ? '0.00' : '700.00');
            $this->getJson('/api/v1/income-statement?'.http_build_query([
                'startDate' => $priorEnd, 'endDate' => $priorEnd, 'accountIds' => [$a['sales']->id, $a['rent']->id],
            ]))->assertOk()->assertJsonPath('isPartial', true)->assertJsonPath('netTotal.0', $closed ? '0.00' : '700.00');
            $this->getJson("/api/v1/cash-flow?startDate=$start&endDate=$cutoff&compareEnabled=true&comparisonMode=previous_period")
                ->assertOk()->assertJsonPath('openingBalance', 700)->assertJsonPath('netChange', 0)
                ->assertJsonPath('endingBalance', 700)->assertJsonPath('comparison.netChange', 700);
            $trial = collect($this->getJson("/api/v1/trial-balance?date=$cutoff")->assertOk()->json());
            $this->assertSame(700, $trial->firstWhere('id', $a['cash']->id)['debit']);
            $this->assertSame($trial->sum('debit'), $trial->sum('credit'));
            $this->assertDatabaseCount('journal_entries', $closed ? 5 : 4);
        }
    }

    /**
     * @return array{0: Company, 1: array<string, string>}
     */
    private function authenticateOwnerCompany(): array
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');

        $company = Company::query()->create([
            'name' => 'Bacmor Security Agency QA Corp',
            'display_name' => 'Bacmor Security Agency QA Corp',
            'slug' => 'bacmor-security-agency-qa',
            'status' => 'active',
            'timezone' => 'Asia/Manila',
            'owner_user_id' => (string) $user->getKey(),
        ]);

        $user->forceFill(['company_id' => (string) $company->getKey()])->save();

        return [$company, ['X-Company-ID' => (string) $company->getKey()]];
    }

    /**
     * @return array<string, int>
     */
    private function createAccountTypes(): array
    {
        $types = [
            'current_assets' => ['current-assets-audit', 'Current Assets', 'asset'],
            'fixed_assets' => ['fixed-assets-audit', 'Fixed Assets', 'asset'],
            'current_liabilities' => ['current-liabilities-audit', 'Current Liabilities', 'liability'],
            'equity' => ['equity-audit', 'Equity', 'equity'],
            'revenue' => ['revenue-audit', 'Revenue', 'revenue'],
            'expense' => ['expense-audit', 'Expenses', 'expense'],
        ];

        $ids = [];
        foreach ($types as $key => [$code, $name, $coreType]) {
            $ids[$key] = DB::table('account_types')->insertGetId([
                'code' => $code,
                'name' => $name,
                'core_type' => $coreType,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $detailRows = [
            'cash' => [$ids['current_assets'], 'cash-in-hand', 'Cash In Hand'],
            'bank' => [$ids['current_assets'], 'bank-accounts', 'Bank Accounts'],
            'receivable' => [$ids['current_assets'], 'accounts-receivable', 'Accounts Receivable'],
            'stock' => [$ids['current_assets'], 'stock-assets', 'Stock Assets'],
            'fixed_asset' => [$ids['fixed_assets'], 'office-equipment', 'Office Equipment'],
            'payable' => [$ids['current_liabilities'], 'accounts-payable', 'Accounts Payable'],
            'tax' => [$ids['current_liabilities'], 'duties-and-taxes', 'Duties and Taxes'],
        ];

        foreach ($detailRows as $key => [$accountTypeId, $code, $name]) {
            $ids[$key.'_detail'] = DB::table('detail_types')->insertGetId([
                'account_type_id' => $accountTypeId,
                'code' => $code,
                'name' => $name,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $ids;
    }

    private function createFundSource(Company $company): FundSource
    {
        return FundSource::query()->create([
            'company_id' => (string) $company->getKey(),
            'name' => 'General Fund',
            'status' => 'active',
        ]);
    }

    /**
     * @param array<string, int> $typeIds
     * @return array<string, Account>
     */
    private function createChartOfAccounts(Company $company, array $typeIds): array
    {
        $currentAssetsHeader = $this->account($company, '1000', 'Current Assets', 'asset', false, null, $typeIds['current_assets'], null);
        $currentLiabilitiesHeader = $this->account($company, '2000', 'Current Liabilities', 'liability', false, null, $typeIds['current_liabilities'], $typeIds['payable_detail']);

        return [
            'currentAssetsHeader' => $currentAssetsHeader,
            'currentLiabilitiesHeader' => $currentLiabilitiesHeader,
            'bank' => $this->account($company, '1010', 'Bank Account', 'asset', true, $currentAssetsHeader, $typeIds['current_assets'], $typeIds['bank_detail']),
            'cash' => $this->account($company, '1020', 'Cash', 'asset', true, $currentAssetsHeader, $typeIds['current_assets'], $typeIds['cash_detail']),
            'online' => $this->account($company, '1030', 'Online Wallet', 'asset', true, $currentAssetsHeader, $typeIds['current_assets'], $typeIds['bank_detail']),
            'check' => $this->account($company, '1040', 'Checks Clearing', 'asset', true, $currentAssetsHeader, $typeIds['current_assets'], $typeIds['bank_detail']),
            'ar' => $this->account($company, '1100', 'Accounts Receivable', 'asset', true, $currentAssetsHeader, $typeIds['current_assets'], $typeIds['receivable_detail']),
            'inventory' => $this->account($company, '1200', 'Inventory Asset', 'asset', true, $currentAssetsHeader, $typeIds['current_assets'], $typeIds['stock_detail']),
            'equipment' => $this->account($company, '1500', 'Equipment', 'asset', true, null, $typeIds['fixed_assets'], $typeIds['fixed_asset_detail']),
            'ap' => $this->account($company, '2100', 'Accounts Payable', 'liability', true, $currentLiabilitiesHeader, $typeIds['current_liabilities'], $typeIds['payable_detail']),
            'vat' => $this->account($company, '2200', 'VAT Payable', 'liability', true, $currentLiabilitiesHeader, $typeIds['current_liabilities'], $typeIds['tax_detail']),
            'equity' => $this->account($company, '3000', 'Opening Balance Equity', 'equity', true, null, $typeIds['equity'], null),
            'sales' => $this->account($company, '4000', 'Sales Revenue', 'revenue', true, null, $typeIds['revenue'], null),
            'cogs' => $this->account($company, '5000', 'Cost of Goods Sold', 'expense', true, null, $typeIds['expense'], null),
            'rent' => $this->account($company, '5100', 'Rent Expense', 'expense', true, null, $typeIds['expense'], null),
        ];
    }

    private function account(
        Company $company,
        string $code,
        string $name,
        string $type,
        bool $isPosting,
        ?Account $parent,
        ?int $accountTypeId,
        ?int $detailTypeId
    ): Account {
        return Account::query()->create([
            'tenant_id' => (string) $company->getKey(),
            'company_id' => (string) $company->getKey(),
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'account_type_id' => $accountTypeId,
            'detail_type_id' => $detailTypeId,
            'parent_id' => $parent?->getKey(),
            'is_posting' => $isPosting,
            'status' => 'active',
        ]);
    }

    /**
     * @param array<int, array{0: Account, 1: string, 2: int|float}> $items
     */
    private function entry(Company $company, FundSource $fundSource, string $date, string $prefix, array $items): JournalEntry
    {
        $entry = JournalEntry::query()->create([
            'company_id' => (string) $company->getKey(),
            'prefix' => $prefix,
            'entry_number' => JournalEntry::query()->where('company_id', $company->getKey())->count() + 1,
            'entry_date' => $date,
            'type' => 'general',
            'fund_source_id' => (string) $fundSource->getKey(),
            'reference_number' => null,
            'notes' => null,
            'amount' => collect($items)->where(1, 'debit')->sum(2),
            'status' => 'posted',
        ]);

        foreach ($items as [$account, $type, $amount]) {
            JournalItem::query()->create([
                'journal_entry_id' => (string) $entry->getKey(),
                'account_id' => (string) $account->getKey(),
                'description' => null,
                'type' => $type,
                'amount' => $amount,
            ]);
        }

        return $entry;
    }
}
