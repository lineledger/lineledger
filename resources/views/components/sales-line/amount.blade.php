@props([
    'line',
])

{{--
    The Amount shown for a sales-form line: a standard line's total with tax, a
    Subtotal's sum of the lines above it (bold), a Discount's or Payment's
    negative amount. See ComputesSalesLines.
--}}
@php $lineType = $line['line_type'] ?? 'standard'; @endphp
@if ($lineType === 'standard')
    <span>{{ number_format(($line['total'] ?? 0) / 100, 2) }}</span>
@else
    <span @class(['font-semibold' => $lineType === 'subtotal']) data-test="line-{{ $lineType }}-amount">{{ number_format(($line['amount'] ?? 0) / 100, 2) }}</span>
@endif
