@use('Modules\Accounting\Exports\ExportAmount')
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Balance Sheet Report</title>
    <style>
        @page { margin: 72pt 28pt 38pt; }
        body, h3, p { margin: 0; }
        body { font: 9pt 'DejaVu Sans', sans-serif; line-height: 1.2; }
        header { position: fixed; top: -57pt; left: 0; right: 0; text-align: center; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12pt; }
        thead { display: table-header-group; }
        th, td { padding: 1.5pt 4pt; text-align: right; }
        th { background: black; color: white; }
        th:first-child, td:first-child { text-align: left; }
        td:not(:first-child) { white-space: nowrap; }
        .amount { width: 23%; }
        .statement td:first-child { overflow-wrap: anywhere; }
        .account { padding-left: 12pt; }
        .group { background: #eee; font-weight: bold; page-break-after: avoid; }
        .subtotal, .total { font-weight: bold; page-break-before: avoid; }
        .subtotal td, .total td { border-top: 0.6pt solid black; }
        .total td { border-bottom: 1.2pt solid black; background: #eee; }
        .earnings { page-break-inside: avoid; }
        .earnings table { font-size: {{ count($labels) >= 3 ? 9 : 7.5 }}pt; margin-bottom: 4pt; }
        .earnings td { white-space: nowrap; border-bottom: 0.5pt solid #bbb; }
        .earnings td[colspan] { white-space: normal; border: none; }
        .earnings th:nth-child(2), .earnings td:nth-child(2) { text-align: left; }
    </style>
</head>
<body>
    <header>
        <h3>{{ $companyName }}</h3>
        <p>Balance Sheet Report</p>
        <p>{{ $dateText }}</p>
    </header>
    @php
        $sections = [
            ['ASSETS', [
                ['Current Assets', $currentAssets, $totalCurrentAssets],
                ['Non-current Assets', $nonCurrentAssets, $totalNonCurrentAssets],
            ], 'Total Assets', $totalAssets],
            ['LIABILITIES', [
                ['Current Liabilities', $currentLiabilities, $totalCurrentLiabilities],
                ['Non-current Liabilities', $nonCurrentLiabilities, $totalNonCurrentLiabilities],
            ], 'Total Liabilities', $totalLiabilities],
            ['EQUITIES', [
                ['Equities', $equityAccounts, $totalEquities],
            ], 'Total Liabilities + Equity', $totalLiabilitiesEquities],
        ];
    @endphp
    {{-- Keep original column indices so each page uses the matching account and total values. --}}
    @foreach(array_chunk($labels, 3, true) as $columns)
        <div @if(!$loop->first) style="page-break-before: always" @endif>
            @if(!empty($currencyReview))
                <p><strong>{{ $currencyReview }}</strong></p>
            @endif
            @foreach($sections as [$title, $groups, $totalLabel, $totals])
                <table class="statement">
                    <thead>
                        <tr>
                            <th>{{ $title }}</th>
                            @foreach($columns as $label)
                                <th class="amount">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($groups as [$name, $accounts, $subtotals])
                            @if(count($groups) > 1)
                                <tr class="group"><td colspan="{{ count($columns) + 1 }}">{{ $name }}</td></tr>
                            @endif
                            @foreach($accounts as $account)
                                @php($amounts = [$account['balance'], ...($account['previousBalances'] ?? [])])
                                <tr>
                                    <td class="account">{{ $account['name'] }}</td>
                                    @foreach($columns as $index => $label)
                                        <td>{{ ExportAmount::ledgerUnits($amounts[$index]) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                            <tr class="subtotal">
                                <td>Total {{ $name }}</td>
                                @foreach($columns as $index => $label)
                                    <td>{{ ExportAmount::ledgerUnits($subtotals[$index]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                        <tr class="total">
                            <td>{{ $totalLabel }}</td>
                            @foreach($columns as $index => $label)
                                <td>{{ ExportAmount::ledgerUnits($totals[$index]) }}</td>
                            @endforeach
                        </tr>
                    </tbody>
                </table>
            @endforeach
            <div class="earnings">
                @include('accounting::balance-sheet.earnings', [
                    'forPdf' => true,
                    'earningsComparison' => array_intersect_key($earningsComparison, $columns),
                ])
            </div>
        </div>
    @endforeach
    <script type="text/php">
        if (isset($pdf)) {
            $pdf->page_text($pdf->get_width() - 80, $pdf->get_height() - 26,
                "Page {PAGE_NUM} of {PAGE_COUNT}", $fontMetrics->getFont("DejaVu Sans"), 8);
        }
    </script>
</body>
</html>
