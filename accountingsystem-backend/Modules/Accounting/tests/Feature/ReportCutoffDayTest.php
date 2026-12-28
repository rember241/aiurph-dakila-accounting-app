<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Users\Models\Company;
use Tests\TestCase;

final class ReportCutoffDayTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-02-28';

    private const RANGE = ['startDate' => self::DAY, 'endDate' => self::DAY];

    private const OVERVIEW = '/api/v1/fund-overview';

    private const FUND_DATES = '?date_from=2026-02-28&date_to=2026-02-28';

    private Account $cash;

    private Account $sales;

    private array $balanceIds;

    private array $incomeIds;

    private FundSource $fund;

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $company = Company::query()->create([
            'name' => 'Cutoff', 'slug' => 'cutoff', 'status' => 'active', 'timezone' => 'UTC', 'owner_user_id' => $user->id,
        ]);
        $user->forceFill(['company_id' => $company->id])->save();
        Sanctum::actingAs($user, [], 'sanctum');
        $this->withHeaders(['X-Company-ID' => $company->id, 'X-Actor-ID' => (string) $user->id]);
        $this->fund = FundSource::query()->create([
            'company_id' => $company->id, 'name' => 'Fund', 'status' => 'active',
        ]);
        $account = fn ($type, $name) => Account::query()->create([
            'company_id' => $company->id, 'type' => $type, 'code' => $type,
            'name' => $name, 'is_posting' => true, 'status' => 'active',
        ]);
        $this->cash = $account('asset', 'Petty Cash');
        $this->sales = $account('revenue', 'Sales');
        $this->balanceIds = [$this->cash->id, $account('liability', 'Payable')->id, $account('equity', 'Capital')->id];
        $this->incomeIds = [$this->sales->id, $account('expense', 'Rent')->id];

        foreach ([
            ['2026-02-27 00:00:00', '1.01'],
            ['2026-02-28 00:00:00', '2.02'],
            ['2026-02-28', '3.03'],
            ['2026-03-01', '9.99'],
        ] as $i => [$day, $amount]) {
            $entry = JournalEntry::query()->create([
                'company_id' => $company->id, 'fund_source_id' => $this->fund->id,
                'entry_date' => substr($day, 0, 10), 'type' => 'general', 'status' => 'posted',
                'prefix' => 'JE', 'entry_number' => $i + 1, 'amount' => $amount,
            ]);
            $this->ids[] = $entry->id;
            // Force both SQLite storage forms and a tie-break order opposite to lexical DATE ordering.
            DB::table('journal_entries')->where('id', $entry->id)->update([
                'entry_date' => $day, 'created_at' => "2026-03-01 12:00:0$i",
            ]);
            foreach (['debit' => $this->cash, 'credit' => $this->sales] as $type => $account) {
                $entry->journalItems()->create(['account_id' => $account->id, 'type' => $type, 'amount' => $amount]);
            }
        }
    }

    public function test_ledger_uses_creation_order_within_the_cutoff_day(): void
    {
        $this->getJson('/api/v1/general-ledger/accounts?'.http_build_query(self::RANGE + ['accountIds' => [$this->cash->id]]))
            ->assertOk()->assertJsonPath('0.openingBalance', 1.01)->assertJsonPath('0.balance', 6.06)
            ->assertJsonPath('0.transactions.0.id', $this->ids[1])->assertJsonPath('0.transactions.0.date', self::DAY)
            ->assertJsonPath('0.transactions.1.id', $this->ids[2]);
    }

    public function test_trial_balance_includes_both_forms(): void
    {
        $rows = $this->getJson('/api/v1/trial-balance?date='.self::DAY)->assertOk()->json();
        $cash = collect($rows)->firstWhere('id', $this->cash->id);
        $this->assertSame(6.06, $cash['debit']);
        $this->assertSame(['2026-02-27', self::DAY, self::DAY], array_column($cash['transactions'], 'date'));
    }

    private function reports(): array
    {
        return [
            '/api/v1/trial-balance?date='.self::DAY,
            '/api/v1/general-ledger/accounts?'.http_build_query(self::RANGE + ['accountIds' => [$this->cash->id]]),
            '/api/v1/balance-sheet?'.http_build_query(['date' => self::DAY, 'accountIds' => $this->balanceIds]),
            '/api/v1/income-statement?'.http_build_query(self::RANGE + ['accountIds' => $this->incomeIds]),
            '/api/v1/cash-flow?'.http_build_query(self::RANGE),
            '/api/v1/accounting/dashboard?startDate=2026-02-01&date='.self::DAY.'&summaryOnly=1',
            "/api/v1/fund-sources/{$this->fund->id}/activity?date_from=2026-02-28&date_to=2026-02-28",
            "/api/v1/fund-sources/{$this->fund->id}/activity/accounts.csv?date_from=2026-02-28&date_to=2026-02-28",
            '/api/v1/trial-balance/download?date='.self::DAY.'&fileType=xlsx',
            '/api/v1/balance-sheet/download?'.http_build_query(['date' => self::DAY, 'accountIds' => $this->balanceIds, 'fileType' => 'pdf']),
            '/api/v1/income-statement/download?'.http_build_query(self::RANGE + ['accountIds' => $this->incomeIds, 'fileType' => 'csv']),
            self::OVERVIEW.self::FUND_DATES,
            self::OVERVIEW.'/download'.self::FUND_DATES,
            self::OVERVIEW.'/lines'.self::FUND_DATES."&fund_id={$this->fund->id}&account_id={$this->cash->id}&scope=period",
        ];
    }

    public function test_fund_overview_includes_both_cutoff_storage_forms_in_the_preview_drills_and_csv(): void
    {
        $browser = ['X-Browser-Session' => '1'];
        $report = $this->getJson(self::OVERVIEW.self::FUND_DATES, $browser)->assertOk()
            ->assertJsonPath('totals.opening', '1.01')->assertJsonPath('totals.operating', '5.05')
            ->assertJsonPath('totals.closing', '6.06')->assertHeader('X-Report-Version');
        $version = $report->headers->get('X-Report-Version');
        $headers = $browser + ['X-Report-Version' => $version];
        $lines = self::OVERVIEW.'/lines'.self::FUND_DATES."&fund_id={$this->fund->id}&account_id={$this->cash->id}";
        $csv = self::OVERVIEW.'/download'.self::FUND_DATES;
        foreach ([$lines.'&scope=period', $csv] as $url) {
            $this->getJson($url, $browser)->assertUnprocessable()->assertHeaderMissing('Content-Disposition');
            $this->getJson($url, $browser + ['X-Report-Version' => $version.', '.$version])
                ->assertConflict()->assertHeaderMissing('Content-Disposition');
        }
        $this->getJson($lines.'&scope=opening', $headers)->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.date', '2026-02-27')->assertJsonPath('data.0.debit', '1.01');
        $period = $this->getJson($lines.'&scope=period', $headers)->assertOk()->assertJsonPath('total', 2)
            ->assertHeader('X-Report-Version', $version)->json('data');
        $this->assertSame([self::DAY, self::DAY], array_column($period, 'date'));
        $this->assertEqualsCanonicalizing(['2.02', '3.03'], array_column($period, 'debit'));
        $this->getJson($lines.'&scope=closing', $headers)->assertOk()->assertJsonPath('total', 3);
        $this->assertStringContainsString(',1.01,5.05,0.00,5.05,6.06,', $this->getJson($csv, $headers)
            ->assertOk()->assertDownload()->assertHeader('X-Report-Version', $version)->streamedContent());

        // A changed posting identity invalidates even a numerically identical preview.
        DB::table('journal_entries')->where('id', $this->ids[1])->update(['entry_number' => 900]);
        $this->getJson($lines.'&scope=period', $headers)->assertConflict()->assertHeaderMissing('X-Report-Version');
        $this->getJson($csv, $headers)->assertConflict()->assertHeaderMissing('Content-Disposition');
    }

    public function test_browser_exports_require_the_submitted_version_but_older_unmarked_clients_can_download(): void
    {
        $routes = $this->reports();
        $browser = ['X-Browser-Session' => '1'];
        foreach ([6 => 7, 0 => 8, 2 => 9, 3 => 10] as $report => $export) {
            $version = $this->getJson($routes[$report], $browser)->assertOk()->headers->get('X-Report-Version');
            $this->getJson($routes[$export], $browser)->assertConflict()->assertHeaderMissing('Content-Disposition')
                ->assertHeaderMissing('X-Session-Changed')->assertHeaderMissing('X-Report-Version');
            $this->getJson($routes[$export], $browser + ['X-Report-Version' => $version.', '.$version])
                ->assertConflict()->assertHeaderMissing('Content-Disposition');
            $this->getJson($routes[$export], $browser + ['X-Report-Version' => $version])
                ->assertOk()->assertDownload()->assertHeader('X-Report-Version', $version);
            $this->getJson($routes[$export])->assertOk()->assertDownload();
        }
    }

    public function test_damaged_journal_amounts_withhold_affected_reports_and_downloads_before_aggregation(): void
    {
        $routes = $this->reports();
        $version = $this->getJson($routes[0])->assertOk()->headers->get('X-Report-Version');
        $bad = DB::getDriverName() === 'pgsql' ? 'NaN' : '2.024';
        $item = DB::table('journal_items')->where('journal_entry_id', $this->ids[1])->where('type', 'debit');
        $item->update(['amount' => $bad]);
        foreach ($routes as $path) {
            $this->getJson($path)->assertConflict()->assertJsonPath('code', 'financial_report_amount_review')
                ->assertHeaderMissing('X-Report-Version')->assertHeaderMissing('Content-Disposition')
                ->assertHeaderMissing('X-Session-Changed')->assertDontSee($this->ids[1])->assertDontSee($bad);
        }
        $this->getJson($routes[8], ['X-Report-Version' => $version])
            ->assertConflict()->assertJsonPath('code', 'financial_report_amount_review');
        $this->getJson('/api/v1/trial-balance?date=2026-02-27')->assertOk();
        $this->getJson("/api/v1/fund-sources/{$this->fund->id}/activity?date_from=2026-03-01")->assertOk();
        $other = FundSource::create(['company_id' => $this->cash->company_id, 'name' => 'Another', 'status' => 'active']);
        $this->getJson("/api/v1/fund-sources/$other->id/activity")->assertOk();
        $item->update(['amount' => '2.02']);
        $this->getJson($routes[0])->assertOk()->assertHeader('X-Report-Version', $version);
        $entry = DB::table('journal_entries')->where('id', $this->ids[1]);
        $entry->update(['amount' => $bad]);
        $this->getJson($routes[0].'&endDate=2026-02-27')->assertConflict()->assertJsonPath('code', 'financial_report_amount_review');
        foreach (['draft', 'void'] as $status) {
            $entry->update(['status' => $status]);
            $this->getJson($routes[0])->assertOk();
        }
    }

    public function test_foreign_counterpart_withholds_the_whole_posting_including_opening_balances(): void
    {
        $other = Company::query()->create([
            'name' => 'Private', 'slug' => 'private', 'owner_user_id' => User::factory()->create()->id,
            'status' => 'active', 'timezone' => 'UTC',
        ]);
        $foreign = Account::query()->create([
            'company_id' => $other->id, 'type' => 'revenue', 'code' => 'PRIVATE-4000',
            'name' => 'Private Revenue', 'is_posting' => true, 'status' => 'active',
        ]);
        $id = $this->ids[1];
        $credit = DB::table('journal_items')->where('journal_entry_id', $id)->where('type', 'credit');
        $this->assertSame(1, $credit->update(['account_id' => $foreign->id]));
        $this->getJson('/api/v1/trial-balance?date=2026-02-27')->assertOk();
        foreach ([...$this->reports(), '/api/v1/general-ledger/accounts?'.http_build_query([
            'startDate' => '2026-03-01', 'endDate' => '2026-03-31', 'accountIds' => [$this->cash->id],
        ])] as $path) {
            $this->getJson($path)->assertConflict()->assertJsonPath('code', 'financial_report_amount_review')
                ->assertHeaderMissing('Content-Disposition')->assertHeaderMissing('X-Report-Version')
                ->assertDontSee($foreign->id)->assertDontSee($foreign->name)->assertDontSee($id);
        }
        $this->getJson('/api/v1/journal-entries?amount_review=1&status=posted')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.amountReviewRequired', true)->assertDontSee($foreign->name)->assertDontSee($foreign->code);
        $detail = $this->getJson('/api/v1/journal-entries/'.$id)->assertOk()
            ->assertJsonPath('data.amountReviewRequired', true)->assertDontSee($foreign->id)
            ->assertDontSee($foreign->name)->assertDontSee($foreign->code);
        $this->assertNull(collect($detail->json('data.journalItems'))->sole('type', 'credit')['amount']);
        $credit->update(['account_id' => $this->sales->id]);
        $this->getJson($this->reports()[0])->assertOk();
    }

    public function test_posted_cent_imbalance_header_mismatch_and_missing_legs_withhold_only_affected_reports(): void
    {
        $id = $this->ids[1];
        $entry = DB::table('journal_entries')->where('id', $id);
        $credit = DB::table('journal_items')->where('journal_entry_id', $id)->where('type', 'credit');
        $routes = $this->reports();
        foreach (['credit', 'header', 'missing'] as $damage) {
            $credit->update(['amount' => $damage === 'credit' ? '2.01' : '2.02']);
            $entry->update(['amount' => $damage === 'header' ? '2.03' : '2.02']);
            if ($damage === 'missing') {
                $credit->delete();
            }
            foreach ($routes as $path) {
                $this->getJson($path)->assertConflict()->assertJsonPath('code', 'financial_report_amount_review')
                    ->assertHeaderMissing('X-Report-Version')->assertHeaderMissing('Content-Disposition')->assertDontSee($id);
            }
            $this->getJson('/api/v1/trial-balance?date=2026-02-27')->assertOk();
            $this->getJson('/api/v1/journal-entries?status=posted&amount_review=1')->assertOk()
                ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id)
                ->assertJsonPath('data.0.amountReviewRequired', true);
            $this->getJson('/api/v1/journal-entries/'.$id)->assertOk()->assertJsonPath('data.amountReviewRequired', true);
            $this->patchJson("/api/v1/journal-entries/$id/void")->assertUnprocessable()->assertJsonValidationErrors('amount');
        }
    }

    public function test_amount_review_includes_the_later_cash_flow_comparison_only_when_requested(): void
    {
        DB::table('journal_items')->where('journal_entry_id', $this->ids[3])->update(['amount' => 0]);
        $cashFlow = '/api/v1/cash-flow?'.http_build_query(self::RANGE);
        $this->getJson($cashFlow)->assertOk();
        $this->getJson($cashFlow.'&compareEnabled=true&comparisonMode=custom&comparisonStartDate=2026-03-01&comparisonEndDate=2026-03-01')
            ->assertConflict()->assertJsonPath('code', 'financial_report_amount_review');
    }

    public function test_undatable_posted_journal_withholds_all_period_reports_and_exports_but_preserves_review_access(): void
    {
        $routes = $this->reports();
        $trial = $routes[0];
        $version = $this->getJson($trial)->assertOk()->headers->get('X-Report-Version');
        $entry = DB::table('journal_entries')->where('id', $this->ids[3]);
        $badDays = DB::getDriverName() === 'pgsql'
            ? ['-infinity', 'infinity', '10000-01-01', '0001-01-01 BC']
            : ['2026-02-30', '2026-02-28 13:00:00', '0000-01-01', 'n/a'];
        foreach ($badDays as $bad) {
            $entry->update(['entry_date' => $bad, 'status' => 'posted']);
            foreach ($routes as $path) {
                $this->getJson($path)->assertConflict()->assertJsonPath('code', 'financial_report_date_review')
                    ->assertHeaderMissing('X-Report-Version')->assertHeaderMissing('Content-Disposition')
                    ->assertDontSee($this->ids[3])->assertDontSee($bad);
            }
            $this->getJson('/api/v1/trial-balance/download?date='.self::DAY.'&fileType=csv', ['X-Report-Version' => $version])
                ->assertConflict()->assertJsonPath('code', 'financial_report_date_review');
            $this->getJson('/api/v1/journal-entries/'.$this->ids[3])->assertOk()
                ->assertJsonPath('data.date', null)->assertJsonPath('data.dateReviewRequired', true);
        }
        // Draft/void and another company's history do not enter the company's posted ledger.
        $entry->update(['status' => 'draft']);
        $this->getJson($trial)->assertOk()->assertHeader('X-Report-Version', $version);
        $entry->update(['status' => 'void']);
        $this->getJson($trial)->assertOk()->assertHeader('X-Report-Version', $version);
        $other = Company::query()->create([
            'name' => 'Other', 'slug' => 'other', 'status' => 'active', 'timezone' => 'UTC',
            'owner_user_id' => User::factory()->create()->id,
        ]);
        $entry->update(['company_id' => $other->id, 'status' => 'posted']);
        $this->getJson($trial)->assertOk()->assertHeader('X-Report-Version', $version);
    }

    public function test_balance_sheet_includes_matching_earnings(): void
    {
        $this->getJson('/api/v1/balance-sheet?'.http_build_query(['date' => self::DAY, 'accountIds' => $this->balanceIds]))
            ->assertOk()->assertJsonPath('totalAssets.0', '6.06')->assertJsonPath('totalLiabilitiesEquities.0', '6.06');
    }

    public function test_income_includes_only_cutoff_day(): void
    {
        $rows = $this->getJson('/api/v1/income-statement?'.http_build_query(self::RANGE + ['accountIds' => $this->incomeIds]))
            ->assertOk()->assertJsonPath('netTotal.0', '5.05')->json('accounts');
        $this->assertSame(self::DAY, collect($rows)->firstWhere('id', $this->sales->id)['transactions'][0]['date']);
    }

    public function test_cash_flow_reconciles_to_ledger(): void
    {
        $this->getJson('/api/v1/cash-flow?'.http_build_query(self::RANGE))
            ->assertOk()->assertJsonPath('openingBalance', 1.01)->assertJsonPath('endingBalance', 6.06)
            ->assertJsonPath('operatingTotal', 5.05)->assertJsonPath('reconciliationDifference', 0)
            ->assertJsonPath('items.0.transactions.0.date', self::DAY);
    }

    public function test_dashboard_matches_cash(): void
    {
        $this->getJson('/api/v1/accounting/dashboard?startDate=2026-02-01&date=2026-02-28&summaryOnly=1')
            ->assertOk()->assertJsonPath('months.5.cashBalance', '6.06');
    }

    public function test_fund_activity_matches_period(): void
    {
        $other = FundSource::create(['company_id' => $this->cash->company_id, 'name' => 'Independent', 'status' => 'active']);
        DB::table('journal_entries')->where('id', $this->ids[3])->update([
            'fund_source_id' => $other->id, 'entry_date' => DB::getDriverName() === 'pgsql' ? '-infinity' : '2026-02-30',
        ]);
        $range = '?date_from=2026-02-28&date_to=2026-02-28';
        $path = "/api/v1/fund-sources/{$this->fund->id}/activity";
        $this->getJson($path.$range)
            ->assertOk()->assertJsonPath('totals.debit', 5.05)->assertJsonPath('lines.data.0.entryId', $this->ids[1]);
        $this->getJson($path.'/accounts.csv'.$range)->assertOk()->assertHeader('Content-Disposition');
        $this->getJson("/api/v1/fund-sources/$other->id/activity".$range)
            ->assertConflict()->assertJsonPath('code', 'financial_report_date_review');
        $this->getJson('/api/v1/journal-entries?date_review=1&status=posted')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->ids[3])->assertJsonPath('data.0.date', null);
        $this->getJson('/api/v1/journal-entries?date_review=0&status=posted')->assertOk()->assertJsonPath('meta.total', 4);
    }

    public function test_activity_and_its_export_keep_the_same_currency_qualification(): void
    {
        $activity = "/api/v1/fund-sources/{$this->fund->id}/activity";
        $range = '?date_from=2026-02-28&date_to=2026-02-28';
        $old = $this->getJson($activity.'?date_from=2026-02-27&date_to=2026-02-27')->assertOk()
            ->headers->get('X-Report-Version');
        $response = $this->getJson($activity.$range)->assertOk()->assertHeader('X-Report-Currency-Review');
        $warning = $response->headers->get('X-Report-Currency-Review');
        $this->assertStringContainsString('without conversion', $warning);
        $this->getJson($activity.'/accounts.csv'.$range, ['X-Report-Version' => $old])
            ->assertConflict()->assertHeaderMissing('Content-Disposition');
        $this->assertStringContainsString($warning, $this->getJson($activity.'/accounts.csv'.$range, [
            'X-Report-Version' => $response->headers->get('X-Report-Version'),
        ])
            ->assertOk()->streamedContent());
    }
}
