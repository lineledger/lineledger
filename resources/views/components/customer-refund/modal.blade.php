{{--
    The "Refund to client" dialog, shared by the credit memo, invoice and payment
    pages. The page's IssuesCustomerRefunds trait owns the wire:model properties
    and the submitRefund action; this only lays them out. For a credit in a
    foreign currency, pass its currency: the amount and the accounts are then
    labelled with one, and a card refund shows the slot (the Exchange rate box).
--}}
@props([
    'contactName',
    'method',
    'bankAccounts',
    'depositAccounts',
    'paymentMethods',
    // [id => label] — a "From payment" picker shows when there is more than one.
    'sourceOptions' => [],
    // The selected source was paid through Stripe: the refund is only recorded here.
    'stripeSource' => false,
    // The credit's currency when it is a foreign one, and the home currency.
    'currency' => null,
    'home' => null,
])

<flux:modal wire:model.self="showRefundModal" class="md:w-[32rem]">
    <form wire:submit="submitRefund" class="space-y-5">
        <div>
            <flux:heading size="lg">{{ __('Refund to client') }}</flux:heading>
            <flux:subheading>{{ $contactName }}</flux:subheading>
        </div>

        @if (count($sourceOptions) > 1)
            <flux:select wire:model.live="refundSourceId" :label="__('From payment')" data-test="refund-source-select">
                @foreach ($sourceOptions as $id => $label)
                    <flux:select.option :value="$id">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif

        <flux:radio.group wire:model.live="refundMethod" :label="__('Method')" variant="segmented">
            <flux:radio value="cheque" :label="__('By cheque')" />
            <flux:radio value="card" :label="__('By credit card')" />
        </flux:radio.group>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            @if ($currency !== null)
                <flux:input wire:model.live.blur="refundAmount" :label="__('Amount (:currency)', ['currency' => $currency])" class="text-right" data-test="refund-amount-input" />
                <flux:input type="date" wire:model.live="refundDate" :label="__('Date')" />
            @else
                <flux:input wire:model="refundAmount" :label="__('Amount')" class="text-right" data-test="refund-amount-input" />
                <flux:input type="date" wire:model="refundDate" :label="__('Date')" />
            @endif
        </div>

        @if ($method === 'cheque')
            <flux:select wire:model="refundBankAccountId" :label="__('Bank account')" data-test="refund-bank-select">
                @foreach ($bankAccounts as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
            @if ($currency !== null && $bankAccounts->isEmpty())
                <flux:text class="text-sm text-muted-foreground" data-test="refund-no-currency-bank">{{ __('This credit memo is in :currency, and there is no bank account in :currency to draw a cheque on. Add one, or refund it by card from a bank account in :home.', ['currency' => $currency, 'home' => $home]) }}</flux:text>
            @else
                <flux:text class="text-sm text-muted-foreground">{{ __('A draft cheque is created (debits Accounts Receivable, credits the bank). Review and post it to print.') }}</flux:text>
            @endif
        @else
            <flux:select wire:model="refundDepositToAccountId" :label="__('Refund from')" data-test="refund-deposit-select">
                @foreach ($depositAccounts as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}{{ $currency !== null ? ' ('.($opt->currency_code ?? $home).')' : '' }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model="refundPaymentMethodId" :label="__('Payment method')">
                <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                @foreach ($paymentMethods as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="refundReference" :label="__('Reference (optional)')" />
            @if ($currency !== null)
                {{ $slot }}
                <flux:text class="text-sm text-muted-foreground">{{ __('Records a negative receipt straight from the bank account. Any difference from the credit memo’s own rate goes to Exchange Gain or Loss.') }}</flux:text>
            @else
                <flux:text class="text-sm text-muted-foreground">{{ __('Records a negative receipt to Undeposited Funds. Deposit it with your other card receipts, or on its own deposit if there are none.') }}</flux:text>
            @endif
        @endif

        @if ($stripeSource)
            <flux:callout variant="warning" icon="exclamation-triangle" data-test="refund-stripe-note">
                <flux:callout.text>{{ __('This payment came in through Stripe. This only records the refund — issue it in your Stripe dashboard too.') }}</flux:callout.text>
            </flux:callout>
        @endif

        <div class="flex justify-end gap-2">
            <flux:button variant="ghost" type="button" wire:click="$set('showRefundModal', false)">{{ __('Cancel') }}</flux:button>
            <flux:button variant="primary" type="submit" data-test="submit-refund-button">
                {{ $method === 'cheque' ? __('Create draft cheque') : __('Record refund') }}
            </flux:button>
        </div>
    </form>
</flux:modal>
