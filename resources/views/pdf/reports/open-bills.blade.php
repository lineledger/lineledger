@extends('pdf.reports._layout', [
    'title' => $title ?? __('Open Bills'),
    'period' => __('as of :date', ['date' => $asOf]),
])

@section('content')
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Bill') }}</th>
            <th>{{ __('Vendor') }}</th>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Due') }}</th>
            <th class="num">{{ __('Total') }}</th>
            <th class="num">{{ __('Paid') }}</th>
            <th class="num">{{ __('Balance') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($report['rows'] as $row)
            <tr>
                <td>{{ $row['bill_no'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['bill_date'] }}</td>
                <td>{{ $row['due_date'] ?? '—' }}{{ $row['days_overdue'] > 0 ? ' ('.__(':n d', ['n' => $row['days_overdue']]).')' : '' }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['total'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['paid'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['balance'] / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="7" style="text-align:center; color:#6b7280;">{{ __('No open bills as of this date.') }}</td></tr>
        @endforelse
    </tbody>
    @if (! empty($report['rows']))
        <tfoot>
            <tr>
                <td colspan="4" style="text-align:right;">{{ __(':count open bills', ['count' => $report['totals']['count']]) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['total'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['paid'] / 100, 2) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($report['totals']['balance'] / 100, 2) }}</td>
            </tr>
        </tfoot>
    @endif
</table>
@endsection
