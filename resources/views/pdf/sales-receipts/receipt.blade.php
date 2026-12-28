<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Sales Receipt') }} {{ $receipt->sales_receipt_no }} — {{ $company->name }}</title>
    <style>
        @page { margin: 36px 40px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
        table { border-collapse: collapse; }
        .full { width: 100%; }
        .top td { vertical-align: top; padding: 0; border: none; }
        .logo { max-height: 64px; max-width: 220px; margin-bottom: 6px; }
        .company-name { font-size: 15px; font-weight: bold; }
        .muted { color: #4b5563; }
        h1.title { font-size: 32px; font-weight: bold; text-align: right; margin: 0 0 8px 0; letter-spacing: 0.02em; }
        .paid { text-align: right; color: #047857; font-weight: bold; font-size: 13px; letter-spacing: 0.08em; }
        table.meta { border: 1px solid #9ca3af; width: 100%; margin-top: 4px; }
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
        $currencySymbol = \App\Support\Currency::symbol($receipt->currency_code ?: $company->currency_code);
        $dateFormat = $company->jurisdiction->shortDateFormat();
    @endphp
    @php
        $billToLines = collect([
            $receipt->contact?->display_name,
            $receipt->contact?->billing_line1,
            $receipt->contact?->billing_line2,
            \App\Support\Contacts\AddressLines::locality($receipt->contact?->billing_city, $receipt->contact?->billing_region, $receipt->contact?->billing_postal_code, $receipt->contact?->billing_country, $company),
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
                <h1 class="title">{{ __('SALES RECEIPT') }}</h1>
                @include('pdf.partials.sales-registration-numbers', ['at' => \App\Enums\RegistrationNumberPosition::UnderTitle])
                <div class="paid">{{ __('PAID') }}</div>
                <table class="meta">
                    <tr>
                        <th>{{ __('Date') }}</th>
                        <th>{{ __('Receipt #') }}</th>
                    </tr>
                    <tr>
                        <td>{{ \App\Support\Locales::formatDate($receipt->receipt_date, $dateFormat) }}</td>
                        <td>{{ $receipt->sales_receipt_no }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="full parties">
        <tr>
            <td style="width: 48%;">
                <div class="box">
                    <div class="box-label">{{ __('Sold To') }}</div>
                    @forelse ($billToLines as $line)
                        <div>{{ $line }}</div>
                    @empty
                        <div class="muted">{{ __('Cash sale') }}</div>
                    @endforelse
                </div>
            </td>
            <td style="width: 4%;"></td>
            <td style="width: 48%;">
                <div class="box">
                    <div class="box-label">{{ __('Payment Details') }}</div>
                    <div>{{ __('Method') }}: {{ $receipt->paymentMethod?->displayName() ?? '—' }}</div>
                    <div>{{ __('Reference') }}: {{ $receipt->reference ?? '—' }}</div>
                    <div>{{ __('Deposited to') }}: {{ $receipt->depositToAccount?->displayName() }}</div>
                </div>
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('Description') }}</th>
                <th class="num" style="width: 10%;">{{ __('Qty') }}</th>
                <th class="num" style="width: 16%;">{{ __('Unit Price') }}</th>
                <th style="width: 10%;">{{ __('Tax') }}</th>
                <th class="num" style="width: 18%;">{{ __('Amount') }}</th>
            </tr>
        </thead>
        <tbody>
            @php $lineAmounts = \App\Support\Sales\DocumentLineSequence::amounts($receipt->lines, withTax: true); @endphp
            @foreach ($receipt->lines as $line)
                <tr @if (\App\Support\Sales\LineDisplay::isSubtotal($line)) style="font-weight: bold;" @endif>
                    <td>{{ $line->description }}</td>
                    <td class="num">{{ \App\Support\Sales\LineDisplay::quantity($line, fn ($q) => \App\Support\DocumentNumbers::quantity($q)) }}</td>
                    <td class="num">
                        {{ \App\Support\Sales\LineDisplay::rate($line, fn ($c) => \App\Support\DocumentNumbers::number($c / 100, 2)) }}
                        @if ($line->line_discount_cents)
                            <div class="muted" style="font-size: 9px;">{{ __('less :amt disc', ['amt' => \App\Support\DocumentNumbers::number($line->line_discount_cents / 100, 2)]) }}</div>
                        @endif
                    </td>
                    <td>{{ $line->taxCode?->label() ?? '—' }}</td>
                    <td class="num">{{ \App\Support\DocumentNumbers::number($lineAmounts[$loop->index] / 100, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($receipt->prices_include_tax)
        <div class="muted" style="font-size: 9px; margin-top: 4px;">{{ __('Prices include tax.') }}</div>
    @endif

    <table class="totals">
        <tr>
            <td>{{ __('Subtotal') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($receipt->subtotal_cents / 100, 2) }}</td>
        </tr>
        <tr>
            <td>{{ __('Tax') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::number($receipt->tax_cents / 100, 2) }}</td>
        </tr>
        <tr class="grand">
            <td>{{ __('Total Paid') }}</td>
            <td class="num">{{ \App\Support\DocumentNumbers::withSymbol(\App\Support\DocumentNumbers::number($receipt->total_cents / 100, 2), $currencySymbol) }}</td>
        </tr>
    </table>

    <div class="footer">
        @include('pdf.partials.sales-registration-numbers', ['at' => \App\Enums\RegistrationNumberPosition::Footer])
        @if (filled($receipt->memo))
            <div class="message">{{ $receipt->memo }}</div>
        @endif
        @if (filled($settings->footer_message))
            <div class="message">{{ $settings->footer_message }}</div>
        @endif
    </div>
</body>
</html>
