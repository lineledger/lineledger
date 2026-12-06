@extends('pdf.reports._layout', [
    'title' => $title,
    'period' => __('as of :date', ['date' => $asOf]),
])

@section('content')
<table class="data">
    <thead>
        <tr>
            <th>{{ $entityLabel }}</th>
            <th class="num">{{ __('Current') }}</th>
            <th class="num">{{ __('1–30') }}</th>
            <th class="num">{{ __('31–60') }}</th>
            <th class="num">{{ __('61–90') }}</th>
            <th class="num">{{ __('90+') }}</th>
            <th class="num">{{ __('Total') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($report['rows'] as $row)
            <tr>
                <td>{{ $row['name'] }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['current'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['b1_30'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['b31_60'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['b61_90'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['b90_plus'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['total'] / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="7" style="text-align:center; color:#6b7280;">{{ $emptyMessage ?? __('No open documents as of this date.') }}</td></tr>
        @endforelse
    </tbody>
    @if (! empty($report['rows']))
        <tfoot>
            <tr>
                <td style="text-align:right;">{{ __('Totals') }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['current'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['b1_30'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['b31_60'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['b61_90'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['b90_plus'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['total'] / 100, 2) }}</td>
            </tr>
        </tfoot>
    @endif
</table>
@endsection
