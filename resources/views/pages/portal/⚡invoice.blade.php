<?php

use App\Enums\InvoiceStatus;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\Sales\CustomerAmountDue;
use App\Support\Sales\DocumentDiscount;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.portal')] #[Title('Invoice')] class extends Component
{
    public Company $company;

    public Invoice $invoice;

    public function mount(Company $company, Invoice $invoice): void
    {
        $customer = auth('customer')->user();

        abort_unless($invoice->company_id === $company->id && $invoice->contact_id === $customer->id && $invoice->isIssued(), 404);

        $this->company = $company;
        $this->invoice = $invoice->load('lines.taxCode');
    }

    /**
     * Whether Pay now has something to charge: this invoice is open in the home
     * currency, the only one taken by card, and the customer owes something once
     * their credit on account is taken off.
     */
    #[Computed]
    public function canPayByCard(): bool
    {
        return $this->invoice->isOpen()
            && $this->invoice->balanceCents() > 0
            && $this->company->canAcceptCardPayments()
            && $this->company->isHomeCurrency($this->invoice->currency_code)
            && (app(CustomerAmountDue::class)->totals($this->company, $this->invoice->contact)[$this->company->currencyCodeFor(null)]['due'] ?? 0) > 0;
    }
}; ?>

<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Invoice :no', ['no' => $invoice->invoice_no]) }}</flux:heading>
            <flux:subheading>
                {{ __('Issued :date', ['date' => $invoice->invoice_date?->toDateString()]) }}
                @if ($invoice->due_date)
                    · {{ __('Due :date', ['date' => $invoice->due_date->toDateString()]) }}
                @endif
            </flux:subheading>
        </div>

        <div class="flex items-end gap-2">
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('portal.dashboard', ['company' => $company->slug])" wire:navigate>
                {{ __('Back') }}
            </flux:button>
            <flux:button size="sm" variant="filled" icon="arrow-down-tray" :href="route('portal.invoices.pdf', ['company' => $company->slug, 'invoice' => $invoice->id])">
                {{ __('PDF') }}
            </flux:button>
            @if ($this->canPayByCard)
                <flux:button size="sm" variant="primary" icon="credit-card" :href="route('portal.pay', ['company' => $company->slug])" wire:navigate data-test="portal-invoice-pay">
                    {{ __('Pay now') }}
                </flux:button>
            @endif
        </div>
    </div>

    @if ($invoice->status === InvoiceStatus::Void)
        <flux:callout icon="x-circle" data-test="portal-invoice-void">
            <flux:callout.heading>{{ __('This invoice was cancelled. Nothing is owed on it.') }}</flux:callout.heading>
        </flux:callout>
    @endif

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Qty') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Unit price') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @php($lineAmounts = \App\Support\Sales\DocumentLineSequence::amounts($invoice->lines))
                @php($lineTotals = \App\Support\Sales\DocumentLineSequence::amounts($invoice->lines, withTax: true))
                @foreach ($invoice->lines as $line)
                    <tr @class(['font-semibold' => \App\Support\Sales\LineDisplay::isSubtotal($line)])>
                        <td class="px-4 py-2">{!! \App\Support\Text\LineDescription::toHtml($line->description) !!}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ \App\Support\Sales\LineDisplay::quantity($line, fn ($q) => rtrim(rtrim(number_format((float) $q, 2), '0'), '.')) }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ \App\Support\Sales\LineDisplay::rate($line, fn ($c) => number_format($c / 100, 2)) }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($lineTotals[$loop->index] / 100, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="bg-muted">
                <tr>
                    <td colspan="3" class="px-4 py-2 text-right text-muted-foreground">{{ __('Subtotal') }}</td>
                    <td class="px-4 py-2 text-right font-mono">{{ number_format($invoice->subtotal_cents / 100, 2) }}</td>
                </tr>
                @if ((int) $invoice->document_discount_cents !== 0)
                    <tr data-test="portal-invoice-discount">
                        <td colspan="3" class="px-4 py-2 text-right text-muted-foreground">{{ __('Discount') }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ DocumentDiscount::shown((int) $invoice->document_discount_cents) }}</td>
                    </tr>
                @endif
                <tr>
                    <td colspan="3" class="px-4 py-2 text-right text-muted-foreground">{{ __('Tax') }}</td>
                    <td class="px-4 py-2 text-right font-mono">{{ number_format($invoice->tax_cents / 100, 2) }}</td>
                </tr>
                <tr>
                    <td colspan="3" class="px-4 py-2 text-right font-semibold">{{ __('Total') }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold">{{ number_format($invoice->total_cents / 100, 2) }} {{ $company->currencyCodeFor($invoice->currency_code) }}</td>
                </tr>
                <tr>
                    <td colspan="3" class="px-4 py-2 text-right font-semibold">{{ __('Balance due') }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold" data-test="portal-invoice-balance">{{ number_format(($invoice->isOpen() ? $invoice->balanceCents() : 0) / 100, 2) }} {{ $company->currencyCodeFor($invoice->currency_code) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
    @if ($invoice->prices_include_tax)
        <flux:text class="text-sm text-muted-foreground" data-test="portal-prices-include-tax">{{ __('Prices include tax.') }}</flux:text>
    @endif

    @php($schedule = $invoice->paymentRequests->isNotEmpty() ? app(\App\Services\Sales\PaymentRequestScheduleStatus::class)->for($invoice) : collect())
    @if ($company->invoiceSettingsOrNew()->show_payment_schedule && $schedule->isNotEmpty())
        <div class="overflow-hidden rounded-lg border border-border" data-test="portal-payment-schedule">
            <div class="border-b border-border bg-muted px-4 py-2 font-medium">{{ __('Payment schedule') }}</div>
            <table class="w-full text-sm">
                <tbody class="divide-y divide-border">
                    @foreach ($schedule as $row)
                        <tr>
                            <td class="px-4 py-2">{{ $row['request']->label }}</td>
                            <td class="px-4 py-2 text-muted-foreground">{{ $row['request']->due_date?->toDateString() }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ number_format($row['request']->amount_cents / 100, 2) }}</td>
                            <td class="px-4 py-2 text-right text-muted-foreground">{{ $row['status']->label() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @php($paymentInstructions = $company->invoiceSettingsOrNew()->payment_instructions)
    @if ($invoice->isOpen() && $invoice->balanceCents() > 0 && filled($paymentInstructions))
        <div class="rounded-lg border border-border p-4">
            <flux:heading size="sm">{{ __('How to pay') }}</flux:heading>
            <div class="mt-2 whitespace-pre-line text-sm text-muted-foreground" data-test="portal-invoice-payment-instructions">{{ $paymentInstructions }}</div>
        </div>
    @endif
</div>
