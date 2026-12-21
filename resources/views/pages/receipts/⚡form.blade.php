<?php

use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\LockedRows;
use App\Livewire\Concerns\EntersExchangeRate;
use App\Livewire\Concerns\GuardsEditLockedForm;
use App\Livewire\Concerns\HandlesPeriodLockOverride;
use App\Livewire\DocumentSave;
use App\Livewire\NumberedDocumentForm;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Rules\MoneyString;
use App\Rules\PaymentDepositAccount;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\DocumentCurrencyGuard;
use App\Services\Posting\ReceiptPoster;
use App\Support\Accounting\HomeCurrency;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

new #[Title('Receive payment')] class extends NumberedDocumentForm {
    use EntersExchangeRate;
    use GuardsEditLockedForm;
    use HandlesPeriodLockOverride;

    public Company $company;

    public ?CustomerReceipt $receipt = null;

    /** Set by selectContact() and friends, which rebuild the apply table to match. */
    #[Locked]
    public ?int $contact_id = null;

    public string $contact_query = '';

    public bool $contact_creating = false;

    public string $new_contact_name = '';

    public string $receipt_no = '';

    public string $receipt_date = '';

    public ?int $deposit_to_account_id = null;

    public ?int $payment_method_id = null;

    public string $reference = '';

    public string $amount = '';

    public string $memo = '';

    /**
     * Built on the server by refreshApplyTable(). Only each row's Apply cell is
     * the browser's to change: which invoice a row pays, and what it still
     * owes, are refused like a #[Locked] property.
     *
     * @var array<int, array{invoice_id: int, invoice_no: string, due_date: string, balance: int, apply: string}>
     */
    #[LockedRows(except: 'apply')]
    public array $applyTable = [];

    /**
     * Already paid back to the customer out of this payment's unapplied credit
     * (refund cheques and card refunds). That much of the amount can't be
     * applied to invoices, and the customer can't change while it stands.
     */
    #[Locked]
    public int $refundedCents = 0;

    protected function editLockRecord(): ?Model
    {
        return $this->receipt;
    }

    protected function exchangeRateDocument(): ?Model
    {
        return $this->receipt;
    }

    protected function exchangeRateCurrencyCode(): ?string
    {
        return $this->currencyOfDocumentOrContact($this->contact_id);
    }

    protected function exchangeRateDate(): string
    {
        return $this->receipt_date;
    }

    protected function numberedDocument(): array
    {
        return ['receipt_no', CustomerReceipt::class, $this->receipt];
    }

    public function mount(Company $company, ?CustomerReceipt $receipt = null): void
    {
        $this->company = $company;

        if ($receipt && $receipt->exists) {
            abort_if($receipt->status === ReceiptStatus::Void, 403, __('Voided receipts cannot be edited.'));
            abort_if($receipt->isRefund(), 403, __('A refund can\'t be edited. Remove it and record it again.'));

            // A payment received on an invoice (its Payment line) is edited on the invoice.
            if ($receipt->isFromInvoicePaymentLine()) {
                Flux::toast(variant: 'warning', text: __('This payment was received on an invoice. Change it on the invoice.'));
                $this->redirectRoute('invoices.show', ['company' => $company->slug, 'invoice' => $receipt->paid_on_invoice_id]);

                return;
            }

            $this->refundedCents = $receipt->refundedCents();

            $this->receipt = $receipt->load('applications.invoice');
            $this->contact_id = $receipt->contact_id;
            $this->receipt_no = $receipt->receipt_no;
            $this->receipt_date = $receipt->receipt_date->toDateString();
            $this->deposit_to_account_id = $receipt->deposit_to_account_id;
            $this->payment_method_id = $receipt->payment_method_id;
            $this->reference = $receipt->reference ?? '';
            $this->amount = number_format($receipt->amount_cents / 100, 2, '.', '');
            $this->memo = $receipt->memo ?? '';

            $this->refreshApplyTable();
            $this->syncExchangeRate();

            return;
        }

        $this->receipt_date = $this->company->currentDateTime()->toDateString();
        $this->suggestNumber(app(DocumentNumberGenerator::class)->next($company, CustomerReceipt::class, 'receipt_no', 'REC'));

        $undeposited = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->where('is_active', true)->first();

        $this->deposit_to_account_id = $undeposited?->id ?? $this->bankAccounts->first()?->id;

        if (request('invoice')) {
            $inv = Invoice::find((int) request('invoice'));
            if ($inv) {
                $this->contact_id = $inv->contact_id;
                // An invoice in another currency can't take this payment (see otherCurrencyNotes()).
                $this->amount = $this->otherCurrencyNote($inv) === null ? number_format($inv->balanceCents() / 100, 2, '.', '') : '';
                $this->refreshApplyTable();
                $this->applyContactPaymentDefault();
            }
        }

        $this->syncExchangeRate();
    }

    public string $recent_invoice_id = '';

    public function selectContact(int $id): void
    {
        if ($this->customerLocked()) {
            return;
        }

        $this->contact_id = $id;
        $this->contact_creating = false;
        $this->new_contact_name = '';
        $this->contact_query = '';
        $this->resetErrorBag(['contact_id', 'new_contact_name']);

        $this->refreshApplyTable();
        $this->applyContactPaymentDefault();
        $this->syncExchangeRate();
    }

    /**
     * Pre-load the customer's preferred payment method (set on their profile) when one
     * is configured, so receiving a payment defaults to how they usually pay.
     */
    protected function applyContactPaymentDefault(): void
    {
        if (! $this->contact_id) {
            return;
        }

        $preferred = Contact::query()->whereKey($this->contact_id)->value('preferred_payment_method_id');

        if ($preferred) {
            $this->payment_method_id = (int) $preferred;
        }
    }

    /**
     * Quick-pick a customer from a recent open invoice. Sets the customer and
     * loads their open invoices into the apply table; the amount stays blank
     * for the user to enter.
     */
    public function updatedRecentInvoiceId(string $value): void
    {
        $invoice = $value === '' ? null : Invoice::find((int) $value);

        $this->recent_invoice_id = '';

        if (! $invoice) {
            return;
        }

        $this->selectContact($invoice->contact_id);
    }

    public function startNewContact(): void
    {
        if ($this->customerLocked()) {
            return;
        }

        $this->distributionIsAuto = true;
        $this->new_contact_name = trim($this->contact_query);
        $this->contact_creating = true;
        $this->contact_id = null;
        $this->contact_query = '';
        $this->applyTable = [];
        $this->resetErrorBag(['contact_id', 'new_contact_name']);
        $this->syncExchangeRate();
    }

    public function clearContact(): void
    {
        if ($this->customerLocked()) {
            return;
        }

        $this->distributionIsAuto = true;
        $this->contact_id = null;
        $this->contact_creating = false;
        $this->new_contact_name = '';
        $this->contact_query = '';
        $this->applyTable = [];
        $this->resetErrorBag(['contact_id', 'new_contact_name']);
        $this->syncExchangeRate();
    }

    /**
     * True while the apply table holds a distribution autoApply() produced.
     * It turns false as soon as the distribution is someone's decision — loaded
     * from an existing receipt, or typed into an Apply cell — and from then on a
     * changed amount is NOT re-walked over the table: that walk goes oldest due
     * date first, so on an edit it would silently pull a payment off the
     * invoice it was meant for. (Amount syncs live per keystroke, which is why
     * the guard cannot simply be "the table has numbers in it".)
     */
    public bool $distributionIsAuto = true;

    /**
     * An exchange rate the form filled in follows the date; one that was
     * typed, or saved on the payment, stays.
     */
    public function updatedReceiptDate(): void
    {
        $this->syncExchangeRate();
    }

    public function updatedAmount(): void
    {
        if (! $this->distributionIsAuto) {
            return;
        }

        $this->autoApply();
    }

    public function updatedApplyTable(mixed $value = null, ?string $key = null): void
    {
        $this->distributionIsAuto = false;
    }

    protected function refreshApplyTable(): void
    {
        $this->applyTable = [];

        if (! $this->contact_id) {
            return;
        }

        // When editing an existing receipt for the same contact, pre-fill from
        // its applications. The balance column shows what the invoice would
        // owe IF this receipt didn't exist (current balance + what THIS
        // receipt already applied) — that's the headroom for re-application.
        $existingApplications = collect();
        $editingSameContact = $this->receipt?->exists && $this->receipt->contact_id === $this->contact_id;

        if ($editingSameContact) {
            // Added up, because the API lets a payment name an invoice twice.
            $existingApplications = $this->receipt->applications->groupBy('invoice_id')->map(fn ($rows): int => (int) $rows->sum('amount_cents'));
        }

        $invoices = Invoice::query()
            ->with('contact:id,currency_code')
            ->where('contact_id', $this->contact_id)
            ->where(function ($q) use ($existingApplications) {
                $q->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value]);

                if ($existingApplications->isNotEmpty()) {
                    // Include invoices the receipt already applies to even if now paid
                    $q->orWhereIn('id', $existingApplications->keys()->all());
                }
            })
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            // One an earlier release applied this receipt to stays, whatever its currency.
            ->filter(fn (Invoice $inv): bool => $existingApplications->has($inv->id) || $this->otherCurrencyNote($inv) === null);

        // The same open balance SaveReceipt holds each application to: what the
        // invoice owes, treating this receipt's own existing application as
        // un-applied, so the user sees the full headroom they can re-apply.
        $balances = app(ReceiptPoster::class)->openBalancesFor($invoices, $this->receipt);

        foreach ($invoices as $inv) {
            $existingApplied = $existingApplications->get($inv->id, 0);

            $this->applyTable[] = [
                'invoice_id' => $inv->id,
                'invoice_no' => $inv->invoice_no,
                'due_date' => $inv->due_date->toDateString(),
                'balance' => $balances[$inv->id] ?? 0,
                'apply' => number_format($existingApplied / 100, 2, '.', ''),
            ];
        }

        // Don't auto-apply on initial edit load — keep the user's existing distribution.
        if ($editingSameContact) {
            $this->distributionIsAuto = false;

            return;
        }

        $this->autoApply();
    }

    /**
     * Why this payment can't pay the invoice, when they are in different
     * currencies. A saved payment keeps its own; any other is in the customer's.
     */
    protected function otherCurrencyNote(Invoice $invoice): ?string
    {
        $currency = $this->receipt !== null && $this->receipt->contact_id === $invoice->contact_id
            ? $this->receipt->currency_code
            : $invoice->contact?->currency_code;

        return app(DocumentCurrencyGuard::class)->refusal($this->company, $invoice, $currency);
    }

    /**
     * Why the customer's open invoices in another currency than this payment
     * aren't among those to apply it to.
     *
     * @return list<string>
     */
    #[Computed]
    public function otherCurrencyNotes(): array
    {
        if (! $this->contact_id) {
            return [];
        }

        return Invoice::query()
            ->with('contact:id,currency_code')
            ->where('contact_id', $this->contact_id)
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value])
            ->whereNotIn('id', array_column($this->applyTable, 'invoice_id'))
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->map(fn (Invoice $invoice): ?string => $this->otherCurrencyNote($invoice))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * A refunded payment stays with its customer: the refund paid that customer back.
     */
    public function customerLocked(): bool
    {
        return $this->refundedCents > 0;
    }

    /**
     * Walk the apply table top-to-bottom, applying available cents until the receipt is consumed.
     * Credit already refunded to the customer isn't available to apply.
     */
    protected function autoApply(): void
    {
        try {
            $remaining = $this->amount === '' ? 0 : Money::fromString($this->amount)->cents;
        } catch (\Throwable) {
            $remaining = 0;
        }

        $remaining = max(0, $remaining - $this->refundedCents);

        foreach ($this->applyTable as $i => $row) {
            $applied = min($remaining, $row['balance']);
            $this->applyTable[$i]['apply'] = number_format($applied / 100, 2, '.', '');
            $remaining -= $applied;
        }

        $this->distributionIsAuto = true;
    }

    /**
     * Save and (re)post as ONE unit of work, as the API does: a repost refused
     * by the poster (locked period, bad amount) must roll the rewritten
     * applications back too, or the invoices would be left re-applied on paper
     * with nothing recomputed.
     */
    public function save(ReceiptPoster $poster): void
    {
        $wasPosted = $this->receipt?->journal_entry_id !== null;

        try {
            $receipt = DocumentSave::whole($this, function () use ($wasPosted, $poster): CustomerReceipt {
                $receipt = app(SaveReceipt::class)->handle($this->validatedPaymentData(), $this->receipt);

                $wasPosted ? $poster->repost($receipt) : $poster->post($receipt);

                return $receipt;
            }, $this->receipt);
        } catch (PeriodLockedException $e) {
            if (! $this->offerPeriodLockOverride($e, 'save')) {
                $this->addError('amount', $e->getMessage());
            }

            return;
        } catch (\RuntimeException $e) {
            $this->addError('amount', $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: $wasPosted ? __('Receipt updated.') : __('Payment recorded.'));
        $this->redirectRoute('receipts.show', ['company' => $this->company->slug, 'receipt' => $receipt->id], navigate: true);
    }

    /**
     * Validate the form and shape it into the payload {@see SaveReceipt} takes.
     *
     * @return array<string, mixed>
     */
    protected function validatedPaymentData(): array
    {
        $companyId = $this->company->id;

        if ($this->contact_creating) {
            $this->validate(
                ['new_contact_name' => ['required', 'string', 'max:255']],
                attributes: ['new_contact_name' => __('customer name')],
            );

            $contact = Contact::create([
                'display_name' => trim($this->new_contact_name),
                'is_customer' => true,
                'is_active' => true,
            ]);

            $this->contact_id = $contact->id;
            $this->contact_creating = false;
            $this->new_contact_name = '';
        }

        $validated = $this->validate([
            'contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->where('company_id', $companyId)->where('is_customer', true)],
            'receipt_no' => $this->numberRules(),
            'receipt_date' => ['required', 'date'],
            'deposit_to_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId), new PaymentDepositAccount($this->receipt?->deposit_to_account_id)],
            'payment_method_id' => ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('company_id', $companyId)],
            'reference' => ['nullable', 'string', 'max:100'],
            'amount' => ['required', 'string', new MoneyString],
            'memo' => ['nullable', 'string'],
            ...$this->exchangeRateRules(),
        ], $this->exchangeRateMessages());

        $amountCents = Money::fromString($validated['amount'])->cents;

        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => __('Amount must be greater than zero.')]);
        }

        $applications = [];
        $totalApplied = 0;

        // Each row's invoice is the server's (#[LockedRows] refuses any other);
        // SaveReceipt checks it is this customer's, still open, and owes at
        // least the amount — against its balance now, not the one the table
        // showed when it was built.
        foreach ($this->applyTable as $row) {
            $applyCents = Money::tryFromString((string) $row['apply'])?->cents ?? 0;

            if ($applyCents <= 0) {
                continue;
            }

            $applications[] = ['invoice_id' => (int) $row['invoice_id'], 'amount_cents' => $applyCents];
            $totalApplied += $applyCents;
        }

        if ($totalApplied > $amountCents) {
            throw ValidationException::withMessages(['applyTable' => __('Applied total exceeds payment amount.')]);
        }

        if ($this->refundedCents > 0 && $totalApplied + $this->refundedCents > $amountCents) {
            throw ValidationException::withMessages(['applyTable' => __(':refunded of this payment has been refunded to the customer, so at most :max can be applied to invoices.', [
                'refunded' => Money::fromCents($this->refundedCents)->toDecimalString(),
                'max' => Money::fromCents(max(0, $amountCents - $this->refundedCents))->toDecimalString(),
            ])]);
        }

        return [
            'contact_id' => $validated['contact_id'],
            'receipt_no' => $this->numberToSave(),
            'receipt_date' => $validated['receipt_date'],
            'deposit_to_account_id' => $validated['deposit_to_account_id'],
            'payment_method_id' => $validated['payment_method_id'] ?: null,
            'reference' => $validated['reference'] ?: null,
            'amount_cents' => $amountCents,
            // The bank's rate, on a foreign-currency payment only.
            'fx_rate' => $this->exchangeRateForSave(),
            'memo' => $validated['memo'] ?: null,
            'applications' => $applications,
        ];
    }

    #[Computed]
    public function customers()
    {
        $query = Contact::query()->where('is_customer', true)->where('is_active', true);

        if (trim($this->contact_query) !== '') {
            $query->where('display_name', 'like', '%'.trim($this->contact_query).'%');
        }

        return $query->orderBy('display_name')->limit(50)->get(['id', 'display_name']);
    }

    #[Computed]
    public function selectedContactName(): ?string
    {
        return $this->contact_id
            ? Contact::query()->where('id', $this->contact_id)->value('display_name')
            : null;
    }

    /**
     * Recent invoices with an open balance, newest first — a shortcut for
     * picking the customer to receive a payment from.
     */
    #[Computed]
    public function recentInvoices()
    {
        return Invoice::query()
            ->whereIn('status', [InvoiceStatus::Posted->value, InvoiceStatus::Partial->value])
            ->with('contact:id,display_name,currency_code')
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'contact_id', 'invoice_no', 'invoice_date', 'total_cents', 'amount_paid_cents', 'currency_code'])
            // A payment is in the customer's currency and can't pay one in another.
            ->filter(fn (Invoice $invoice): bool => app(DocumentCurrencyGuard::class)->refusal($this->company, $invoice, $invoice->contact?->currency_code) === null);
    }

    #[Computed]
    public function depositToOptions()
    {
        // Active bank/undeposited accounts, plus whatever is already selected so an
        // edit never silently drops a since-deactivated account.
        return Account::query()
            ->where(function ($q) {
                $q->where(fn ($inner) => $inner->paymentDepositAccounts()->where('is_active', true));

                if ($this->deposit_to_account_id) {
                    $q->orWhere('id', $this->deposit_to_account_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'subtype']);
    }

    #[Computed]
    public function bankAccounts()
    {
        return Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->get(['id']);
    }

    #[Computed]
    public function paymentMethodOptions()
    {
        return PaymentMethod::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Outstanding credit for the selected customer, with the open-invoice total and
     * net balance, so the user can see why an invoice's own balance differs from
     * what the customer actually owes. Null when no customer or no credit.
     *
     * All three are home-currency cents, as the ledger is: the apply table shows a
     * foreign customer's invoices in their own currency, at whatever rates.
     *
     * @return array{credit: int, open_invoices: int, net: int}|null
     */
    #[Computed]
    public function creditSummary(): ?array
    {
        if (! $this->contact_id) {
            return null;
        }

        $openInvoices = array_sum(array_column($this->applyTable, 'balance'));

        if ($this->company->isMulticurrencyEnabled()) {
            $shown = array_column($this->applyTable, 'balance', 'invoice_id');
            $openInvoices = HomeCurrency::applyTableTotal($this->company, Invoice::query()->whereKey(array_keys($shown))->get(), $shown);
        }

        // The customer's existing on-account credit = the gap between their open invoices
        // and their true GL AR balance (credit memos + unapplied payments + GL credits).
        // Same figure AR Aging uses; floored so a net-credit customer reads $0 owing.
        $arAccountIds = Account::query()
            ->where('company_id', $this->company->id)
            ->where('subtype', AccountSubtype::AccountsReceivable->value)
            ->pluck('id');

        $glAr = $arAccountIds->isEmpty() ? 0 : (int) DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $this->company->id)
            ->where('je.is_posted', true)
            ->whereIn('jl.account_id', $arAccountIds)
            ->where('jl.contact_id', $this->contact_id)
            ->sum(DB::raw('jl.debit_cents - jl.credit_cents'));

        $credit = max(0, $openInvoices - max(0, $glAr));

        if ($credit <= 0) {
            return null;
        }

        return [
            'credit' => $credit,
            'open_invoices' => $openInvoices,
            'net' => $openInvoices - $credit,
        ];
    }

    /**
     * Receipt amount not applied to any invoice — it posts to AR as an on-account
     * customer credit (an overpayment / prepayment), not lost. Surfaced so it's never silent.
     */
    public function unappliedCents(): int
    {
        try {
            $amount = $this->amount === '' ? 0 : Money::fromString($this->amount)->cents;
        } catch (\Throwable) {
            $amount = 0;
        }

        return max(0, $amount - $this->totalApplied() - $this->refundedCents);
    }

    public function totalApplied(): int
    {
        $total = 0;
        foreach ($this->applyTable as $row) {
            try {
                $total += Money::fromString($row['apply'] === '' ? '0' : $row['apply'])->cents;
            } catch (\Throwable) {
            }
        }

        return $total;
    }

    /**
     * The amount as typed, in cents; 0 while it is blank or half-typed.
     */
    public function amountCents(): int
    {
        return Money::tryFromString($this->amount)?->cents ?? 0;
    }
}; ?>

<section class="w-full">
    @if ($editLockBlocked) <x-edit-lock.blocked :lock="$this->editLockView" /> @else
    <x-edit-lock.status :lock="$this->editLockView" />

    <flux:heading size="xl" level="1" class="mb-6">{{ __('Receive payment') }}</flux:heading>

    <form wire:submit="save" class="space-y-6">
        @if ($this->recentInvoices->isNotEmpty())
            <flux:select
                wire:model.live="recent_invoice_id"
                :label="__('Quick pick from a recent invoice')"
                class="md:max-w-md"
                data-test="receipt-recent-invoices"
            >
                <flux:select.option value="">{{ __('Recent invoices…') }}</flux:select.option>
                @foreach ($this->recentInvoices as $inv)
                    <flux:select.option :value="$inv->id">
                        {{ $inv->invoice_no }} — {{ $inv->contact?->display_name }} ({{ $inv->invoice_date->toDateString() }})
                    </flux:select.option>
                @endforeach
            </flux:select>
        @endif

        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            @if ($this->customerLocked())
                <flux:input :value="$this->selectedContactName" :label="__('Customer')" readonly
                    :description="__('Part of this payment was refunded to this customer, so it stays with them.')"
                    data-test="receipt-customer-locked" />
            @else
                <x-contact-combo
                    :label="__('Customer')"
                    :placeholder="__('Search or type to add a new customer…')"
                    :add-label="__('customer')"
                    :options="$this->customers"
                    :selected-id="$contact_id"
                    :selected-name="$this->selectedContactName"
                    :query="$contact_query"
                    :creating="$contact_creating"
                    :new-name="$new_contact_name"
                    data-test="receipt-customer-combo"
                />
            @endif

            <flux:input wire:model="receipt_no" :label="__('Receipt #')" required data-test="receipt-no-input" />
            <flux:input type="date" wire:model.live="receipt_date" :label="__('Date')" required data-test="receipt-date-input" />
            <x-amount-input model="amount" :label="__('Amount')" placeholder="0.00" required data-test="receipt-amount-input" />

            <flux:select wire:model="deposit_to_account_id" :label="__('Deposit to')" required data-test="receipt-deposit-select">
                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                @foreach ($this->depositToOptions as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model="payment_method_id" :label="__('Payment method')" data-test="receipt-method-select">
                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                @foreach ($this->paymentMethodOptions as $m)
                    <flux:select.option :value="$m->id">{{ $m->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="reference" :label="__('Reference')" :placeholder="$company->jurisdiction->chequeLabel('ref')" />
        </div>

        {{-- A payment in a foreign currency converts at its own rate: the bank's. --}}
        @if ($this->exchangeRateCurrency())
            <x-exchange-rate-field
                :currency="$this->exchangeRateCurrency()"
                :home="$company->currency_code"
                :rate="$fx_rate"
                :amount-cents="$this->amountCents()"
                :on-file="$fxRateOnFile"
                :fixed="$fxRateFixed"
                :help="__('Type the rate your bank used. It is saved on this payment only and does not change the rates in Settings.')"
            />
        @endif

        <flux:input wire:model="memo" :label="__('Memo')" />

        @if ($this->creditSummary)
            @php($summary = $this->creditSummary)
            {{-- The rest of the form is in the payment's currency, so say which this is. --}}
            @php($homeUnit = $this->exchangeRateCurrency() ? ' '.$company->currency_code : '')
            <div class="rounded-lg border border-emerald-300 bg-emerald-50 p-4 dark:border-emerald-700/60 dark:bg-emerald-950/30" data-test="receipt-credit-summary">
                <div class="flex items-start gap-3">
                    <flux:icon name="receipt-refund" class="mt-0.5 size-5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <div class="flex-1">
                        <flux:text class="font-medium text-emerald-800 dark:text-emerald-200">
                            {{ __('This customer has :amount in available credit.', ['amount' => number_format($summary['credit'] / 100, 2).$homeUnit]) }}
                            <flux:link
                                :href="route('reports.contact-statement', ['company' => $company->slug, 'contact' => $contact_id, 'kind' => 'ar'])"
                                wire:navigate
                                data-test="receipt-credit-statement-link"
                            >{{ __('See AR Statement') }}</flux:link>
                        </flux:text>
                        <flux:text class="mt-1 text-sm text-emerald-700/90 dark:text-emerald-300/90">
                            {{ __('Credit memos reduce the customer\'s overall balance, not a single invoice — so an invoice can still show its full amount.') }}
                        </flux:text>
                        <div class="mt-2 grid grid-cols-3 gap-3 text-sm">
                            <div>
                                <div class="text-muted-foreground">{{ __('Open invoices') }}</div>
                                <div class="font-mono" data-test="receipt-credit-open">{{ number_format($summary['open_invoices'] / 100, 2) }}{{ $homeUnit }}</div>
                            </div>
                            <div>
                                <div class="text-muted-foreground">{{ __('Available credit') }}</div>
                                <div class="font-mono">({{ number_format($summary['credit'] / 100, 2) }}){{ $homeUnit }}</div>
                            </div>
                            <div>
                                <div class="text-muted-foreground">{{ __('Net balance') }}</div>
                                <div class="font-mono font-semibold" data-test="receipt-credit-net">{{ number_format($summary['net'] / 100, 2) }}{{ $homeUnit }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        @if (! empty($applyTable))
            <div>
                <flux:heading class="mb-2">{{ __('Apply to invoices') }}</flux:heading>
                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted">
                            <tr>
                                <th class="px-3 py-2 text-left">{{ __('Invoice') }}</th>
                                <th class="px-3 py-2 text-left">{{ __('Due') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Open balance') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Apply') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($applyTable as $i => $row)
                                <tr wire:key="apply-{{ $row['invoice_id'] }}" data-test="apply-row">
                                    <td class="px-3 py-2 font-mono">{{ $row['invoice_no'] }}</td>
                                    <td class="px-3 py-2">{{ $row['due_date'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono">{{ number_format($row['balance'] / 100, 2) }}</td>
                                    <td class="px-3 py-2">
                                        <x-amount-input model="applyTable.{{ $i }}.apply" class="text-right" data-test="apply-input" />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-muted">
                            <tr>
                                <td colspan="3" class="px-3 py-2 text-right font-medium">{{ __('Total applied') }}</td>
                                <td class="px-3 py-2 text-right font-mono" data-test="total-applied">{{ number_format($this->totalApplied() / 100, 2) }}</td>
                            </tr>
                            @if ($refundedCents > 0)
                                <tr>
                                    <td colspan="3" class="px-3 py-2 text-right font-medium">{{ __('Refunded to customer') }}</td>
                                    <td class="px-3 py-2 text-right font-mono" data-test="receipt-refunded">{{ number_format($refundedCents / 100, 2) }}</td>
                                </tr>
                            @endif
                            @if ($this->unappliedCents() > 0)
                                <tr class="text-amber-700 dark:text-amber-400">
                                    <td colspan="3" class="px-3 py-2 text-right font-medium">{{ __('Unapplied — left as customer credit') }}</td>
                                    <td class="px-3 py-2 text-right font-mono" data-test="receipt-unapplied">{{ number_format($this->unappliedCents() / 100, 2) }}</td>
                                </tr>
                            @endif
                        </tfoot>
                    </table>
                </div>

                @if ($this->unappliedCents() > 0)
                    <flux:text class="mt-2 text-sm text-amber-700 dark:text-amber-400" data-test="receipt-unapplied-note">
                        {{ __(':amount of this payment isn\'t applied to an invoice and will sit as an on-account credit for the customer. Increase an Apply amount, or lower the receipt Amount, to clear it.', ['amount' => $this->company->currencySymbol().number_format($this->unappliedCents() / 100, 2)]) }}
                    </flux:text>
                @endif

                @error('applyTable') <flux:text class="mt-2 text-red-600">{{ $message }}</flux:text> @enderror
            </div>
        @endif

        <x-other-currency-notes :notes="$this->otherCurrencyNotes" />

        @error('amount') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror

        <div class="flex justify-end gap-2">
            <flux:button variant="primary" type="submit" data-test="save-receipt-button">{{ __('Save & post') }}</flux:button>
        </div>
    </form>

    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
    @endif
</section>
