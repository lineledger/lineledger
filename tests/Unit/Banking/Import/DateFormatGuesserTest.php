<?php

use App\Services\Banking\Import\Support\DateFormatGuesser;

it('detects ISO dates unambiguously', function () {
    $guess = DateFormatGuesser::guess(['2026-01-03', '2026-12-31']);

    expect($guess['format'])->toBe('Y-m-d')
        ->and($guess['ambiguous'])->toBeFalse();
});

it('infers month-first when a value has a day past 12', function () {
    $guess = DateFormatGuesser::guess(['01/13/2026', '02/28/2026']);

    expect($guess['format'])->toBe('m/d/Y')
        ->and($guess['ambiguous'])->toBeFalse();
});

it('infers day-first when the first part exceeds 12', function () {
    $guess = DateFormatGuesser::guess(['13/01/2026', '28/02/2026']);

    expect($guess['format'])->toBe('d/m/Y')
        ->and($guess['ambiguous'])->toBeFalse();
});

it('flags day/month ambiguity when every value could be read either way', function () {
    $guess = DateFormatGuesser::guess(['03/04/2026', '05/06/2026']);

    expect($guess['ambiguous'])->toBeTrue();
});

it('reads dates that could be either in the order it is told to prefer', function () {
    expect(DateFormatGuesser::guess(['03/04/2026'])['format'])->toBe('m/d/Y')
        ->and(DateFormatGuesser::guess(['03/04/2026'], dayFirst: true)['format'])->toBe('d/m/Y')
        ->and(DateFormatGuesser::guess(['3.4.26', '5.6.26'], dayFirst: true))->toBe(['format' => 'd.m.y', 'ambiguous' => true]);
});

it('lets the dates overrule that preference', function () {
    expect(DateFormatGuesser::guess(['3/4/2026', '4/13/2026'], dayFirst: true))->toBe(['format' => 'm/d/Y', 'ambiguous' => false])
        ->and(DateFormatGuesser::guess(['3/4/2026', '13/4/2026']))->toBe(['format' => 'd/m/Y', 'ambiguous' => false]);
});

it('finds nothing unclear in dates that are the same either way, or have a month name', function () {
    expect(DateFormatGuesser::guess(['05/05/2026', '06/06/2026'])['ambiguous'])->toBeFalse()
        ->and(DateFormatGuesser::guess(['05 Mar 2026', '6 March 2026']))->toBe(['format' => 'd M Y', 'ambiguous' => false])
        ->and(DateFormatGuesser::guess(['05-Mar-26']))->toBe(['format' => 'd-M-y', 'ambiguous' => false]);
});

it('ignores a time after the date', function () {
    expect(DateFormatGuesser::guess(['2026-01-03 14:22:05', '2026-01-04T09:00:00Z']))->toBe(['format' => 'Y-m-d', 'ambiguous' => false]);
});

it('finds dates without a year only when no other format fits', function () {
    expect(DateFormatGuesser::guess(['15 Jan', '3 Feb']))->toBe(['format' => 'd M', 'ambiguous' => false])
        ->and(DateFormatGuesser::guess(['Jan 15', 'Feb. 3']))->toBe(['format' => 'M d', 'ambiguous' => false])
        ->and(DateFormatGuesser::guess(['Jan-15-26']))->toBe(['format' => 'M-d-y', 'ambiguous' => false])
        ->and(DateFormatGuesser::guess(['20260115120000']))->toBe(['format' => 'Ymd', 'ambiguous' => false]);
});
