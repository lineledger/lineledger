{{-- The registration numbers a sales document carries: GST/HST or VAT number
     and company number, then the provincial sales tax number (QST, PST) when
     the company has one. Every sales document includes this twice, once under
     its title and once in its footer, with $at saying which place that is; it
     prints only in the place Settings → Invoices chose
     (InvoiceSetting::registrationNumberPosition()). Under the title the lines
     take $align (right by default) to sit with the title. --}}
@php
    $registrationAt = $at ?? \App\Enums\RegistrationNumberPosition::Footer;
    $underTitle = $registrationAt === \App\Enums\RegistrationNumberPosition::UnderTitle;
@endphp
@if ($settings->registrationNumberPosition() === $registrationAt)
    @php
        $provincialTaxNumber = $company->provincialTaxNumber();
        $provincialTaxLabel = $company->provincialTaxLabel();
    @endphp
    @if ($underTitle)
        <div class="regs-top" style="font-size: 10px; color: #374151; margin: 0 0 8px 0; text-align: {{ $align ?? 'right' }};">
    @endif
    @include('pdf.partials.registration-numbers')
    @if ($settings->show_tax_number && filled($provincialTaxNumber))
        <div class="taxno">{{ __(':tax No.', ['tax' => $provincialTaxLabel]) }} {{ $provincialTaxNumber }}</div>
    @endif
    @if ($underTitle)
        </div>
    @endif
@endif
