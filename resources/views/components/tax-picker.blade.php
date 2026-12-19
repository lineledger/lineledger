@props([
    'model',
    'options',
    'selected' => [],
    'empty' => null,
    'size' => null,
    'fullWidth' => true,
    'named' => false,
    'test' => 'line-tax',
])

{{--
    The tax picker: a menu of codes to tick, two at most (a line's primary and
    secondary tax, e.g. GST and QST). The menu says so and counts them, and once
    one is picked "+ Add a second tax" shows under it and opens the same menu.
    Where a line takes one tax (UK VAT) neither hint shows.

    Props:
      model      the bound array of tax code ids; the host fans it out to the
                 primary and secondary columns
      options    the TaxCode collection the menu lists
      selected   the ids picked now
      empty      what the button says with none picked (default: Select tax)
      size       the button's size (Flux: sm, xs; null for a form field)
      fullWidth  whether the button fills its column
      named      list each code with its full name, for settings forms
      test       data-test on the button
--}}
@php
    $selectedIds = array_values(array_filter(array_map('intval', (array) $selected)));
    $hintsSecond = $options->count() > 1 && (! app()->bound('current_company') || app('current_company')->suggestsSecondTax());
    // Fills its column and grows to a second line, so two codes are both readable
    // and never run into the next column.
    $minHeight = match ($size) { 'xs' => 'min-h-6', 'sm' => 'min-h-8', default => 'min-h-10' };
    $buttonClass = $fullWidth ? "w-full justify-between! text-start font-normal h-auto! whitespace-normal! py-1 {$minHeight}" : 'font-normal';
    $labels = $options->whereIn('id', $selectedIds)->map->label()->values();
@endphp
<div {{ $attributes }} data-tax-picker>
    <flux:dropdown :class="$fullWidth ? 'block w-full' : ''">
        <flux:button variant="outline" :size="$size" icon:trailing="chevron-down" :class="$buttonClass" data-test="{{ $test }}">
            <span class="min-w-0">
                @forelse ($labels as $label)
                    <span class="whitespace-nowrap">{{ $label }}{{ $loop->last ? '' : ',' }}</span>
                @empty
                    {{ $empty ?? __('Select tax') }}
                @endforelse
            </span>
        </flux:button>
        <flux:menu>
            @if ($hintsSecond)
                <flux:menu.heading data-test="tax-picker-heading">{{ $selectedIds === [] ? __('Pick up to two taxes') : __('Pick up to two taxes (:count of 2 selected)', ['count' => count($selectedIds)]) }}</flux:menu.heading>
            @endif
            <flux:menu.checkbox.group wire:model.live="{{ $model }}">
                @foreach ($options as $opt)
                    <flux:menu.checkbox value="{{ $opt->id }}" :disabled="count($selectedIds) === 2 && ! in_array((int) $opt->id, $selectedIds, true)" keep-open>{{ $named ? $opt->label().' — '.$opt->displayName() : $opt->label() }}</flux:menu.checkbox>
                @endforeach
            </flux:menu.checkbox.group>
        </flux:menu>
    </flux:dropdown>
    @if ($hintsSecond && count($selectedIds) === 1)
        <button type="button" class="mt-1 block text-xs text-accent-content hover:underline" x-on:click="$el.closest('[data-tax-picker]').querySelector('[data-flux-button]').click()" data-test="{{ $test }}-add-second">{{ __('+ Add a second tax') }}</button>
    @endif
</div>
