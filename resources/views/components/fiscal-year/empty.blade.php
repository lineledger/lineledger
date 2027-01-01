@props(['year' => null])

{{--
    What a list with no rows says: the slot, or, when a fiscal year is chosen, that
    it is the year that came up empty, with a way back to every year.
--}}
@if ($year)
    <span data-test="fiscal-year-empty">{{ __('Nothing here for fiscal year :label.', ['label' => $year->label()]) }}</span>
    <flux:button size="sm" variant="ghost" class="ms-1" wire:click="$set('fiscalYear', 'all')" data-test="fiscal-year-show-all">{{ __('Show all years') }}</flux:button>
@else
    {{ $slot }}
@endif
