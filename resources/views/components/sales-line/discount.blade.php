@props([
    'index',
    'line',
    'test' => 'line-discount-pct',
])

{{--
    The Disc % cell of a standard sales-form line. A discount is typed as a
    percentage. A line saved with an amount off instead shows that amount under
    the input (see sales-line.discount-amount): typing a percentage replaces
    it, and its button takes it off. See ComputesSalesLines.
--}}
<flux:input wire:model.live="lines.{{ $index }}.discount_pct" class="lg:text-right" placeholder="0" :data-test="$test" />
<x-sales-line.discount-amount :index="$index" :line="$line" />
