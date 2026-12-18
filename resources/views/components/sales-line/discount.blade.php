@props([
    'index',
    'line',
    'test' => 'line-discount-pct',
])

{{--
    The Disc % cell of a standard sales-form line. A discount is typed as a
    percentage. A line saved with an amount off instead (an online shop's
    coupon, sent over the API) shows that amount under the input: typing a
    percentage replaces it, and the button takes it off. See ComputesSalesLines.
--}}
@php $amountOff = ($line['discount_pct'] ?? '') === '' ? (int) ($line['discount_cents'] ?? 0) : 0; @endphp
<flux:input wire:model.live="lines.{{ $index }}.discount_pct" class="lg:text-right" placeholder="0" :data-test="$test" />
@if ($amountOff > 0)
    <div class="mt-1 flex items-center justify-end gap-1 text-xs text-muted-foreground" data-test="line-discount-amount">
        <span>{{ __(':amount off', ['amount' => number_format($amountOff / 100, 2)]) }}</span>
        <button
            type="button"
            class="rounded px-1 hover:bg-muted hover:text-foreground"
            wire:click="$set('lines.{{ $index }}.discount_cents', 0)"
            title="{{ __('Remove this discount') }}"
            aria-label="{{ __('Remove this discount') }}"
            data-test="line-discount-amount-remove"
        >&times;</button>
    </div>
@endif
