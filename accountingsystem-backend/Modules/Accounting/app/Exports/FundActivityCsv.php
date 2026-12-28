<?php

namespace Modules\Accounting\Exports;

use Symfony\Component\HttpFoundation\StreamedResponse;

final class FundActivityCsv
{
    public function download(string $fund, array $period, array $accounts, ?string $currencyReview = null): StreamedResponse
    {
        return response()->streamDownload(function () use ($fund, $period, $accounts, $currencyReview) {
            $out = fopen('php://output', 'wb');
            $write = static fn (array $row) => fputcsv($out, $row, ',', '"', '', "\r\n");
            $write(['Posted fund activity', 'From', 'To', 'Account code', 'Account name', 'Debit', 'Credit',
                ...($currencyReview ? ['Currency review'] : [])]);
            foreach ($accounts as $account) {
                $write([
                    $this->text($fund), $period['date_from'], $period['date_to'],
                    $this->text($account['code']), $this->text($account['name']),
                    $account['debit'], $account['credit'],
                    ...($currencyReview ? [$currencyReview] : []),
                ]);
            }
            fclose($out);
        }, 'fund-activity-by-account.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function text(string $value): string
    {
        // CSV quoting alone does not stop spreadsheet formula evaluation.
        return preg_match('/^[\p{Z}\p{C}]*[=+@\-\t\r\n＝＋＠－]/u', $value) ? "'".$value : $value;
    }
}
