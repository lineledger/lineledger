<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('1099 Summary') }} — {{ $company->name }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
        h1 { font-size: 18px; margin: 0 0 4px 0; }
        .subtitle { color: #4b5563; margin-bottom: 14px; }
        .meta { color: #6b7280; font-size: 10px; margin-bottom: 18px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 6px 8px; border-bottom: 1px solid #e5e7eb; }
        thead th { background: #f3f4f6; text-align: left; font-size: 10px; text-transform: uppercase; letter-spacing: 0.04em; color: #374151; }
        td.num, th.num { text-align: right; font-family: DejaVu Sans Mono, monospace; }
        tfoot td { font-weight: bold; background: #f9fafb; border-top: 2px solid #d1d5db; }
        .footer { margin-top: 16px; color: #6b7280; font-size: 9px; }
    </style>
</head>
<body>
    <h1>{{ __('1099 Summary') }}</h1>
    <div class="subtitle">{{ $company->name }}</div>
    <div class="meta">
        {{ __('Calendar year: :year', ['year' => $year]) }}<br>
        {{ __('Reporting threshold: :amount', ['amount' => $threshold]) }}<br>
        {{ __('Generated') }} {{ \App\Support\Reporting\GeneratedAt::label($company) }}
    </div>

    <table>
        <thead>
            <tr>
                <th>{{ __('Vendor') }}</th>
                <th>{{ __('Tax ID') }}</th>
                <th class="num">{{ __('Total paid') }}</th>
            </tr>
        </thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td>{{ $row['name'] }}{{ $row['meets_threshold'] ? '' : ' ('.__('below :amount', ['amount' => $threshold]).')' }}</td>
                <td>{{ $row['tax_number'] ?: '—' }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($row['total_cents'] / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="3" style="text-align:center; color:#6b7280;">{{ __('No 1099-tracked vendors with payments in :year.', ['year' => $year]) }}</td></tr>
        @endforelse
        </tbody>
        @if (! empty($rows))
            <tfoot>
                <tr>
                    <td colspan="2" style="text-align:right;">{{ __('Total (:count)', ['count' => $totals['count']]) }}</td>
                    <td class="num">{{ \App\Support\DocumentNumbers::number($totals['total'] / 100, 2) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>

    <div class="footer">{{ __('Includes posted bill payments, cheques and pay-now expenses to 1099-tracked vendors during the calendar year. Leaves out payments charged to a credit card account or made with a card or payment-app method, which the card company or app reports on Form 1099-K. 1099-NEC Box 1 (nonemployee compensation).') }}</div>
</body>
</html>
