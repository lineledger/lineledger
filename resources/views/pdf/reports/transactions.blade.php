@extends('pdf.reports._layout', [
    'title' => $title ?? __('Transactions'),
    'period' => $period,
    'metaLines' => array_filter([$context ?? null]),
])

@section('content')
@php
    $totalDebit = collect($rows)->sum('debit');
    $totalCredit = collect($rows)->sum('credit');
@endphp
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Entry #') }}</th>
            <th>{{ __('Account') }}</th>
            <th>{{ __('Name') }}</th>
            <th>{{ __('Memo') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $row)
            <tr>
                <td>{{ $row['date'] }}</td>
                <td>{{ $row['entry_no'] }}</td>
                <td>{{ $row['account'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['memo'] }}</td>
                <td class="num">{{ $row['debit'] ? \App\Support\DocumentNumbers::number($row['debit'] / 100, 2) : '' }}</td>
                <td class="num">{{ $row['credit'] ? \App\Support\DocumentNumbers::number($row['credit'] / 100, 2) : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="7" style="text-align:center; color:#6b7280;">{{ __('No transactions match these filters.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="5" style="text-align:right;">{{ __('Totals') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($totalDebit / 100, 2) }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($totalCredit / 100, 2) }}</td>
        </tr>
    </tfoot>
</table>
@endsection
