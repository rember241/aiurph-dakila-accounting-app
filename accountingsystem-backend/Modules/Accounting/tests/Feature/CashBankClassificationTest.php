<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Services\CashFlow\CashAccountTypes;
use Modules\Users\Models\Tenant;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesAccountingPeriods;
use Tests\TestCase;

final class CashBankClassificationTest extends TestCase
{
    use CreatesAccountingPeriods, RefreshDatabase;

    private Tenant $company;

    private Account $equity;

    private Account $payable;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create(['company_id' => null]);
        $this->company = Tenant::create(['name' => 'Cash chart', 'slug' => 'cash-chart', 'status' => 'active',
            'owner_user_id' => $owner->id, 'timezone' => 'UTC']);
        $owner->forceFill(['company_id' => $this->company->id])->save();
        $this->actingAs($owner);
        $this->openPeriod($this->company, '2026-05-01');
        $this->equity = $this->account('3000', 'Opening equity', ['type' => 'equity']);
        $this->payable = $this->account('2100', 'Payable', ['type' => 'liability']);
        $this->type = DB::table('account_types')->insertGetId([
            'code' => 'assets', 'name' => 'Assets', 'core_type' => 'asset', 'is_active' => true,
        ]);
    }

    private function account(string $code, string $name, array $attributes = []): Account
    {
        return Account::create($attributes + ['company_id' => $this->company->id, 'name' => $name, 'code' => $code,
            'type' => 'asset', 'status' => 'active', 'is_posting' => true, 'is_contra' => false]);
    }

    private function detail(string $code): array
    {
        return ['account_type_id' => $this->type, 'detail_type_id' => DB::table('detail_types')->insertGetId([
            'account_type_id' => $this->type, 'code' => $code, 'name' => $code, 'is_active' => true,
        ])];
    }

    private function book(Account $bank): string
    {
        $expense = $this->account('5100', 'Bank fees', ['type' => 'expense']);
        $fund = FundSource::create(['company_id' => $this->company->id, 'name' => 'General', 'status' => 'active']);
        foreach ([
            1 => ['2026-04-30', '10000.00', $bank, $this->equity],
            2 => ['2026-05-02', '250.00', $expense, $bank],
        ] as $number => [$date, $amount, $debit, $credit]) {
            $entry = JournalEntry::create(['company_id' => $this->company->id, 'fund_source_id' => $fund->id,
                'entry_date' => $date, 'entry_number' => $number, 'prefix' => 'JE', 'amount' => $amount,
                'type' => 'general', 'status' => 'posted']);
            $entry->journalItems()->create(['account_id' => $debit->id, 'type' => 'debit', 'amount' => $amount]);
            $item = $entry->journalItems()->create(['account_id' => $credit->id, 'type' => 'credit', 'amount' => $amount]);
        }

        return $item->id;
    }

    private function reports(Account $bank): void
    {
        $this->getJson('/api/v1/cash-flow?startDate=2026-05-01&endDate=2026-05-31')->assertOk()
            ->assertJsonPath('openingBalance', 10000)->assertJsonPath('endingBalance', 9750)
            ->assertJsonPath('operatingTotal', -250)->assertJsonPath('reconciliationDifference', 0);
        $this->getJson('/api/v1/accounting/dashboard?startDate=2026-05-01&date=2026-05-31&summaryOnly=1')
            ->assertOk()->assertJsonPath('months.4.cashBalance', '10000.00')->assertJsonPath('months.5.cashBalance', '9750.00');
        $this->getJson('/api/v1/balance-sheet?'.http_build_query([
            'date' => '2026-05-31', 'accountIds' => [$bank->id, $this->payable->id, $this->equity->id],
        ]))->assertOk()->assertJsonPath('totalCurrentAssets.0', '9750.00')->assertJsonPath('totalNonCurrentAssets.0', '0.00')
            ->assertJsonPath('totalLiabilitiesEquities.0', '9750.00');
    }

    public static function bankMarkers(): iterable
    {
        foreach (['Bank Account', 'Bank Accounts', 'Cash in Bank', 'Cash in Banks'] as $name) {
            yield $name => [$name, null, null];
            yield "parent $name" => ['Operating', strtoupper($name), null];
            yield "detail $name" => ['Operating', null, str_replace(' ', '-', strtolower($name))];
        }
        yield 'mixed case' => ['bAnK aCcOuNt', null, null];
        yield 'workbook' => ['CiB-Operating', null, 'cash-on-hand-and-in-banks'];
    }

    #[DataProvider('bankMarkers')]
    public function test_cash_markers_agree_across_historical_reports(string $name, ?string $parent, ?string $detail): void
    {
        $group = $parent ? $this->account('1000', $parent, ['is_posting' => false]) : null;
        $bank = $this->account('1100', $name, ['parent_id' => $group?->id] + ($detail ? $this->detail($detail) : []));
        $this->book($bank);
        $this->reports($bank);
    }

    public function test_legacy_group_evolution_preserves_posted_descendants_even_when_inactive(): void
    {
        $attributes = $this->detail('legacy') + ['is_posting' => false];
        $group = $this->account('1000', 'Other', $attributes);
        $branch = $this->account('1100', 'Branch', $attributes + ['parent_id' => $group->id]);
        $bank = $this->account('1101', 'Operating', ['parent_id' => $branch->id]);
        $edit = fn (string $name) => $this->putJson("/api/v1/accounts/{$group->id}", $attributes + [
            'type' => 'asset', 'name' => $name, 'status' => 'active',
        ]);
        $edit('bAnK aCcOuNt')->assertOk();
        $this->book($bank);
        $edit('CASH IN BANKS')->assertOk();
        $edit('Other')->assertUnprocessable()->assertJsonValidationErrors('account');
        $bank->update(['status' => 'inactive']);
        $this->reports($bank);
    }

    public function test_reporting_aliases_do_not_expand_legacy_purchasing(): void
    {
        foreach (['Bank Account', 'Cash in Banks', 'BANK ACCOUNTS', 'cash in bank'] as $alias) {
            $this->assertTrue(CashAccountTypes::matchesReportName($alias));
            $this->assertFalse(CashAccountTypes::matchesName($alias));
        }
        $this->assertNotContains('undeposited-cash', CashAccountTypes::DETAIL_CODES);
    }

    public static function nonCashMarkers(): iterable
    {
        foreach (['property-plant-and-equipment', 'receivables', 'accounts-receivable', 'inventory', 'inventory-assets', 'stock-assets'] as $code) {
            yield "own $code" => [$code, false];
            yield "inherited $code" => [$code, true];
        }
    }

    #[DataProvider('nonCashMarkers')]
    public function test_explicit_non_cash_never_becomes_cash_through_a_label(string $code, bool $inherited): void
    {
        $parent = $inherited ? $this->account('1000', 'Bank Accounts', ['is_posting' => false]) : null;
        $leaf = $this->account('1100', $inherited ? 'Operating' : 'Bank Account', $this->detail($code) + ['parent_id' => $parent?->id]);
        $this->book($leaf);
        $this->assertNonCashReports($leaf, $code === 'property-plant-and-equipment');
        if (in_array($code, ['accounts-receivable', 'receivables'], true)) {
            $this->getJson('/api/v1/accounting/dashboard?startDate=2026-05-01&date=2026-05-31&summaryOnly=1')
                ->assertOk()->assertJsonPath('months.5.receivables', '9750.00');
        }
    }

    private function assertNonCashReports(Account $leaf, bool $nonCurrent): void
    {
        $this->getJson('/api/v1/general-ledger/accounts?'.http_build_query([
            'startDate' => '2026-05-01', 'endDate' => '2026-05-31', 'accountIds' => [$leaf->id],
        ]))->assertOk()->assertJsonPath('0.openingBalance', 10000)->assertJsonPath('0.balance', 9750);
        $this->getJson('/api/v1/cash-flow?startDate=2026-05-01&endDate=2026-05-31')
            ->assertOk()->assertJsonPath('openingBalance', 0)->assertJsonPath('endingBalance', 0);
        $this->getJson('/api/v1/accounting/dashboard?startDate=2026-05-01&date=2026-05-31&summaryOnly=1')
            ->assertOk()->assertJsonPath('months.5.cashBalance', null);
        $this->getJson('/api/v1/balance-sheet?'.http_build_query([
            'date' => '2026-05-31', 'accountIds' => [$leaf->id, $this->payable->id, $this->equity->id],
        ]))->assertOk()->assertJsonPath('totalAssets.0', '9750.00')->assertJsonPath('totalLiabilitiesEquities.0', '9750.00')
            ->assertJsonPath('totalCurrentAssets.0', $nonCurrent ? '0.00' : '9750.00')
            ->assertJsonPath('totalNonCurrentAssets.0', $nonCurrent ? '9750.00' : '0.00');
    }

    public function test_incompatible_branch_stops_inheritance_without_erasing_independent_cash_details(): void
    {
        $bank = $this->account('1000', 'Bank Accounts', ['is_posting' => false]);
        $branch = $this->account('1100', 'Cash in Bank', $this->detail('property-plant-and-equipment') + [
            'parent_id' => $bank->id, 'is_posting' => false,
        ]);
        $leaf = $this->account('1101', 'Machine', ['parent_id' => $branch->id]);
        $this->book($leaf);
        $this->assertNonCashReports($leaf, true);
        $cash = $this->account('1102', 'Till', $this->detail('undeposited-cash') + ['parent_id' => $branch->id]);
        $this->assertSame([$cash->id], CashAccountTypes::cashAccountIds(CashAccountTypes::chart($this->company->id)));
    }

    public static function conflictingTypes(): iterable
    {
        yield 'account type' => ['fixed-assets', false];
        yield 'detail owner type' => ['non-current-assets', true];
        yield 'noncurrent alias' => ['noncurrent-assets', false];
    }

    #[DataProvider('conflictingTypes')]
    public function test_non_current_metadata_wins_even_over_a_cash_detail(string $code, bool $detailOwner): void
    {
        $type = DB::table('account_types')->insertGetId(['code' => $code, 'name' => $code, 'core_type' => 'asset', 'is_active' => true]);
        $detail = $this->detail('bank-accounts');
        if ($detailOwner) {
            DB::table('detail_types')->where('id', $detail['detail_type_id'])->update(['account_type_id' => $type]);
        } else {
            $detail['account_type_id'] = $type;
        }
        $leaf = $this->account('1100', 'Bank Account', $detail);
        $this->book($leaf);
        $this->assertNonCashReports($leaf, true);
    }

    public function test_renaming_a_posted_non_cash_leaf_cannot_rewrite_history(): void
    {
        $detail = $this->detail('legacy');
        $bank = $this->account('1100', 'Other', $detail);
        $this->book($bank);
        $this->putJson("/api/v1/accounts/{$bank->id}", $detail + [
            'name' => 'cAsH iN bAnKs', 'type' => 'asset', 'status' => 'active', 'is_posting' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('account');
        $this->assertSame('Other', $bank->fresh()->name);
        $this->getJson('/api/v1/cash-flow?startDate=2026-05-01&endDate=2026-05-31')->assertOk()
            ->assertJsonPath('openingBalance', 0)->assertJsonPath('endingBalance', 0);
    }
}
