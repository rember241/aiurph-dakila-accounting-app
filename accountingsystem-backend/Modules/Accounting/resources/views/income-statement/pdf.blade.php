@use('Modules\Accounting\Exports\ExportAmount')
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Income Statement Report</title>
    <style>
        @page { margin: 84pt 28pt 38pt; }
        body, h3, p { margin: 0; }
        body { font: 9pt 'DejaVu Sans', sans-serif; }
        header { position: fixed; top: -70pt; left: 0; right: 0; text-align: center; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 16pt; }
        thead { display: table-header-group; }
        th, td { padding: 3pt 4pt; text-align: right; }
        th:first-child, td:first-child { text-align: left; }
        td:first-child { overflow-wrap: anywhere; }
        td:not(:first-child) { white-space: nowrap; }
        .amount { width: 24%; }
        .title th { text-align: center; }
        .title th, .net td { color: white; background: black; }
        .total, .net { font-weight: bold; page-break-before: avoid; }
        .total td { border-top: 0.75pt solid black; background: #eee; }
        .columns th { border-bottom: 0.75pt solid black; }
        .compact { font-size: 8pt; }
    </style>
</head>
<body>
    <header>
        <h3>{{ $companyName }}</h3>
        <p>Income Statement Report</p>
        <p>For the period of {{ $labels[0] }}</p>
    </header>
    {{-- Preserve original indices when paginating wide comparisons. --}}
    @foreach(array_chunk($labels, 3, true) as $columns)
        <div @if(!$loop->first) style="page-break-before: always" @endif>
            @if(!empty($currencyReview))
                <p><strong>{{ $currencyReview }}</strong></p>
            @endif
            @foreach([
                ['REVENUE', $revenueAccounts, $totalRevenue],
                ['EXPENSES', $expenseAccounts, $totalExpense],
            ] as [$title, $accounts, $totals])
                @continue($title === 'DISPOSAL GAINS' && empty($accounts))
                <table @class(['compact' => count($labels) === 3])>
                    <thead>
                        <tr class="title"><th colspan="{{ count($columns) + 1 }}">{{ $title }}</th></tr>
                        <tr class="columns">
                            <th>Account Name</th>
                            @foreach($columns as $label)
                                {{-- The full date range and selection warning are in the fixed header. --}}
                                <th class="amount">{{ Str::before($label, ' (') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($accounts as $account)
                            @php($amounts = [$account['balance'], ...($account['previousBalances'] ?? [])])
                            <tr>
                                <td>{{ $account['name'] }}</td>
                                @foreach($columns as $index => $label)
                                    <td>{{ ExportAmount::ledgerUnits($amounts[$index]) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                        <tr class="total">
                            <td>TOTAL {{ $title }}</td>
                            @foreach($columns as $index => $label)
                                <td>{{ ExportAmount::ledgerUnits($totals[$index]) }}</td>
                            @endforeach
                        </tr>
                        @if($title === 'EXPENSES')
                            <tr class="net">
                                <td>NET PROFIT/LOSS</td>
                                @foreach($columns as $index => $label)
                                    <td>{{ ExportAmount::ledgerUnits($netTotal[$index]) }}</td>
                                @endforeach
                            </tr>
                        @endif
                    </tbody>
                </table>
            @endforeach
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
