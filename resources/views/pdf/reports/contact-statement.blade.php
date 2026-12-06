@extends('pdf.reports._layout', [
    'title' => $title,
    'period' => $startDate.' '.__('to').' '.$endDate,
    'metaLines' => [$contact->display_name],
])

@section('content')
@php($showRep = $showRep ?? false)
@php($cols = $showRep ? 8 : 7)
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Type') }}</th>
            <th>{{ __('Doc #') }}</th>
            @if ($showRep)
                <th>{{ __('Rep') }}</th>
            @endif
            <th>{{ __('Memo') }}</th>
            <th class="num">{{ __('Debit') }}</th>
            <th class="num">{{ __('Credit') }}</th>
            <th class="num">{{ __('Running') }}</th>
        </tr>
    </thead>
    <tbody>
        <tr class="italic">
            <td colspan="{{ $cols - 1 }}">{{ __('Opening balance') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['opening'] / 100, 2) }}</td>
        </tr>
        @forelse ($report['lines'] as $line)
            <tr>
                <td>{{ $line['date'] }}</td>
                <td>{{ $line['type'] }}</td>
                <td>{{ $line['doc_no'] }}</td>
                @if ($showRep)
                    <td>{{ $line['sales_rep'] ?? '' }}</td>
                @endif
                <td>{{ $line['memo'] }}</td>
                <td class="num">{{ $line['debit'] ? \App\Support\DocumentNumbers::number($line['debit'] / 100, 2) : '' }}</td>
                <td class="num">{{ $line['credit'] ? \App\Support\DocumentNumbers::number($line['credit'] / 100, 2) : '' }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($line['running'] / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="{{ $cols }}" style="text-align:center; color:#6b7280;">{{ __('No transactions in this range.') }}</td></tr>
        @endforelse
        @if (! empty($report['lines']))
            <tr class="subtotal">
                <td colspan="{{ $cols - 3 }}" style="text-align:right;">{{ __('Period totals') }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['period_debit'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['period_credit'] / 100, 2) }}</td>
                <td></td>
            </tr>
        @endif
    </tbody>
    <tfoot>
        <tr>
            <td colspan="{{ $cols - 1 }}" style="text-align:right;">{{ __('Closing balance') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['closing'] / 100, 2) }}</td>
        </tr>
    </tfoot>
</table>
@endsection
