<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    @php use App\Support\Tax\LineTaxBreakdown; @endphp
    <title>{{ __('Estimate') }} {{ $estimate->estimate_no }} — {{ $company->name }}</title>
    <style>
        @page { margin: 36px 40px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
        table { border-collapse: collapse; }
        .full { width: 100%; }
        .top td { vertical-align: top; padding: 0; border: none; }
        .logo { max-height: 64px; max-width: 220px; margin-bottom: 6px; }
        .company-name { font-size: 15px; font-weight: bold; }
        .muted { color: #4b5563; }
        h1.title { font-size: 34px; font-weight: bold; text-align: right; margin: 0 0 8px 0; letter-spacing: 0.02em; }
        table.meta { border: 1px solid #9ca3af; width: 100%; }
        table.meta th, table.meta td { border: 1px solid #9ca3af; padding: 4px 8px; text-align: center; font-size: 10px; }
        table.meta th { background: #f3f4f6; text-transform: uppercase; letter-spacing: 0.03em; }
        .parties { margin-top: 20px; }
        .parties td { vertical-align: top; padding: 0; border: none; }
        .box { border: 1px solid #9ca3af; min-height: 70px; padding: 6px 8px; }
        .box-label { font-size: 9px; text-transform: uppercase; letter-spacing: 0.04em; color: #374151; border-bottom: 1px solid #d1d5db; padding-bottom: 3px; margin-bottom: 4px; }
        table.lines { width: 100%; margin-top: 18px; border: 1px solid #9ca3af; }
        table.lines th, table.lines td { border: 1px solid #d1d5db; padding: 5px 8px; }
        table.lines thead th { background: #f3f4f6; font-size: 10px; text-transform: uppercase; letter-spacing: 0.03em; color: #374151; }
        .num { text-align: right; font-family: DejaVu Sans Mono, monospace; }
        table.totals { width: 45%; margin-top: 10px; margin-left: 55%; }
        table.totals td { padding: 4px 8px; }
        table.totals td.num { font-family: DejaVu Sans Mono, monospace; }
        table.totals tr.grand td { border-top: 2px solid #9ca3af; font-size: 14px; font-weight: bold; }
        .footer { margin-top: 28px; border-top: 1px solid #d1d5db; padding-top: 8px; color: #374151; }
        .footer .taxno { font-size: 10px; }
        .footer .message { margin-top: 6px; color: #4b5563; white-space: pre-line; }
    </style>
</head>
<body>
    @php
        $currencySymbol = \App\Support\Currency::symbol($estimate->currencyCode());
        $dateFormat = $company->jurisdiction->shortDateFormat();
    @endphp
    @php
        $billLines = collect([
            $estimate->contact?->display_name,
            $estimate->contact?->billing_line1,
            $estimate->contact?->billing_line2,
            \App\Support\Contacts\AddressLines::locality($estimate->contact?->billing_city, $estimate->contact?->billing_region, $estimate->contact?->billing_postal_code, $estimate->contact?->billing_country, $company),
        ])->filter()->values();

        $shipLines = collect([
            $estimate->contact?->shipping_line1,
            $estimate->contact?->shipping_line2,
            \App\Support\Contacts\AddressLines::locality($estimate->contact?->shipping_city, $estimate->contact?->shipping_region, $estimate->contact?->shipping_postal_code, $estimate->contact?->shipping_country, $company),
        ])->filter()->values();
    @endphp

    <table class="full top">
        <tr>
            <td style="width: 55%;">
                @include('pdf.partials._company-header', [
                    'company' => $company,
                    'settings' => $settings,
                    'documentLogo' => ($settings->show_logo ? $company->documentLogoDataUri() : null),
                    'logoMaxHeight' => $company->documentLogoMaxHeight(),
                ])
            </td>
            <td style="width: 45%;">
                <h1 class="title">{{ __('ESTIMATE') }}</h1>
                @include('pdf.partials.sales-registration-numbers', ['at' => \App\Enums\RegistrationNumberPosition::UnderTitle])
                <table class="meta">
                    <tr>
                        <th>{{ __('Date') }}</th>
                        <th>{{ __('Estimate #') }}</th>
                    </tr>
                    <tr>
                        <td>{{ \App\Support\Locales::formatDate($estimate->estimate_date, $dateFormat) }}</td>
                        <td>{{ $estimate->estimate_no }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="full parties">
        <tr>
            <td style="width: 48%;">
                <div class="box">
                    <div class="box-label">{{ __('Bill To') }}</div>
                    @foreach ($billLines as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                </div>
            </td>
            <td style="width: 4%;"></td>
            <td style="width: 48%;">
                <div class="box">
                    <div class="box-label">{{ __('Ship To') }}</div>
                    @foreach ($shipLines as $line)
                        <div>{{ $line }}</div>
                    @endforeach
                </div>
            </td>
        </tr>
    </table>

    <table class="meta full" style="margin-top: 14px;">
        <tr>
            <th>{{ __('Terms') }}</th>
            <th>{{ __('Valid Until') }}</th>
            <th>{{ __('P.O. #') }}</th>
            @if (filled($estimate->contract_contact))
                <th>{{ __('Contract with') }}</th>
            @endif
            <th>{{ __('Rep') }}</th>
        </tr>
        <tr>
            <td>{{ $estimate->terms ? \App\Support\Locales::name($estimate->terms->name) : '—' }}</td>
            <td>{{ \App\Support\Locales::formatDate($estimate->expires_on, $dateFormat) }}</td>
            <td>{{ $estimate->customer_po ?: '—' }}</td>
            @if (filled($estimate->contract_contact))
                <td>{{ $estimate->contract_contact }}</td>
            @endif
            <td>{{ optional($estimate->salesRep)->display_name ?? '—' }}</td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                @if ($settings->show_qty_column) <th class="num" style="width: 8%;">{{ __('Qty') }}</th> @endif
                @if ($settings->show_item_column) <th style="width: 18%;">{{ __('Item') }}</th> @endif
                <th>{{ __('Description') }}</th>
                @if ($settings->show_tax_column) <th style="width: 8%;">{{ __('Tax') }}</th> @endif
                <th class="num" style="width: 14%;">{{ __('Price Each') }}</th>
                <th class="num" style="width: 14%;">{{ __('Amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @php $lineAmounts = \App\Support\Sales\DocumentLineSequence::amounts($estimate->lines); @endphp
            @foreach ($estimate->lines as $line)
                <tr @if (\App\Support\Sales\LineDisplay::isSubtotal($line)) style="font-weight: bold;" @endif>
                    @if ($settings->show_qty_column)
                        <td class="num">{{ \App\Support\Sales\LineDisplay::quantity($line, fn ($q) => \App\Support\DocumentNumbers::quantity($q)) }}</td>
                    @endif
                    @if ($settings->show_item_column)
                        <td>{{ optional($line->item)->name }}</td>
                    @endif
                    <td>
                        {{ $line->description }}
                        @if ($line->service_date)
                            <div class="muted" style="font-size: 9px;">{{ __('Service date') }}: {{ \App\Support\Locales::formatDate($line->service_date, $dateFormat) }}</div>
                        @endif
                    </td>
                    @if ($settings->show_tax_column)
                        <td>{{ optional($line->taxCode)->label() }}</td>
                    @endif
                    <td class="num">
                        {{ \App\Support\Sales\LineDisplay::rate($line, fn ($c) => \App\Support\DocumentNumbers::number($c / 100, 2)) }}
                        @if ($line->line_discount_cents)
                            <div class="muted" style="font-size: 9px;">{{ __('less :amt disc', ['amt' => \App\Support\DocumentNumbers::number($line->line_discount_cents / 100, 2)]) }}</div>
                        @endif
                    </td>
                    <td class="num">{{ \App\Support\DocumentNumbers::number($lineAmounts[$loop->index] / 100, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr>
            <td>{{ __('Subtotal') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($estimate->subtotal_cents / 100, 2) }}</td>
        </tr>
        @foreach ($taxSummary as $tax)
            <tr>
                <td>{{ LineTaxBreakdown::labelWithRate($tax['label'], $tax['rate']) }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number($tax['tax_cents'] / 100, 2) }}</td>
            </tr>
        @endforeach
        <tr class="grand">
            <td>{{ __('Total') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::withSymbol(\App\Support\DocumentNumbers::number($estimate->total_cents / 100, 2), $currencySymbol) }}</td>
        </tr>
    </table>

    <div class="footer">
        @include('pdf.partials.sales-registration-numbers', ['at' => \App\Enums\RegistrationNumberPosition::Footer])
        @if (filled($estimate->customer_message))
            <div class="message">{{ $estimate->customer_message }}</div>
        @endif
        @if (filled($settings->footer_message))
            <div class="message">{{ $settings->footer_message }}</div>
        @endif
    </div>
</body>
</html>
