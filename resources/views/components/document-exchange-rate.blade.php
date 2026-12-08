{{-- A foreign-currency document's own exchange rate and what its amount is
     worth at it, for show pages that have no Home equivalent row of their
     own (credit memos, vendor credits, sales receipts, cheques, expenses,
     deposits). Render it only for a foreign-currency document:
     <x-document-exchange-rate :currency="…" :home="$company->currency_code"
         :rate="$document->fx_rate" :amount-cents="$document->total_cents" />
     A draft has no rate until it is saved with one or first posts: the rate
     then shows as a dash and the note says when it will be set. --}}
@props([
    'currency',
    'home',
    'rate' => null,
    'amountCents' => 0,
])

@php
    $rate = \App\Support\Currency::normalizeRate($rate);
    $homeCents = $rate !== null ? \App\Support\Currency::toHomeCents((int) $amountCents, $rate) : null;
@endphp

<div {{ $attributes->class('grid grid-cols-2 gap-4 md:grid-cols-4') }} data-test="document-exchange-rate">
    <div>
        <flux:text class="text-muted-foreground">{{ __('Exchange rate') }}</flux:text>
        <div class="font-mono" data-test="document-exchange-rate-value">
            @if ($rate !== null)
                1 {{ $currency }} = {{ $rate }} {{ $home }}
            @else
                —
            @endif
        </div>
    </div>
    <div>
        <flux:text class="text-muted-foreground">{{ __('Home value') }}</flux:text>
        <div class="font-mono" data-test="document-home-value">
            @if ($homeCents !== null)
                {{ number_format($homeCents / 100, 2) }} {{ $home }}
            @else
                —
            @endif
        </div>
    </div>
    @if ($rate === null)
        <flux:text class="col-span-2 text-muted-foreground">{{ __('The rate on file for the date is locked when this is posted.') }}</flux:text>
    @endif
</div>
