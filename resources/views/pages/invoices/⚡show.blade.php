<?php

use App\Actions\Sales\RecordCustomerRefund;
use App\Actions\Sales\SaveInvoicePaymentRequests;
use App\Actions\Sales\SendInvoiceToCustomer;
use App\Enums\Activity;
use App\Enums\ChequeStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentRequestType;
use App\Enums\PermissionAction;
use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\IssuesCustomerRefunds;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Attachment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Models\ReceiptApplication;
use App\Services\AttachmentService;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Posting\ReceiptPoster;
use App\Services\Sales\PaymentRequestScheduleStatus;
use App\Support\Mail\Recipients;
use App\Support\Access\CurrentViewer;
use App\Support\Accounting\RealizedExchange;
use App\Support\Currency;
use App\Support\Money;
use App\Support\Sales\DocumentDiscount;
use App\Support\Tax\LineTaxBreakdown;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Invoice')] class extends Component {
    use DeletesTransaction;
    use IssuesCustomerRefunds;
    use ShowsEditLock;
    use WithFileUploads;

    public Company $company;

    public Invoice $invoice;

    public array $newAttachments = [];

    public string $sendToEmail = '';

    public string $sendCc = '';

    public string $sendBcc = '';

    public bool $sendCcSelf = false;

    public string $sendMessage = '';

    /**
     * Editable milestone rows: [{label, type: percent|fixed, value, due_date}].
     *
     * @var array<int, array{label: string, type: string, value: string, due_date: ?string}>
     */
    public array $milestones = [];

    public bool $editingSchedule = false;

    /**
     * Which optional line columns are shown for this document, read from and
     * persisted to the shared per-company InvoiceSetting.
     *
     * @var array<string, bool>
     */
    public array $fieldVisibility = [];

    /**
     * The toggleable line columns, keyed by the property name used in
     * $fieldVisibility, mapped to the InvoiceSetting column that persists them.
     *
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

    protected function editLockRecord(): ?Model
    {
        return $this->invoice;
    }

    protected function deletableDocument(): Model
    {
        return $this->invoice;
    }

    public function mount(Company $company, Invoice $invoice): void
    {
        $this->company = $company;
        $this->invoice = $invoice->load('lines.item', 'lines.account', 'lines.taxCode.agency', 'lines.secondaryTaxCode.agency', 'contact', 'salesRep', 'journalEntry');

        $this->loadFieldVisibility();

        $settings = $company->invoiceSettingsOrNew();
        $this->sendToEmail = (string) ($this->invoice->contact->email ?? '');
        $this->sendCcSelf = (bool) $settings->email_cc_self;
        $this->sendMessage = $company->invoiceEmailMessageFor($this->invoice->contact, nothingToPay: (int) $this->invoice->total_cents === 0);

        $this->loadMilestones();
    }

    protected function loadMilestones(): void
    {
        $this->milestones = $this->invoice->paymentRequests
            ->map(fn ($request): array => [
                'label' => (string) $request->label,
                'type' => $request->request_type->value,
                'value' => $request->request_type === PaymentRequestType::Percent
                    ? rtrim(rtrim((string) $request->percent, '0'), '.')
                    : Money::fromCents((int) $request->amount_cents)->toDecimalString(),
                'due_date' => $request->due_date?->toDateString(),
            ])
            ->all();
    }

    /**
     * The derived schedule (statuses computed from payments) for display.
     *
     * @return \Illuminate\Support\Collection<int, array{request: \App\Models\InvoicePaymentRequest, status: \App\Enums\PaymentRequestStatus}>
     */
    #[Computed]
    public function paymentSchedule(): \Illuminate\Support\Collection
    {
        return app(PaymentRequestScheduleStatus::class)->for($this->invoice);
    }

    public function addMilestone(): void
    {
        $this->milestones[] = ['label' => '', 'type' => 'percent', 'value' => '', 'due_date' => null];
        $this->editingSchedule = true;
    }

    public function removeMilestone(int $index): void
    {
        unset($this->milestones[$index]);
        $this->milestones = array_values($this->milestones);
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function savePaymentSchedule(SaveInvoicePaymentRequests $action): void
    {
        $requests = collect($this->milestones)
            ->filter(fn (array $m): bool => trim($m['label']) !== '' && trim((string) $m['value']) !== '')
            ->map(fn (array $m): array => $m['type'] === PaymentRequestType::Percent->value
                ? ['label' => $m['label'], 'type' => 'percent', 'percent' => (float) $m['value'], 'due_date' => $m['due_date'] ?: null]
                : ['label' => $m['label'], 'type' => 'fixed', 'amount_cents' => Money::fromString((string) $m['value'])->cents, 'due_date' => $m['due_date'] ?: null])
            ->values()
            ->all();

        try {
            $action->handle($this->invoice, $requests);
        } catch (\App\Exceptions\Posting\PostingValidationException $e) {
            $this->addError('milestones', $e->getMessage());

            return;
        }

        $this->invoice->load('paymentRequests');
        $this->loadMilestones();
        $this->editingSchedule = false;
        unset($this->paymentSchedule);
        Flux::toast(variant: 'success', text: __('Payment schedule saved.'));
    }

    protected function loadFieldVisibility(): void
    {
        $settings = $this->company->invoiceSettingsOrNew();

        foreach (self::VISIBILITY_MAP as $key => $column) {
            $this->fieldVisibility[$key] = (bool) $settings->{$column};
        }
    }

    /**
     * Persist a toggle change immediately so the layout sticks for the company.
     * Only the mapped line columns are written, leaving header-field flags intact.
     * A member who can only look changes what they see here, not the company's
     * layout (a property hook runs outside the method permission gate).
     */
    public function updatedFieldVisibility(): void
    {
        if (! CurrentViewer::permits(Activity::Invoices, PermissionAction::Modify)) {
            return;
        }

        $payload = [];

        foreach (self::VISIBILITY_MAP as $key => $column) {
            $payload[$column] = (bool) ($this->fieldVisibility[$key] ?? true);
        }

        InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], $payload);
    }

    /**
     * Columns spanned by the totals labels in the footer: every line column
     * except the final Total amount. Always-on columns are Description, Subtotal
     * and Tax amount (3); Item, Qty, Account, Unit and the Tax code are optional.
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
    public function sendToClient(SendInvoiceToCustomer $action): void
    {
        $this->validate([
            'sendToEmail' => ['required', 'string'],
            'sendCc' => ['nullable', 'string'],
            'sendBcc' => ['nullable', 'string'],
            'sendMessage' => ['nullable', 'string', 'max:2000'],
        ]);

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

        // A human filled in this modal and clicked Send, so it goes out regardless of
        // the customer's automated-email preference, which is left untouched.
        $action->handle($this->company, $this->invoice, $to, (string) $this->sendMessage, $cc, $bcc, bypassOptIn: true);

        Flux::modal('send-invoice')->close();
        Flux::toast(variant: 'success', text: __('Invoice queued for delivery to :email.', ['email' => implode(', ', $to)]));
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function void(InvoicePoster $poster): void
    {
        try {
            $poster->void($this->invoice);
        } catch (\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Invoice voided.'));
        $this->redirectRoute('invoices.index', ['company' => $this->company->slug], navigate: true);
    }

    /**
     * Cents of this invoice's balance the ledger has already settled (via a journal
     * entry to AR) and could therefore be closed without posting anything.
     */
    #[Computed]
    public function reconcilableCents(): int
    {
        return app(InvoiceReconciler::class)->closableCents($this->invoice);
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function reconcile(InvoiceReconciler $reconciler): void
    {
        $closed = $reconciler->reconcileInvoice($this->invoice);

        if ($closed <= 0) {
            Flux::toast(variant: 'warning', text: __('Nothing to close — this balance is still owed in the ledger.'));

            return;
        }

        $this->invoice->refresh();
        unset($this->reconcilableCents);

        Flux::toast(variant: 'success', text: __('Closed :amount already settled in the ledger.', ['amount' => $this->company->currencySymbol($this->invoice->currency_code).number_format($closed / 100, 2)]));
    }

    /**
     * The posted payments applied to this invoice, oldest first.
     *
     * @return Collection<int, ReceiptApplication>
     */
    #[Computed]
    public function payments(): Collection
    {
        return $this->invoice->receiptApplications()
            ->whereHas('receipt', fn ($q) => $q->where('status', ReceiptStatus::Posted->value))
            ->with('receipt.paymentMethod')
            ->get()
            ->sortBy(fn (ReceiptApplication $a) => [$a->receipt->receipt_date->toDateString(), $a->receipt->id])
            ->values();
    }

    /**
     * On a foreign-currency invoice, what each payment in the Payments list
     * converted at: the payment's own exchange rate and the exchange gain (+)
     * or loss (−) of the part applied here, against the rate this invoice was
     * booked at. Keyed by application id; empty on a home-currency invoice.
     * The payment's page has the figure its journal entry booked, which over
     * several invoices can differ from these shares by a cent.
     *
     * @return array<int, array{rate: string, realized_cents: int}>
     */
    #[Computed]
    public function paymentExchange(): array
    {
        if ($this->company->isHomeCurrency($this->invoice->currency_code)) {
            return [];
        }

        $invoiceRate = Currency::normalizeRate($this->invoice->fx_rate);
        $rows = [];

        foreach ($this->payments as $application) {
            $rate = Currency::normalizeRate($application->receipt->getAttribute('fx_rate'));

            if ($rate === null) {
                continue;
            }

            $rows[(int) $application->id] = [
                'rate' => $rate,
                'realized_cents' => RealizedExchange::receivableShareCents((int) $application->amount_cents, $rate, $invoiceRate),
            ];
        }

        return $rows;
    }

    /**
     * The customer's overpayments: home-currency payments with credit left that
     * no invoice took — e.g. a cheque that came in after a card payment had
     * already paid this invoice — plus any payment refunded from this invoice,
     * so its refunds stay listed once the credit is used up. Each carries its
     * live refunds. Oldest first.
     *
     * @return Collection<int, CustomerReceipt>
     */
    #[Computed]
    public function overpayments(): Collection
    {
        if ($this->invoice->contact_id === null
            || ! in_array($this->invoice->status, [InvoiceStatus::Posted, InvoiceStatus::Partial, InvoiceStatus::Paid], true)) {
            return collect();
        }

        $refundedFromHere = CustomerReceipt::query()
            ->where('from_invoice_id', $this->invoice->id)
            ->where('status', '!=', ReceiptStatus::Void->value)
            ->whereNotNull('refunded_receipt_id')
            ->pluck('refunded_receipt_id')
            ->merge(Cheque::query()
                ->where('from_invoice_id', $this->invoice->id)
                ->where('status', '!=', ChequeStatus::Void->value)
                ->whereNotNull('refunded_receipt_id')
                ->pluck('refunded_receipt_id'))
            ->map(fn ($id) => (int) $id)
            ->all();

        return CustomerReceipt::query()
            ->where('contact_id', $this->invoice->contact_id)
            ->where('status', ReceiptStatus::Posted->value)
            ->where('amount_cents', '>', 0)
            ->whereNull('credit_memo_id')
            ->whereNull('refunded_receipt_id')
            ->with([
                'paymentMethod',
                'applications',
                'refundCheques' => fn ($q) => $q->where('status', '!=', ChequeStatus::Void->value)->orderBy('id'),
                'refundReceipts' => fn ($q) => $q->where('status', '!=', ReceiptStatus::Void->value)->orderBy('id'),
            ])
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->get()
            ->filter(fn (CustomerReceipt $payment) => $this->company->isHomeCurrency($payment->currency_code)
                && ($payment->remainingRefundableCents() > 0 || in_array((int) $payment->id, $refundedFromHere, true)))
            ->values();
    }

    /**
     * Overpayment credit left to refund across the customer's payments.
     */
    #[Computed]
    public function overpaymentCreditCents(): int
    {
        return (int) $this->overpayments->sum(fn (CustomerReceipt $payment) => $payment->remainingRefundableCents());
    }

    /**
     * The "From payment" choices in the refund dialog.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function refundSourceOptions(): array
    {
        return $this->refundSources
            ->mapWithKeys(fn (CustomerReceipt $payment) => [(int) $payment->id => __(':no · :date · :method — :amount credit', [
                'no' => $payment->receipt_no,
                'date' => $payment->receipt_date->toDateString(),
                'method' => $payment->paymentMethod?->displayName() ?? __('Payment'),
                'amount' => number_format($payment->remainingRefundableCents() / 100, 2),
            ])])
            ->all();
    }

    /**
     * Refund the newest overpayment first: it is usually the one that crossed.
     */
    protected function eligibleRefundSources(): Collection
    {
        return $this->overpayments
            ->filter(fn (CustomerReceipt $payment) => $payment->remainingRefundableCents() > 0)
            ->sortByDesc(fn (CustomerReceipt $payment) => [$payment->receipt_date->toDateString(), $payment->id])
            ->values();
    }

    protected function removableRefundCheques(): Builder
    {
        return Cheque::query()->whereIn('refunded_receipt_id', $this->overpayments->pluck('id'));
    }

    protected function removableRefundReceipts(): Builder
    {
        return CustomerReceipt::query()->whereIn('refunded_receipt_id', $this->overpayments->pluck('id'));
    }

    protected function refundInvoiceContext(): ?Invoice
    {
        return $this->invoice;
    }

    protected function afterRefundChanged(): void
    {
        unset($this->overpayments, $this->overpaymentCreditCents, $this->refundSourceOptions);
    }

    // The refund spends a payment's credit and leaves the invoice untouched, so
    // these aren't #[GuardsEditLock]: that would re-version the invoice and turn
    // away whoever is editing it. The payment's own lock is checked instead.
    #[Requires([Activity::Cheques, Activity::Receipts], PermissionAction::Create)]
    public function submitRefund(RecordCustomerRefund $action): void
    {
        $this->processRefund($action);
    }

    #[Requires(Activity::Cheques, PermissionAction::Delete)]
    public function deleteRefundCheque(int $chequeId, ChequePoster $poster): void
    {
        $this->removeRefundCheque($chequeId, $poster);
    }

    #[Requires(Activity::Receipts, PermissionAction::Delete)]
    public function deleteRefundReceipt(int $receiptId, ReceiptPoster $poster): void
    {
        $this->removeRefundReceipt($receiptId, $poster);
    }

    #[Requires(null, PermissionAction::Modify)]
    public function uploadAttachments(AttachmentService $service): void
    {
        $this->validate(AttachmentService::uploadRules());

        $service->upload($this->invoice, $this->newAttachments, Auth::id());

        $this->newAttachments = [];
        unset($this->attachments);

        Flux::toast(variant: 'success', text: __('Attachments uploaded.'));
    }

    #[Requires(null, PermissionAction::Modify)]
    public function removeAttachment(int $id, AttachmentService $service): void
    {
        $service->remove(Attachment::findOrFail($id), $this->invoice);

        unset($this->attachments);

        Flux::toast(variant: 'success', text: __('Attachment removed.'));
    }

    #[Computed]
    public function attachments()
    {
        return $this->invoice->attachments()->get();
    }
}; ?>

<section class="w-full">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Invoice') }} {{ $invoice->invoice_no }}</flux:heading>
            <flux:subheading>
                {{ $invoice->contact->display_name }} &middot;
                {{ $invoice->invoice_date->toDateString() }} &middot;
                {{ __('Due') }} {{ $invoice->due_date->toDateString() }}
            </flux:subheading>
            <div class="mt-2 hidden items-center gap-2 lg:flex">
                @switch($invoice->status->value)
                    @case('draft') <flux:badge color="amber">{{ __('Draft') }}</flux:badge> @break
                    @case('posted') <flux:badge color="blue">{{ __('Posted') }}</flux:badge> @break
                    @case('partial') <flux:badge color="indigo">{{ __('Partial') }}</flux:badge> @break
                    @case('paid') <flux:badge color="green">{{ __('Paid') }}</flux:badge> @break
                    @case('void') <flux:badge color="zinc">{{ \App\Enums\InvoiceStatus::Void->label() }}</flux:badge> @break
                @endswitch

                @if ($invoice->journal_entry_id)
                    <flux:badge color="zinc">
                        <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $invoice->journal_entry_id]) }}" wire:navigate class="underline">
                            {{ __('GL entry') }} {{ optional($invoice->journalEntry)->entry_no }}
                        </a>
                    </flux:badge>
                @endif
            </div>

            @if ($invoice->salesRep || $invoice->customer_po || $invoice->contract_contact || $invoice->ship_date || $invoice->ship_via || $invoice->fob || $invoice->tracking_no)
                <div class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm text-muted-foreground" data-test="invoice-meta">
                    @if ($invoice->salesRep)<div>{{ __('Sales rep') }}: {{ $invoice->salesRep->display_name }}</div>@endif
                    @if ($invoice->customer_po)<div>{{ __('PO #') }}: {{ $invoice->customer_po }}</div>@endif
                    @if ($invoice->contract_contact)<div>{{ __('Contract signed with') }}: {{ $invoice->contract_contact }}</div>@endif
                    @if ($invoice->ship_date)<div>{{ __('Ship date') }}: {{ $invoice->ship_date->toDateString() }}</div>@endif
                    @if ($invoice->ship_via)<div>{{ __('Ship via') }}: {{ $invoice->ship_via }}</div>@endif
                    @if ($invoice->fob)<div>{{ __('FOB') }}: {{ $invoice->fob }}</div>@endif
                    @if ($invoice->tracking_no)<div>{{ __('Tracking #') }}: {{ $invoice->tracking_no }}</div>@endif
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($invoice->status !== InvoiceStatus::Void && $invoice->status !== InvoiceStatus::Draft && $invoice->balanceCents() > 0)
                @reaches('receipts.create')
                <flux:button variant="primary" class="!hidden lg:!inline-flex" :href="route('receipts.create', ['company' => $company->slug, 'invoice' => $invoice->id])" wire:navigate data-test="receive-payment-button">
                    {{ __('Receive payment') }}
                </flux:button>
                @endreaches
            @elseif ($this->canRefund)
                <flux:button variant="primary" class="!hidden lg:!inline-flex" icon="banknotes" wire:click="openRefund" data-test="refund-invoice-button">
                    {{ __('Refund to client') }}
                </flux:button>
            @endif

            <flux:dropdown align="end" data-test="invoice-show-field-settings">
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
                <flux:button icon:trailing="chevron-down" data-test="invoice-actions-menu">{{ __('Actions') }}</flux:button>
                <flux:menu>
                    @if ($invoice->status !== InvoiceStatus::Void && $invoice->status !== InvoiceStatus::Draft && $invoice->balanceCents() > 0)
                        @reaches('receipts.create')
                        <flux:menu.item class="lg:hidden" icon="banknotes" :href="route('receipts.create', ['company' => $company->slug, 'invoice' => $invoice->id])" wire:navigate data-test="receive-payment-menu-item">
                            {{ __('Receive payment') }}
                        </flux:menu.item>
                        @endreaches
                    @endif
                    @if ($this->canRefund)
                        {{-- On a paid invoice the header button carries it on wide screens. --}}
                        <flux:menu.item :class="$invoice->balanceCents() <= 0 ? 'lg:hidden' : ''" icon="banknotes" wire:click="openRefund" data-test="refund-invoice-menu-item">
                            {{ __('Refund to client') }}
                        </flux:menu.item>
                    @endif
                    @if ($invoice->status !== InvoiceStatus::Draft)
                        <flux:menu.item icon="printer" :href="route('invoices.print', ['company' => $company->slug, 'invoice' => $invoice->id])" target="_blank" data-test="print-invoice-button">
                            {{ __('Print') }}
                        </flux:menu.item>
                    @endif
                    @if ($invoice->status !== InvoiceStatus::Draft && $invoice->status !== InvoiceStatus::Void)
                        <flux:modal.trigger name="send-invoice">
                            <flux:menu.item icon="paper-airplane" data-test="send-invoice-button">
                                {{ $invoice->member_id ? __('Send to member') : __('Send to client') }}
                            </flux:menu.item>
                        </flux:modal.trigger>
                    @endif
                    @if ($invoice->status !== InvoiceStatus::Void)
                        @reaches('invoices.edit')
                        <flux:menu.item icon="pencil" :href="route('invoices.edit', ['company' => $company->slug, 'invoice' => $invoice->id])" wire:navigate data-test="edit-invoice-button">
                            {{ __('Edit') }}
                        </flux:menu.item>
                        @endreaches
                    @endif
                    @if ($invoice->status !== InvoiceStatus::Void && $invoice->status !== InvoiceStatus::Draft)
                        @reaches('credit-memos.create')
                        <flux:menu.item icon="receipt-refund" :href="route('credit-memos.create', ['company' => $company->slug, 'invoice' => $invoice->id])" wire:navigate data-test="credit-memo-invoice-button">
                            {{ __('Credit Memo') }}
                        </flux:menu.item>
                        @endreaches
                    @endif
                    @if ($invoice->status !== InvoiceStatus::Void && $invoice->status !== InvoiceStatus::Draft && $invoice->balanceCents() > 0 && $this->reconcilableCents > 0)
                        @callable($this, 'reconcile')
                        <flux:menu.item
                            icon="check-circle"
                            wire:click="reconcile"
                            wire:confirm="{{ __('Close the remaining :amount? It was already settled by a journal entry, so no new ledger entry is posted.', ['amount' => $this->company->currencySymbol($this->invoice->currency_code).number_format($this->reconcilableCents / 100, 2)]) }}"
                            data-test="reconcile-invoice-button"
                        >{{ __('Close settled balance') }}</flux:menu.item>
                        @endcallable
                    @endif
                    @if ($invoice->status !== InvoiceStatus::Void && $invoice->status !== InvoiceStatus::Draft)
                        <flux:menu.separator />
                        @callable($this, 'void')
                        <flux:menu.item icon="x-circle" variant="danger" wire:click="void" wire:confirm="{{ __('Void this invoice? A reversing GL entry will be posted.') }}" data-test="void-invoice-button">
                            {{ __('Void') }}
                        </flux:menu.item>
                        @endcallable
                    @endif
                    @if ($this->canOfferDelete)
                        @if ($invoice->status === InvoiceStatus::Void || $invoice->status === InvoiceStatus::Draft)
                            <flux:menu.separator />
                        @endif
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
        <table class="w-full min-w-[42rem] text-sm">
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
                @php $lineAmounts = \App\Support\Sales\DocumentLineSequence::amounts($invoice->lines); @endphp
                @php $lineTotals = \App\Support\Sales\DocumentLineSequence::amounts($invoice->lines, withTax: true); @endphp
                @foreach ($invoice->lines as $line)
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
                            @if ($line->tax_override_cents !== null || $line->secondary_tax_override_cents !== null)
                                <span class="block text-xs text-muted-foreground" data-test="line-tax-as-charged">{{ __('as charged') }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($lineTotals[$loop->index] / 100, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="bg-muted">
                <tr>
                    <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ __('Subtotal') }}</td>
                    <td class="px-4 py-2 text-right font-mono">{{ number_format($invoice->subtotal_cents / 100, 2) }}</td>
                </tr>
                @if ((int) $invoice->document_discount_cents !== 0)
                    <tr data-test="invoice-document-discount">
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ __('Discount') }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ DocumentDiscount::shown((int) $invoice->document_discount_cents) }}</td>
                    </tr>
                @endif
                @php
                    $taxRows = LineTaxBreakdown::forLines($invoice->lines);
                @endphp
                @forelse ($taxRows as $taxRow)
                    <tr data-test="invoice-tax-row">
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ LineTaxBreakdown::labelWithRate($taxRow['label'], $taxRow['rate']) }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($taxRow['tax_cents'] / 100, 2) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ __('Tax') }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($invoice->tax_cents / 100, 2) }}</td>
                    </tr>
                @endforelse
                <tr class="text-base">
                    <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-semibold">
                        {{ __('Total') }}
                        @if ($invoice->currency_code && ! $company->isHomeCurrency($invoice->currency_code))
                            <span class="font-normal text-muted-foreground">{{ $invoice->currency_code }}</span>
                        @endif
                    </td>
                    <td class="px-4 py-2 text-right font-mono font-semibold">{{ number_format($invoice->total_cents / 100, 2) }}</td>
                </tr>
                @if ($invoice->currency_code && ! $company->isHomeCurrency($invoice->currency_code) && $invoice->home_total_cents)
                    <tr>
                        <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right text-xs text-muted-foreground">{{ __('Home equivalent (:code @ :rate)', ['code' => $company->currency_code, 'rate' => rtrim(rtrim((string) $invoice->fx_rate, '0'), '.')]) }}</td>
                        <td class="px-4 py-2 text-right font-mono text-xs text-muted-foreground">{{ number_format($invoice->home_total_cents / 100, 2) }}</td>
                    </tr>
                @endif
                <tr>
                    <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-medium">{{ __('Paid') }}</td>
                    <td class="px-4 py-2 text-right font-mono">{{ number_format($invoice->amount_paid_cents / 100, 2) }}</td>
                </tr>
                <tr class="text-base">
                    <td colspan="{{ $this->lineLeadingColspan }}" class="px-4 py-2 text-right font-semibold">{{ __('Balance due') }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold">{{ number_format($invoice->balanceCents() / 100, 2) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
    @if ($invoice->prices_include_tax)
        <flux:text class="mt-2 text-sm text-muted-foreground" data-test="prices-include-tax-note">{{ __('Prices include tax.') }}</flux:text>
    @endif

    @if ($this->payments->isNotEmpty() || $this->overpayments->isNotEmpty())
        <div class="mt-6 space-y-5 rounded-lg border border-border p-4" data-test="invoice-payments">
            @if ($this->payments->isNotEmpty())
                <div class="space-y-2">
                    <flux:heading size="sm">{{ __('Payments') }}</flux:heading>

                    @foreach ($this->payments as $application)
                        <div class="flex items-center justify-between rounded-md border border-border px-3 py-2 text-sm" wire:key="pay-{{ $application->id }}" data-test="invoice-payment-row">
                            <a href="{{ route('receipts.show', ['company' => $company->slug, 'receipt' => $application->receipt->id]) }}" wire:navigate class="flex flex-wrap items-center gap-2 hover:underline">
                                <flux:icon name="banknotes" class="size-4 text-muted-foreground" />
                                <span>{{ $application->receipt->receipt_no }}</span>
                                <span class="text-muted-foreground">{{ $application->receipt->receipt_date->toDateString() }}</span>
                                @if ($application->receipt->paymentMethod)
                                    <span class="text-muted-foreground">· {{ $application->receipt->paymentMethod->displayName() }}</span>
                                @endif
                                @if ($application->receipt->reference)
                                    <span class="text-muted-foreground">· {{ $application->receipt->reference }}</span>
                                @endif
                                {{-- A foreign invoice: the payment's own rate, and what it gained or lost against the invoice's. --}}
                                @if (array_key_exists($application->id, $this->paymentExchange))
                                    <span class="text-muted-foreground" data-test="invoice-payment-rate">· {{ __('Paid at :rate', ['rate' => $this->paymentExchange[$application->id]['rate']]) }}</span>
                                    @if ($this->paymentExchange[$application->id]['realized_cents'] < 0)
                                        <span class="text-muted-foreground" data-test="invoice-payment-exchange">· {{ __('Exchange loss: :amount', ['amount' => number_format(abs($this->paymentExchange[$application->id]['realized_cents']) / 100, 2).' '.$company->currency_code]) }}</span>
                                    @elseif ($this->paymentExchange[$application->id]['realized_cents'] > 0)
                                        <span class="text-muted-foreground" data-test="invoice-payment-exchange">· {{ __('Exchange gain: :amount', ['amount' => number_format($this->paymentExchange[$application->id]['realized_cents'] / 100, 2).' '.$company->currency_code]) }}</span>
                                    @endif
                                @endif
                            </a>
                            <span class="font-mono">{{ number_format($application->amount_cents / 100, 2) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($this->overpayments->isNotEmpty())
                <div class="space-y-2" data-test="invoice-overpayments">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:heading size="sm">{{ __('Overpayment (customer credit)') }}</flux:heading>
                        <flux:text class="text-sm text-muted-foreground" data-test="invoice-credit-remaining">
                            {{ __('Credit remaining: :amount', ['amount' => number_format($this->overpaymentCreditCents / 100, 2)]) }}
                        </flux:text>
                    </div>
                    <flux:text class="text-sm text-muted-foreground">{{ __('Payments from this customer that no invoice took. Refund them to the client, or apply them to another invoice.') }}</flux:text>

                    @foreach ($this->overpayments as $payment)
                        <div class="space-y-2" wire:key="op-{{ $payment->id }}">
                            <div class="flex items-center justify-between rounded-md border border-border px-3 py-2 text-sm" data-test="invoice-overpayment-row">
                                <a href="{{ route('receipts.show', ['company' => $company->slug, 'receipt' => $payment->id]) }}" wire:navigate class="flex flex-wrap items-center gap-2 hover:underline">
                                    <flux:icon name="banknotes" class="size-4 text-muted-foreground" />
                                    <span>{{ $payment->receipt_no }}</span>
                                    <span class="text-muted-foreground">{{ $payment->receipt_date->toDateString() }}</span>
                                    @if ($payment->paymentMethod)
                                        <span class="text-muted-foreground">· {{ $payment->paymentMethod->displayName() }}</span>
                                    @endif
                                    @if ($payment->reference)
                                        <span class="text-muted-foreground">· {{ $payment->reference }}</span>
                                    @endif
                                </a>
                                <span class="font-mono">{{ number_format($payment->refundableBaseCents() / 100, 2) }}</span>
                            </div>

                            @if ($payment->refundCheques->isNotEmpty() || $payment->refundReceipts->isNotEmpty())
                                <div class="ms-6 space-y-2">
                                    <x-customer-refund.list :company="$company" :cheques="$payment->refundCheques" :receipts="$payment->refundReceipts" />
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    <x-customer-refund.modal
        :contact-name="$invoice->contact?->display_name ?? ''"
        :method="$refundMethod"
        :bank-accounts="$this->refundBankAccounts"
        :deposit-accounts="$this->refundDepositAccounts"
        :payment-methods="$this->refundPaymentMethods"
        :source-options="$this->refundSourceOptions"
        :stripe-source="$this->selectedRefundSource?->stripe_payment_intent_id !== null"
    />

    {{-- Milestone / deposit payment schedule. An invoice for 0.00 asks for nothing. --}}
    @if ($invoice->status !== InvoiceStatus::Void && (int) $invoice->total_cents !== 0)
        <div class="mt-6 rounded-lg border border-border" data-test="payment-schedule">
            <div class="flex items-center justify-between border-b border-border bg-muted px-4 py-2">
                <span class="font-medium">{{ __('Payment schedule') }}</span>
                <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="$toggle('editingSchedule')" data-test="edit-schedule">{{ __('Edit') }}</flux:button>
            </div>

            @if (! $editingSchedule)
                @if ($this->paymentSchedule->isNotEmpty())
                    <table class="w-full text-sm">
                        <tbody class="divide-y divide-border">
                            @foreach ($this->paymentSchedule as $row)
                                <tr data-test="schedule-row">
                                    <td class="px-4 py-2">{{ $row['request']->label }}</td>
                                    <td class="px-4 py-2 text-muted-foreground">{{ $row['request']->due_date?->toDateString() }}</td>
                                    <td class="px-4 py-2 text-right font-mono">{{ number_format($row['request']->amount_cents / 100, 2) }}</td>
                                    <td class="px-4 py-2 text-right">
                                        <flux:badge size="sm" :color="$row['status'] === \App\Enums\PaymentRequestStatus::Paid ? 'green' : ($row['status'] === \App\Enums\PaymentRequestStatus::Cancelled ? 'zinc' : 'amber')">{{ $row['status']->label() }}</flux:badge>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <div class="px-4 py-4 text-sm text-muted-foreground">{{ __('No payment schedule. Add deposit or progress milestones for this invoice.') }}</div>
                @endif
            @else
                <div class="space-y-3 p-4">
                    @error('milestones') <flux:text class="text-red-600" data-test="schedule-error">{{ $message }}</flux:text> @enderror
                    @foreach ($milestones as $i => $milestone)
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-12" data-test="milestone-edit-row" wire:key="milestone-{{ $i }}">
                            <flux:input wire:model="milestones.{{ $i }}.label" :placeholder="__('e.g. 50% deposit')" class="sm:col-span-4" />
                            <flux:select wire:model.live="milestones.{{ $i }}.type" class="sm:col-span-3">
                                <flux:select.option value="percent">{{ __('Percentage') }}</flux:select.option>
                                <flux:select.option value="fixed">{{ __('Fixed amount') }}</flux:select.option>
                            </flux:select>
                            <flux:input wire:model="milestones.{{ $i }}.value" :placeholder="$milestone['type'] === 'percent' ? '50' : '0.00'" class="sm:col-span-2" />
                            <flux:input type="date" wire:model="milestones.{{ $i }}.due_date" class="sm:col-span-2" />
                            <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeMilestone({{ $i }})" class="sm:col-span-1" data-test="remove-milestone" />
                        </div>
                    @endforeach
                    <div class="flex items-center gap-2">
                        <flux:button size="sm" variant="ghost" icon="plus" wire:click="addMilestone" data-test="add-milestone">{{ __('Add milestone') }}</flux:button>
                        @callable($this, 'savePaymentSchedule')
                        <flux:button size="sm" variant="primary" wire:click="savePaymentSchedule" data-test="save-schedule">{{ __('Save schedule') }}</flux:button>
                        @endcallable
                    </div>
                </div>
            @endif
        </div>
    @endif

    @php
        $taxRegistrations = $invoice->lines
            ->flatMap(fn ($line) => [optional($line->taxCode)->agency, optional($line->secondaryTaxCode)->agency])
            ->filter(fn ($agency) => $agency && filled($agency->registration_number))
            ->unique('id')
            ->values();
    @endphp

    @if ($taxRegistrations->isNotEmpty())
        <div class="mt-4 space-y-1 text-sm text-muted-foreground" data-test="invoice-tax-registrations">
            @foreach ($taxRegistrations as $agency)
                <div>{{ $agency->label() }}: <span class="font-mono">{{ $agency->registration_number }}</span></div>
            @endforeach
        </div>
    @endif

    @if ($invoice->memo)
        <flux:text class="mt-4 text-muted-foreground">{{ $invoice->memo }}</flux:text>
    @endif

    @if ($invoice->customer_message)
        <flux:text class="mt-2 text-muted-foreground" data-test="invoice-customer-message">{{ $invoice->customer_message }}</flux:text>
    @endif

    <div class="mt-6 space-y-3 rounded-lg border border-border p-4" data-test="invoice-attachments">
        <flux:heading size="sm">{{ __('Attachments') }}</flux:heading>

        @forelse ($this->attachments as $att)
            <div class="flex items-center justify-between rounded-md border border-border px-3 py-2" wire:key="att-{{ $att->id }}" data-test="invoice-attachment-row">
                <x-attachment-link :attachment="$att" :company="$company" />
                @callable($this, 'removeAttachment')
                <flux:button variant="ghost" size="sm" icon="x-mark"
                    wire:click="removeAttachment({{ $att->id }})"
                    wire:confirm="{{ __('Remove this attachment?') }}"
                    data-test="invoice-attachment-remove" />
                @endcallable
            </div>
        @empty
            <flux:text class="text-sm text-muted-foreground">{{ __('No attachments yet.') }}</flux:text>
        @endforelse

        <x-attachment-dropzone model="newAttachments"
            accept=".pdf,image/*,.doc,.docx,.xls,.xlsx"
            :description="__('PDF, images, or Office docs up to 10 MB each.')"
            data-test="invoice-attachment-input" />

        @error('newAttachments.*') <flux:text class="text-sm text-red-600">{{ $message }}</flux:text> @enderror

        @if (count($newAttachments) > 0)
            @callable($this, 'uploadAttachments')
            <flux:button variant="filled" wire:click="uploadAttachments" data-test="invoice-attachment-upload">
                {{ __('Upload :count file(s)', ['count' => count($newAttachments)]) }}
            </flux:button>
            @endcallable
        @endif
    </div>

    <flux:modal name="send-invoice" class="md:w-[32rem]">
        <form wire:submit="sendToClient" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ $invoice->member_id ? __('Send invoice to member') : __('Send invoice to client') }}</flux:heading>
                <flux:subheading>{{ $company->invoiceSettingsOrNew()->email_include_link
                    ? __('They get a one-click link to view and pay invoice :no, with the PDF attached.', ['no' => $invoice->invoice_no])
                    : __('They get invoice :no as a PDF, with no links.', ['no' => $invoice->invoice_no]) }}</flux:subheading>
            </div>

            <x-two-factor-required :feature="\App\Enums\SensitiveFeature::CustomerEmail" :company="$company" />

            @unless ($invoice->contact?->invoice_emails_enabled)
                <flux:callout icon="information-circle" data-test="send-invoice-opted-out">
                    {{ __('This customer has automated invoice emails turned off. Sending now will still reach them, and will not change that setting.') }}
                </flux:callout>
            @endunless

            @php($emailSettings = $company->invoiceSettingsOrNew())
            <flux:field>
                <flux:label>{{ __('Replies go to') }}</flux:label>
                <flux:input
                    type="text"
                    :value="$emailSettings->email_from_address ?: __('System default')"
                    readonly
                    variant="filled"
                    data-test="send-invoice-from"
                />
                <flux:description>
                    {{ __('Change this under') }}
                    <flux:link :href="route('settings.invoices', ['company' => $company])" wire:navigate>{{ __('Invoice settings') }}</flux:link>.
                </flux:description>
            </flux:field>

            <flux:input wire:model="sendToEmail" :label="__('To')" required :description="__('Separate multiple addresses with commas.')" data-test="send-invoice-to" />

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model="sendCc" :label="__('CC')" data-test="send-invoice-cc" />
                <flux:input wire:model="sendBcc" :label="__('BCC')" data-test="send-invoice-bcc" />
            </div>

            <flux:checkbox wire:model="sendCcSelf" :label="__('CC my business email')" :description="implode(', ', $company->businessEmailsFor(auth()->user()))" data-test="send-invoice-cc-self" />

            <flux:textarea wire:model="sendMessage" :label="__('Message')" rows="5" data-test="send-invoice-message" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" icon="paper-airplane" data-test="send-invoice-submit">
                    {{ __('Send') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$invoice" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
