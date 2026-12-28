@use('Modules\Accounting\Exports\ExportAmount')
<table @unless($forPdf ?? false) style="width: 100%; font-size: 9pt" @endunless>
    <tbody>
    <tr><td colspan="6">Unclosed prior earnings are not added to reported equity.</td></tr>
    @if($isPartial)
        <tr><td colspan="6">Equity reflects selected accounts; earnings cover the whole company.</td></tr>
    @endif
    @if(collect($earningsComparison)->contains('fiscalYearStart', null))
        <tr><td colspan="6">Finance review required: without a unique fiscal year, current earnings cover all posted history through the cutoff. Prior earnings are unknown.</td></tr>
    @endif
    @if(collect($earningsComparison)->contains(fn ($row) => $row['unclosedPriorEarnings'] !== null && bccomp($row['unclosedPriorEarnings'], '0', 2) !== 0))
        <tr><td colspan="6">Finance review required: check prior-year closing entries for nonzero differences.</td></tr>
    @endif
    @if($forPdf ?? false)
    </tbody>
</table>
<table>
    <thead>
    @endif
    <tr>
        <th>As of</th><th>Fiscal year start</th><th>Current earnings</th><th>Reported equity</th>
        <th>Unclosed prior earnings</th><th>Equity including prior earnings (comparison only)</th>
    </tr>
    @if($forPdf ?? false)
    </thead>
    <tbody>
    @endif
    @foreach($earningsComparison as $period)
        <tr>
            <td data-type="s">{{ $period['date'] }}</td>
            <td data-type="s">{{ $period['fiscalYearStart'] ?? 'Unavailable' }}</td>
            @foreach(['currentEarnings', 'reportedEquity', 'unclosedPriorEarnings', 'equityIncludingUnclosedPrior'] as $key)
                @if(!isset($period[$key]))
                    <td data-type="s">Unavailable</td>
                @elseif($forPdf ?? false)
                    <td>{{ ExportAmount::ledgerUnits($period[$key]) }}</td>
                @elseif($csv ?? false)
                    <td data-type="s">{{ $period[$key] }}</td>
                @else
                    <td {{ ExportAmount::excelAttributes($period[$key], grouped: false) }}>{{ $period[$key] }}</td>
                @endif
            @endforeach
        </tr>
    @endforeach
    </tbody>
</table>
