@props(['years'])

{{-- The fiscal year picker of App\Livewire\Concerns\FiltersByFiscalYear. Pass the host's $this->fiscalYears. --}}
<flux:select wire:model.live="fiscalYear" :aria-label="__('Fiscal year')" {{ $attributes->class('max-w-xs sm:w-auto') }} data-test="fiscal-year">
    @foreach ($years as $year)
        <flux:select.option :value="$year->key()">{{ __('Fiscal year :label', ['label' => $year->label()]) }}</flux:select.option>
    @endforeach
    <flux:select.option value="all">{{ __('All years') }}</flux:select.option>
</flux:select>
