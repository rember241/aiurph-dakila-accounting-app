<table>
    <thead>
    <tr>
        <th>Account Name</th><th>Core Type</th><th>Account Type</th>
        @foreach($labels as $dateLabel)
            <th>{{ $dateLabel }}{{ $loop->first && !empty($currencyReview) ? " - $currencyReview" : '' }}</th>
        @endforeach
    </tr>
    </thead>
    <tbody>
    @foreach(['Current Asset' => $currentAssets, 'Non-current Asset' => $nonCurrentAssets, 'Current Liability' => $currentLiabilities, 'Non-current Liability' => $nonCurrentLiabilities, 'Equity' => $equityAccounts] as $title => $accounts)
        @foreach($accounts as $account)
            <tr>
                <td data-type="s">{{ \Modules\Accounting\Exports\CsvLabel::escape($account['name']) }}</td>
                <td>{{ ucfirst($account['coreType']) }}</td>
                <td>{{ $title }}</td>
                <td data-type="s">{{ $account['balance'] }}</td>
                @foreach($account['previousBalances'] ?? [] as $value)
                    <td data-type="s">{{ $value }}</td>
                @endforeach
            </tr>
        @endforeach
    @endforeach
    @foreach(['Total current assets' => $totalCurrentAssets, 'Total non-current assets' => $totalNonCurrentAssets, 'Total assets' => $totalAssets, 'Total current liabilities' => $totalCurrentLiabilities, 'Total non-current liabilities' => $totalNonCurrentLiabilities, 'Total liabilities' => $totalLiabilities, 'Total equities' => $totalEquities, 'Total liabilities + equity' => $totalLiabilitiesEquities] as $title => $values)
        <tr><td>{{ $title }}</td><td></td><td></td>
            @foreach($values as $value)
                <td data-type="s">{{ $value }}</td>
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
@include('accounting::balance-sheet.earnings', ['csv' => true])
