{{--
    "Apply to invoices" dialog for money in, shared by the import wizard and the
    For Review feed. The page uses App\Livewire\Concerns\AppliesStatementLineInvoices.
--}}
@props(['rows', 'target', 'total'])

@php($valid = $total > 0 && $total <= $target)

<flux:modal name="apply-invoices" class="md:w-[680px]" wire:close="cancelApplyInvoices" data-test="apply-invoices-modal">
    <div class="space-y-4">
        <flux:heading size="lg">{{ __('Apply this payment to invoices') }}</flux:heading>
        <flux:subheading>{{ __('Apply :amount to the open invoices below. An invoice may be paid in part, and anything left over is kept as credit on the customer’s account.', ['amount' => number_format($target / 100, 2)]) }}</flux:subheading>

        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm">
                <thead class="bg-muted text-xs uppercase text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 text-left">{{ __('Invoice #') }}</th>
                        <th class="px-3 py-2 text-left">{{ __('Due') }}</th>
                        <th class="px-3 py-2 text-right">{{ __('Open balance') }}</th>
                        <th class="px-3 py-2 text-right">{{ __('Apply') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($rows as $i => $row)
                        <tr wire:key="apply-invoice-{{ $row['invoice_id'] }}" data-test="apply-invoices-row">
                            <td class="px-3 py-2 whitespace-nowrap">{{ $row['invoice_no'] }}</td>
                            <td class="px-3 py-2 whitespace-nowrap text-muted-foreground">{{ $row['due_date'] }}</td>
                            <td class="px-3 py-2 text-right font-mono">{{ number_format($row['balance'] / 100, 2) }}</td>
                            <td class="px-3 py-2 text-right">
                                <x-amount-input model="applyInvoicesRows.{{ $i }}.apply" modifiers=".live.debounce.300ms" size="sm" placeholder="0.00" class="ml-auto w-32 text-right" data-test="apply-invoices-apply" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @error('applyInvoicesRows')
            <flux:text class="text-red-600" data-test="apply-invoices-error">{{ $message }}</flux:text>
        @enderror

        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <span class="font-mono {{ $valid ? 'text-green-600 dark:text-green-500' : 'text-muted-foreground' }}" data-test="apply-invoices-total">
                {{ __('Applied :a of :t', ['a' => number_format($total / 100, 2), 't' => number_format($target / 100, 2)]) }}
                @if ($valid && $total < $target)
                    · {{ __(':amount kept as credit', ['amount' => number_format(($target - $total) / 100, 2)]) }}
                @endif
            </span>
            <div class="flex gap-2">
                <flux:button variant="ghost" wire:click="cancelApplyInvoices" data-test="apply-invoices-cancel">{{ __('Cancel') }}</flux:button>
                <flux:button variant="primary" wire:click="saveApplyInvoices" :disabled="! $valid" data-test="apply-invoices-save">{{ __('Save') }}</flux:button>
            </div>
        </div>
    </div>
</flux:modal>
