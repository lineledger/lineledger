<?php

use App\Enums\AccountSubtype;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\LockedRows;
use App\Livewire\Concerns\EntersExchangeRate;
use App\Livewire\Concerns\GuardsEditLockedForm;
use App\Livewire\Concerns\HandlesPeriodLockOverride;
use App\Livewire\DocumentSave;
use App\Livewire\NumberedDocumentForm;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PaymentMethod;
use App\Actions\Purchasing\SaveBillPayment;
use App\Rules\BillPaymentSource;
use App\Rules\MoneyString;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\DocumentCurrencyGuard;
use App\Services\Posting\DocumentNumberGenerator;
use App\Support\Accounting\ControlAccountBalances;
use App\Support\Accounting\HomeCurrency;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;

new #[Title('Pay bills')] class extends NumberedDocumentForm {
    use EntersExchangeRate;
    use GuardsEditLockedForm;
    use HandlesPeriodLockOverride;

    public Company $company;

    public ?BillPayment $payment = null;

    public string $contactRole = 'vendor'; // vendor | employee — toggles the contact list

    public ?int $contact_id = null;

    public string $payment_no = '';

    public string $payment_date = '';

    public ?int $paid_from_account_id = null;

    public ?int $payment_method_id = null;

    public string $reference = '';

    public string $memo = '';

    /**
     * What an existing payment came to, when that isn't what its Apply column
     * adds up to: one recorded over the API can leave part of itself on account
     * with the payee. Such a payment keeps its amount, and the Apply column only
     * moves money between the bills and the account. Any other payment is the
     * sum of its Apply column, and $amount stays unused.
     */
    public string $amount = '';

    #[Locked]
    public bool $keepsAmount = false;

    /**
     * Built on the server by refreshApplyTable() for the selected payee. Only
     * each row's Apply cell is the browser's to change: which bill a row pays,
     * and what it still owes, are refused like a #[Locked] property.
     *
     * @var array<int, array{bill_id: int, bill_no: string, due_date: string, balance: int, apply: string}>
     */
    #[LockedRows(except: 'apply')]
    public array $applyTable = [];

    protected function editLockRecord(): ?Model
    {
        return $this->payment;
    }

    protected function exchangeRateDocument(): ?Model
    {
        return $this->payment;
    }

    protected function exchangeRateCurrencyCode(): ?string
    {
        return $this->currencyOfDocumentOrContact($this->contact_id);
    }

    protected function exchangeRateDate(): string
    {
        return $this->payment_date;
    }

    protected function numberedDocument(): array
    {
        return ['payment_no', BillPayment::class, $this->payment];
    }

    public function mount(Company $company, ?BillPayment $payment = null): void
    {
        $this->company = $company;

        if ($payment && $payment->exists) {
            abort_if($payment->status === BillPaymentStatus::Void, 403, __('Voided payments cannot be edited.'));

            $this->payment = $payment->load('applications.bill');
            $this->contactRole = $payment->payment_type === BillType::Reimbursement ? 'employee' : 'vendor';
            $this->contact_id = $payment->contact_id;
            $this->payment_no = $payment->payment_no;
            $this->payment_date = $payment->payment_date->toDateString();
            $this->paid_from_account_id = $payment->paid_from_account_id;
            $this->payment_method_id = $payment->payment_method_id;
            $this->reference = $payment->reference ?? '';
            $this->memo = $payment->memo ?? '';

            $this->refreshApplyTable();

            if ($this->totalApplied() !== (int) $payment->amount_cents) {
                $this->keepsAmount = true;
                $this->amount = number_format($payment->amount_cents / 100, 2, '.', '');
            }

            $this->syncExchangeRate();

            return;
        }

        $this->payment_date = $this->company->currentDateTime()->toDateString();
        $this->suggestNumber(app(DocumentNumberGenerator::class)->next($company, BillPayment::class, 'payment_no', 'PAY'));

        $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->first();
        $this->paid_from_account_id = $bank?->id;

        if (request('bill')) {
            $bill = Bill::find((int) request('bill'));
            if ($bill) {
                $this->contactRole = $bill->bill_type === BillType::Reimbursement ? 'employee' : 'vendor';
                $this->contact_id = $bill->contact_id;
                $this->refreshApplyTable();
            }
        }

        $this->syncExchangeRate();
    }

    public function updatedContactRole(): void
    {
        $this->contact_id = null;
        $this->applyTable = [];
        $this->syncExchangeRate();
    }

    /**
     * An exchange rate the form filled in follows the date; one that was
     * typed, or saved on the payment, stays.
     */
    public function updatedPaymentDate(): void
    {
        $this->syncExchangeRate();
    }

    public function updatedContactId(): void
    {
        $this->refreshApplyTable();
        $this->syncExchangeRate();

        // Default the memo to the supplier's account number so it prints on the
        // payment cheque (QuickBooks behaviour). The user can still overwrite it.
        // Only a vendor has one (Contact::paymentMemoDefault()).
        if ($this->memo === '' && $this->contact_id && $contact = Contact::find($this->contact_id)) {
            if (($memo = $contact->paymentMemoDefault()) !== null) {
                $this->memo = $memo;
            }
        }
    }

    protected function refreshApplyTable(): void
    {
        $this->applyTable = [];

        if (! $this->contact_id) {
            return;
        }

        // When editing for the same contact, pre-fill existing applications
        // so the user sees what was previously paid against each bill.
        $existing = collect();
        $editingSameContact = $this->payment?->exists && $this->payment->contact_id === $this->contact_id;

        if ($editingSameContact) {
            // Added up, because the API lets a payment name a bill twice.
            $existing = $this->payment->applications->groupBy('bill_id')->map(fn ($rows): int => (int) $rows->sum('amount_cents'));
        }

        $billType = $this->contactRole === 'employee' ? BillType::Reimbursement : BillType::Vendor;

        $bills = Bill::query()
            ->with('contact:id,currency_code')
            ->where('contact_id', $this->contact_id)
            ->where('bill_type', $billType)
            ->where(function ($q) use ($existing) {
                $q->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value]);
                if ($existing->isNotEmpty()) {
                    $q->orWhereIn('id', $existing->keys()->all());
                }
            })
            ->orderBy('due_date')
            ->get()
            // One an earlier release applied this payment to stays, whatever its currency.
            ->filter(fn (Bill $bill): bool => $existing->has($bill->id) || $this->otherCurrencyNote($bill) === null);

        // The same open balance SaveBillPayment holds each application to, with
        // this payment's own existing application counted as still open.
        $balances = app(BillPaymentPoster::class)->openBalancesFor($bills, $this->payment);

        foreach ($bills as $b) {
            $existingApplied = $existing->get($b->id, 0);

            $this->applyTable[] = [
                'bill_id' => $b->id,
                'bill_no' => $b->bill_no,
                'due_date' => $b->due_date->toDateString(),
                'balance' => $balances[$b->id] ?? 0,
                'apply' => number_format($existingApplied / 100, 2, '.', ''),
            ];
        }
    }

    /**
     * Why this payment can't pay the bill, when they are in different
     * currencies. A saved payment keeps its own; any other is in the payee's.
     */
    protected function otherCurrencyNote(Bill $bill): ?string
    {
        $currency = $this->payment !== null && $this->payment->contact_id === $bill->contact_id
            ? $this->payment->currency_code
            : $bill->contact?->currency_code;

        return app(DocumentCurrencyGuard::class)->refusal($this->company, $bill, $currency);
    }

    /**
     * Why the payee's open bills in another currency than this payment aren't
     * among those to pay.
     *
     * @return list<string>
     */
    #[Computed]
    public function otherCurrencyNotes(): array
    {
        if (! $this->contact_id) {
            return [];
        }

        return Bill::query()
            ->with('contact:id,currency_code')
            ->where('contact_id', $this->contact_id)
            ->where('bill_type', $this->contactRole === 'employee' ? BillType::Reimbursement : BillType::Vendor)
            ->whereIn('status', [BillStatus::Posted->value, BillStatus::Partial->value])
            ->whereNotIn('id', array_column($this->applyTable, 'bill_id'))
            ->orderBy('due_date')
            ->get()
            ->map(fn (Bill $bill): ?string => $this->otherCurrencyNote($bill))
            ->filter()
            ->values()
            ->all();
    }

    public function save(BillPaymentPoster $poster, bool $print = false): void
    {
        $companyId = $this->company->id;

        $roleFilter = $this->contactRole === 'employee' ? 'is_employee' : 'is_vendor';

        $validated = $this->validate([
            'contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->where('company_id', $companyId)->where($roleFilter, true)],
            'payment_no' => $this->numberRules(),
            'payment_date' => ['required', 'date'],
            'paid_from_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId), new BillPaymentSource($this->payment?->paid_from_account_id)],
            'payment_method_id' => ['nullable', 'integer', Rule::exists('payment_methods', 'id')->where('company_id', $companyId)],
            'reference' => [$this->isChequeMethod() ? 'required' : 'nullable', 'string', 'max:100'],
            'memo' => ['nullable', 'string'],
            ...($this->keepsAmount ? ['amount' => ['required', 'string', new MoneyString]] : []),
            ...$this->exchangeRateRules(),
        ], [
            'reference.required' => __('Cheque # is required when paying by cheque.'),
            ...$this->exchangeRateMessages(),
        ]);

        $applications = [];
        $appliedCents = 0;

        // Each row's bill is the server's (#[LockedRows] refuses any other);
        // SaveBillPayment checks it is this payee's, of this payment's kind,
        // still open, and owes at least the amount — against its balance now,
        // not the one the table showed when it was built.
        foreach ($this->applyTable as $row) {
            $applyCents = Money::tryFromString((string) $row['apply'])?->cents ?? 0;

            if ($applyCents <= 0) {
                continue;
            }

            $applications[] = ['bill_id' => (int) $row['bill_id'], 'amount_cents' => $applyCents];
            $appliedCents += $applyCents;
        }

        $totalCents = $this->keepsAmount ? $this->paymentTotal() : $appliedCents;

        if ($totalCents <= 0) {
            $this->keepsAmount
                ? $this->addError('amount', __('Amount must be greater than zero.'))
                : $this->addError('applyTable', __('Enter an amount to apply to at least one bill.'));

            return;
        }

        if ($appliedCents > $totalCents) {
            $this->addError('applyTable', __('Applied total exceeds payment amount.'));

            return;
        }

        $billType = $this->contactRole === 'employee' ? BillType::Reimbursement : BillType::Vendor;
        $wasPosted = $this->payment?->journal_entry_id !== null;

        // Save and (re)post as ONE unit of work, as the API does: a repost the
        // poster refuses must roll the rewritten applications back too.
        try {
            $payment = DocumentSave::whole($this, function () use ($validated, $billType, $totalCents, $applications, $wasPosted, $poster): BillPayment {
                $payment = app(SaveBillPayment::class)->handle([
                    'contact_id' => $validated['contact_id'],
                    'payment_type' => $billType->value,
                    'payment_no' => $this->numberToSave(),
                    'payment_date' => $validated['payment_date'],
                    'paid_from_account_id' => $validated['paid_from_account_id'],
                    'payment_method_id' => $validated['payment_method_id'] ?: null,
                    'reference' => $validated['reference'] ?: null,
                    'amount_cents' => $totalCents,
                    // The bank's rate, on a foreign-currency payment only.
                    'fx_rate' => $this->exchangeRateForSave(),
                    'memo' => $validated['memo'] ?: null,
                    'applications' => $applications,
                ], $this->payment);

                $wasPosted ? $poster->repost($payment) : $poster->post($payment);

                return $payment;
            }, $this->payment);
        } catch (PeriodLockedException $e) {
            if (! $this->offerPeriodLockOverride($e, 'save')) {
                $this->addError('applyTable', $e->getMessage());
            }

            return;
        } catch (\RuntimeException $e) {
            $this->addError('applyTable', $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: $wasPosted ? __('Payment updated.') : __('Payment recorded.'));

        if ($print && $this->isChequeMethod()) {
            // PDF response — needs a hard navigation, not Livewire's SPA navigate.
            $this->redirect(route('bill-payments.print-cheque', ['company' => $this->company->slug, 'payment' => $payment->id]));

            return;
        }

        $this->redirectRoute('bill-payments.show', ['company' => $this->company->slug, 'payment' => $payment->id], navigate: true);
    }

    public function saveAndPrint(BillPaymentPoster $poster): void
    {
        $this->save($poster, print: true);
    }

    public function isChequeMethod(): bool
    {
        if (! $this->payment_method_id) {
            return false;
        }

        return (bool) PaymentMethod::query()->whereKey($this->payment_method_id)->value('is_cheque');
    }

    #[Computed]
    public function contactOptions()
    {
        $field = $this->contactRole === 'employee' ? 'is_employee' : 'is_vendor';

        return Contact::query()->where($field, true)->where('is_active', true)->orderBy('display_name')->get(['id', 'display_name']);
    }

    #[Computed]
    public function bankAccountOptions()
    {
        // Active bank + credit-card accounts (a card-funded bill payment increases
        // the card liability), plus the one already selected so editing a payment
        // never drops a since-deactivated account.
        return Account::query()
            ->where(function ($q) {
                $q->where(fn ($inner) => $inner->billPaymentSources()->where('is_active', true));

                if ($this->paid_from_account_id) {
                    $q->orWhere('id', $this->paid_from_account_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'subtype']);
    }

    #[Computed]
    public function paymentMethodOptions()
    {
        return PaymentMethod::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'is_cheque']);
    }

    public function totalApplied(): int
    {
        $t = 0;
        foreach ($this->applyTable as $row) {
            try {
                $t += Money::fromString($row['apply'] === '' ? '0' : $row['apply'])->cents;
            } catch (\Throwable) {
            }
        }

        return $t;
    }

    /**
     * What leaves the account.
     */
    public function paymentTotal(): int
    {
        return $this->keepsAmount ? (Money::tryFromString($this->amount)->cents ?? 0) : $this->totalApplied();
    }

    /**
     * The part of the payment that pays no bill and stays on account.
     */
    public function unappliedCents(): int
    {
        return max(0, $this->paymentTotal() - $this->totalApplied());
    }

    /**
     * Outstanding credit for the selected payee, with the open-bill total and net
     * balance, so the user can see why a bill's own balance differs from what is
     * actually owed them. The mirror of the Receive payment credit summary:
     * vendor credits (and overpayments) net through the AP control account rather
     * than against a single bill. An employee's nets through the reimbursements
     * payable account, like the claims listed. Null when no contact or no credit.
     *
     * All three are home-currency cents, as the ledger is: the apply table shows a
     * foreign vendor's bills in their own currency, at whatever rates.
     *
     * @return array{credit: int, open_bills: int, net: int}|null
     */
    #[Computed]
    public function creditSummary(): ?array
    {
        if (! $this->contact_id) {
            return null;
        }

        $openBills = array_sum(array_column($this->applyTable, 'balance'));

        if ($this->company->isMulticurrencyEnabled()) {
            $shown = array_column($this->applyTable, 'balance', 'bill_id');
            $openBills = HomeCurrency::applyTableTotal($this->company, Bill::query()->whereKey(array_keys($shown))->get(), $shown);
        }

        // The payee's existing on-account credit = the gap between their open bills and
        // what the ledger says they are owed; floored so a net-credit payee reads $0 owing.
        $credit = max(0, $openBills - max(0, $this->owedOnLedger()));

        if ($credit <= 0) {
            return null;
        }

        return [
            'credit' => $credit,
            'open_bills' => $openBills,
            'net' => $openBills - $credit,
        ];
    }

    /**
     * What the ledger says the payee is owed on the account this kind of payment
     * settles: reimbursements payable for an employee, Accounts Payable for a vendor.
     */
    private function owedOnLedger(): int
    {
        if ($this->contactRole === 'employee') {
            // The apply table counts what the payment being edited already pays as
            // still open, so its own entry is left out here too.
            return ControlAccountBalances::reimbursements(
                $this->company->id,
                [$this->contact_id],
                $this->payment?->journal_entry_id,
            )[$this->contact_id] ?? 0;
        }

        // The vendor's GL AP balance (bills less vendor credits, payments and GL credits),
        // the same figure AP Aging uses. AP is credit-normal, so it is summed
        // credit − debit (opposite of AR).
        $apAccountIds = Account::query()
            ->where('company_id', $this->company->id)
            ->where('subtype', AccountSubtype::AccountsPayable->value)
            ->pluck('id');

        return $apAccountIds->isEmpty() ? 0 : (int) DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $this->company->id)
            ->where('je.is_posted', true)
            ->whereIn('jl.account_id', $apAccountIds)
            ->where('jl.contact_id', $this->contact_id)
            ->sum(DB::raw('jl.credit_cents - jl.debit_cents'));
    }
}; ?>

<section class="w-full">
    @if ($editLockBlocked) <x-edit-lock.blocked :lock="$this->editLockView" /> @else
    <x-edit-lock.status :lock="$this->editLockView" />

    <flux:heading size="xl" level="1" class="mb-6">{{ __('Pay bills') }}</flux:heading>

    <form wire:submit="save" class="space-y-6">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <flux:select wire:model.live="contactRole" :label="__('Pay to')">
                <flux:select.option value="vendor">{{ __('Vendor') }}</flux:select.option>
                <flux:select.option value="employee">{{ __('Employee (reimbursement)') }}</flux:select.option>
            </flux:select>

            <flux:select wire:model.live="contact_id" :label="$contactRole === 'employee' ? __('Employee') : __('Vendor')" required data-test="payment-contact-select">
                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                @foreach ($this->contactOptions as $c)
                    <flux:select.option :value="$c->id">{{ $c->display_name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:input wire:model="payment_no" :label="__('Payment #')" required data-test="payment-no-input" />
            <flux:input type="date" wire:model.live="payment_date" :label="__('Date')" required data-test="payment-date-input" />

            <flux:select wire:model="paid_from_account_id" :label="__('Pay from')" required data-test="payment-from-select">
                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                @foreach ($this->bankAccountOptions as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}@if ($opt->subtype === AccountSubtype::CreditCard) ({{ __('Credit card') }})@endif</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="payment_method_id" :label="__('Method')" data-test="payment-method-select">
                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                @foreach ($this->paymentMethodOptions as $m)
                    <flux:select.option :value="$m->id">{{ $m->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="reference" :label="$this->isChequeMethod() ? __('Cheque #') : __('Reference')" :required="$this->isChequeMethod()" :placeholder="$this->isChequeMethod() ? __('e.g. 1023') : ''" data-test="payment-reference-input" />

            @if ($keepsAmount)
                <x-amount-input model="amount" :label="__('Amount')" required data-test="payment-amount-input" />
            @endif
        </div>

        {{-- A payment in a foreign currency converts at its own rate: the bank's. --}}
        @if ($this->exchangeRateCurrency())
            <x-exchange-rate-field
                :currency="$this->exchangeRateCurrency()"
                :home="$company->currency_code"
                :rate="$fx_rate"
                :amount-cents="$this->paymentTotal()"
                :on-file="$fxRateOnFile"
                :fixed="$fxRateFixed"
                :help="__('Type the rate your bank used. It is saved on this payment only and does not change the rates in Settings.')"
            />
        @endif

        <flux:input wire:model="memo" :label="__('Memo')" />

        @if ($this->creditSummary)
            @php($creditNoun = $contactRole === 'employee' ? __('employee') : __('vendor'))
            {{-- The rest of the form is in the payment's currency, so say which this is. --}}
            @php($homeUnit = $this->exchangeRateCurrency() ? ' '.$company->currency_code : '')
            <div class="rounded-lg border border-emerald-300 bg-emerald-50 p-4 dark:border-emerald-700/60 dark:bg-emerald-950/30" data-test="payment-credit-summary">
                <div class="flex items-start gap-3">
                    <flux:icon name="receipt-refund" class="mt-0.5 size-5 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <div class="flex-1">
                        <flux:text class="font-medium text-emerald-800 dark:text-emerald-200">
                            {{ __('This :who has :amount in available credit.', ['who' => $creditNoun, 'amount' => number_format($this->creditSummary['credit'] / 100, 2).$homeUnit]) }}
                            {{-- The statement covers Accounts Payable only, so it has none of an employee's reimbursements. --}}
                            @if ($contactRole !== 'employee')
                                <flux:link
                                    :href="route('reports.contact-statement', ['company' => $company->slug, 'contact' => $contact_id, 'kind' => 'ap'])"
                                    wire:navigate
                                    data-test="payment-credit-statement-link"
                                >{{ __('See AP Statement') }}</flux:link>
                            @endif
                        </flux:text>
                        <flux:text class="mt-1 text-sm text-emerald-700/90 dark:text-emerald-300/90">
                            {{ __('Credits reduce the :who\'s overall balance, not a single bill — so a bill can still show its full amount.', ['who' => $creditNoun]) }}
                        </flux:text>
                        <div class="mt-2 grid grid-cols-3 gap-3 text-sm">
                            <div>
                                <div class="text-muted-foreground">{{ __('Open bills') }}</div>
                                <div class="font-mono" data-test="payment-credit-open">{{ number_format($this->creditSummary['open_bills'] / 100, 2) }}{{ $homeUnit }}</div>
                            </div>
                            <div>
                                <div class="text-muted-foreground">{{ __('Available credit') }}</div>
                                <div class="font-mono">({{ number_format($this->creditSummary['credit'] / 100, 2) }}){{ $homeUnit }}</div>
                            </div>
                            <div>
                                <div class="text-muted-foreground">{{ __('Net balance') }}</div>
                                <div class="font-mono font-semibold" data-test="payment-credit-net">{{ number_format($this->creditSummary['net'] / 100, 2) }}{{ $homeUnit }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        @if (! empty($applyTable))
            <div>
                <flux:heading class="mb-2">{{ __('Open bills') }}</flux:heading>
                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted">
                            <tr>
                                <th class="px-3 py-2 text-left">{{ __('Bill #') }}</th>
                                <th class="px-3 py-2 text-left">{{ __('Due') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Open balance') }}</th>
                                <th class="px-3 py-2 text-right">{{ __('Apply') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($applyTable as $i => $row)
                                <tr wire:key="apply-{{ $row['bill_id'] }}" data-test="apply-bill-row">
                                    <td class="px-3 py-2 font-mono">{{ $row['bill_no'] }}</td>
                                    <td class="px-3 py-2">{{ $row['due_date'] }}</td>
                                    <td class="px-3 py-2 text-right font-mono">{{ number_format($row['balance'] / 100, 2) }}</td>
                                    <td class="px-3 py-2">
                                        <x-amount-input model="applyTable.{{ $i }}.apply" class="text-right" data-test="apply-bill-input" />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-muted">
                            @if ($keepsAmount)
                                <tr>
                                    <td colspan="3" class="px-3 py-2 text-right font-medium">{{ __('Total applied') }}</td>
                                    <td class="px-3 py-2 text-right font-mono" data-test="payment-applied">{{ number_format($this->totalApplied() / 100, 2) }}</td>
                                </tr>
                                @if ($this->unappliedCents() > 0)
                                    <tr class="text-amber-700 dark:text-amber-400">
                                        <td colspan="3" class="px-3 py-2 text-right font-medium">{{ __('Unapplied — left on account') }}</td>
                                        <td class="px-3 py-2 text-right font-mono" data-test="payment-unapplied">{{ number_format($this->unappliedCents() / 100, 2) }}</td>
                                    </tr>
                                @endif
                            @endif
                            <tr>
                                <td colspan="3" class="px-3 py-2 text-right font-medium">{{ __('Payment total') }}</td>
                                <td class="px-3 py-2 text-right font-mono" data-test="payment-total">{{ number_format($this->paymentTotal() / 100, 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        @elseif ($contact_id)
            <flux:text class="py-4 text-center text-muted-foreground">{{ __('No open bills for this contact.') }}</flux:text>
        @endif

        @if ($this->unappliedCents() > 0)
            <flux:text class="text-sm text-amber-700 dark:text-amber-400" data-test="payment-unapplied-note">
                {{ __(':amount of this payment isn\'t applied to a bill and stays on account with the payee. Increase an Apply amount, or lower the payment Amount, to clear it.', ['amount' => number_format($this->unappliedCents() / 100, 2)]) }}
            </flux:text>
        @endif

        <x-other-currency-notes :notes="$this->otherCurrencyNotes" />

        @error('applyTable') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror

        <div class="flex justify-end gap-2">
            @if ($this->isChequeMethod())
                <flux:button variant="filled" type="button" wire:click="saveAndPrint" icon="printer" data-test="save-and-print-cheque-button">
                    {{ __('Save, post & print cheque') }}
                </flux:button>
            @endif
            <flux:button variant="primary" type="submit" data-test="save-payment-button">{{ __('Save & post') }}</flux:button>
        </div>
    </form>

    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
    @endif
</section>
