<?php

namespace Modules\Accounting\Tests\Feature;

use Maatwebsite\Excel\Facades\Excel;
use Modules\Accounting\Exports\BalanceSheetExport;
use Modules\Accounting\Exports\IncomeStatementExport;
use Modules\Accounting\Exports\TrialBalanceExport;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ExportAmountPrecisionTest extends TestCase
{
    private const CURRENT = '100000000000000.01';

    private const PRIOR = '-100000000000000.02';

    private const LIMIT = '10000000000000.00';

    public static function reports(): array
    {
        // Occurrences include account rows, historical columns, totals and earnings.
        return [
            'trial' => ['trial-balance', 2, 2],
            'balance' => ['balance-sheet', 11, 11],
            'income' => ['income-statement', 5, 5],
        ];
    }

    private function export(string $report, string $type): TrialBalanceExport|BalanceSheetExport|IncomeStatementExport
    {
        $labels = ['Current', 'Prior', 'Earlier', 'Oldest'];
        $values = [self::CURRENT, self::PRIOR, self::LIMIT, '1234.56'];
        $accounts = [[
            'name' => 'Example', 'coreType' => 'asset', 'balance' => self::CURRENT,
            'previousBalances' => array_slice($values, 1),
        ]];

        return match ($report) {
            'trial-balance' => new TrialBalanceExport($type, 'Company', 'Current', [
                ['name' => 'Example', 'type' => 'asset', 'debit' => self::CURRENT, 'credit' => '0.00'],
                ['name' => 'Other', 'type' => 'asset', 'debit' => self::LIMIT, 'credit' => '1234.56'],
                ['name' => 'Negative', 'type' => 'asset', 'debit' => '0.00', 'credit' => self::PRIOR],
            ], [], [], [], [], self::CURRENT, self::PRIOR),
            'balance-sheet' => new BalanceSheetExport($type, 'Company', 'Current', $labels,
                $accounts, [], [], [], [], $values, $values, $values, $values, $values, $values, $values, $values,
                [[
                    'date' => '2026-03-31', 'fiscalYearStart' => '2026-01-01',
                    'currentEarnings' => self::CURRENT, 'reportedEquity' => self::PRIOR,
                    'unclosedPriorEarnings' => self::PRIOR, 'equityIncludingUnclosedPrior' => self::CURRENT,
                ]], true),
            'income-statement' => new IncomeStatementExport($type, 'Company', $labels,
                $accounts, $accounts, $values, $values, $values),
        };
    }

    #[DataProvider('reports')]
    public function test_xlsx_keeps_exact_text_and_ordinary_numeric_cells(string $report, int $current, int $prior): void
    {
        $path = tempnam(sys_get_temp_dir(), 'precision');
        try {
            file_put_contents($path, Excel::raw($this->export($report, 'xlsx'), 'Xlsx'));
            $book = IOFactory::createReader('Xlsx')->load($path);
            $sheet = $book->getActiveSheet();
            $counts = [self::CURRENT => 0, self::PRIOR => 0, self::LIMIT => 0];
            $ordinary = 0;
            foreach ($sheet->getCoordinates() as $coordinate) {
                $cell = $sheet->getCell($coordinate);
                $value = $cell->getValue();
                if (is_string($value) && isset($counts[$value])) {
                    $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                    $counts[$value]++;
                } elseif ($value === 1234.56) {
                    $this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
                    $this->assertSame('1,234.56', $cell->getFormattedValue());
                    $ordinary++;
                }
            }
            $this->assertSame($current, $counts[self::CURRENT]);
            $this->assertSame($prior, $counts[self::PRIOR]);
            $this->assertGreaterThan(0, $counts[self::LIMIT]);
            $this->assertGreaterThan(0, $ordinary);
        } finally {
            if (isset($book)) {
                $book->disconnectWorksheets();
            }
            unlink($path);
        }
    }

    #[DataProvider('reports')]
    public function test_csv_keeps_raw_decimals(string $report, int $current, int $prior): void
    {
        $csv = Excel::raw($this->export($report, 'csv'), 'Csv');
        $this->assertSame($current, substr_count($csv, self::CURRENT));
        $this->assertSame($prior, substr_count($csv, self::PRIOR));
        $this->assertStringContainsString(self::LIMIT, $csv);
    }

    #[DataProvider('reports')]
    public function test_pdf_groups_exact_ledger_units_without_assigning_a_currency(string $report, int $current, int $prior): void
    {
        $data = $this->export($report, 'xlsx')->view()->getData();
        $html = view("accounting::$report.pdf", $data)->render();
        $this->assertStringNotContainsString('₱', $html);
        $this->assertSame($current, substr_count($html, '100,000,000,000,000.01'));
        $this->assertSame($prior, substr_count($html, '(100,000,000,000,000.02)'));
        $this->assertStringContainsString('1,234.56', $html);
    }
}
