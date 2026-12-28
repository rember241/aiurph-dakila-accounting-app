<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Database\Seeders\CoaAccountTypeSeeder;
use Modules\Accounting\Database\Seeders\CoaDetailTypeSeeder;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Accounting\Services\FundSources\FundOverviewQuery;
use Modules\Users\Models\Company;
use Modules\Users\Models\Role;
use Modules\Users\Models\TenantMembership;
use Tests\TestCase;

final class FundOverviewApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/fund-overview';

    private const DATES = '?date_from=2026-02-01&date_to=2026-02-28';

    private const REPORT = self::BASE.self::DATES;

    private const CSV = self::BASE.'/download'.self::DATES;

    private Company $company;

    private FundSource $fund;

    private Account $cash;

    private Account $equity;

    private Account $sales;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->company('local');
        $this->fund = $this->fund('Fund A');
        $this->seed([CoaAccountTypeSeeder::class, CoaDetailTypeSeeder::class]);
        $this->cash = $this->account('1100', 'Cash', 'asset', detail: 'bank-accounts');
        $this->equity = $this->account('3100', 'Fund equity', 'equity');
        $this->sales = $this->account('4100', 'Sales', 'revenue');
        FiscalYear::query()->create([
            'company_id' => $this->company->id, 'code' => 'FY26', 'name' => 'Fiscal year',
            'start_date' => '2026-02-01', 'end_date' => '2027-01-31', 'status' => 'open', 'is_current' => true,
        ]);
        $this->withHeader('X-Company-ID', $this->company->id);
    }

    public function test_positions_explain_the_approved_example_and_tie_to_gl_trial_balance_and_balance_sheet(): void
    {
        $this->asReader();
        $b = $this->fund('Fund B');
        $ar = $this->account('1200', 'Receivable', 'asset');
        $ap = $this->account('2100', 'Payable', 'liability');
        $expense = $this->account('5100', 'Rent', 'expense');
        $this->entry('2026-01-31', $this->cash, $this->equity, '100000.00');
        $this->entry('2026-02-01', $ar, $this->sales, '40000.00');
        $this->entry('2026-02-02', $this->cash, $ar, '10000.00');
        $this->entry('2026-02-10', $expense, $ap, '15000.00');
        // No transfer metadata exists yet: these are two direct equity movements.
        $this->entry('2026-02-28', $this->equity, $this->cash, '20000.00');
        $this->entry('2026-02-28', $this->cash, $this->equity, '20000.00', $b);

        $report = $this->getJson(self::REPORT)->assertOk()->assertHeader('X-Report-Version')
            ->assertJsonPath('currency', 'Ledger units')->assertJsonCount(1, 'issues')
            ->assertSee('Currency has not been confirmed')
            ->assertJsonPath('unassigned', null)->assertJsonCount(2, 'funds')
            ->assertJsonStructure(['funds' => [['id', 'name', 'status', 'issues', 'accounts' => [
                ['id', 'code', 'name', 'type', 'opening', 'period', 'closing'],
            ]]]])->json();
        $funds = collect($report['funds'])->keyBy('id');
        $totals = [
            'opening' => '100000.00', 'operating' => '25000.00', 'other' => '0.00',
            'change' => '25000.00', 'closing' => '125000.00', 'assets' => '140000.00',
            'liabilities' => '15000.00', 'income' => '40000.00', 'expenses' => '15000.00',
            'difference' => '0.00',
        ];
        foreach ($totals as $key => $amount) {
            $this->assertSame($amount, $report['totals'][$key], "Company $key");
        }
        $expectedA = array_replace($totals, [
            'other' => '-20000.00', 'change' => '5000.00', 'closing' => '105000.00', 'assets' => '120000.00',
        ]);
        foreach ($expectedA as $key => $amount) {
            $this->assertSame($amount, $funds[$this->fund->id][$key], "Fund A $key");
            $this->assertSame(bcsub($totals[$key], $amount, 2), $funds[$b->id][$key], "Fund B $key");
        }
        $accounts = collect($funds[$this->fund->id]['accounts'])->keyBy('id');
        $this->assertSame('90000.00', $accounts[$this->cash->id]['closing']);
        $this->assertSame('30000.00', $accounts[$ar->id]['closing']);
        $this->assertSame('15000.00', $accounts[$ap->id]['closing']);

        $gl = $this->getJson('/api/v1/general-ledger/accounts?'.http_build_query([
            'startDate' => '2026-02-01', 'endDate' => '2026-02-28', 'accountIds' => $accounts->keys()->all(),
        ]))->assertOk()->assertJsonCount(6)->json();
        $trial = collect($this->getJson('/api/v1/trial-balance?date=2026-02-28')
            ->assertOk()->assertJsonCount(6)->json())->keyBy('id');
        foreach ($gl as $row) {
            $parts = $funds->pluck('accounts')->collapse()->where('id', $row['id']);
            [$positive, $negative] = $row['normalBalance'] === 'debit' ? ['debit', 'credit'] : ['credit', 'debit'];
            $balance = $trial[$row['id']];
            foreach ([
                'opening' => bcadd((string) $row['openingBalance'], '0', 2),
                'period' => bcsub((string) $row[$positive], (string) $row[$negative], 2),
                'closing' => bcsub((string) $balance[$positive], (string) $balance[$negative], 2),
            ] as $key => $expected) {
                $sum = $parts->reduce(fn ($sum, $part) => bcadd($sum, $part[$key], 2), '0.00');
                $this->assertSame($expected, $sum, "{$row['name']} $key");
            }
        }
        $this->getJson('/api/v1/balance-sheet?'.http_build_query([
            'date' => '2026-02-28', 'compareWith' => 'specific', 'compareDate' => '2026-01-31',
            'accountIds' => [$this->cash->id, $ar->id, $ap->id, $this->equity->id],
        ]))->assertOk()->assertJsonPath('totalAssets.0', $report['totals']['assets'])
            ->assertJsonPath('totalLiabilities.0', $report['totals']['liabilities']);

        $this->entry('2026-02-28', $ap, $this->cash, '15000.00');
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.liabilities', '0.00')
            ->assertJsonPath('totals.assets', '125000.00')->assertJsonPath('totals.closing', '125000.00');
        $this->entry('2026-02-28', $this->cash, $this->equity, '20000.00');
        $this->entry('2026-02-28', $this->equity, $this->cash, '20000.00', $b);
        $reversed = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.operating', '25000.00')
            ->assertJsonPath('totals.closing', '125000.00')->json('funds');
        $positions = array_column($reversed, 'closing', 'id');
        $this->assertSame('125000.00', $positions[$this->fund->id]);
        $this->assertSame('0.00', $positions[$b->id]);
    }

    public function test_closing_journals_move_earnings_once_without_erasing_operations_or_prior_earnings(): void
    {
        $this->asReader();
        $expense = $this->account('5100', 'Depreciation', 'expense');
        $contra = $this->account('1199', 'Accumulated depreciation', 'asset');
        $contra->update(['is_contra' => true]);
        $this->entry('2026-01-31', $this->cash, $this->sales, '12.34');
        $sale = $this->entry('2026-02-01', $this->cash, $this->sales, '40000.00');
        $this->entry('2026-02-02', $expense, $contra, '15000.00');
        $before = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.opening', '12.34')
            ->assertJsonPath('totals.income', '40000.00')->assertJsonPath('totals.expenses', '15000.00')
            ->assertJsonPath('totals.operating', '25000.00')->assertJsonPath('totals.other', '0.00')
            ->assertJsonPath('totals.assets', '25012.34')->assertJsonPath('totals.closing', '25012.34')
            ->assertJsonPath('totals.difference', '0.00')->json('totals');

        $this->entry('2026-02-28', $this->sales, $this->equity, '40012.34', type: 'closing');
        $this->entry('2026-02-28', $this->equity, $expense, '15000.00', type: 'closing');
        $closed = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals', $before);
        $this->getJson('/api/v1/accounting/dashboard?startDate=2026-02-01&date=2026-02-28&summaryOnly=1')
            ->assertOk()->assertJsonPath('months.5.netProfit', '25000.00')
            ->assertJsonPath('months.4.netProfit', '12.34');
        $this->getJson('/api/v1/income-statement?'.http_build_query([
            'accountIds' => [$this->sales->id, $expense->id],
            'startDate' => '2026-03-01', 'endDate' => '2026-03-31',
            'compareWith' => 'specific', 'compareStartDate' => '2026-02-01', 'compareEndDate' => '2026-02-28',
        ]))->assertOk()->assertJsonPath('netTotal', ['0.00', '25000.00', '-25000.00']);
        $headers = ['X-Report-Version' => $closed->headers->get('X-Report-Version')];
        $this->getJson($this->lines($this->fund, $this->sales), $headers)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.entryId', $sale->id);
        $this->getJson($this->lines($this->fund, $this->sales, 'closing'), $headers)
            ->assertOk()->assertJsonPath('total', 3)->assertJsonPath('data.2.debit', '40012.34');
        $this->getJson(self::BASE.'?date_from=2026-03-01&date_to=2026-03-01')
            ->assertOk()->assertJsonPath('totals.opening', '25012.34')->assertJsonPath('totals.change', '0.00')
            ->assertJsonPath('totals.closing', '25012.34')->assertJsonPath('totals.difference', '0.00');
        $this->assertDatabaseCount('journal_entries', 5);
    }

    public function test_overlapping_years_withhold_the_earnings_split_in_both_reports(): void
    {
        $this->asReader();
        $this->entry('2026-02-03', $this->cash, $this->sales, '40000.00');
        FiscalYear::create([
            'company_id' => $this->company->id, 'code' => 'OVERLAP', 'name' => 'Second year',
            'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'status' => 'closed', 'is_current' => false,
        ]);
        $this->getJson(self::BASE.'?date_from=2026-04-01&date_to=2026-04-30')->assertOk()
            ->assertJsonPath('totals.closing', '40000.00')->assertSee('No unique fiscal year');
        $payable = $this->account('2100', 'Payable', 'liability');
        $this->getJson('/api/v1/balance-sheet?'.http_build_query([
            'date' => '2026-04-30', 'compareWith' => 'specific', 'compareDate' => '2026-03-31',
            'accountIds' => [$this->cash->id, $payable->id, $this->equity->id],
        ]))->assertOk()->assertJsonPath('totalAssets.0', '40000.00')->assertJsonPath('totalLiabilitiesEquities.0', '40000.00')
            ->assertJsonPath('earningsComparison.0.fiscalYearStart', null)
            ->assertJsonPath('earningsComparison.0.unclosedPriorEarnings', null)
            ->assertJsonPath('earningsComparison.0.currentEarnings', '40000.00')
            ->assertJsonPath('earningsComparison.1.fiscalYearStart', '2026-02-01');
    }

    public function test_offsetting_cash_legs_cannot_hide_a_misclassified_closing(): void
    {
        $this->asReader();
        $bank = $this->account('1110', 'Bank', 'asset');
        $closing = $this->entry('2026-02-28', $this->cash, $this->sales, '40000.00', type: 'closing');
        $closing->update(['amount' => '80000.00']);
        foreach (['debit' => $this->equity, 'credit' => $bank] as $side => $account) {
            $closing->journalItems()->create(['account_id' => $account->id, 'type' => $side, 'amount' => '40000.00']);
        }
        $report = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.change', '0.00')
            ->assertSee('A closing journal includes an asset or liability');
        $csv = $this->getJson(self::CSV, ['X-Report-Version' => $report->headers->get('X-Report-Version')])
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Review the operating result', $csv);
        $this->getJson('/api/v1/income-statement?'.http_build_query([
            'accountIds' => [$this->sales->id], 'startDate' => '2026-02-01', 'endDate' => '2026-02-28',
        ]))->assertConflict()->assertJsonPath('code', 'financial_report_closing_review');
    }

    public function test_archived_fund_drills_include_only_posted_lines_in_the_requested_scope_and_page(): void
    {
        $this->asReader();
        $opening = $this->entry('2026-01-31', $this->cash, $this->equity, '100.01');
        $period = [];
        for ($i = 0; $i < 20; $i++) {
            $period[] = $this->entry('2026-02-01', $this->cash, $this->sales, '0.01')->id;
        }
        $last = $this->entry('2026-02-28', $this->equity, $this->cash, '1.02');
        $period[] = $last->id;
        $this->entry('2026-03-01', $this->cash, $this->sales, '999.99');
        $this->entry('2026-02-01', $this->cash, $this->sales, '999.99', status: 'draft');
        $this->entry('2026-01-31', $this->cash, $this->sales, '999.99', status: 'void');
        $this->entry('2026-02-28', $this->cash, $this->sales, '999.99', $this->fund('Other'));
        $this->fund->delete();
        $report = $this->getJson(self::REPORT)->assertOk();
        $a = collect($report->json('funds'))->firstWhere('id', $this->fund->id);
        $this->assertSame('archived', $a['status']);
        $this->assertSame('99.19', $a['closing']);
        $headers = ['X-Report-Version' => $report->headers->get('X-Report-Version')];
        foreach (['opening' => [$opening->id], 'period' => $period, 'closing' => [$opening->id, ...$period]] as $scope => $ids) {
            $url = $this->lines($this->fund, $this->cash, $scope);
            $rows = $this->getJson($url, $headers)->assertOk()->assertJsonPath('total', count($ids))
                ->assertJsonCount(min(20, count($ids)), 'data')->assertDontSee('Private memo')->json('data');
            if (count($ids) > 20) {
                $more = $this->getJson($url.'&page=2', $headers)->assertOk()->assertJsonPath('total', count($ids))
                    ->assertJsonCount(count($ids) - 20, 'data')->json('data');
                $rows = [...$rows, ...$more];
            }
            $this->assertEqualsCanonicalizing($ids, array_column($rows, 'entryId'), $scope);
        }
        $byEntry = collect($rows)->keyBy('entryId');
        $this->assertSame('100.01', $byEntry[$opening->id]['debit']);
        $this->assertSame('0.00', $byEntry[$opening->id]['credit']);
        $this->assertSame('2026-01-31', $byEntry[$opening->id]['date']);
        $this->assertSame('0.00', $byEntry[$last->id]['debit']);
        $this->assertSame('1.02', $byEntry[$last->id]['credit']);
        $this->assertSame('2026-02-28', $byEntry[$last->id]['date']);
        $this->assertSame('JE-0022', $byEntry[$last->id]['journalNumber']);
        $this->assertSame($last->journalItems()->where('account_id', $this->cash->id)->sole()->id, $byEntry[$last->id]['lineId']);
        // The journal detail screen reads the existing edit payload on this API.
        $this->getJson("/api/v1/journal-entries/{$last->id}/edit")->assertForbidden();
    }

    public function test_mismatched_fund_is_unassigned_once_and_foreign_journals_are_not_counted(): void
    {
        $this->asReader();
        $other = $this->company('other');
        $foreign = $this->fund('Private fund', $other);
        $this->entry('2026-02-01', $this->cash, $this->sales, '7.20');
        $this->entry('2026-02-01', $this->cash, $this->sales, '8.31', $foreign);
        $this->entry('2026-02-01', $this->cash, $this->sales, '999.99', company: $other);
        $report = $this->getJson(self::REPORT)->assertOk()->assertJsonCount(1, 'funds')
            ->assertJsonPath('funds.0.closing', '7.20')->assertJsonPath('unassigned.closing', '8.31')
            ->assertJsonPath('totals.closing', '15.51')->assertDontSee($foreign->id)->assertDontSee('Private fund');
        $report->assertSee('A posted journal has no valid fund in this company.');
        $this->getJson("/api/v1/fund-sources/{$this->fund->id}/activity".self::DATES)
            ->assertOk()->assertJsonPath('unassigned.entryCount', 1)->assertJsonPath('unassigned.debit', 8.31)
            ->assertJsonPath('totals.debit', 7.2)->assertDontSee($foreign->id)->assertDontSee('Private fund');
        $headers = ['X-Report-Version' => $report->headers->get('X-Report-Version')];
        $csv = $this->getJson(self::CSV, $headers)->assertOk()->streamedContent();
        $this->assertSame(1, substr_count($csv, 'Unassigned,'));
        $this->assertStringNotContainsString('Private fund', $csv);
        $this->getJson(str_replace($this->fund->id, 'unassigned', $this->lines($this->fund, $this->cash)), $headers)
            ->assertUnprocessable();
        $this->assertDatabaseHas('journal_entries', ['company_id' => $this->company->id, 'fund_source_id' => $foreign->id]);
    }

    public function test_foreign_account_is_not_disclosed_or_silently_reconciled(): void
    {
        $this->asReader();
        $other = $this->company('other');
        $foreign = $this->account('4150', 'Private account', 'revenue', $other);
        $version = $this->getJson(self::REPORT)->assertOk()->headers->get('X-Report-Version');
        $this->entry('2026-02-01', $this->cash, $foreign, '17.01');
        $this->assertAmountHold($version);
        // The internal diagnostic still explains the fault. Never expose a partial report over HTTP.
        $report = app(FundOverviewQuery::class)->report($this->company->id, '2026-02-01', '2026-02-28');
        $this->assertStringNotContainsString('Private account', json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($foreign->id, json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertContains('A posted account, tax or organizational unit reference is missing or outside this company.', $report['issues']);
        $this->assertTrue($report['incomplete']);
        $this->assertStringContainsString('exclude debits of 0.00 and credits of 17.01', implode(' ', $report['issues']));
        $this->assertSame('17.01', $report['totals']['difference']);
        $this->assertSame('17.01', $report['funds'][0]['difference']);
    }

    private function assertAmountHold(string $version): void
    {
        foreach ([self::REPORT, self::CSV, $this->lines($this->fund, $this->cash)] as $url) {
            $this->getJson($url, ['X-Report-Version' => $version])->assertConflict()
                ->assertHeaderMissing('Content-Disposition')->assertHeaderMissing('X-Report-Version')
                ->assertExactJson([
                    'code' => 'financial_report_amount_review',
                    'message' => 'A posted journal has an invalid amount. Review journal amounts before generating reports.',
                ]);
        }
    }

    public function test_only_accounting_read_can_access_any_overview_route_and_versions_do_not_grant_access(): void
    {
        $this->entry('2026-02-01', $this->cash, $this->sales, '1.00');
        $urls = [self::REPORT, self::CSV, $this->lines($this->fund, $this->cash)];
        foreach ($urls as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        $role = $this->asReader();
        $version = $this->getJson(self::REPORT)->assertOk()->headers->get('X-Report-Version');
        $role->update(['module_permissions' => ['journal' => ['read']]]);
        $this->getJson("/api/v1/fund-sources/{$this->fund->id}/activity".self::DATES)->assertOk();
        foreach ($urls as $url) {
            $this->getJson($url, ['X-Report-Version' => $version])->assertForbidden();
        }
    }

    public function test_foreign_ids_do_not_extend_line_scope_and_versions_cannot_cross_companies(): void
    {
        $this->asReader();
        $other = $this->company('other');
        $foreign = $this->fund('Private fund', $other);
        $bank = $this->account('1110', 'Private bank', 'asset', $other);
        $income = $this->account('4110', 'Private sales', 'revenue', $other);
        $this->entry('2026-02-01', $bank, $income, '912.34', $foreign, company: $other);
        $report = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.closing', '0.00')->assertDontSee('Private');
        $headers = ['X-Report-Version' => $report->headers->get('X-Report-Version')];
        foreach ([[$foreign, $this->cash], [$this->fund, $bank], [$foreign, $bank]] as [$fund, $account]) {
            $this->getJson($this->lines($fund, $account), $headers)->assertNotFound()
                ->assertDontSee('912.34')->assertDontSee('Private bank');
        }
        Sanctum::actingAs($other->owner, [], 'sanctum');
        $this->withHeader('X-Company-ID', $other->id);
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.closing', '912.34');
        $this->getJson(self::CSV, $headers)->assertConflict()->assertHeaderMissing('Content-Disposition');
        $this->getJson($this->lines($foreign, $bank), $headers)->assertConflict();
    }

    public function test_dates_and_drill_parameters_are_validated_before_returning_results(): void
    {
        $this->asReader();
        $this->getJson(self::BASE)->assertUnprocessable()->assertJsonValidationErrors(['date_from', 'date_to']);
        $this->getJson(self::BASE.'?date_from=2026-02-02&date_to=2026-02-01')->assertUnprocessable();
        $this->getJson(self::BASE.'?date_from=2026-02-01&date_to=2026-02-30')->assertUnprocessable();
        $version = $this->getJson(self::REPORT)->assertOk()->headers->get('X-Report-Version');
        $headers = ['X-Report-Version' => $version];
        $this->getJson(self::BASE.'/download', $headers)->assertUnprocessable()->assertHeaderMissing('Content-Disposition');
        $this->getJson(self::BASE.'/lines'.self::DATES.'&fund_id=bad&account_id=bad&scope=all&page=0', $headers)
            ->assertUnprocessable()->assertJsonValidationErrors(['fund_id', 'account_id', 'scope', 'page']);
    }

    public function test_download_and_lines_require_the_same_dates_and_current_report_version(): void
    {
        $this->asReader();
        $this->entry('2026-02-01', $this->cash, $this->sales, '20.01');
        $urls = [self::CSV, $this->lines($this->fund, $this->cash)];
        $version = $this->getJson(self::REPORT)->assertOk()->headers->get('X-Report-Version');
        $this->assertNotEmpty($version);
        $headers = ['X-Report-Version' => $version];
        foreach ($urls as $url) {
            $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('X-Report-Version')
                ->assertHeaderMissing('Content-Disposition');
            $this->getJson(str_replace('2026-02-28', '2026-02-27', $url), $headers)
                ->assertConflict()->assertHeaderMissing('Content-Disposition');
        }
        $this->entry('2026-01-31', $this->cash, $this->equity, '0.01');
        foreach ($urls as $url) {
            $this->getJson($url, $headers)->assertConflict()->assertHeaderMissing('Content-Disposition');
        }
        $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.closing', '20.02');
    }

    public function test_offsetting_postings_invalidate_pages_and_exports_even_when_all_totals_match(): void
    {
        $this->asReader();
        for ($i = 0; $i < 21; $i++) {
            $this->entry('2026-02-02', $this->cash, $this->sales, '0.01');
        }
        $report = $this->getJson(self::REPORT)->assertOk();
        $headers = ['X-Report-Version' => $report->headers->get('X-Report-Version')];
        $url = $this->lines($this->fund, $this->cash);
        $this->getJson($url, $headers)->assertOk()->assertJsonCount(20, 'data');
        $this->entry('2026-02-01', $this->cash, $this->sales, '1.00');
        $this->entry('2026-02-01', $this->sales, $this->cash, '1.00');
        $this->getJson(self::REPORT)->assertJsonPath('funds', $report->json('funds'));
        $this->getJson($url.'&page=2', $headers)->assertConflict();
        $this->getJson(self::CSV, $headers)->assertConflict();
    }

    public function test_unused_funds_and_offsetting_bad_journals_remain_visible(): void
    {
        $this->asReader();
        $this->fund('Unused')->update(['status' => 'inactive']);
        $a = $this->entry('2026-02-01', $this->cash, $this->sales, '2.00');
        $b = $this->entry('2026-02-02', $this->cash, $this->sales, '2.00');
        $this->entry('2026-02-03', $this->cash, $this->equity, '1.00', type: 'closing');
        $this->getJson('/api/v1/accounting/dashboard?startDate=2026-02-01&date=2026-02-28&summaryOnly=1')
            ->assertConflict()->assertJsonPath('code', 'financial_report_closing_review');
        $version = $this->getJson(self::REPORT)->assertOk()
            ->assertJsonPath('funds.1.status', 'inactive')->assertJsonPath('funds.1.closing', '0.00')
            ->assertSee('A closing journal includes an asset or liability')->headers->get('X-Report-Version');
        $a->journalItems()->where('type', 'debit')->update(['amount' => '1.99']);
        $b->journalItems()->where('type', 'debit')->update(['amount' => '2.01']);
        $this->assertAmountHold($version);
        $report = app(FundOverviewQuery::class)->report($this->company->id, '2026-02-01', '2026-02-28');
        $this->assertSame('0.00', $report['totals']['difference']);
        $this->assertSame('inactive', $report['funds'][1]['status']);
        $this->assertSame('0.00', $report['funds'][1]['closing']);
        $this->assertContains('A posted journal is unbalanced.', $report['issues']);
        $this->assertContains('A closing journal includes an asset or liability. Review the operating result and other changes.', $report['issues']);
        $this->assertContains('A journal amount does not match its posted debits.', $report['issues']);
    }

    public function test_csv_exports_safe_fund_labels_and_exact_positions_without_private_fields(): void
    {
        $this->asReader();
        $this->fund->update(['name' => ' =SUM(1,2)']);
        $b = $this->fund('@Grant');
        $this->entry('2026-01-31', $this->cash, $this->equity, '100.01');
        $this->entry('2026-02-01', $this->cash, $this->sales, '25.02');
        $this->entry('2026-02-28', $this->equity, $this->cash, '20.03');
        $this->entry('2026-02-28', $this->cash, $this->equity, '20.03', $b);
        $this->entry('2026-03-01', $this->cash, $this->sales, '999.99');
        $report = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('totals.closing', '125.03');
        $version = $report->headers->get('X-Report-Version');
        $csv = $this->getJson(self::CSV, ['X-Report-Version' => $version])->assertOk()
            ->assertDownload('fund-overview.csv')->assertHeader('X-Report-Version', $version)->streamedContent();
        foreach (['Private memo', $this->fund->id, $this->cash->id, '999.99'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $csv);
        }
        $file = fopen('php://memory', 'w+');
        fwrite($file, $csv);
        rewind($file);
        $headings = fgetcsv($file, null, ',', '"', '');
        $this->assertSame(['Fund', 'From', 'To', 'Currency', 'Opening', 'Operating result',
            'Other (includes transfers)', 'Change', 'Closing', 'Fund issues', 'Report issues'], $headings);
        $rows = [];
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($file);
        $this->assertCount(2, $rows);
        foreach ($report->json('funds') as $fund) {
            $this->assertContains([
                "'".$fund['name'], '2026-02-01', '2026-02-28', 'Ledger units', $fund['opening'],
                $fund['operating'], $fund['other'], $fund['change'], $fund['closing'],
                implode('; ', $fund['issues']), implode('; ', $report->json('issues')),
            ], $rows);
        }
    }

    public function test_confirmation_invalidates_the_previous_drill_down_and_csv_and_preserves_cents(): void
    {
        $owner = User::findOrFail($this->company->owner_user_id);
        $owner->forceFill(['company_id' => $this->company->id])->save();
        Sanctum::actingAs($owner, [], 'sanctum');
        $this->entry('2026-02-10', $this->cash, $this->sales, '100.25');
        $previous = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('currency', 'Ledger units')
            ->assertJsonPath('totals.closing', '100.25')->headers->get('X-Report-Version');
        $url = '/api/v1/accounting/ledger-currency';
        $version = $this->getJson($url)->assertOk()->json('data.version');
        $this->patchJson($url, ['code' => 'PHP', 'confirmed' => true, 'qualified_review' => true], [
            'X-Actor-ID' => (string) $owner->id, 'X-Ledger-Version' => $version,
        ])->assertOk();
        $lines = $this->lines($this->fund, $this->cash);
        $this->getJson($lines, ['X-Report-Version' => $previous])->assertConflict();
        $this->get(self::CSV, ['X-Report-Version' => $previous])->assertConflict();
        $new = $this->getJson(self::REPORT)->assertOk()->assertJsonPath('currency', 'PHP')
            ->assertJsonPath('totals.closing', '100.25')->assertJsonPath('totals.difference', '0.00')
            ->assertHeaderMissing('X-Report-Currency-Review')->headers->get('X-Report-Version');
        $this->getJson($lines, ['X-Report-Version' => $new])->assertOk()->assertJsonPath('data.0.debit', '100.25');
        $csv = $this->get(self::CSV, ['X-Report-Version' => $new])->assertOk()->streamedContent();
        $this->assertStringContainsString(',PHP,0.00,100.25,', $csv);
        $this->assertStringNotContainsString('ledger units', $csv);
    }

    private function lines(FundSource $fund, Account $account, string $scope = 'period'): string
    {
        return self::BASE.'/lines'.self::DATES."&fund_id={$fund->id}&account_id={$account->id}&scope=$scope";
    }

    private function company(string $slug): Company
    {
        return Company::query()->create([
            'name' => 'Test company', 'slug' => $slug, 'status' => 'active',
            'timezone' => 'UTC', 'owner_user_id' => User::factory()->create()->id,
        ]);
    }

    private function asReader(): Role
    {
        $member = User::factory()->create();
        $member->forceFill(['company_id' => $this->company->id])->save();
        $membership = TenantMembership::query()->create([
            'tenant_id' => $this->company->id, 'user_id' => $member->id, 'status' => 'active',
            'invited_by_user_id' => $this->company->owner_user_id, 'joined_at' => now(),
        ]);
        $role = Role::query()->create([
            'tenant_id' => $this->company->id, 'system_generated' => false, 'key' => 'overview-reader',
            'name' => 'Overview reader', 'department' => 'Finance', 'status' => 'active',
            'access_level' => 'read', 'permission_scope' => 'department', 'module_permissions' => ['accounting' => ['read']],
        ]);
        $membership->roles()->attach($role->id);
        Sanctum::actingAs($member, [], 'sanctum');

        return $role;
    }

    private function fund(string $name, ?Company $company = null): FundSource
    {
        return FundSource::query()->create([
            'company_id' => ($company ?? $this->company)->id, 'name' => $name, 'status' => 'active',
        ]);
    }

    private function account(string $code, string $name, string $type, ?Company $company = null, ?string $detail = null): Account
    {
        $group = $detail ? DB::table('detail_types')->where('code', $detail)->firstOrFail() : null;

        return Account::query()->create([
            'company_id' => ($company ?? $this->company)->id, 'code' => $code, 'name' => $name,
            'account_type_id' => $group?->account_type_id, 'detail_type_id' => $group?->id,
            'type' => $type, 'is_posting' => true, 'status' => 'active',
        ]);
    }

    private function entry(
        string $date, Account $debit, Account $credit, string $amount, ?FundSource $fund = null,
        string $status = 'posted', string $type = 'general', ?Company $company = null,
    ): JournalEntry {
        $entry = JournalEntry::query()->create([
            'company_id' => ($company ?? $this->company)->id, 'fund_source_id' => ($fund ?? $this->fund)->id,
            'entry_date' => $date, 'prefix' => 'JE', 'entry_number' => ++$this->sequence,
            'status' => $status, 'type' => $type, 'amount' => $amount, 'notes' => 'Private memo',
        ]);
        foreach (['debit' => $debit, 'credit' => $credit] as $side => $account) {
            $entry->journalItems()->create([
                'account_id' => $account->id, 'type' => $side, 'amount' => $amount, 'description' => 'Private memo',
                'is_generated_input_vat' => false,
            ]);
        }

        return $entry;
    }
}
