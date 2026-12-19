{{--
    Why a save was refused over a line's stated tax (the tax a line carries
    from the system that made the sale, which the form has no input for):
    the tax is more than a line whose price now includes it, its tax code has
    no tax agency, and so on. SalesLineBuilder raises these on
    lines.N.tax_override_cents, a field no cell of the form shows, so they are
    printed here, under the lines, with the line each is about.
--}}
@php
    $refusals = [];

    foreach (['tax_override_cents', 'secondary_tax_override_cents', 'tax_override', 'secondary_tax_override'] as $field) {
        foreach ($errors->get("lines.*.{$field}") as $key => $messages) {
            $number = ((int) (explode('.', $key)[1] ?? 0)) + 1;

            foreach ((array) $messages as $message) {
                $refusals[] = __('Line :number: :message', ['number' => $number, 'message' => $message]);
            }
        }
    }
@endphp
@foreach (array_unique($refusals) as $refusal)
    <flux:text class="text-red-600" data-test="line-stated-tax-error">{{ $refusal }}</flux:text>
@endforeach
