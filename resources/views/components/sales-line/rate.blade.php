@props([
    'index',
    'line',
    'test' => 'line-unit-price',
])

{{--
    The Rate / Unit price cell of a sales-form line. A standard line edits its unit
    price; a Discount takes "10%" (a percentage of the line above) or an amount; a
    Payment takes the amount received; a Subtotal has no rate. See ComputesSalesLines.
--}}
@switch($line['line_type'] ?? 'standard')
    @case('subtotal')
        @break
    @case('discount')
        <flux:input wire:model.live.blur="lines.{{ $index }}.rate" class="lg:text-right" :placeholder="__('10% or 25.00')" data-test="line-discount-rate" />
        @break
    @case('payment')
        <x-amount-input model="lines.{{ $index }}.unit_price" class="lg:text-right" data-test="line-payment-amount" />
        @break
    @default
        <x-amount-input model="lines.{{ $index }}.unit_price" class="lg:text-right" :data-test="$test" />
@endswitch
<x-line-amount-error :index="$index" />
