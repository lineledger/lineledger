<?php

use App\Services\Banking\Import\Support\StatementDateParser;
use Carbon\CarbonImmutable;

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

it('reads month names, timestamps and time zones the ways banks write them', function (string $value) {
    expect(StatementDateParser::parse($value, 'm/d/Y')?->toDateString())->toBe('2026-01-15')
        ->and(StatementDateParser::looksLikeDate($value))->toBeTrue();
})->with([
    '2026-Jan-15', '2026 Jan 15', 'Jan-15-26', 'Jan-15-2026', 'Jan 15/26', '15/Jan/26', '15Jan2026', '15JAN26',
    '20260115', '20260115120000', '2026-01-15Z', '2026-01-15T09:30:00Z',
]);

it('gives a date without a year the one that fits the statement', function (string $value, string $closing, ?string $iso) {
    expect(StatementDateParser::parse($value, 'Y-m-d'))->toBeNull()
        ->and(StatementDateParser::parse($value, 'Y-m-d', CarbonImmutable::parse($closing))?->toDateString())->toBe($iso);
})->with([
    ['15 Jan', '2026-01-31', '2026-01-15'],
    ['Dec 28', '2026-01-14', '2025-12-28'],
    ['28-Dec', '2026-12-31', '2026-12-28'],
    'a posting just after the last day' => ['Feb 2', '2026-01-31', '2026-02-02'],
    'in a leap year' => ['29 Feb', '2028-03-10', '2028-02-29'],
    'in any other' => ['29 Feb', '2026-03-10', null],
    ['31 Apr', '2026-04-30', null],
]);

it('finds the last time a day came round', function () {
    $today = CarbonImmutable::parse('2026-02-03');

    expect(StatementDateParser::lastBefore(2, 3, $today)->toDateString())->toBe('2026-02-03')
        ->and(StatementDateParser::lastBefore(2, 4, $today)->toDateString())->toBe('2025-02-04')
        ->and(StatementDateParser::lastBefore(2, 29, $today))->toBeNull();
});
