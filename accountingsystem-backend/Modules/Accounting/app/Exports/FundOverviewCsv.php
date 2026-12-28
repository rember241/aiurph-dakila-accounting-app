<?php

namespace Modules\Accounting\Exports;

use Symfony\Component\HttpFoundation\StreamedResponse;

final class FundOverviewCsv
{
    public function download(array $period, array $report): StreamedResponse
    {
        return response()->streamDownload(function () use ($period, $report) {
            $out = fopen('php://output', 'wb');
            $write = static fn (array $row) => fputcsv($out, $row, ',', '"', '', "\r\n");
            $write([
                'Fund', 'From', 'To', 'Currency', 'Opening', 'Operating result',
                'Other (includes transfers)', 'Change', 'Closing', 'Fund issues', 'Report issues',
            ]);

            $rows = $report['funds'];
            if ($report['unassigned'] !== null) {
                $rows[] = $report['unassigned'];
            }
            $currency = $this->text($report['currency'] ?? '');
            $issues = $this->text(implode('; ', $report['issues']));
            foreach ($rows as $fund) {
                $write([
                    $this->text($fund['name']), $period['date_from'], $period['date_to'], $currency,
                    $fund['opening'], $fund['operating'], $fund['other'], $fund['change'], $fund['closing'],
                    $this->text(implode('; ', $fund['issues'])), $issues,
                ]);
            }
            fclose($out);
        }, 'fund-overview.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function text(string $value): string
    {
        // Spreadsheet applications can evaluate formulas even in quoted CSV cells.
        return preg_match('/^[\p{Z}\p{C}]*[=+@\-\t\r\n＝＋＠－]/u', $value) ? "'".$value : $value;
    }
}
