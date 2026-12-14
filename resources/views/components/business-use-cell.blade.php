@props([
    'index',
    'line',
    'prefix' => 'lines',
    'receiptCents' => 0,
    'businessCents' => 0,
])

{{--
    The Business % cell of a purchase line (expenses, cheques, bills,
    reimbursements) when the company tracks business use of mixed-use expenses.
    Blank means 100%. Under 100 it says what the line books out of the receipt,
    so the full amount stays visible beside the share that posts. Host logic:
    App\Livewire\Concerns\AppliesBusinessUse.

    Props:
      index          the line's index in the bound array
      line           the line's state (business_use_percent)
      prefix         the bound array's property name
      receiptCents   the receipt's pre-tax amount on the line
      businessCents  the business share of it that the line books
--}}
@php($model = $prefix.'.'.$index.'.business_use_percent')
@php($percent = trim((string) ($line['business_use_percent'] ?? '')))
<div wire:key="{{ $model }}">
    <flux:input
        type="number"
        step="0.01"
        min="0.01"
        max="100"
        size="sm"
        placeholder="100"
        class="lg:text-right"
        wire:model.live.debounce.500ms="{{ $model }}"
        aria-label="{{ __('Business use %') }}"
        data-test="line-business-use"
    />
    @if ($percent !== '' && (int) $receiptCents !== (int) $businessCents)
        <p class="mt-1 text-xs text-muted-foreground lg:text-right" data-test="line-business-use-hint">
            {{ __(':business of :receipt', ['business' => number_format($businessCents / 100, 2), 'receipt' => number_format($receiptCents / 100, 2)]) }}
        </p>
    @endif
</div>
