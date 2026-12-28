<?php

use App\Actions\Sales\RefundSalesReceipt;
use App\Enums\Activity;
use App\Enums\ChequeStatus;
use App\Enums\PermissionAction;
use App\Enums\ReceiptStatus;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\Deposit;
use App\Models\SalesReceipt;
use App\Services\Posting\DepositedReceipts;
use App\Services\Posting\SalesReceiptPoster;
use App\Support\Tax\LineTaxBreakdown;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Sales receipt')] class extends Component {
    use DeletesTransaction;
    use ShowsEditLock;

    public Company $company;

    public SalesReceipt $receipt;

    public bool $showRefundModal = false;

    public string $refundDate = '';

    public ?int $refundDepositToAccountId = null;

    /** The customer to refund, asked for only when the sale has none. */
    public ?int $refundContactId = null;

    /**
     * Where each RefundSalesReceipt error (keyed by API field) shows in the dialog.
     */
    private const REFUND_ERROR_FIELDS = [
        'refund_date' => 'refundDate',
        'deposit_to_account_id' => 'refundDepositToAccountId',
        'contact_id' => 'refundContactId',
    ];

    protected function editLockRecord(): ?Model
    {
        return $this->receipt;
    }

    protected function deletableDocument(): Model
    {
        return $this->receipt;
    }

    public function mount(Company $company, SalesReceipt $receipt): void
    {
        $this->company = $company;
        $this->receipt = $receipt->load('contact', 'depositToAccount', 'paymentMethod', 'lines.account', 'lines.taxCode', 'lines.secondaryTaxCode', 'journalEntry');
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function void(SalesReceiptPoster $poster): void
    {
        try {
            $poster->void($this->receipt);
        } catch (PeriodLockedException|\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Sales receipt voided.'));
        $this->redirectRoute('sales-receipts.index', ['company' => $this->company->slug], navigate: true);
    }

    /**
     * The deposit that holds this receipt, if one does. While it does, the
     * receipt can't be voided and its total can't change
     * ({@see DepositedReceipts}), so the page says so instead of offering Void.
     */
    #[Computed]
    public function heldByDeposit(): ?Deposit
    {
        return app(DepositedReceipts::class)->holding($this->receipt);
    }

    /**
     * The refunds of this receipt that stand: the credit memo of each, with
     * the card refund that paid it back. (Once that one is voided, the credit
     * memo's own page can pay it back again, by card or by cheque.) While
     * there is one the receipt can't be voided, so the page lists them instead
     * of offering Void.
     *
     * @return EloquentCollection<int, CreditMemo>
     */
    #[Computed]
    public function refunds(): EloquentCollection
    {
        return $this->receipt->refundCreditMemos()
            ->with([
                'refundReceipts' => fn ($refunds) => $refunds->where('status', '!=', ReceiptStatus::Void->value)->orderBy('id'),
                'refundCheques' => fn ($cheques) => $cheques->where('status', '!=', ChequeStatus::Void->value)->orderBy('id'),
            ])
            ->get();
    }

    #[Computed]
    public function refundedCents(): int
    {
        return (int) $this->refunds->sum('total_cents');
    }

    /**
     * Refund is offered for a posted sale in the home currency that took in
     * money and that nothing has been refunded from yet: it gives the whole
     * sale back.
     */
    #[Computed]
    public function canRefund(): bool
    {
        return $this->receipt->status === SalesReceiptStatus::Posted
            && (int) $this->receipt->total_cents > 0
            && ! $this->receipt->isForeignCurrency()
            && $this->refunds->isEmpty();
    }

    /**
     * The accounts a refund can be paid from: the bank accounts and
     * Undeposited Funds in the home currency.
     *
     * @return EloquentCollection<int, Account>
     */
    #[Computed]
    public function refundAccounts(): EloquentCollection
    {
        return Account::query()
            ->paymentDepositAccounts()
            ->whereNull('currency_code')
            ->where(fn ($accounts) => $accounts->where('is_active', true)->orWhere('id', $this->receipt->deposit_to_account_id))
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    /**
     * The customers to choose from when the sale has none.
     *
     * @return EloquentCollection<int, Contact>
     */
    #[Computed]
    public function refundCustomers(): EloquentCollection
    {
        return Contact::query()
            ->where('is_customer', true)
            ->where('is_active', true)
            ->orderBy('display_name')
            ->get(['id', 'display_name']);
    }

    public function openRefund(): void
    {
        if (! $this->canRefund) {
            return;
        }

        $this->resetErrorBag();
        $this->refundDate = $this->company->currentDateTime()->toDateString();
        // The money goes back the way it came unless the user says otherwise.
        $this->refundDepositToAccountId = ($this->refundAccounts->firstWhere('id', $this->receipt->deposit_to_account_id)
            ?? $this->refundAccounts->first())?->id;
        $this->refundContactId = null;
        $this->showRefundModal = true;
    }

    /**
     * Refund the whole sale: a posted credit memo for the receipt's lines,
     * paid back at once out of the chosen account (RefundSalesReceipt).
     */
    #[Requires(null, PermissionAction::Modify)]
    #[Requires(Activity::CreditMemos, PermissionAction::Create)]
    #[Requires(Activity::Receipts, PermissionAction::Create)]
    #[GuardsEditLock]
    public function refund(RefundSalesReceipt $action): void
    {
        $this->validate([
            'refundDate' => ['required', 'date'],
            'refundDepositToAccountId' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->company->id)],
            'refundContactId' => [
                Rule::requiredIf($this->receipt->contact_id === null),
                'nullable',
                'integer',
                Rule::exists('contacts', 'id')->where('company_id', $this->company->id)->where('is_customer', true),
            ],
        ], attributes: [
            'refundDate' => __('date'),
            'refundDepositToAccountId' => __('account'),
            'refundContactId' => __('customer'),
        ]);

        try {
            $documents = $action->handle($this->receipt, [
                'refund_date' => $this->refundDate,
                'deposit_to_account_id' => $this->refundDepositToAccountId,
                'contact_id' => $this->receipt->contact_id === null ? $this->refundContactId : null,
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $property = self::REFUND_ERROR_FIELDS[$field] ?? null;

                $property !== null
                    ? $this->addError($property, $messages[0])
                    : Flux::toast(variant: 'danger', text: $messages[0]);
            }

            return;
        } catch (PeriodLockedException|\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        $this->showRefundModal = false;
        $this->receipt->refresh();
        unset($this->refunds, $this->refundedCents, $this->canRefund);

        Flux::toast(variant: 'success', text: __('Sales receipt refunded. Credit memo :no was posted and paid back.', ['no' => $documents['credit_memo']->credit_memo_no]));
    }

}; ?>

<section class="w-full">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Sales receipt') }} {{ $receipt->sales_receipt_no }}</flux:heading>
            <flux:subheading>
                {{ $receipt->contact?->display_name ?? __('Cash sale') }} &middot;
                {{ $receipt->receipt_date->toDateString() }} &middot;
                {{ __('Deposited to') }} {{ $receipt->depositToAccount->displayName() }}
            </flux:subheading>
            <div class="mt-2 flex items-center gap-2">
                @switch($receipt->status->value)
                    @case('draft') <flux:badge color="amber">{{ __('Draft') }}</flux:badge> @break
                    @case('posted') <flux:badge color="green">{{ __('Posted') }}</flux:badge> @break
                    @case('void') <flux:badge color="zinc">{{ \App\Enums\SalesReceiptStatus::Void->label() }}</flux:badge> @break
                @endswitch

                @if ($receipt->journal_entry_id)
                    <flux:badge color="zinc">
                        <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $receipt->journal_entry_id]) }}" wire:navigate class="underline">
                            {{ __('GL entry') }} {{ optional($receipt->journalEntry)->entry_no }}
                        </a>
                    </flux:badge>
                @endif

                @if ($this->refunds->isNotEmpty())
                    <flux:badge color="green" data-test="sales-receipt-refunded-badge">
                        {{ $this->refundedCents >= (int) $receipt->total_cents ? __('Refunded') : __('Partly refunded') }}
                    </flux:badge>
                @endif

                @if ($this->heldByDeposit)
                    <flux:badge color="blue" data-test="sales-receipt-on-deposit">
                        @reaches('deposits.show')
                        <a href="{{ route('deposits.show', ['company' => $company->slug, 'deposit' => $this->heldByDeposit->id]) }}" wire:navigate class="underline">
                            {{ __('On deposit :no', ['no' => $this->heldByDeposit->deposit_no]) }}
                        </a>
                        @else
                        {{ __('On deposit :no', ['no' => $this->heldByDeposit->deposit_no]) }}
                        @endreaches
                    </flux:badge>
                @endif
            </div>
            @if ($this->heldByDeposit && $receipt->status === SalesReceiptStatus::Posted)
                <flux:text class="mt-2 text-sm text-muted-foreground" data-test="sales-receipt-on-deposit-note">
                    {{ __('To void this sales receipt or change its total, remove it from the deposit, or delete the deposit, first.') }}
                </flux:text>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($this->canRefund)
                @callable($this, 'refund')
                <flux:button variant="primary" icon="banknotes" wire:click="openRefund" data-test="refund-sales-receipt-button">
                    {{ __('Refund') }}
                </flux:button>
                @endcallable
            @endif

            <flux:dropdown align="end">
                <flux:button icon:trailing="chevron-down" data-test="sales-receipt-actions-menu">{{ __('Actions') }}</flux:button>
                <flux:menu>
                    <flux:menu.item icon="printer" :href="route('sales-receipts.print', ['company' => $company->slug, 'receipt' => $receipt->id])" target="_blank" data-test="print-sales-receipt-button">
                        {{ __('Print') }}
                    </flux:menu.item>
                    @if ($receipt->status !== SalesReceiptStatus::Void)
                        @reaches('sales-receipts.edit')
                        <flux:menu.item icon="pencil" :href="route('sales-receipts.edit', ['company' => $company->slug, 'receipt' => $receipt->id])" wire:navigate data-test="edit-sales-receipt-button">
                            {{ __('Edit') }}
                        </flux:menu.item>
                        @endreaches
                    @endif
                    @php $canVoid = $receipt->status === SalesReceiptStatus::Posted && $this->heldByDeposit === null && $this->refunds->isEmpty(); @endphp
                    @if ($canVoid)
                        <flux:menu.separator />
                        @callable($this, 'void')
                        <flux:menu.item icon="x-circle" variant="danger" wire:click="void" wire:confirm="{{ __('Void this sales receipt? A reversing GL entry will be posted.') }}" data-test="void-sales-receipt-button">
                            {{ __('Void') }}
                        </flux:menu.item>
                        @endcallable
                    @endif
                    @if ($this->canOfferDelete)
                        @if (! $canVoid)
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

    <div class="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4">
        <div>
            <flux:text class="text-muted-foreground">{{ __('Total') }}</flux:text>
            <div class="text-lg font-mono">{{ number_format($receipt->total_cents / 100, 2) }}</div>
        </div>
        <div>
            <flux:text class="text-muted-foreground">{{ __('Method') }}</flux:text>
            <div>{{ $receipt->paymentMethod?->displayName() ?? '—' }}</div>
        </div>
        <div>
            <flux:text class="text-muted-foreground">{{ __('Reference') }}</flux:text>
            <div>{{ $receipt->reference ?? '—' }}</div>
        </div>
    </div>

    @if ($receipt->isForeignCurrency())
        <x-document-exchange-rate
            class="mb-4"
            :currency="mb_strtoupper((string) $receipt->currency_code)"
            :home="$company->currency_code"
            :rate="$receipt->fx_rate"
            :amount-cents="(int) $receipt->total_cents"
        />
    @endif

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Account') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Qty') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Unit price') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Tax') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @php $lineAmounts = \App\Support\Sales\DocumentLineSequence::amounts($receipt->lines); @endphp
                @php $lineTotals = \App\Support\Sales\DocumentLineSequence::amounts($receipt->lines, withTax: true); @endphp
                @foreach ($receipt->lines as $line)
                    <tr data-test="sales-receipt-show-line">
                        <td class="px-4 py-2">{{ $line->description }}</td>
                        <td class="px-4 py-2 text-muted-foreground">@if ($line->account){{ $line->account->code }} — {{ $line->account->displayName() }}@endif</td>
                        <td class="px-4 py-2 text-right font-mono">{{ \App\Support\Sales\LineDisplay::quantity($line, fn ($q) => rtrim(rtrim((string) $q, '0'), '.')) }}</td>
                        <td class="px-4 py-2 text-right font-mono">
                            {{ \App\Support\Sales\LineDisplay::rate($line, fn ($c) => number_format($c / 100, 2)) }}
                            @if ($line->line_discount_cents)
                                <div class="text-xs text-muted-foreground">{{ __('less :amt disc', ['amt' => number_format($line->line_discount_cents / 100, 2)]) }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">
                            {{ $line->taxCode?->label() ?? '—' }}
                            @if ($line->secondaryTaxCode)
                                <span class="block">{{ $line->secondaryTaxCode->label() }}</span>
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
                    <td colspan="5" class="px-4 py-2 text-right font-medium">{{ __('Subtotal') }}</td>
                    <td class="px-4 py-2 text-right font-mono">{{ number_format($receipt->subtotal_cents / 100, 2) }}</td>
                </tr>
                @php
                    $taxRows = LineTaxBreakdown::forLines($receipt->lines);
                @endphp
                @forelse ($taxRows as $taxRow)
                    <tr data-test="sales-receipt-tax-row">
                        <td colspan="5" class="px-4 py-2 text-right font-medium">{{ LineTaxBreakdown::labelWithRate($taxRow['label'], $taxRow['rate']) }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($taxRow['tax_cents'] / 100, 2) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-4 py-2 text-right font-medium">{{ __('Tax') }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($receipt->tax_cents / 100, 2) }}</td>
                    </tr>
                @endforelse
                <tr class="text-base">
                    <td colspan="5" class="px-4 py-2 text-right font-semibold">{{ __('Total') }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold">{{ number_format($receipt->total_cents / 100, 2) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
    @if ($receipt->prices_include_tax)
        <flux:text class="mt-2 text-sm text-muted-foreground" data-test="prices-include-tax-note">{{ __('Prices include tax.') }}</flux:text>
    @endif

    @if ($receipt->memo)
        <flux:text class="mt-4 text-muted-foreground">{{ $receipt->memo }}</flux:text>
    @endif

    @if ($this->refunds->isNotEmpty())
        <div class="mt-6 space-y-2 rounded-lg border border-border p-4" data-test="sales-receipt-refunds">
            <div class="flex items-center justify-between">
                <flux:heading size="sm">{{ __('Refunds') }}</flux:heading>
                <flux:text class="text-sm text-muted-foreground">
                    {{ __('Refunded :refunded of :total', [
                        'refunded' => number_format($this->refundedCents / 100, 2),
                        'total' => number_format($receipt->total_cents / 100, 2),
                    ]) }}
                </flux:text>
            </div>

            @foreach ($this->refunds as $creditMemo)
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border px-3 py-2 text-sm" wire:key="refund-{{ $creditMemo->id }}" data-test="sales-receipt-refund-row">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <flux:icon name="receipt-refund" class="size-4 text-muted-foreground" />
                        @reaches('credit-memos.show')
                        <a href="{{ route('credit-memos.show', ['company' => $company->slug, 'credit_memo' => $creditMemo->id]) }}" wire:navigate class="underline" data-test="sales-receipt-refund-credit-memo-link">
                            {{ __('Credit memo') }} {{ $creditMemo->credit_memo_no }}
                        </a>
                        @else
                        <span>{{ __('Credit memo') }} {{ $creditMemo->credit_memo_no }}</span>
                        @endreaches
                        <span class="text-muted-foreground">{{ $creditMemo->credit_memo_date?->toDateString() }}</span>
                        @foreach ($creditMemo->refundReceipts as $refundReceipt)
                            @reaches('receipts.show')
                            <a href="{{ route('receipts.show', ['company' => $company->slug, 'receipt' => $refundReceipt->id]) }}" wire:navigate class="text-muted-foreground underline" data-test="sales-receipt-refund-receipt-link">
                                {{ __('Card refund') }} {{ $refundReceipt->receipt_no }}
                            </a>
                            @else
                            <span class="text-muted-foreground">{{ __('Card refund') }} {{ $refundReceipt->receipt_no }}</span>
                            @endreaches
                        @endforeach
                        @foreach ($creditMemo->refundCheques as $refundCheque)
                            @php $chequeRoute = $refundCheque->journal_entry_id ? 'cheques.show' : 'cheques.edit'; @endphp
                            @reaches($chequeRoute)
                            <a href="{{ route($chequeRoute, ['company' => $company->slug, 'cheque' => $refundCheque->id]) }}" wire:navigate class="text-muted-foreground underline" data-test="sales-receipt-refund-cheque-link">
                                {{ __('Cheque') }} {{ $refundCheque->cheque_no }}
                            </a>
                            @else
                            <span class="text-muted-foreground">{{ __('Cheque') }} {{ $refundCheque->cheque_no }}</span>
                            @endreaches
                        @endforeach
                        @if ($creditMemo->refundReceipts->isEmpty() && $creditMemo->refundCheques->isEmpty())
                            <span class="text-muted-foreground" data-test="sales-receipt-refund-unpaid">{{ __('Not paid back: the refund was voided') }}</span>
                        @endif
                    </div>
                    <span class="font-mono">{{ number_format($creditMemo->total_cents / 100, 2) }}</span>
                </div>
            @endforeach

            @if ($receipt->status === SalesReceiptStatus::Posted)
                <flux:text class="text-sm text-muted-foreground" data-test="sales-receipt-refunded-note">
                    {{ __('To void this sales receipt, or take its total below what was refunded, void each refund and then its credit memo first.') }}
                </flux:text>
            @endif
        </div>
    @endif

    {{-- Lists bank accounts and, for a sale with no customer, every customer:
         only for a member who may refund. --}}
    @callable($this, 'refund')
    <flux:modal wire:model.self="showRefundModal" class="md:w-[32rem]">
        <form wire:submit="refund" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Refund sales receipt :no', ['no' => $receipt->sales_receipt_no]) }}</flux:heading>
                <flux:subheading>{{ $receipt->contact?->display_name ?? __('Cash sale') }} &middot; {{ number_format($receipt->total_cents / 100, 2) }}</flux:subheading>
            </div>

            @if ($receipt->contact_id === null && $showRefundModal)
                <flux:select wire:model="refundContactId" :label="__('Customer')" data-test="refund-customer-select">
                    <flux:select.option value="">{{ __('Choose the customer to refund') }}</flux:select.option>
                    @foreach ($this->refundCustomers as $opt)
                        <flux:select.option :value="$opt->id">{{ $opt->display_name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:text class="text-sm text-muted-foreground">{{ __('This sale has no customer. Its refund is recorded as a credit memo, which needs one.') }}</flux:text>
            @endif

            <flux:input type="date" wire:model="refundDate" :label="__('Date')" data-test="refund-date-input" />

            <flux:select wire:model="refundDepositToAccountId" :label="__('Refund from')" data-test="refund-account-select">
                @foreach ($this->refundAccounts as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:text class="text-sm text-muted-foreground">
                {{ __('The whole sale is refunded: a credit memo for :amount is posted and paid back from this account in one step. Stock is not changed; record a stock adjustment for goods that come back.', ['amount' => number_format($receipt->total_cents / 100, 2)]) }}
            </flux:text>

            <div class="flex justify-end gap-2">
                <flux:button variant="ghost" type="button" wire:click="$set('showRefundModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button variant="primary" type="submit" data-test="confirm-refund-sales-receipt-button">{{ __('Refund :amount', ['amount' => number_format($receipt->total_cents / 100, 2)]) }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endcallable

    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$receipt" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
