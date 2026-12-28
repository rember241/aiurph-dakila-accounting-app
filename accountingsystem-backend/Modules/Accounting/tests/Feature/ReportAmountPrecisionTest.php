<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\JournalEntries\JournalItem;
use Modules\Accounting\Services\Reports\ReportAmount;
use Modules\Users\Models\Company;
use Tests\TestCase;

class ReportAmountPrecisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_large_posted_balances_survive_ledger_cash_comparison_and_trial_downloads(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');
        $company = Company::create([
            'name' => 'Precision', 'slug' => 'precision', 'status' => 'active',
            'timezone' => 'UTC', 'owner_user_id' => $user->id,
        ]);
        $user->forceFill(['company_id' => $company->id])->save();
        $this->withHeader('X-Company-ID', (string) $company->id);
        $fund = FundSource::create(['company_id' => $company->id, 'name' => 'General', 'status' => 'active']);
        $account = fn (string $code, string $name, string $type) => Account::factory()->create([
            'company_id' => $company->id, 'tenant_id' => $company->id,
            'code' => $code, 'name' => $name, 'type' => $type, 'normal_balance' => 'debit',
            'is_posting' => true, 'status' => 'active', 'is_contra' => false,
            'account_type_id' => null, 'detail_type_id' => null, 'parent_id' => null,
        ]);
        $cash = $account('1000', 'Petty Cash', 'asset');
        $expense = $account('5000', 'Rent', 'expense');
        $number = 0;
        $post = function (string $date, string $amount, Account $debit) use ($company, $fund, $cash, &$number) {
            $entry = JournalEntry::create([
                'company_id' => $company->id, 'fund_source_id' => $fund->id,
                'prefix' => 'JE', 'entry_number' => ++$number, 'entry_date' => $date,
                'type' => 'general', 'amount' => $amount, 'status' => 'posted',
            ]);
            foreach (['debit' => $debit, 'credit' => $cash] as $type => $side) {
                JournalItem::create([
                    'journal_entry_id' => $entry->id, 'account_id' => $side->id,
                    'type' => $type, 'amount' => $amount,
                ]);
            }
        };

        // Every journal and line fits DECIMAL(14,2). The two period totals
        // collapse to the same binary64 value despite differing by one cent.
        foreach (['2026-04' => '1.01', '2026-05' => '1.02'] as $month => $tail) {
            for ($i = 0; $i < 100; $i++) {
                $post($month.'-01', '999999999999.99', $expense);
            }
            $post($month.'-02', $tail, $expense);
        }
        $period = 'startDate=2026-05-01&endDate=2026-05-31';
        $activity = "/api/v1/fund-sources/$fund->id/activity";
        $may = '?date_from=2026-05-01&date_to=2026-05-31';
        $overview = '/api/v1/fund-overview';
        $version = $this->getJson($overview.$may)->assertOk()
            ->assertJsonPath('totals.opening', '-100000000000000.01')
            ->assertJsonPath('totals.change', '-100000000000000.02')
            ->assertJsonPath('totals.closing', '-200000000000000.03')->headers->get('X-Report-Version');
        $positions = $this->getJson($overview.'/download'.$may, ['X-Report-Version' => $version])
            ->assertOk()->assertHeader('X-Report-Version', $version)->streamedContent();
        $this->assertStringContainsString(',-100000000000000.01,-100000000000000.02,0.00,-100000000000000.02,-200000000000000.03,', $positions);
        $this->getJson($activity.'?date_from=2026-04-01&date_to=2026-04-30')
            ->assertOk()->assertJsonPath('totals.debit', '100000000000000.01')
            ->assertJsonPath('accounts.0.credit', '100000000000000.01');
        $fundVersion = $this->getJson($activity.$may)->assertOk()
            ->assertJsonPath('totals.debit', '100000000000000.02')->assertJsonPath('totals.credit', '100000000000000.02')
            ->assertJsonPath('accounts.0.credit', '100000000000000.02')->assertJsonPath('accounts.1.debit', '100000000000000.02')
            ->assertJsonPath('totals.netActivity', 0)->assertHeader('X-Report-Version')->headers->get('X-Report-Version');
        $csv = $this->getJson($activity.'/accounts.csv'.$may, ['X-Report-Version' => $fundVersion])
            ->assertOk()->assertHeader('X-Report-Version', $fundVersion)->streamedContent();
        $this->assertSame(2, substr_count($csv, '100000000000000.02'));
        $this->getJson('/api/v1/general-ledger/accounts?'.$period.'&'.http_build_query([
            'accountIds' => [$cash->id, $expense->id],
        ]))->assertOk()
            ->assertJsonPath('0.openingBalance', '-100000000000000.01')
            ->assertJsonPath('0.credit', '100000000000000.02')
            ->assertJsonPath('0.transactions.0.balance', '-101000000000000.00')
            ->assertJsonPath('0.transactions.100.credit', 1.02)
            ->assertJsonPath('0.transactions.100.balance', '-200000000000000.03')
            ->assertJsonPath('0.balance', '-200000000000000.03')
            ->assertJsonPath('1.debit', '100000000000000.02')
            ->assertJsonPath('1.balance', '200000000000000.03');
        $this->getJson('/api/v1/cash-flow?'.$period.'&compareEnabled=true&comparisonMode=custom'
            .'&comparisonStartDate=2026-04-01&comparisonEndDate=2026-04-30')->assertOk()
            ->assertJsonPath('openingBalance', '-100000000000000.01')
            ->assertJsonPath('endingBalance', '-200000000000000.03')
            ->assertJsonPath('comparison.netChange', '-100000000000000.01')
            ->assertJsonPath('items.0.total', '-100000000000000.02')
            ->assertJsonPath('sections.0.currentTotal', '-100000000000000.02')
            ->assertJsonPath('sections.0.varianceAmount', -0.01)
            ->assertJsonPath('sections.0.variancePercent', 0)
            ->assertJsonPath('sections.1.variancePercent', null)
            ->assertJsonPath('sections.0.lines.0.varianceAmount', -0.01)
            ->assertJsonPath('summary.netCashFlowVariance', -0.01)
            ->assertJsonPath('summary.endingCashVariance', '-100000000000000.02')
            ->assertJsonPath('reconciliationDifference', 0);
        $this->getJson('/api/v1/general-ledger/accounts?startDate=2026-06-01&endDate=2026-06-30&'
            .http_build_query(['accountIds' => [$cash->id]]))->assertOk()
            ->assertJsonPath('0.transactions', [])
            ->assertJsonPath('0.balance', '-200000000000000.03');

        $trial = $this->getJson('/api/v1/trial-balance?date=2026-05-31')->assertOk()
            ->assertJsonPath('0.credit', '200000000000000.03')
            ->assertJsonPath('0.transactions.201.balance', '-200000000000000.03')
            ->assertJsonPath('1.debit', '200000000000000.03')->assertHeader('X-Report-Version');
        $url = '/api/v1/trial-balance/download?date=2026-05-31&fileType=csv';
        $version = $trial->headers->get('X-Report-Version');
        foreach ([[], ['X-Report-Version' => $version]] as $headers) {
            $download = $this->get($url, $headers)->assertOk();
            $this->assertSame(4, substr_count(file_get_contents($download->getFile()->getPathname()), '200000000000000.03'));
        }
        $post('2026-05-31', '0.01', $expense);
        $this->getJson($activity.'/accounts.csv'.$may, ['X-Report-Version' => $fundVersion])
            ->assertConflict()->assertHeaderMissing('Content-Disposition')->assertHeaderMissing('X-Report-Version');
        $this->get($url, ['X-Report-Version' => $version])->assertStatus(409);
        $post('2026-06-01', '999999999999.99', $account('1200', 'Mystery Clearing', 'asset'));
        $this->getJson('/api/v1/cash-flow?startDate=2026-06-01&endDate=2026-06-30')->assertOk()
            ->assertJsonPath('unmappedTransactions.0.amount', -999999999999.99)
            ->assertJsonPath('unmappedTransactions.0.accounts.0.amount', 999999999999.99)
            ->assertJsonPath('reconciliationDifference', -999999999999.99)
            ->assertJsonPath('summary.netCashFlowPrevious', null);
    }

    public function test_wire_amount_switches_at_the_absolute_threshold(): void
    {
        foreach (['', '-'] as $sign) {
            $small = $sign.'9999999999999.99';
            $this->assertSame($small, json_encode(ReportAmount::wire($small), JSON_THROW_ON_ERROR));
            foreach (['10000000000000.00', '70368744177664.01', '70368744177664.02'] as $large) {
                $this->assertSame($sign.$large, ReportAmount::wire($sign.$large));
            }
        }
    }
}
