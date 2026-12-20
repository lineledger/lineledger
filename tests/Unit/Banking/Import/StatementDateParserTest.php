<?php

use App\Services\Banking\Import\Support\StatementDateParser;

it('reads a date in the given format, padded or not', function (string $value, string $format, string $iso) {
    expect(StatementDateParser::parse($value, $format)?->toDateString())->toBe($iso);
})->with([
    ['05/03/2026', 'd/m/Y', '2026-03-05'],
    ['5/3/2026', 'd/m/Y', '2026-03-05'],
    ['5/3/2026', 'm/d/Y', '2026-05-03'],
    'another separator, same order' => ['05-03-2026', 'd/m/Y', '2026-03-05'],
    'a two-digit year, same order' => ['05/03/26', 'd/m/Y', '2026-03-05'],
    'a time after it' => ['05/03/2026 14:22', 'd/m/Y', '2026-03-05'],
    'a time in the format too' => ['05/03/2026 14:22', 'd/m/Y H:i', '2026-03-05'],
    'an ISO date in a day-first file' => ['2026-03-05', 'd/m/Y', '2026-03-05'],
    'a month name' => ['Mar. 5, 2026', 'Y-m-d', '2026-03-05'],
    'a weekday' => ['Thursday, March 5, 2026', 'Y-m-d', '2026-03-05'],
]);

it('reads nothing from a day that doesn’t exist or an order it wasn’t given', function (string $value, string $format) {
    expect(StatementDateParser::parse($value, $format))->toBeNull();
})->with([
    ['15/03/2026', 'm/d/Y'],
    ['31/02/2026', 'd/m/Y'],
    ['2026-02-30', 'Y-m-d'],
    ['05/03/2026', 'Y-m-d'],
    ['05/03/0026', 'd/m/Y'],
    ['', 'Y-m-d'],
    ['Pending', 'Y-m-d'],
    ['12345', 'Y-m-d'],
]);
