<?php

use App\Enums\DepositStatus;
use App\Enums\PermissionAction;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\GuardsEditLock;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\DeletesTransaction;
use App\Livewire\Concerns\ShowsEditLock;
use App\Models\Company;
use App\Models\Deposit;
use App\Services\Posting\DepositPoster;
use Flux\Flux;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Deposit')] class extends Component {
    use DeletesTransaction;
    use ShowsEditLock;

    public Company $company;

    public Deposit $deposit;

    protected function editLockRecord(): ?Model
    {
        return $this->deposit;
    }

    public function mount(Company $company, Deposit $deposit): void
    {
        $this->company = $company;
        $this->deposit = $deposit->load('lines.customerReceipt.contact', 'lines.account', 'lines.contact', 'bankAccount', 'journalEntry');
    }

    #[Requires(null, PermissionAction::Delete)]
    #[GuardsEditLock]
    public function void(DepositPoster $poster): void
    {
        try {
            $poster->void($this->deposit);
        } catch (\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Deposit voided.'));
        $this->redirectRoute('deposits.index', ['company' => $this->company->slug], navigate: true);
    }

    #[Requires(null, PermissionAction::Modify)]
    #[GuardsEditLock]
    public function post(DepositPoster $poster): void
    {
        try {
            $poster->post($this->deposit);
        } catch (PeriodLockedException|\RuntimeException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __('Deposit posted.'));
        $this->redirectRoute('deposits.show', ['company' => $this->company->slug, 'deposit' => $this->deposit->id], navigate: true);
    }
}; ?>

<section class="w-full">
    <x-edit-lock.banner :lock="$this->editLockBanner" />

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Deposit') }} {{ $deposit->deposit_no }}</flux:heading>
            <flux:subheading>
                {{ $deposit->deposit_date->toDateString() }} &middot;
                {{ $deposit->bankAccount->displayName() }}
            </flux:subheading>
            <div class="mt-2 hidden items-center gap-2 lg:flex">
                @switch($deposit->status->value)
                    @case('draft') <flux:badge color="amber">{{ __('Draft') }}</flux:badge> @break
                    @case('posted') <flux:badge color="green">{{ __('Posted') }}</flux:badge> @break
                    @case('void') <flux:badge color="zinc">{{ \App\Enums\DepositStatus::Void->label() }}</flux:badge> @break
                @endswitch

                @if ($deposit->journal_entry_id)
                    <flux:badge color="zinc">
                        <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $deposit->journal_entry_id]) }}" wire:navigate class="underline">
                            {{ __('GL entry') }} {{ optional($deposit->journalEntry)->entry_no }}
                        </a>
                    </flux:badge>
                @endif
            </div>
        </div>

        <div class="flex gap-2">
            @if ($deposit->status === DepositStatus::Draft)
                @reaches('deposits.edit')
                <flux:button
                    variant="filled"
                    :href="route('deposits.edit', ['company' => $company->slug, 'deposit' => $deposit->id])"
                    wire:navigate
                    data-test="edit-deposit-button"
                >
                    {{ __('Edit') }}
                </flux:button>
                @endreaches
                @callable($this, 'post')
                <flux:button variant="primary" wire:click="post" data-test="post-deposit-button">{{ __('Post') }}</flux:button>
                @endcallable
            @endif

            @if ($deposit->status === DepositStatus::Posted)
                @reaches('deposits.edit')
                <flux:button
                    variant="primary"
                    :href="route('deposits.edit', ['company' => $company->slug, 'deposit' => $deposit->id])"
                    wire:navigate
                    data-test="edit-deposit-button"
                >
                    {{ __('Edit') }}
                </flux:button>
                @endreaches
            @endif

            @reaches('deposits.create')
            <flux:button
                variant="filled"
                icon="document-duplicate"
                :href="route('deposits.create', ['company' => $company->slug, 'from' => $deposit->id])"
                wire:navigate
                data-test="duplicate-deposit-button"
            >
                {{ __('Duplicate') }}
            </flux:button>
            @endreaches

            @if ($deposit->status === DepositStatus::Posted)
                @callable($this, 'void')
                <flux:button variant="danger" wire:click="void" wire:confirm="{{ __('Void this deposit? A reversing GL entry will be posted and undeposited receipts will be released.') }}" data-test="void-deposit-button">
                    {{ __('Void') }}
                </flux:button>
                @endcallable
            @endif
            @if ($this->canOfferDelete)
                @callable($this, 'prepareDelete')
                <flux:button variant="ghost" icon="trash" wire:click="prepareDelete" data-test="delete-transaction-button">
                    {{ __('Delete') }}
                </flux:button>
                @endcallable
            @endif
        </div>
    </div>

    {{-- A deposit on a foreign-currency account converts at its own rate. --}}
    @php($fxCurrency = $deposit->bankAccount?->currency_code)
    @if ($fxCurrency !== null && ! $company->isHomeCurrency($fxCurrency))
        <x-document-exchange-rate
            class="mb-4"
            :currency="mb_strtoupper($fxCurrency)"
            :home="$company->currency_code"
            :rate="$deposit->fx_rate"
            :amount-cents="$deposit->amount_cents"
        />
    @endif

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Source') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach ($deposit->lines as $line)
                    <tr data-test="deposit-show-line">
                        <td class="px-4 py-2">
                            @if ($line->customer_receipt_id)
                                {{ __('Receipt') }}
                                <a href="{{ route('receipts.show', ['company' => $company->slug, 'receipt' => $line->customer_receipt_id]) }}" wire:navigate class="font-mono underline">
                                    {{ optional($line->customerReceipt)->receipt_no }}
                                </a>
                            @else
                                {{ optional($line->account)->code }} — {{ optional($line->account)->displayName() }}
                            @endif
                        </td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $line->description }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($line->amount_cents / 100, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="bg-muted">
                <tr class="text-base">
                    <td colspan="2" class="px-4 py-2 text-right font-semibold">{{ __('Deposit total') }}</td>
                    <td class="px-4 py-2 text-right font-mono font-semibold">{{ number_format($deposit->amount_cents / 100, 2) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>

    @if ($deposit->memo) <flux:text class="mt-4 text-muted-foreground">{{ $deposit->memo }}</flux:text> @endif
    <x-transaction-delete-dialog :preview="$deletionPreview" :document="$deposit" />
    <x-period-lock-override :company="$company" :message="$periodLockMessage" />
</section>
