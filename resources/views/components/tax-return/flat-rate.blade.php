{{-- A VAT return's Flat Rate Scheme calculation (HMRC VAT Notice 733:
     https://www.gov.uk/guidance/flat-rate-scheme-for-small-businesses-vat-notice-733--2).
     `figures` is the FlatRateFigures TaxReturnCalculator attaches to a return
     when the scheme covers part of its period — live for a draft or a report,
     rebuilt from `tax_returns.flat_rate` once filed.

     Top: one row per run of days, with its turnover including VAT, flat rate
     and flat rate VAT. Left: how the scheme changes the return's net owing,
     which is the row the tiles and the reconciliation carry. Right: the journal
     lines filing posts, in the order TaxReturnAdjustmentPoster writes them.

     `filed` is true for a frozen record, false for a live draft and null where
     neither note fits (a report). A frozen record holds no account ids, so a
     filed return leaves the three accounts out and passes the entry it posted. --}}
@props([
    'figures',
    'symbol' => '£',
    'filed' => null,
    'payableAccount' => null,
    'incomeAccount' => null,
    'expenseAccount' => null,
    'entry' => null,
    'entryUrl' => null,
])

@php
    $money = fn (int $cents): string => ($cents < 0 ? '-' : '').$symbol.number_format(abs($cents) / 100, 2);
    $accountLabel = fn ($account, string $fallback): string => $account ? "{$account->code} — {$account->displayName()}" : $fallback;

    $schemeSegments = $figures->schemeSegments();

    // The scheme's effect on the net owing, as a sum that adds up on screen.
    $effectRows = [
        ['label' => __('Flat rate VAT'), 'cents' => $figures->flatRateVatCents(), 'test' => 'vat'],
        ['label' => __('Less VAT charged on sales in the scheme'), 'cents' => -$figures->vatChargedCents(), 'test' => 'vat-charged'],
        ['label' => __('Input VAT not reclaimed'), 'cents' => $figures->inputVatNotReclaimedCents(), 'test' => 'input-vat'],
    ];

    // Under the normal rules: the days off the scheme, and whatever was
    // accounted for outside it. Already in the return's own figures.
    $outsideRows = array_values(array_filter([
        ['label' => __('VAT on sales outside the scheme, due in full'), 'cents' => $figures->outsideVatOnSalesCents(), 'test' => 'outside-sales-vat'],
        ['label' => __('Input VAT reclaimed outside the scheme'), 'cents' => $figures->outsideInputVatCents(), 'test' => 'outside-input-vat'],
    ], fn (array $row) => $row['cents'] !== 0));

    $payableLabel = $accountLabel($payableAccount, __('Tax payable account'));
    $legLabels = [
        \App\Services\Tax\FlatRateFigures::LEG_INCOME => $accountLabel($incomeAccount, __('Flat rate income account')),
        \App\Services\Tax\FlatRateFigures::LEG_EXPENSE => $accountLabel($expenseAccount, __('Irrecoverable VAT account')),
    ];

    // Raising the net owing debits the scheme's account and credits the
    // payable account; lowering it does the reverse.
    $journal = [];

    foreach ($figures->postings() as $posting) {
        $cents = abs($posting['effect_cents']);
        $raises = $posting['effect_cents'] > 0;
        $account = $legLabels[$posting['leg']];

        $journal[] = ['account' => $raises ? $account : $payableLabel, 'debit' => $cents, 'credit' => null, 'test' => $posting['leg'].'-debit'];
        $journal[] = ['account' => $raises ? $payableLabel : $account, 'debit' => null, 'credit' => $cents, 'test' => $posting['leg'].'-credit'];
    }
@endphp

<div {{ $attributes->class('mb-6 rounded-lg border border-border') }} data-test="flat-rate-panel">
    <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-border px-4 py-3">
        <flux:heading size="lg">{{ __('Flat Rate Scheme') }}</flux:heading>
        @if ($filed !== null)
            <flux:text class="text-xs text-muted-foreground">
                {{ $filed ? __('As filed.') : __('Worked out live until the return is filed.') }}
            </flux:text>
        @endif
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Period') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Turnover including VAT') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Flat rate') }}</th>
                    <th class="px-4 py-2 text-right">{{ __('Flat rate VAT') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach ($figures->segments as $segment)
                    <tr data-test="flat-rate-segment">
                        <td class="px-4 py-2 whitespace-nowrap">{{ $segment['from'] }} → {{ $segment['to'] }}</td>
                        @if ($segment['basis_points'] === null)
                            <td colspan="3" class="px-4 py-2 text-right text-muted-foreground" data-test="flat-rate-segment-off">{{ __('Not on the scheme — the normal VAT rules apply') }}</td>
                        @else
                            <td class="px-4 py-2 text-right font-mono" data-test="flat-rate-segment-turnover">{{ $money($segment['turnover_cents']) }}</td>
                            <td class="px-4 py-2 text-right font-mono" data-test="flat-rate-segment-rate">{{ \App\Support\Tax\FlatRateScheme::percent($segment['basis_points']) }}%</td>
                            <td class="px-4 py-2 text-right font-mono" data-test="flat-rate-segment-vat">{{ $money($segment['flat_rate_vat_cents']) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
            @if (count($schemeSegments) > 1)
                <tfoot class="bg-muted/40 font-semibold">
                    <tr>
                        <td class="px-4 py-2">{{ __('Total') }}</td>
                        <td class="px-4 py-2 text-right font-mono" data-test="flat-rate-turnover">{{ $money($figures->turnoverCents()) }}</td>
                        <td class="px-4 py-2"></td>
                        <td class="px-4 py-2 text-right font-mono">{{ $money($figures->flatRateVatCents()) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>

    <div class="grid grid-cols-1 divide-y divide-border border-t border-border md:grid-cols-2 md:divide-x md:divide-y-0">
        <div class="p-4">
            <div class="mb-2 text-xs font-medium uppercase text-muted-foreground">{{ __('Effect on the net owing') }}</div>
            <dl class="space-y-1 text-sm">
                @foreach ($effectRows as $row)
                    <div class="flex justify-between gap-4">
                        <dt>{{ $row['label'] }}</dt>
                        <dd class="font-mono" data-test="flat-rate-{{ $row['test'] }}">{{ $money($row['cents']) }}</dd>
                    </div>
                @endforeach
                <div class="flex justify-between gap-4 border-t border-border pt-1 font-semibold">
                    <dt>{{ __('Flat Rate Scheme') }}</dt>
                    <dd class="font-mono" data-test="flat-rate-effect">{{ $money($figures->effectOnNetCents()) }}</dd>
                </div>
            </dl>

            @if ($outsideRows !== [])
                <dl class="mt-4 space-y-1 text-sm text-muted-foreground">
                    @foreach ($outsideRows as $row)
                        <div class="flex justify-between gap-4">
                            <dt>{{ $row['label'] }}</dt>
                            <dd class="font-mono" data-test="flat-rate-{{ $row['test'] }}">{{ $money($row['cents']) }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </div>

        <div class="p-4">
            <div class="mb-2 text-xs font-medium uppercase text-muted-foreground">{{ $filed ? __('Posted on filing') : __('Filing will post') }}</div>
            @if ($journal === [])
                <flux:text class="text-sm text-muted-foreground" data-test="flat-rate-nothing-to-post">{{ __('Nothing to post: the flat rate VAT equals the VAT charged, and there is no input VAT to write off.') }}</flux:text>
            @else
                <table class="w-full text-sm" data-test="flat-rate-journal">
                    <thead>
                        <tr class="text-xs text-muted-foreground">
                            <th class="pb-1 text-left font-normal">{{ __('Account') }}</th>
                            <th class="pb-1 text-right font-normal">{{ __('Debit') }}</th>
                            <th class="pb-1 text-right font-normal">{{ __('Credit') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($journal as $line)
                            <tr data-test="flat-rate-journal-{{ $line['test'] }}">
                                <td class="py-0.5 pr-4">{{ $line['account'] }}</td>
                                <td class="py-0.5 pl-4 text-right font-mono">{{ $line['debit'] !== null ? $money($line['debit']) : '' }}</td>
                                <td class="py-0.5 pl-4 text-right font-mono">{{ $line['credit'] !== null ? $money($line['credit']) : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <flux:text class="mt-2 text-xs text-muted-foreground">
                    {{ __('Dated the last day of the period, so the payable account ends the period at the net owing.') }}
                </flux:text>
            @endif

            @if ($entry)
                <flux:text class="mt-2 text-sm">
                    {{ __('Posted to the ledger as') }}
                    @if ($entryUrl)
                        <a href="{{ $entryUrl }}" wire:navigate class="font-mono underline" data-test="flat-rate-entry-link">{{ $entry->entry_no }}</a>
                    @else
                        <span class="font-mono">{{ $entry->entry_no }}</span>
                    @endif
                    @if ($entry->isVoided())
                        <span class="text-muted-foreground">({{ __('reversed') }})</span>
                    @endif
                </flux:text>
            @endif
        </div>
    </div>

    <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground" data-test="flat-rate-boxes-note">
        {{ __('Box 6 is your flat rate turnover including VAT, plus the value before VAT of any sales outside the scheme. Box 7 counts only the purchases whose VAT you reclaim outside the scheme.') }}
    </div>
</div>
