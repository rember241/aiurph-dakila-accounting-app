@use('Modules\Accounting\Exports\ExportAmount')
{{-- Company Name and Date Text --}}
<table>
    <tbody>
        <tr >
            <td data-type="s" colspan="{{ count($labels) + 1 }}" style="font-weight: bold;">{{$companyName}}</td>
        </tr>
        <tr>
            <td colspan="{{ count($labels) + 1 }}">Income Statement Report</td>
        </tr>
        <tr>
            <td colspan="{{ count($labels) + 1 }}">{{"For the period of $labels[0]"}}</td>
        </tr>
        <tr>
            <td colspan="{{ count($labels) + 1 }}" style="font-style: italic">Amounts in ledger units</td>
        </tr>
        @include('accounting::currency-review-excel', ['columns' => count($labels) + 1])
    </tbody>
</table>

@foreach([
    ['name' => 'REVENUE', 'accounts' => $revenueAccounts, 'total' => $totalRevenue],
] as $section)
@continue($section['name'] === 'DISPOSAL GAINS' && empty($section['accounts']))
<table>
    <thead>
        <tr>
            <th colspan="{{ count($labels) + 1 }}" style="font-weight: bold; border-bottom: 2px solid black">
                {{ $section['name'] }}
            </th>
        </tr>
        <tr>
            <th style="font-weight: bold; border-bottom: 2px solid black">Account Name</th>
            @foreach($labels as $dateLabel)
                <th style="font-weight: bold; border-bottom: 2px solid black; text-align: right">
                    {{ $dateLabel }}
                </th>
            @endforeach
        </tr>
    </thead>

    <tbody>
    @foreach($section['accounts'] as $account)
        <tr>
            <td data-type="s">{{$account['name']}}</td>
            <td {{ ExportAmount::excelAttributes($account['balance']) }} style="text-align: right;">
                {{ $account['balance'] }}
            </td>
            @if(isset($account['previousBalances']))
                @foreach($account['previousBalances'] as $previousBalance)
                    <td {{ ExportAmount::excelAttributes($previousBalance) }} style="text-align: right;">
                        {{ $previousBalance }}
                    </td>
                @endforeach
            @endif
        </tr>
    @endforeach
    </tbody>

    <tfoot>
        <tr>
            <td style="font-weight: bold; border-top: 2px solid black">TOTAL {{ $section['name'] }}</td>
            @foreach($section['total'] as $total)
                <td {{ ExportAmount::excelAttributes($total) }} style="text-align: right; font-weight: bold; border-top: 2px solid black">
                    {{ $total }}
                </td>
            @endforeach
        </tr>
    </tfoot>
</table>
@endforeach

{{-- Expense Table --}}
<table>
    <thead>
        <tr>
            <th colspan="{{ count($labels) + 1 }}" style="font-weight: bold; border-bottom: 2px solid black">
                EXPENSES
            </th>
        </tr>
        <tr>
            <th style="font-weight: bold; border-bottom: 2px solid black">Account Name</th>
            @foreach($labels as $dateLabel)
                <th style="font-weight: bold; border-bottom: 2px solid black; text-align: right">
                    {{ $dateLabel }}
                </th>
            @endforeach
        </tr>
    </thead>

    <tbody>
    @foreach($expenseAccounts as $account)
        <tr>
            <td data-type="s">{{$account['name']}}</td>
            <td {{ ExportAmount::excelAttributes($account['balance']) }} style="text-align: right;">
                {{ $account['balance'] }}
            </td>
            @if(isset($account['previousBalances']))
                @foreach($account['previousBalances'] as $previousBalance)
                    <td {{ ExportAmount::excelAttributes($previousBalance) }} style="text-align: right;">
                        {{ $previousBalance }}
                    </td>
                @endforeach
            @endif
        </tr>
    @endforeach
    </tbody>

    <tfoot>
        <tr>
            <td style="font-weight: bold; border-top: 2px solid black">TOTAL EXPENSES</td>
            @foreach($totalExpense as $expense)
                <td {{ ExportAmount::excelAttributes($expense) }} style="text-align: right; font-weight: bold; border-top: 2px solid black">
                    {{ $expense }}
                </td>
            @endforeach
        </tr>
        <tr>
            <td style="font-weight: bold; border-top: 2px solid black">NET PROFIT/LOSS</td>
            @foreach($netTotal as $total)
                <td {{ ExportAmount::excelAttributes($total) }} style="text-align: right; font-weight: bold; border-top: 2px solid black">
                    {{ $total }}
                </td>
            @endforeach
        </tr>
    </tfoot>
</table>
