<?php

use App\Actions\Sales\ConvertEstimateToInvoice;
use App\Actions\Sales\ConvertEstimateToSalesOrder;
use App\Actions\Sales\SendEstimateToCustomer;
use App\Enums\Activity;
use App\Enums\EstimateStatus;
use App\Enums\PermissionAction;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Company;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Support\Access\CurrentViewer;
use App\Support\Locales;
use App\Support\Mail\Recipients;
use App\Support\Tax\LineTaxBreakdown;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use App\Support\Access\RecordRedirect;

new #[Title('Estimate')] class extends Component {
    use DeletesTransaction;
    use ShowsEditLock;

    public Company $company;

    public Estimate $estimate;

    public string $sendToEmail = '';

    public string $sendCc = '';

    public string $sendBcc = '';

    public bool $sendCcSelf = false;

    public string $sendSubject = '';

    public string $sendMessage = '';

    /**
     * Which optional line columns are shown, read from and saved to the
     * per-company InvoiceSetting that invoices and credit memos use.
     *
     * @var array<string, bool>
     */
    public array $fieldVisibility = [];

    /**
     * @var array<string, string>
     */
    protected const VISIBILITY_MAP = [
        'item_column' => 'show_item_column',
        'qty_column' => 'show_qty_column',
        'tax_column' => 'show_tax_column',
        'service_date_column' => 'show_service_date_column',
        'account_column' => 'show_account_column',
        'unit_column' => 'show_unit_column',
    ];

    /** Arrived from the form's Save & send: show the send dialog. */
    public bool $openSendDialog = false;

    protected function editLockRecord(): ?Model
    {
        return $this->estimate;
    }

    public function mount(Company $company, Estimate $estimate): void
    {
        $this->company = $company;
        $this->estimate = $estimate->load('lines.item', 'lines.account', 'lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'contact', 'salesRep', 'convertedInvoice', 'convertedSalesOrder', 'emails.user');

        $settings = $company->invoiceSettingsOrNew();

        foreach (self::VISIBILITY_MAP as $key => $column) {
            $this->fieldVisibility[$key] = (bool) $settings->{$column};
        }

        $contact = $this->estimate->contact;
        $this->sendToEmail = (string) ($contact->email ?? '');
        $this->sendCcSelf = (bool) $settings->email_cc_self;
        $this->sendMessage = $company->estimateEmailMessageFor($contact);
        $this->sendSubject = Locales::using(
            Locales::forDocument($contact, $company),
            fn (): string => __('Estimate :no from :company', ['no' => $estimate->estimate_no, 'company' => $company->brandDisplayName()]),
        );
        $this->openSendDialog = session()->get('send_estimate') === $estimate->id;
    }

    /**
     * Persist a toggle change immediately so the layout sticks for the company.
     * A member who can only look changes what they see here, not the company's
     * layout (a property hook runs outside the method permission gate).
     */
    public function updatedFieldVisibility(): void
    {
        if (! CurrentViewer::permits(Activity::Estimates, PermissionAction::Modify)) {
            return;
        }

        $payload = [];

        foreach (self::VISIBILITY_MAP as $key => $column) {
            $payload[$column] = (bool) ($this->fieldVisibility[$key] ?? true);
        }

        InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], $payload);
    }

    /**
     * Columns spanned by the totals labels in the footer: every line column but
     * the last. Description, Subtotal and the tax amount are always shown.
     */
    #[Computed]
    public function lineLeadingColspan(): int
    {
        return 3
            + (int) ($this->fieldVisibility['item_column'] ?? true)
            + (int) ($this->fieldVisibility['qty_column'] ?? true)
            + (int) ($this->fieldVisibility['tax_column'] ?? true)
            + (int) ($this->fieldVisibility['account_column'] ?? true)
            + (int) ($this->fieldVisibility['unit_column'] ?? true);
    }

    #[Requires(null, PermissionAction::Print)]
    public function sendToClient(SendEstimateToCustomer $action): void
    {
        $this->validate([
            'sendToEmail' => ['required', 'string'],
            'sendCc' => ['nullable', 'string'],
            'sendBcc' => ['nullable', 'string'],
            'sendSubject' => ['required', 'string', 'max:150'],
            'sendMessage' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['sendSubject' => __('subject')]);

        $to = Recipients::parse($this->sendToEmail, 'sendToEmail');
        $cc = Recipients::parse($this->sendCc, 'sendCc');
        $bcc = Recipients::parse($this->sendBcc, 'sendBcc');

        if ($to === []) {
            throw ValidationException::withMessages(['sendToEmail' => __('Enter at least one recipient.')]);
        }

        // A copy for the organization's own records, at the address the dialog shows.
        if ($this->sendCcSelf) {
            $cc = Recipients::withCopiesTo($this->company->businessEmailsFor(Auth::user()), $cc, $to, $bcc);
        }

        Recipients::ensureWithinLimit('sendToEmail', $to, $cc, $bcc);

        $action->handle($this->company, $this->estimate, $to, trim($this->sendSubject), $this->sendMessage, $cc, $bcc);

        $this->estimate->load('emails.user');

        Flux::modal('send-estimate')->close();
        Flux::toast(variant: 'success', text: __('Estimate queued for delivery to :email.', ['email' => implode(', ', $to)]));
    }

    /**
     * Whether a Convert action should be offered. Normally driven by status, but
     * also re-enabled for an orphaned estimate whose converted invoice was deleted.
     */
    #[Computed]
    public function canConvert(): bool
    {
        return $this->estimate->effectiveStatus()->canConvert()
            || $this->isOrphaned();
    }

    public function isOrphaned(): bool
    {
        return $this->estimate->status === EstimateStatus::Converted
            && $this->estimate->converted_invoice_id === null
            && $this->estimate->converted_sales_order_id === null;
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function accept(): void
    {
        if ($this->estimate->status !== EstimateStatus::Pending) {
            return;
        }

        $this->estimate->update(['status' => EstimateStatus::Accepted]);

        Flux::toast(variant: 'success', text: __('Estimate accepted.'));
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function reject(): void
    {
        if (! in_array($this->estimate->status, [EstimateStatus::Pending, EstimateStatus::Accepted], true)) {
            return;
        }

        $this->estimate->update(['status' => EstimateStatus::Rejected]);

        Flux::toast(variant: 'success', text: __('Estimate rejected.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    #[Requires(Activity::Invoices, PermissionAction::Create)]
    #[GuardsEditLock]
    public function convert(ConvertEstimateToInvoice $action): void
    {
        // Revive an orphaned estimate (its invoice was deleted) so it can convert again.
        if ($this->isOrphaned()) {
            $this->estimate->forceFill(['status' => EstimateStatus::Pending])->save();
        }

        try {
            $invoice = $action->handle($this->estimate);
        } catch (\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Estimate converted to invoice.'));
        $this->redirectRoute(RecordRedirect::route('invoices.edit'), ['company' => $this->company->slug, 'invoice' => $invoice->id], navigate: true);
    }

    #[Requires(null, PermissionAction::Modify)]
    #[Requires(Activity::SalesOrders, PermissionAction::Create)]
    #[GuardsEditLock]
    public function convertToSalesOrder(ConvertEstimateToSalesOrder $action): void
    {
        // Revive an orphaned estimate (its document was deleted) so it can convert again.
        if ($this->isOrphaned()) {
            $this->estimate->forceFill(['status' => EstimateStatus::Pending])->save();
        }

        try {
            $salesOrder = $action->handle($this->estimate);
        } catch (\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Estimate converted to sales order.'));
        $this->redirectRoute('sales-orders.show', ['company' => $this->company->slug, 'salesOrder' => $salesOrder->id], navigate: true);
    }
}; ?>

<section class="w-full">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Estimate') }} {{ $estimate->estimate_no }}</flux:heading>
            <flux:subheading>
                {{ $estimate->contact->display_name }} &middot;
                {{ $estimate->estimate_date->toDateString() }}
                @if ($estimate->expires_on)
                    &middot; {{ __('Expires') }} {{ $estimate->expires_on->toDateString() }}
                @endif
            </flux:subheading>
            <div class="mt-2 hidden items-center gap-2 lg:flex">
                @switch($estimate->effectiveStatus()->value)
                    @case('pending') <flux:badge color="amber">{{ __('Pending') }}</flux:badge> @break
                    @case('accepted') <flux:badge color="blue">{{ __('Accepted') }}</flux:badge> @break
                    @case('rejected') <flux:badge color="red">{{ __('Rejected') }}</flux:badge> @break
                    @case('converted') <flux:badge color="green">{{ __('Converted') }}</flux:badge> @break
                    @case('expired') <flux:badge color="zinc">{{ __('Expired') }}</flux:badge> @break
                @endswitch

                @if ($estimate->convertedInvoice)
                    <flux:badge color="zinc">
                        <a href="{{ route('invoices.show', ['company' => $company->slug, 'invoice' => $estimate->converted_invoice_id]) }}" wire:navigate class="underline">
                            {{ __('Invoice') }} {{ $estimate->convertedInvoice->invoice_no }}
                        </a>
                    </flux:badge>
                @elseif ($estimate->convertedSalesOrder)
                    <flux:badge color="zinc">
                        <a href="{{ route('sales-orders.show', ['company' => $company->slug, 'salesOrder' => $estimate->converted_sales_order_id]) }}" wire:navigate class="underline">
                            {{ __('Sales Order') }} {{ $estimate->convertedSalesOrder->order_no }}
                        </a>
                    </flux:badge>
                @elseif ($this->isOrphaned())
                    <flux:badge color="red">{{ __('Converted document was deleted') }}</flux:badge>
                @endif
            </div>

            @if ($estimate->salesRep || $estimate->customer_po || $estimate->contract_contact)
                <div class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm text-muted-foreground" data-test="estimate-meta">
                    @if ($estimate->salesRep)<div>{{ __('Sales rep') }}: {{ $estimate->salesRep->display_name }}</div>@endif
                    @if ($estimate->customer_po)<div>{{ __('PO #') }}: {{ $estimate->customer_po }}</div>@endif
                    @if ($estimate->contract_contact)<div>{{ __('Contract signed with') }}: {{ $estimate->contract_contact }}</div>@endif
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($this->canConvert)
                @callable($this, 'convert')
                <flux:button variant="primary" class="!hidden lg:!inline-flex" wire:click="convert" wire:confirm="{{ __('Create a draft invoice from this estimate?') }}" data-test="convert-estimate-button">
                    {{ __('Convert to invoice') }}
                </flux:button>
                @endcallable
            @endif

            <flux:dropdown align="end" data-test="estimate-show-field-settings">
                <flux:button variant="ghost" icon="adjustments-horizontal" icon:trailing="chevron-down">{{ __('Columns') }}</flux:button>

                <flux:menu>
                    <flux:menu.group :heading="__('Line columns')">
                        <flux:menu.checkbox wire:model.live="fieldVisibility.item_column" keep-open>{{ __('Item') }}</flux:menu.checkbox>
                        <flux:menu.checkbox wire:model.live="fieldVisibility.account_column" keep-open>{{ __('Account') }}</flux:menu.checkbox>
                        <flux:menu.checkbox wire:model.live="fieldVisibility.qty_column" keep-open>{{ __('Qty') }}</flux:menu.checkbox>
                        <flux:menu.checkbox wire:model.live="fieldVisibility.unit_column" keep-open>{{ __('Unit') }}</flux:menu.checkbox>
                        <flux:menu.checkbox wire:model.live="fieldVisibility.tax_column" keep-open>{{ __('Tax') }}</flux:menu.checkbox>
                        <flux:menu.checkbox wire:model.live="fieldVisibility.service_date_column" keep-open>{{ __('Service date') }}</flux:menu.checkbox>
                    </flux:menu.group>
                </flux:menu>
            </flux:dropdown>

            <flux:dropdown align="end">
                <flux:button icon:trailing="chevron-down" data-test="estimate-actions-menu">{{ __('Actions') }}</flux:button>
                <flux:menu>
                    @if ($this->canConvert)
                        @callable($this, 'convert')
                        <flux:menu.item class="lg:hidden" icon="document-text" wire:click="convert" wire:confirm="{{ __('Create a draft invoice from this estimate?') }}" data-test="convert-estimate-menu-item">
                            {{ __('Convert to invoice') }}
                        </flux:menu.item>
                        @endcallable
                        @callable($this, 'convertToSalesOrder')
                        <flux:menu.item icon="clipboard-document-check" wire:click="convertToSalesOrder" wire:confirm="{{ __('Create a sales order from this estimate?') }}" data-test="convert-estimate-to-sales-order-button">
                            {{ __('Convert to sales order') }}
                        </flux:menu.item>
                        @endcallable
                    @endif
                    @callable($this, 'sendToClient')
                    <flux:modal.trigger name="send-estimate">
                        <flux:menu.item icon="paper-airplane" data-test="send-estimate-button">
                            {{ __('Send by email') }}
                        </flux:menu.item>
                    </flux:modal.trigger>
                    @endcallable
                    <flux:menu.item icon="printer" :href="route('estimates.print', ['company' => $company->slug, 'estimate' => $estimate->id])" target="_blank" data-test="print-estimate-button">
                        {{ __('Print') }}
                    </flux:menu.item>
                    @if ($estimate->status->isEditable())
                        @reaches('estimates.edit')
                        <flux:menu.item icon="pencil" :href="route('estimates.edit', ['company' => $company->slug, 'estimate' => $estimate->id])" wire:navigate data-test="edit-estimate-button">
                            {{ __('Edit') }}
                        </flux:menu.item>
                        @endreaches
                    @endif
                    @if ($estimate->status === EstimateStatus::Pending)
                        @callable($this, 'accept')
                        <flux:menu.item icon="check" wire:click="accept" data-test="accept-estimate-button">
                            {{ __('Accept') }}
                        </flux:menu.item>
                        @endcallable
                    @endif
                    @if (in_array($estimate->status, [EstimateStatus::Pending, EstimateStatus::Accepted], true))
                        @callable($this, 'reject')
                        <flux:menu.item icon="x-mark" wire:click="reject" wire:confirm="{{ __('Reject this estimate?') }}" data-test="reject-estimate-button">
                            {{ __('Reject') }}
                        </flux:menu.item>
                        @endcallable
                    @endif
                    @if ($this->canOfferDelete)
                        <flux:menu.separator />
                        @callable($this, 'prepareDelete')
                        <flux:menu.item icon="trash" variant="danger" wire:click="prepareDelete" data-test="delete-transaction-button">
                            {{ __('Delete') }}
                        </flux:menu.item>
                        @endcallable
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    @if ($fieldVisibility['item_column'])
                        <th class="px-4 py-2 text-left">{{ __('Item') }}</th>
                    @endif
                    <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                    @if ($fieldVisibility['account_column'])
                        <th class="px-4 py-2 text-left">{{ __('Account') }}</th>
                    @endif
                    @if ($fieldVisibility['qty_column'])
                        <th class="px-4 py-2 text-right">{{ __('Qty') }}</th>
                    @endif
                    @if ($fieldVisibility['unit_column'])
                        <th class="px-4 py-2 text-right">{{ __('Unit') }}</th>
                    @endif
                    @if ($fieldVisibility['tax_column'])
                        <th class="px-4 py-2 text-left">{{ __('Tax') }}</th>
                    @endif
                    <th class="px-4 py-2 text-right">{{ __('Subtotal') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Tax') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Total') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @php $lineAmounts = \App\Support\Sales\DocumentLineSequence::amounts($estimate->lines); @endphp
                @php $lineTotals = \App\Support\Sales\DocumentLineSequence::amounts($estimate->lines, withTax: true); @endphp
                @foreach ($estimate->lines as $line)
                    <tr @class(['font-semibold' => \App\Support\Sales\LineDisplay::isSubtotal($line)])>
                        @if ($fieldVisibility['item_column'])
                            <td class="px-4 py-2 text-muted-foreground">{{ optional($line->item)->name }}</td>
                        @endif
                        <td class="px-4 py-2">
                            {!! \App\Support\Text\LineDescription::toHtml($line->description) !!}
                            @if ($fieldVisibility['service_date_column'] && $line->service_date)
                                <div class="text-xs text-muted-foreground">{{ __('Service date') }}: {{ $line->service_date->toDateString() }}</div>
                            @endif
                        </td>
                        @if ($fieldVisibility['account_column'])
                            <td class="px-4 py-2 text-muted-foreground">@if ($line->account){{ $line->account->code }} — {{ $line->account->displayName() }}@endif</td>
                        @endif
                        @if ($fieldVisibility['qty_column'])
                            <td class="px-4 py-2 text-right">{{ \App\Support\Sales\LineDisplay::quantity($line, fn ($q) => rtrim(rtrim((string) $q, '0'), '.')) }}</td>
                        @endif
                        @if ($fieldVisibility['unit_column'])
                            <td class="px-4 py-2 text-right font-mono">
                                {{ \App\Support\Sales\LineDisplay::rate($line, fn ($c) => number_format($c / 100, 2)) }}
                                @if ($line->line_discount_cents)
                                    <div class="text-xs text-muted-foreground">{{ __('less :amt disc', ['amt' => number_format($line->line_discount_cents / 100, 2)]) }}</div>
                                @endif
                            </td>
                        @endif
                        @if ($fieldVisibility['tax_column'])
                            <td class="px-4 py-2 text-muted-foreground">
                                {{ optional($line->taxCode)->label() }}
                                @if ($line->secondaryTaxCode)
                                    <span class="block">{{ $line->secondaryTaxCode->label() }}</span>
                                @endif
                            </td>
                        @endif
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($lineAmounts[$loop->index] / 100, 2) }}</td>
                        <td class="px-4 py-2 text-right font-mono" data-test="line-tax-amount">
                            @if (\App\Support\Sales\LineDisplay::isSubtotal($line))
                                {{-- A Subtotal stores no tax of its own: show the tax of the lines it adds up. --}}
                                {{ number_format(($lineTotals[$loop->index] - $lineAmounts[$loop->index]) / 100, 2) }}
                            @else
                                {{ number_format($line->line_tax_cents / 100, 2) }}
                            @endif
                            @if ($line->secondary_tax_cents)
                                <span class="block">{{ number_format($line->secondary_tax_cents / 100, 2) }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($lineTotals[$loop->index] / 100, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="bg-muted">
                <tr>
                    <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ __('Subtotal') }}</td>
                    <td class="px-4 py-2 text-right font-mono">{{ number_format($estimate->subtotal_cents / 100, 2) }}</td>
                </tr>
                @php
                    $taxRows = LineTaxBreakdown::forLines($estimate->lines);
                @endphp
                @forelse ($taxRows as $taxRow)
                    <tr data-test="estimate-tax-row">
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ LineTaxBreakdown::labelWithRate($taxRow['label'], $taxRow['rate']) }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($taxRow['tax_cents'] / 100, 2) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ __('Tax') }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($estimate->tax_cents / 100, 2) }}</td>
                    </tr>
                @endforelse
                <tr class="text-base">
                    <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-semibold">{{ __('Total') }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold">{{ number_format($estimate->total_cents / 100, 2) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>

    @php
        $taxRegistrations = $estimate->lines
            ->flatMap(fn ($line) => [optional($line->taxCode)->agency, optional($line->secondaryTaxCode)->agency])
            ->filter(fn ($agency) => $agency && filled($agency->registration_number))
            ->unique('id')
            ->values();
    @endphp

    @if ($taxRegistrations->isNotEmpty())
        <div class="mt-4 space-y-1 text-sm text-muted-foreground" data-test="estimate-tax-registrations">
            @foreach ($taxRegistrations as $agency)
                <div>{{ $agency->label() }}: <span class="font-mono">{{ $agency->registration_number }}</span></div>
            @endforeach
        </div>
    @endif

    @if ($estimate->customer_message)
        <flux:text class="mt-4 text-muted-foreground">{{ $estimate->customer_message }}</flux:text>
    @endif

    @if ($estimate->memo)
        <flux:text class="mt-2 text-muted-foreground">{{ $estimate->memo }}</flux:text>
    @endif

    @if ($estimate->emails->isNotEmpty())
        @php($tz = $company->timezone ?: 'UTC')
        <div class="mt-8" data-test="estimate-emails">
            <flux:heading size="lg">{{ __('Emails') }}</flux:heading>
            <ul class="mt-2 divide-y divide-border rounded-lg border border-border text-sm">
                @foreach ($estimate->emails as $email)
                    <li class="space-y-1 px-4 py-3" wire:key="estimate-email-{{ $email->id }}">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-4">
                            <span class="font-medium break-all">{{ $email->sent_to }}</span>
                            <span class="text-muted-foreground">
                                {{ $email->created_at->copy()->setTimezone($tz)->format('Y-m-d H:i') }}@if ($email->user) &middot; {{ $email->user->name }}@endif
                            </span>
                        </div>
                        @if ($email->cc)<div class="break-all text-muted-foreground">{{ __('CC') }}: {{ $email->cc }}</div>@endif
                        @if ($email->bcc)<div class="break-all text-muted-foreground">{{ __('BCC') }}: {{ $email->bcc }}</div>@endif
                        <div class="text-muted-foreground">{{ $email->subject }}</div>
                        @if ($email->response)
                            <div class="flex flex-wrap items-center gap-2 pt-1" data-test="estimate-email-response">
                                <flux:badge size="sm" :color="$email->response === \App\Enums\EstimateResponse::Accepted ? 'blue' : 'red'">{{ $email->response->label() }}</flux:badge>
                                <span>{{ __(':name answered online on :when, for a total of :total.', [
                                    'name' => $email->responder_name,
                                    'when' => $email->responded_at->setTimezone($tz)->format('Y-m-d H:i'),
                                    'total' => number_format($email->response_total_cents / 100, 2),
                                ]) }}</span>
                            </div>
                            @if ($email->response_note)<div class="whitespace-pre-line">{{ $email->response_note }}</div>@endif
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @callable($this, 'sendToClient')
    <flux:modal name="send-estimate" class="md:w-[32rem]">
        <form wire:submit="sendToClient" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Send estimate by email') }}</flux:heading>
                <flux:subheading>{{ __('They get estimate :no as a PDF and a link to view it and accept or reject it.', ['no' => $estimate->estimate_no]) }}</flux:subheading>
            </div>

            <x-two-factor-required :feature="\App\Enums\SensitiveFeature::CustomerEmail" :company="$company" />

            @if ($estimate->isPastExpiryDate())
                <flux:callout icon="information-circle" data-test="send-estimate-unanswerable">
                    {{ __('This estimate has expired, so the link will not open it. Change its expiry date first if you want an answer.') }}
                </flux:callout>
            @elseif ($estimate->status !== EstimateStatus::Pending)
                <flux:callout icon="information-circle" data-test="send-estimate-unanswerable">
                    {{ __('This estimate is no longer pending, so the customer can view it but not accept or reject it.') }}
                </flux:callout>
            @endif

            <flux:field>
                <flux:label>{{ __('Replies go to') }}</flux:label>
                <flux:input
                    type="text"
                    :value="$company->invoiceSettingsOrNew()->email_from_address ?: __('System default')"
                    readonly
                    variant="filled"
                />
                <flux:description>
                    {{ __('Change this under') }}
                    <flux:link :href="route('settings.invoices', ['company' => $company])" wire:navigate>{{ __('Invoice settings') }}</flux:link>.
                </flux:description>
            </flux:field>

            <flux:input wire:model="sendToEmail" :label="__('To')" required :description="__('Separate multiple addresses with commas.')" data-test="send-estimate-to" />

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model="sendCc" :label="__('CC')" data-test="send-estimate-cc" />
                <flux:input wire:model="sendBcc" :label="__('BCC')" data-test="send-estimate-bcc" />
            </div>

            <flux:checkbox wire:model="sendCcSelf" :label="__('CC my business email')" :description="implode(', ', $company->businessEmailsFor(auth()->user()))" data-test="send-estimate-cc-self" />

            <flux:input wire:model="sendSubject" :label="__('Subject')" required maxlength="150" data-test="send-estimate-subject" />

            <flux:textarea wire:model="sendMessage" :label="__('Message')" rows="5" data-test="send-estimate-message" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" icon="paper-airplane" data-test="send-estimate-submit">
                    {{ __('Send') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    @if ($openSendDialog)
        <div x-data x-init="$nextTick(() => $flux.modal('send-estimate').show())" data-test="send-estimate-open"></div>
    @endif
    @endcallable

    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$estimate" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
