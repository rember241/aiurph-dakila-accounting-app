<table>
    <thead>
        <tr><th>Account Name</th><th>Account Type</th><th>Debit</th><th>Credit</th><th>Cutoff{{ !empty($currencyReview) ? " - $currencyReview" : '' }}</th></tr>
    </thead>
    <tbody>
    @foreach([$assetAccounts, $liabilityAccounts, $equityAccounts, $revenueAccounts, $expenseAccounts] as $accounts)
        @foreach($accounts as $account)
            <tr>
                <td data-type="s">{{ \Modules\Accounting\Exports\CsvLabel::escape($account['name']) }}</td>
                <td>{{ ucfirst($account['type']) }}</td>
                <td data-type="s">{{ $account['debit'] }}</td>
                <td data-type="s">{{ $account['credit'] }}</td>
                <td>{{ $dateText }}</td>
            </tr>
        @endforeach
    @endforeach
    <tr>
        <td>Total</td><td></td>
        <td data-type="s">{{ $totalDebit }}</td>
        <td data-type="s">{{ $totalCredit }}</td>
        <td>{{ $dateText }}</td>
    </tr>
    </tbody>
</table>
