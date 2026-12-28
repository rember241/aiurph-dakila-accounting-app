@if(!empty($currencyReview))
    @foreach(explode("\n", wordwrap($currencyReview, 55)) as $line)
        <tr><td data-type="s" colspan="{{ $columns }}" style="font-weight: bold;">{{ $line }}</td></tr>
    @endforeach
@endif
