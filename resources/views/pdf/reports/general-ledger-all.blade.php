@extends('pdf.reports._layout', [
    'title' => $title ?? __('General Ledger'),
    'period' => $startDate.' '.__('to').' '.$endDate,
    'metaLines' => [
        __('All accounts, grouped by journal entry.'),
        __(':count entries', ['count' => $report['entry_count']]).' · '.__(':count lines', ['count' => $report['line_count']]),
    ],
])

@section('content')
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Entry #') }}</th>
            <th>{{ __('Code') }}</th>
            <th>{{ __('Account') }}</th>
            <th>{{ __('Memo') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($report['entries'] as $entry)
            <tr class="section">
                <td>{{ $entry['date'] }}</td>
                <td>{{ $entry['entry_no'] }}</td>
                <td colspan="3">{{ $entry['memo'] }}</td>
                <td></td>
                <td></td>
            </tr>
            @foreach ($entry['lines'] as $line)
                <tr>
                    <td></td>
                    <td></td>
                    <td>{{ $line['account_code'] }}</td>
                    <td>{{ $line['account_name'] }}</td>
                    <td>{{ $line['memo'] }}</td>
                    <td class="num">{{ $line['debit'] ? \App\Support\DocumentNumbers::number($line['debit'] / 100, 2) : '' }}</td>
                    <td class="num">{{ $line['credit'] ? \App\Support\DocumentNumbers::number($line['credit'] / 100, 2) : '' }}</td>
                </tr>
            @endforeach
            <tr class="subtotal">
                <td colspan="4"></td>
                <td style="text-align:right;">{{ __('Entry total') }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($entry['total_debit'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($entry['total_credit'] / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="7" style="text-align:center; color:#6b7280;">{{ __('No posted entries in this range.') }}</td></tr>
        @endforelse
    </tbody>
    @if ($report['entry_count'] > 0)
        <tfoot>
            <tr>
                <td colspan="4"></td>
                <td style="text-align:right;">{{ __('Grand total') }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['total_debit'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['total_credit'] / 100, 2) }}</td>
            </tr>
        </tfoot>
    @endif
</table>
@endsection
