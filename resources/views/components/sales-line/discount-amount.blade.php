@props([
    'index',
    'line',
])

{{--
    A standard line's discount held as an amount instead of a percentage (an
    online shop's coupon, sent over the API, or an order line's, on the invoice
    or bill made from it): the amount, and a button that
    takes it off the line. Shown under Disc %, or under the unit price on a
    form whose Disc % column is switched off, so the line's amount is never
    lower than its price without a reason in sight. See ComputesSalesLines.
--}}
@php $amountOff = ($line['discount_pct'] ?? '') === '' ? (int) ($line['discount_cents'] ?? 0) : 0; @endphp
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
