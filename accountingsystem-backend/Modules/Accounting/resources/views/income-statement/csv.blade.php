<table>
    <thead>
        <tr>
            <th>Account Name</th>
            <th>Account Type</th>
            @foreach($labels as $dateLabel)
                <th>{{ $dateLabel }}{{ $loop->first && !empty($currencyReview) ? " - $currencyReview" : '' }}</th>
            @endforeach
        </tr>
    </thead>

    <tbody>
    @foreach(['Revenue' => $revenueAccounts, 'Expense' => $expenseAccounts] as $type => $accounts)
    @foreach($accounts as $account)
        <tr>
            <td data-type="s">{{ \Modules\Accounting\Exports\CsvLabel::escape($account['name']) }}</td>
            <td>{{ $type }}</td>
            <td data-type="s">{{ $account['balance'] }}</td>
            @if(isset($account['previousBalances']))
                @foreach($account['previousBalances'] as $previousBalance)
                    <td data-type="s">{{ $previousBalance }}</td>
                @endforeach
            @endif
        </tr>
    @endforeach
    @endforeach
    @foreach(['Total revenue' => $totalRevenue, 'Total expenses' => $totalExpense, 'Net profit/loss' => $netTotal] as $title => $values)
        <tr><td>{{ $title }}</td><td></td>
            @foreach($values as $value)
                <td data-type="s">{{ $value }}</td>
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
