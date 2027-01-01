<?php

use App\Livewire\Concerns\FiltersByFiscalYear;
use App\Models\Company;
use App\Models\SalesReceipt;
use App\Support\Search\DocumentSearchFields;
use App\Support\Search\SearchTerms;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Sales receipts')] class extends Component {
    use FiltersByFiscalYear;
    use WithPagination;
    public Company $company;

    #[Url(as: 'q')]
    public string $search = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->initFiscalYear();
    }

    #[Computed]
    public function salesReceipts()
    {
        return SalesReceipt::query()
            ->with('contact', 'depositToAccount')
            ->tap(fn ($q) => SearchTerms::parse($this->search)->apply($q, DocumentSearchFields::salesReceipts()))
            ->tap($this->inFiscalYear('receipt_date'))
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->paginate(25);
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Sales receipts') }}</flux:heading>
            <flux:subheading>{{ __('Paid-in-full sales — revenue and cash booked in one step.') }}</flux:subheading>
        </div>

        @reaches('sales-receipts.create')
        <flux:button variant="primary" icon="plus" :href="route('sales-receipts.create', ['company' => $company->slug])" wire:navigate data-test="new-sales-receipt-button">
            {{ __('New sales receipt') }}
        </flux:button>
        @endreaches
    </div>

    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
        <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Search receipt # or customer…') }}" icon="magnifying-glass" class="sm:max-w-md" />
        <x-fiscal-year.select :years="$this->fiscalYears" />
    </div>

    {{-- Mobile: stacked cards --}}
    <div class="space-y-3 lg:hidden">
        @forelse ($this->salesReceipts as $r)
            <a href="{{ route('sales-receipts.show', ['company' => $company->slug, 'receipt' => $r->id]) }}" wire:navigate class="block rounded-lg border border-border p-4" data-test="sales-receipt-card">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-mono font-medium">{{ $r->sales_receipt_no }}</span>
                    @switch($r->status->value)
                        @case('draft') <flux:badge color="amber" size="sm">{{ __('Draft') }}</flux:badge> @break
                        @case('posted') <flux:badge color="green" size="sm">{{ __('Posted') }}</flux:badge> @break
                        @case('void') <flux:badge color="zinc" size="sm">{{ \App\Enums\SalesReceiptStatus::Void->label() }}</flux:badge> @break
                    @endswitch
                </div>
                <div class="mt-1 text-sm text-muted-foreground">{{ optional($r->contact)->display_name ?? __('Cash sale') }}</div>
                <div class="mt-3 flex items-end justify-between gap-2">
                    <div class="text-xs text-muted-foreground">{{ $r->receipt_date->toDateString() }}</div>
                    <div class="text-right font-mono font-semibold">{{ number_format($r->total_cents / 100, 2) }}</div>
                </div>
            </a>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground"><x-fiscal-year.empty :year="$this->selectedFiscalYear">{{ __('No sales receipts yet.') }}</x-fiscal-year.empty></flux:text>
        @endforelse
    </div>

    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Receipt #') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Customer') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Deposited to') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Total') }}</th>
                    <th class="px-4 py-2">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->salesReceipts as $r)
                    <tr data-test="sales-receipt-row">
                        <td class="px-4 py-2 whitespace-nowrap">{{ $r->receipt_date->toDateString() }}</td>
                        <td class="px-4 py-2 font-mono">
                            <a href="{{ route('sales-receipts.show', ['company' => $company->slug, 'receipt' => $r->id]) }}" wire:navigate class="underline">{{ $r->sales_receipt_no }}</a>
                        </td>
                        <td class="px-4 py-2">{{ optional($r->contact)->display_name ?? __('Cash sale') }}</td>
                        <td class="px-4 py-2 text-muted-foreground">{{ optional($r->depositToAccount)->displayName() }}</td>
                        <td class="px-4 py-2 text-right font-mono">{{ number_format($r->total_cents / 100, 2) }}</td>
                        <td class="px-4 py-2">
                            @switch($r->status->value)
                                @case('draft') <flux:badge color="amber">{{ __('Draft') }}</flux:badge> @break
                                @case('posted') <flux:badge color="green">{{ __('Posted') }}</flux:badge> @break
                                @case('void') <flux:badge color="zinc">{{ \App\Enums\SalesReceiptStatus::Void->label() }}</flux:badge> @break
                            @endswitch
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-muted-foreground"><x-fiscal-year.empty :year="$this->selectedFiscalYear">{{ __('No sales receipts yet.') }}</x-fiscal-year.empty></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->salesReceipts->links() }}</div>
</section>
