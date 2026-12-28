<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Users\Models\Company;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class ReportBatchReadTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private FundSource $fund;

    private int $number = 0;

    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');
        $this->company = $this->company($user, 'reports');
        $user->forceFill(['company_id' => $this->company->id])->save();
        $this->withHeaders(['X-Company-ID' => $this->company->id]);
        $this->fund = FundSource::query()->create([
            'company_id' => $this->company->id, 'name' => 'Fund', 'status' => 'active',
        ]);
        foreach (['asset', 'liability', 'equity', 'revenue', 'expense'] as $type) {
            $this->accounts[$type] = $this->account($type, $type);
        }
    }

    public function test_http_query_counts_stay_flat_and_histories_are_scoped_and_cent_exact(): void
    {
        $this->freezeTime();
        $a = $this->accounts;
        $this->entry($a['asset'], $a['equity'], '0.10', '2026-01-15');
        $first = $this->entry($a['asset'], $a['revenue'], '0.20');
        $second = $this->entry($a['asset'], $a['revenue'], '0.13');
        $this->entry($a['asset'], $a['revenue'], '90.00', '2026-03-10');
        $this->entry($a['asset'], $a['revenue'], '80.00', status: 'draft');
        $a['asset']->update(['status' => 'inactive']);
        $other = $this->company(User::factory()->create(), 'foreign');
        $foreign = $this->account('asset', 'foreign', $other);
        $foreignSale = $this->account('revenue', 'foreign-sale', $other);
        $foreignFund = FundSource::query()->create([
            'company_id' => $other->id, 'name' => 'Other fund', 'status' => 'active',
        ]);
        $this->entry($foreign, $foreignSale, '70.00', fund: $foreignFund);
        $this->getJson('/api/v1/general-ledger/accounts?'.http_build_query([
            'accountIds' => [$a['asset']->id, $foreign->id], 'startDate' => '2026-02-01', 'endDate' => '2026-02-28',
        ]))->assertUnprocessable()->assertJsonValidationErrors('accountIds.1');

        $this->reports(); // Warm middleware and lazy providers before measuring.
        [$small, $reports] = $this->reports();
        $ids = [$first->id, $second->id];
        sort($ids);
        $gl = collect($reports['general-ledger/accounts'])->firstWhere('id', $a['asset']->id);
        $this->assertSame(0.1, $gl['openingBalance']);
        $this->assertSame(0.33, $gl['debit']);
        $this->assertSame(0.43, $gl['balance']);
        $this->assertSame($ids, array_column($gl['transactions'], 'id'));
        $this->assertSame($ids[0] === $first->id ? 0.30 : 0.23, $gl['transactions'][0]['balance']);
        $this->assertSame(0.43, $gl['transactions'][1]['balance']);
        $trial = collect($reports['trial-balance'])->firstWhere('id', $a['asset']->id);
        $this->assertSame(0.43, $trial['debit']);
        $this->assertNotContains($foreign->id, array_column($reports['trial-balance'], 'id'));
        $this->assertSame(0.43, $trial['transactions'][2]['balance']);
        $this->assertSame($ids, array_slice(array_column($trial['transactions'], 'id'), 1));
        $this->assertSame(['0.43'], $reports['balance-sheet']['totalAssets']);
        $this->assertSame(['0.43'], $reports['balance-sheet']['totalLiabilitiesEquities']);
        $this->assertSame(['0.33'], $reports['income-statement']['netTotal']);
        $this->assertSame($ids, array_column($reports['income-statement']['accounts'][0]['transactions'], 'id'));

        for ($i = 1; $i <= 12; $i++) {
            $asset = $this->accounts["asset$i"] = $this->account('asset', "asset$i");
            $sale = $this->accounts["sale$i"] = $this->account('revenue', "sale$i");
            $this->entry($asset, $sale, '0.01');
        }
        [$large, $reports] = $this->reports();
        $this->assertSame($small, $large);
        $this->assertSame(['0.55'], $reports['balance-sheet']['totalAssets']);
        $this->assertSame(['0.45'], $reports['income-statement']['netTotal']);
        $this->assertCount(29, $reports['general-ledger/accounts']);
    }

    public function test_unclassified_contra_and_liability_postings_reconcile_by_core_type(): void
    {
        $a = $this->accounts;
        $contra = $this->accounts['discount'] = $this->account('revenue', 'discount');
        $contra->forceFill(['is_contra' => true])->save();
        $this->entry($a['asset'], $a['revenue'], '100.21');
        $this->entry($contra, $a['asset'], '0.12');
        $this->entry($a['asset'], $a['liability'], '0.03');
        [, $reports] = $this->reports();
        $this->assertSame(['100.09'], $reports['income-statement']['netTotal']);
        $this->getJson('/api/v1/accounting/dashboard?startDate=2026-02-01&date=2026-02-28&summaryOnly=1')
            ->assertOk()->assertJsonPath('months.5.totalIncome', '100.09')
            ->assertJsonPath('months.5.netProfit', '100.09')->assertJsonCount(1, 'rankings.totalIncome')
            ->assertJsonPath('rankings.totalIncome.0.amount', '100.21');
        $this->assertSame(['0.03'], $reports['balance-sheet']['totalLiabilities']);
        $this->assertSame(['100.12'], $reports['balance-sheet']['totalAssets']);
        $this->assertSame(['100.12'], $reports['balance-sheet']['totalLiabilitiesEquities']);
    }

    public function test_filtered_exports_identify_partial_scope_without_loading_history(): void
    {
        $a = $this->accounts;
        $this->entry($a['asset'], $a['revenue'], '0.10');
        $this->entry($a['asset'], $a['revenue'], '0.20');
        $this->entry($a['revenue'], $a['equity'], '0.30')->update(['type' => 'closing']);
        $this->account('asset', 'omitted-asset');
        $this->account('expense', 'omitted-expense');
        $pdfHeadings = [];
        View::composer(['accounting::balance-sheet.pdf', 'accounting::income-statement.pdf'], function ($view) use (&$pdfHeadings) {
            $data = $view->getData();
            $pdfHeadings[] = $data['dateText'] ?? $data['labels'][0];
        });
        foreach ($this->filters() as $name => $filters) {
            if ($name === 'general-ledger/accounts') {
                continue;
            }
            foreach (['csv' => 'Csv', 'xlsx' => 'Xlsx', 'pdf' => null] as $file => $reader) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                try {
                    $download = $this->get("/api/v1/$name/download?".http_build_query($filters + ['fileType' => $file]))
                        ->assertOk()->assertDownload();
                    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
                } finally {
                    DB::disableQueryLog();
                }
                $this->assertStringContainsString('journal_items', $queries);
                $this->assertStringNotContainsString('line_id', $queries);
                if ($reader === null) {
                    $this->assertStringStartsWith('%PDF', $download->getContent());

                    continue;
                }
                $book = IOFactory::createReader($reader)->load($download->baseResponse->getFile()->getPathname());
                $rows = collect($book->getActiveSheet()->toArray(null, true, false));
                $book->disconnectWorksheets();
                $this->assertStringNotContainsString('₱', $rows->flatten()->implode(' '));
                $this->assertStringContainsString('ledger units', $rows->flatten()->implode(' '));
                if ($name !== 'trial-balance') {
                    $this->assertStringContainsString('Partial - selected accounts', $rows->flatten()->implode(' '));
                }
                $row = $rows->first(fn ($row) => $row[0] === ($name === 'income-statement' ? 'revenue' : 'asset'));
                $this->assertContains(0.3, array_map('floatval', $row));
            }
        }
        $this->assertCount(2, $pdfHeadings);
        foreach ($pdfHeadings as $heading) {
            $this->assertStringContainsString('Partial - selected accounts', $heading);
        }
    }

    private function reports(): array
    {
        $counts = $reports = [];
        foreach ($this->filters() as $name => $filters) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $reports[$name] = $this->getJson("/api/v1/$name?".http_build_query($filters))->assertOk()->json();
                $counts[$name] = count(DB::getQueryLog());
                $this->assertGreaterThan(0, $counts[$name]);
            } finally {
                DB::disableQueryLog();
            }
        }

        return [$counts, $reports];
    }

    private function filters(): array
    {
        $accounts = collect($this->accounts);
        $range = ['startDate' => '2026-02-01', 'endDate' => '2026-02-28'];
        $date = ['date' => $range['endDate']];

        return [
            'general-ledger/accounts' => $range + ['accountIds' => $accounts->pluck('id')->all()],
            'trial-balance' => $date,
            'balance-sheet' => $date + ['accountIds' => $accounts->whereIn('type', ['asset', 'liability', 'equity'])->pluck('id')->all()],
            'income-statement' => $range + ['accountIds' => $accounts->whereIn('type', ['revenue', 'expense'])->pluck('id')->all()],
        ];
    }

    private function company(User $user, string $slug): Company
    {
        return Company::query()->create([
            'name' => $slug, 'slug' => $slug, 'status' => 'active', 'timezone' => 'UTC', 'owner_user_id' => $user->id,
        ]);
    }

    private function account(string $type, string $name, ?Company $company = null): Account
    {
        return Account::query()->create([
            'company_id' => ($company ?? $this->company)->id, 'type' => $type,
            'code' => $name, 'name' => $name, 'is_posting' => true, 'status' => 'active',
        ]);
    }

    private function entry(
        Account $debit,
        Account $credit,
        string $amount,
        string $date = '2026-02-10',
        string $status = 'posted',
        ?FundSource $fund = null,
    ): JournalEntry {
        $entry = JournalEntry::query()->create([
            'company_id' => $debit->company_id, 'fund_source_id' => ($fund ?? $this->fund)->id,
            'entry_date' => $date, 'type' => 'general', 'status' => $status,
            'prefix' => 'JE', 'entry_number' => ++$this->number, 'amount' => $amount,
        ]);
        foreach (['debit' => $debit, 'credit' => $credit] as $type => $account) {
            $entry->journalItems()->create(['account_id' => $account->id, 'type' => $type, 'amount' => $amount]);
        }

        return $entry;
    }
}
