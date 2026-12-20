<?php

use App\Enums\BillPaymentStatus;
use App\Enums\BillType;
use App\Enums\PermissionAction;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\BillPayment;
use App\Models\Company;
use App\Services\Posting\BillPaymentPoster;
use App\Support\Accounting\RealizedExchange;
use App\Support\Currency;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Payment')] class extends Component {
    use DeletesTransaction;
    use ShowsEditLock;

    public Company $company;

    public BillPayment $payment;

    protected function editLockRecord(): ?Model
    {
        return $this->payment;
    }

    public function mount(Company $company, BillPayment $payment): void
    {
        $this->company = $company;
        $this->payment = $payment->load('contact', 'paidFromAccount', 'applications.bill', 'journalEntry');
    }

    /**
     * What a foreign-currency payment converted at: its currency, its own
     * exchange rate, the home value that gives, and the exchange gain (+) or
     * loss (−) its journal entry booked against the bills it paid. Null for a
     * home-currency payment. The rate and home value are null until the
     * payment has a rate, the realized figure until it is posted. The home
     * value is the amount at the rate, as the bank side is booked.
     *
     * @return array{currency: string, rate: ?string, home_cents: ?int, realized_cents: ?int}|null
     */
    #[Computed]
    public function exchange(): ?array
    {
        $currency = $this->payment->getAttribute('currency_code');

        if ($this->company->isHomeCurrency($currency)) {
            return null;
        }

        $entry = $this->payment->status === BillPaymentStatus::Posted ? $this->payment->journalEntry : null;
        $exchangeAccountId = $this->company->exchange_gain_loss_account_id;
        $rate = Currency::normalizeRate($this->payment->getAttribute('fx_rate'));

        return [
            'currency' => mb_strtoupper((string) $currency),
            'rate' => $rate,
            'home_cents' => $rate === null ? null : Currency::toHomeCents((int) $this->payment->amount_cents, $rate),
            'realized_cents' => $entry === null
                ? null
                : RealizedExchange::bookedCents($entry->lines, $exchangeAccountId === null ? null : (int) $exchangeAccountId),
        ];
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function void(BillPaymentPoster $poster): void
    {
        try {
            $poster->void($this->payment);
        } catch (PeriodLockedException|\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Payment voided.'));
        $this->redirectRoute('bill-payments.index', ['company' => $this->company->slug], navigate: true);
    }
}; ?>

<section class="w-full">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Payment') }} {{ $payment->payment_no }}</flux:heading>
            <flux:subheading>
                {{ $payment->contact->display_name }} &middot;
                {{ $payment->payment_date->toDateString() }} &middot;
                {{ __('From') }} {{ $payment->paidFromAccount->displayName() }}
            </flux:subheading>
            <div class="mt-2 hidden items-center gap-2 lg:flex">
                @switch($payment->status->value)
                    @case('draft') <flux:badge color="amber">{{ __('Draft') }}</flux:badge> @break
                    @case('posted') <flux:badge color="green">{{ __('Posted') }}</flux:badge> @break
                    @case('void') <flux:badge color="zinc">{{ \App\Enums\BillPaymentStatus::Void->label() }}</flux:badge> @break
                @endswitch
                <flux:badge color="zinc">{{ __($payment->payment_type->label()) }}</flux:badge>

                @if ($payment->journal_entry_id)
                    <flux:badge color="zinc">
                        <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $payment->journal_entry_id]) }}" wire:navigate class="underline">
                            {{ __('GL entry') }} {{ optional($payment->journalEntry)->entry_no }}
                        </a>
                    </flux:badge>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:dropdown align="end">
                <flux:button icon:trailing="chevron-down" data-test="payment-actions-menu">{{ __('Actions') }}</flux:button>
                <flux:menu>
                    <flux:menu.item icon="printer" :href="route('bill-payments.print', ['company' => $company->slug, 'payment' => $payment->id])" target="_blank" data-test="print-payment-button">
                        {{ __('Print') }}
                    </flux:menu.item>
                    @if ($payment->status === BillPaymentStatus::Posted && $payment->paymentMethod?->is_cheque && filled($payment->reference))
                        <flux:menu.item icon="printer" :href="route('bill-payments.print-cheque', ['company' => $company->slug, 'payment' => $payment->id])" target="_blank" data-test="print-cheque-button">
                            {{ $company->jurisdiction->chequeLabel('print') }}
                        </flux:menu.item>
                    @endif
                    @if ($payment->status !== BillPaymentStatus::Void)
                        @reaches('bill-payments.edit')
                        <flux:menu.item icon="pencil" :href="route('bill-payments.edit', ['company' => $company->slug, 'payment' => $payment->id])" wire:navigate data-test="edit-payment-button">
                            {{ __('Edit') }}
                        </flux:menu.item>
                        @endreaches
                    @endif
                    @if ($payment->status === BillPaymentStatus::Posted)
                        <flux:menu.separator />
                        @callable($this, 'void')
                        <flux:menu.item icon="x-circle" variant="danger" wire:click="void" wire:confirm="{{ __('Void this payment? Applied bills will be reopened and a reversing GL entry will be posted.') }}" data-test="void-payment-button">
                            {{ __('Void') }}
                        </flux:menu.item>
                        @endcallable
                    @endif
                    @if ($this->canOfferDelete)
                        @if ($payment->status !== BillPaymentStatus::Posted)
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
            <flux:text class="text-muted-foreground">{{ __('Amount') }}</flux:text>
            <div class="text-lg font-mono">
                {{ number_format($payment->amount_cents / 100, 2) }}
                @if ($this->exchange)
                    <span class="text-sm text-muted-foreground" data-test="payment-currency">{{ $this->exchange['currency'] }}</span>
                @endif
            </div>
        </div>
        <div>
            <flux:text class="text-muted-foreground">{{ __('Method') }}</flux:text>
            <div>{{ $payment->paymentMethod?->displayName() ?? '—' }}</div>
        </div>
        <div>
            <flux:text class="text-muted-foreground">{{ __('Reference') }}</flux:text>
            <div>{{ $payment->reference ?? '—' }}</div>
        </div>
    </div>

    {{-- A foreign-currency payment converts at its own rate; what that left
         against the bills' rates is the realized exchange gain or loss. --}}
    @if ($this->exchange)
        <div class="mb-4 grid grid-cols-2 gap-4 md:grid-cols-4" data-test="payment-exchange">
            <div>
                <flux:text class="text-muted-foreground">{{ __('Exchange rate') }}</flux:text>
                <div class="font-mono" data-test="payment-exchange-rate">
                    @if ($this->exchange['rate'] !== null)
                        1 {{ $this->exchange['currency'] }} = {{ $this->exchange['rate'] }} {{ $company->currency_code }}
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <flux:text class="text-muted-foreground">{{ __('Home value') }}</flux:text>
                <div class="font-mono" data-test="payment-home-value">
                    @if ($this->exchange['home_cents'] !== null)
                        {{ number_format($this->exchange['home_cents'] / 100, 2) }} {{ $company->currency_code }}
                    @else
                        —
                    @endif
                </div>
            </div>
            @if ($this->exchange['realized_cents'] !== null)
                <div>
                    <flux:text class="text-muted-foreground" data-test="payment-exchange-result-label">
                        @if ($this->exchange['realized_cents'] < 0)
                            {{ __('Exchange loss') }}
                        @elseif ($this->exchange['realized_cents'] > 0)
                            {{ __('Exchange gain') }}
                        @else
                            {{ __('Exchange gain or loss') }}
                        @endif
                    </flux:text>
                    <div class="font-mono" data-test="payment-exchange-result">
                        {{ number_format(abs($this->exchange['realized_cents']) / 100, 2) }} {{ $company->currency_code }}
                    </div>
                </div>
            @endif
        </div>
    @endif

    @if ($payment->applications->isNotEmpty())
        <flux:heading class="mb-2">{{ __('Applied to') }}</flux:heading>
        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted">
                    <tr>
                        <th class="px-4 py-2 text-left">{{ $payment->payment_type === BillType::Reimbursement ? __('Reimbursement') : __('Bill') }}</th>
                        <th class="px-4 py-2 text-right">{{ __('Amount applied') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($payment->applications as $app)
                        <tr data-test="payment-application-row">
                            <td class="px-4 py-2 font-mono">
                                @php $route = $payment->payment_type === BillType::Reimbursement ? 'reimbursements.show' : 'bills.show'; @endphp
                                <a href="{{ route($route, ['company' => $company->slug, 'bill' => $app->bill_id]) }}" wire:navigate class="underline">
                                    {{ optional($app->bill)->bill_no }}
                                </a>
                            </td>
                            <td class="px-4 py-2 text-right font-mono">{{ number_format($app->amount_cents / 100, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$payment" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
