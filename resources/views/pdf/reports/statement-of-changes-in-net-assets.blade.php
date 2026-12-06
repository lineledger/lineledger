@extends('pdf.reports._layout', [
    'title' => $title ?? __('Statement of Changes in Net Assets'),
    'period' => $startDate.' '.__('to').' '.$endDate,
])

@section('content')
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Net asset class') }}</th>
            <th class="num">{{ __('Opening balance') }}</th>
            <th class="num">{{ __('Excess (deficiency)') }}</th>
            <th class="num">{{ __('Other changes') }}</th>
            <th class="num">{{ __('Closing balance') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($report['classes'] as $class)
            <tr>
                <td>{{ $class['label'] }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($class['opening'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($class['excess'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($class['other'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($class['closing'] / 100, 2) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr class="total">
            <td>{{ __('Total net assets') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['total']['opening'] / 100, 2) }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['total']['excess'] / 100, 2) }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['total']['other'] / 100, 2) }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['total']['closing'] / 100, 2) }}</td>
        </tr>
    </tfoot>
</table>
@endsection
