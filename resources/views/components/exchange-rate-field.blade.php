{{-- The Exchange rate field of a form whose component uses EntersExchangeRate
     (Receive payment, Pay bills, and the invoice, bill, credit memo, vendor
     credit, sales receipt, cheque, expense and deposit forms). The input is
     bound to the component's fx_rate; beside it: what one unit converts to,
     the amount's home value at the rate in the box, and the rate on file for
     the date with where it came from and a way to take it. A fixed rate
     (other entries depend on it) is read-only, with the reason instead.
     Render it only for a foreign-currency transaction:
     <x-exchange-rate-field :currency="$this->exchangeRateCurrency()" :home="$company->currency_code"
         :rate="$fx_rate" :amount-cents="…" :on-file="$fxRateOnFile" :fixed="$fxRateFixed" :help="__('…')" /> --}}
@props([
    'currency',
    'home',
    'rate' => '',
    'amountCents' => 0,
    'onFile' => null,
    'fixed' => null,
    'help' => null,
])

@php
    $typedRate = \App\Support\Currency::normalizeRate($rate);
    $foreignCents = (int) $amountCents;
    $homeCents = $typedRate !== null && $foreignCents !== 0
        ? \App\Support\Currency::toHomeCents($foreignCents, $typedRate)
        : null;

    $fileRate = $onFile['rate'] ?? null;
    $fileLine = match (true) {
        $fileRate === null => __('No rate on file for this date. Enter one.'),
        $onFile['source'] === \App\Models\ExchangeRate::SOURCE_MANUAL => __('The rate on file for this date is :rate, entered by hand in Settings (dated :date).', ['rate' => $fileRate, 'date' => $onFile['date']]),
        $onFile['source'] === \App\Models\ExchangeRate::SOURCE_API => __('The rate on file for this date is :rate, fetched automatically (dated :date).', ['rate' => $fileRate, 'date' => $onFile['date']]),
        default => __('The rate on file for this date is :rate (dated :date).', ['rate' => $fileRate, 'date' => $onFile['date']]),
    };
    $isFixed = filled($fixed);
    $offerFileRate = ! $isFixed && $fileRate !== null && $fileRate !== $typedRate;
@endphp

<div {{ $attributes->class('rounded-lg border border-border p-4') }} data-test="fx-rate-field">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:gap-6">
        <div class="sm:w-48">
            <flux:input
                wire:model.live.blur="fx_rate"
                :label="__('Exchange rate')"
                inputmode="decimal"
                autocomplete="off"
                :disabled="$isFixed"
                data-test="fx-rate"
            />
        </div>

        <div class="flex-1 space-y-1 text-sm sm:pt-7">
            @if ($typedRate !== null)
                <div class="font-mono" data-test="fx-unit">1 {{ $currency }} = {{ $typedRate }} {{ $home }}</div>
            @endif

            @if ($homeCents !== null)
                <div data-test="fx-home-value">
                    {{ __(':foreign is :home at this rate.', [
                        'foreign' => number_format($foreignCents / 100, 2).' '.$currency,
                        'home' => number_format($homeCents / 100, 2).' '.$home,
                    ]) }}
                </div>
            @endif

            @if ($isFixed)
                <div class="text-muted-foreground" data-test="fx-rate-fixed">{{ $fixed }}</div>
            @else
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-muted-foreground" data-test="fx-on-file">
                    <span>{{ $fileLine }}</span>
                    @if ($offerFileRate)
                        <flux:button size="xs" variant="filled" type="button" wire:click="useExchangeRateOnFile" data-test="fx-use-on-file">
                            {{ __('Use the rate on file') }}
                        </flux:button>
                    @endif
                </div>

                @if (filled($help))
                    <div class="text-xs text-muted-foreground">{{ $help }}</div>
                @endif
            @endif
        </div>
    </div>
</div>
