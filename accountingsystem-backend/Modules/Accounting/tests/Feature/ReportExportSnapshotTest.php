<?php

namespace Modules\Accounting\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\ChartOfAccounts\Account;
use Modules\Accounting\Models\FundSources\FundSource;
use Modules\Accounting\Models\JournalEntries\JournalEntry;
use Modules\Accounting\Models\PeriodManagement\FiscalYear;
use Modules\Users\Models\Company;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class ReportExportSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private FundSource $fund;

    private array $ids = [];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        Sanctum::actingAs($user, [], 'sanctum');
        $this->company = Company::query()->create([
            'name' => '=1+2', 'slug' => 'snapshot', 'status' => 'active', 'timezone' => 'UTC', 'owner_user_id' => $user->id,
        ]);
        $user->forceFill(['company_id' => $this->company->id])->save();
        $this->withHeaders(['X-Company-ID' => $this->company->id]);
        $this->fund = FundSource::query()->create([
            'company_id' => $this->company->id, 'name' => 'Fund', 'status' => 'active',
        ]);
        FiscalYear::query()->create([
            'company_id' => $this->company->id, 'code' => 'FY26', 'name' => 'Report year',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open', 'is_current' => true,
        ]);
        foreach (['asset', 'liability', 'equity', 'revenue', 'expense', 'asset', 'expense'] as $index => $type) {
            $this->ids[] = Account::query()->create([
                'company_id' => $this->company->id, 'type' => $type, 'code' => "A$index",
                'name' => match ($index) {
                    0 => '=1+3', 3 => '+1+4', default => "Account $index"
                },
                'is_posting' => true, 'status' => 'active',
            ])->id;
        }
        $this->sale('2025-12-31', '3.20');
        $this->sale('2026-02-28', '7.10');
        $this->sale('2026-03-01', '99.99');
    }

    private function sale(string $date, string $amount): void
    {
        $entry = JournalEntry::query()->create([
            'company_id' => $this->company->id, 'fund_source_id' => $this->fund->id,
            'entry_date' => $date, 'type' => 'general', 'status' => 'posted',
            'prefix' => 'JE', 'entry_number' => ++$this->sequence, 'amount' => $amount,
        ]);
        foreach (['debit' => 0, 'credit' => 3] as $type => $index) {
            $entry->journalItems()->create(['account_id' => $this->ids[$index], 'type' => $type, 'amount' => $amount]);
        }
    }

    private function reports(): array
    {
        return [
            'balance-sheet' => [
                'accountIds' => array_slice($this->ids, 0, 3), 'date' => '2026-02-28',
                'compareWith' => 'specific', 'compareDate' => '2025-12-31',
            ],
            'income-statement' => [
                'accountIds' => array_slice($this->ids, 3, 2), 'startDate' => '2026-02-01', 'endDate' => '2026-02-28',
            ],
            'trial-balance' => ['date' => '2026-02-28'],
        ];
    }

    public function test_exports_use_submitted_amounts_scope_cutoff_and_safe_labels(): void
    {
        $this->checkExports(false);
    }

    public function test_confirmation_changes_versions_and_labels_without_changing_amounts(): void
    {
        $versions = [];
        foreach ($this->reports() as $name => $filters) {
            $versions[$name] = $this->getJson("/api/v1/$name?".http_build_query($filters))
                ->assertOk()->assertHeader('X-Report-Currency-Status', 'unconfirmed')->headers->get('X-Report-Version');
        }
        $url = '/api/v1/accounting/ledger-currency';
        $review = $this->getJson($url)->assertOk()->json('data.version');
        $this->patchJson($url, ['code' => 'PHP', 'confirmed' => true, 'qualified_review' => true], [
            'X-Ledger-Version' => $review, 'X-Actor-ID' => (string) $this->company->owner_user_id,
        ])->assertOk();
        foreach ($this->reports() as $name => $filters) {
            $this->get("/api/v1/$name/download?".http_build_query($filters + ['fileType' => 'csv']),
                ['X-Report-Version' => $versions[$name]])->assertConflict()->assertHeaderMissing('Content-Disposition');
        }
        $this->checkExports(true);
    }

    private function checkExports(bool $confirmed): void
    {
        foreach ($this->reports() as $name => $filters) {
            $url = "/api/v1/$name";
            $generated = $this->getJson($url.'?'.http_build_query($filters))->assertOk();
            if ($confirmed) {
                $generated->assertHeader('X-Report-Currency-Status', 'confirmed')
                    ->assertHeader('X-Report-Currency-Code', 'PHP')->assertHeaderMissing('X-Report-Currency-Review');
            }
            $version = $generated->headers->get('X-Report-Version');
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $version);
            $this->getJson($url.'?'.http_build_query($filters))->assertHeader('X-Report-Version', $version);
            $amount = match ($name) {
                'income-statement' => $generated->json('netTotal.0'),
                'balance-sheet' => $generated->json('totalAssets.0'),
                'trial-balance' => number_format(array_sum(array_column($generated->json(), 'debit')), 2),
            };
            $this->assertSame($name === 'income-statement' ? '7.10' : '10.30', $amount);
            $pdfData = [];
            View::composer("accounting::$name.pdf", function ($view) use (&$pdfData) {
                $pdfData = $view->getData();
            });
            foreach (['csv', 'xlsx', 'pdf'] as $format) {
                $download = $this->get($url.'/download?'.http_build_query($filters + ['fileType' => $format]),
                    ['X-Report-Version' => $version])->assertOk()->assertDownload()->assertHeader('X-Report-Version', $version);
                if ($format === 'pdf') {
                    $this->assertStringStartsWith('%PDF', $download->getContent());
                    $text = strip_tags(view("accounting::$name.pdf", $pdfData)->render());
                } else {
                    $path = $download->baseResponse->getFile()->getPathname();
                    $label = $name === 'income-statement' ? '+1+4' : '=1+3';
                    if ($format === 'csv') {
                        $text = file_get_contents($path);
                        $this->assertStringContainsString("'".$label, $text);
                    } else {
                        $book = IOFactory::createReader('Xlsx')->load($path);
                        $sheet = $book->getActiveSheet();
                        foreach ($sheet->getCoordinates() as $coordinate) {
                            $this->assertFalse($sheet->getCell($coordinate)->isFormula());
                        }
                        $text = collect($sheet->toArray(null, false, true))->flatten()->implode(' ');
                        $this->assertStringContainsString($label, $text);
                        $book->disconnectWorksheets();
                    }
                }
                $this->assertStringContainsString($amount, $text);
                $this->assertStringContainsString($confirmed ? 'Amounts in PHP' : $generated->headers->get('X-Report-Currency-Review'), preg_replace('/\s+/', ' ', $text));
                if ($confirmed) {
                    $this->assertStringNotContainsString('ledger units', $text);
                }
                $this->assertStringNotContainsString('99.99', $text);
                $this->assertMatchesRegularExpression('/2026-02-28|Feb(?:ruary)? 28, 2026/', $text);
                if ($name !== 'trial-balance') {
                    $this->assertStringContainsString('Partial - selected accounts', $text);
                }
                if ($name === 'balance-sheet') {
                    $this->assertStringContainsString('Unclosed prior earnings are not added', $text);
                    $this->assertStringContainsString('Unavailable', $text);
                    $this->assertStringContainsString('3.20', $text);
                    $this->assertStringContainsString('7.10', $text);
                }
            }
        }
    }

    public function test_same_totals_with_changed_filters_and_new_postings_refuse_export(): void
    {
        $versions = [];
        foreach ($this->reports() as $name => $filters) {
            $url = "/api/v1/$name";
            $versions[$name] = $this->getJson($url.'?'.http_build_query($filters))->assertOk()->headers->get('X-Report-Version');
            if ($name === 'trial-balance') {
                $filters['date'] = '2026-02-27';
            } else {
                $filters['accountIds'][] = $this->ids[$name === 'balance-sheet' ? 5 : 6];
            }
            $this->get($url.'/download?'.http_build_query($filters + ['fileType' => 'csv']),
                ['X-Report-Version' => $versions[$name]])->assertConflict();
        }
        $this->sale('2026-02-28', '0.01');
        foreach ($this->reports() as $name => $filters) {
            foreach (['csv', 'xlsx', 'pdf'] as $format) {
                $this->get("/api/v1/$name/download?".http_build_query($filters + ['fileType' => $format]),
                    ['X-Report-Version' => $versions[$name]])->assertConflict()->assertHeaderMissing('Content-Disposition');
            }
        }
    }

    public function test_empty_trial_balance_is_bound_to_company_even_with_identical_name_and_rows(): void
    {
        $url = '/api/v1/trial-balance';
        $date = 'date=2024-01-01';
        $version = $this->getJson("$url?$date")->assertOk()->assertExactJson([])->headers->get('X-Report-Version');
        $user = User::factory()->create();
        $other = Company::query()->create([
            'name' => $this->company->name, 'slug' => 'other', 'status' => 'active', 'timezone' => 'UTC', 'owner_user_id' => $user->id,
        ]);
        $user->forceFill(['company_id' => $other->id])->save();
        Sanctum::actingAs($user, [], 'sanctum');
        $this->withHeaders(['X-Company-ID' => $other->id]);
        $this->getJson("$url?date=2026-02-28")->assertOk()->assertExactJson([])
            ->assertHeader('X-Report-Currency-Status', 'unconfirmed')
            ->assertHeaderMissing('X-Report-Currency-Code')
            ->assertHeader('X-Report-Currency-Review', 'Currency has not been confirmed. Amounts are shown in ledger units without conversion.');
        $this->getJson("$url?$date")->assertOk()->assertExactJson([]);
        $this->get("$url/download?$date&fileType=csv", ['X-Report-Version' => $version])->assertConflict();
        $this->get("$url/download?$date&fileType=csv")->assertOk()->assertDownload();
    }
}
