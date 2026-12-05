@extends('pdf.reports._layout', [
    'title' => __('General Ledger'),
    'period' => $startDate.' '.__('to').' '.$endDate,
    'metaLines' => [$account->code.' — '.$account->displayName()],
])

@section('content')
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Entry #') }}</th>
            <th>{{ __('Memo') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
            <th class="num">{{ __('Running') }}</th>
        </tr>
    </thead>
    <tbody>
        <tr class="italic">
            <td colspan="5">{{ __('Opening balance') }}</td>
            <td class="num">{{ number_format($report['opening'] / 100, 2) }}</td>
        </tr>
        @forelse ($report['lines'] as $line)
            <tr>
                <td>{{ $line['date'] }}</td>
                <td>{{ $line['entry_no'] }}</td>
                <td>{{ $line['memo'] }}</td>
                <td class="num">{{ $line['debit'] ? number_format($line['debit'] / 100, 2) : '' }}</td>
                <td class="num">{{ $line['credit'] ? number_format($line['credit'] / 100, 2) : '' }}</td>
                <td class="num">{{ number_format($line['running'] / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="6" style="text-align:center; color:#6b7280;">{{ __('No activity in this range.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr>
            <td colspan="5" style="text-align:right;">{{ __('Closing balance') }}</td>
            <td class="num">{{ number_format($report['closing'] / 100, 2) }}</td>
        </tr>
    </tfoot>
</table>
@endsection
