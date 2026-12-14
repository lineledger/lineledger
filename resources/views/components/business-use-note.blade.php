@props([
    'percent' => null,
    'receiptCents' => null,
])

{{--
    Under a posted purchase line's description: the business-use share it
    booked and the receipt it came from ("60% business use of 100.00"), so the
    full cost stays on record beside the share claimed. Renders nothing for a
    line without a share. See App\Support\Tax\BusinessUseShare.
--}}
@if ($percent !== null && $receiptCents !== null)
    <span {{ $attributes->merge(['class' => 'mt-0.5 block text-xs text-muted-foreground', 'data-test' => 'line-business-use-note']) }}>{{ __(':percent% business use of :amount', ['percent' => \App\Support\Tax\BusinessUseShare::label((string) $percent), 'amount' => number_format($receiptCents / 100, 2)]) }}</span>
@endif
