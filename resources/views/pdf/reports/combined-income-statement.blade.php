@extends('pdf.reports._combined-layout', [
    'title' => __('Combined Income Statement'),
    'period' => $startDate.' '.__('to').' '.$endDate,
])

@section('content')
@php $labels ??= \App\Support\Reporting\StatementLabels::forType(null); @endphp
<table class="data">
    <thead>
        <tr><th>{{ __('Line') }}</th><th class="num">{{ __('Amount') }}</th></tr>
    </thead>
    <tbody>
        @foreach (['income' => __('Income'), 'cogs' => __('Cost of Goods Sold'), 'expense' => __('Expenses')] as $key => $label)
            @if (! empty($report[$key]))
                <tr class="section"><td colspan="2">{{ $label }}</td></tr>
                @foreach ($report[$key] as $block)
                    @if ($block['type'] === 'section')
                        <tr class="subsection"><td colspan="2" style="padding-left: 16px;">{{ $block['name'] }}</td></tr>
                    @endif
                    @foreach ($block['rows'] as $line)
                        <tr>
                            <td style="padding-left: {{ $block['type'] === 'section' ? '32px' : '16px' }};">{{ $line['name'] }}</td>
                            <td class="num">{{ \App\Support\DocumentNumbers::number($line['current'] / 100, 2) }}</td>
                        </tr>
                    @endforeach
                    @if ($block['type'] === 'section')
                        <tr class="subtotal">
                            <td style="text-align:right;">{{ __('Total') }} {{ $block['name'] }}</td>
                            <td class="num">{{ \App\Support\DocumentNumbers::number($block['subtotal'] / 100, 2) }}</td>
                        </tr>
                    @endif
                @endforeach
                <tr class="subtotal">
                    <td style="text-align:right;">{{ __('Total') }} {{ $label }}</td>
                    <td class="num">{{ \App\Support\DocumentNumbers::number($report['total_'.$key] / 100, 2) }}</td>
                </tr>
                @if ($key === 'cogs')
                    <tr class="subtotal">
                        <td style="text-align:right;">{{ $labels->grossProfit() }}</td>
                        <td class="num">{{ \App\Support\DocumentNumbers::number($report['gross_profit'] / 100, 2) }}</td>
                    </tr>
                @endif
            @endif
        @endforeach
    </tbody>
    <tfoot>
        <tr class="total">
            <td style="text-align:right;">{{ $labels->netIncome() }}</td>
            <td class="num {{ $report['net_income'] < 0 ? 'neg' : '' }}">{{ \App\Support\DocumentNumbers::number($report['net_income'] / 100, 2) }}</td>
        </tr>
    </tfoot>
</table>
@endsection
