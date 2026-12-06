@extends('pdf.reports._combined-layout', [
    'title' => __('Combined Trial Balance'),
    'period' => __('as of').' '.$asOf,
])

@section('content')
<table class="data">
    <thead>
        <tr><th>{{ __('Account') }}</th><th class="num">{{ __('Debit') }}</th><th class="num">{{ __('Credit') }}</th></tr>
    </thead>
    <tbody>
        @foreach ($report['companies'] as $sectionRow)
            <tr class="section"><td colspan="3">{{ $sectionRow['company']['name'] }}</td></tr>
            @foreach ($sectionRow['rows'] as $row)
                <tr>
                    <td style="padding-left: 16px;">{{ $row['code'] }} — {{ $row['name'] }}</td>
                    <td class="num">{{ $row['debit'] ? \App\Support\DocumentNumbers::number($row['debit'] / 100, 2) : '' }}</td>
                    <td class="num">{{ $row['credit'] ? \App\Support\DocumentNumbers::number($row['credit'] / 100, 2) : '' }}</td>
                </tr>
            @endforeach
            <tr class="subtotal">
                <td style="text-align:right;">{{ __('Subtotal') }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($sectionRow['total_debit'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($sectionRow['total_credit'] / 100, 2) }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr class="total">
            <td style="text-align:right;">{{ __('Total') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['total_debit'] / 100, 2) }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($report['total_credit'] / 100, 2) }}</td>
        </tr>
    </tfoot>
</table>
@endsection
