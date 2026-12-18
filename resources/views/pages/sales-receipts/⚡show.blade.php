<?php

use App\Enums\PermissionAction;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Company;
use App\Models\Deposit;
use App\Models\SalesReceipt;
use App\Services\Posting\DepositedReceipts;
use App\Services\Posting\SalesReceiptPoster;
use App\Support\Tax\LineTaxBreakdown;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Sales receipt')] class extends Component {
    use DeletesTransaction;
    use ShowsEditLock;

    public Company $company;

    public SalesReceipt $receipt;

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
                    @case('void') <flux:badge color="zinc">{{ __('Void') }}</flux:badge> @break
                @endswitch

                @if ($receipt->journal_entry_id)
                    <flux:badge color="zinc">
                        <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $receipt->journal_entry_id]) }}" wire:navigate class="underline">
                            {{ __('GL entry') }} {{ optional($receipt->journalEntry)->entry_no }}
                        </a>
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
                    @php $canVoid = $receipt->status === SalesReceiptStatus::Posted && $this->heldByDeposit === null; @endphp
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
                        <td class="px-4 py-2 text-right font-mono">{{ \App\Support\Sales\LineDisplay::rate($line, fn ($c) => number_format($c / 100, 2)) }}</td>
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
    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$receipt" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
