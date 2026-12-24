@props(['index'])

{{-- Under a line's price: that the line comes to more than one line can be. See LineAmountCheck. --}}
@php($problem = \Illuminate\Support\Arr::first(array_intersect($errors->get('lines.'.$index.'.quantity'), \App\Rules\LineAmountFits::messages())))
@if ($problem !== null)
    <flux:text class="mt-1 text-xs text-red-600" data-test="line-amount-error">{{ $problem }}</flux:text>
@endif
