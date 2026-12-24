<?php

use App\Services\Banking\Import\Support\AmountParser;

it('parses anglo thousands and decimals', function () {
    expect(AmountParser::toCents('1,234.56'))->toBe(123456)
        ->and(AmountParser::toCents('-12.50'))->toBe(-1250)
        ->and(AmountParser::toCents('$1 234.50'))->toBe(123450)
        ->and(AmountParser::toCents('2000'))->toBe(200000);
});

it('parses european decimals when told the separator is a comma', function () {
    expect(AmountParser::toCents('1.234,56', ','))->toBe(123456)
        ->and(AmountParser::toCents('12,50', ','))->toBe(1250);
});

it('treats parentheses and DR/CR suffixes as signs', function () {
    expect(AmountParser::toCents('(45.00)'))->toBe(-4500)
        ->and(AmountParser::toCents('45.00 CR'))->toBe(4500)
        ->and(AmountParser::toCents('45.00 DR'))->toBe(-4500);
});

it('returns null for blank or unparseable input', function () {
    expect(AmountParser::toCents(null))->toBeNull()
        ->and(AmountParser::toCents(''))->toBeNull()
        ->and(AmountParser::toCents('  '))->toBeNull()
        ->and(AmountParser::toCents('n/a'))->toBeNull();
});

it('reads a sign marker with or without a space, and every kind of minus', function (string $value, int $cents) {
    expect(AmountParser::toCents($value))->toBe($cents);
})->with([
    ['45.00DR', -4500],
    ['1,234.56DR', -123456],
    ['DR45.00', -4500],
    ['45.00 Dr.', -4500],
    ['45.00CR', 4500],
    ['45.00 Cr.', 4500],
    ['50.00 OD', -5000],
    ['50.00D', -5000],
    ['Debit 45.00', -4500],
    ["\u{2212}45.00", -4500],
    ["\u{2013}45.00", -4500],
    ['45.00-', -4500],
    ['-$45.00', -4500],
    ['$-45.00', -4500],
    ['$(45.00)', -4500],
    ['(45.00) DR', -4500],
]);

it('ignores what names the currency and groups the thousands', function (string $value, int $cents) {
    expect(AmountParser::toCents($value))->toBe($cents);
})->with([
    ['CAD 45.00', 4500],
    ['45.00 USD', 4500],
    ['US$45.00', 4500],
    ['-C$45.00', -4500],
    ['£1,234.56', 123456],
    ["1\u{00A0}234.56", 123456],
    ["1\u{202F}234\u{202F}567.89", 123456789],
    ["1'234.56", 123456],
    ['1,00,000.00', 10000000],
    ['="45.00"', 4500],
    ['+45.00', 4500],
    ['.5', 50],
    ['12.3450', 1235],
]);

it('refuses a value that isn’t one amount in the given number format, rather than guess', function (string $value, string $separator) {
    expect(AmountParser::toCents($value, $separator))->toBeNull();
})->with([
    ['45,00', '.'],
    ['1.250,00', '.'],
    ['1,23', '.'],
    ['1.2.3', '.'],
    ['12.50', ','],
    ['1,250.00', ','],
    ['2000.00 ?', '.'],
    ['100.00 200.00', '.'],
    ['12 34', '.'],
    ['JOHN 12', '.'],
    ['2026-01-05', '.'],
    ['12345678901234567', '.'],
    ['-', '.'],
]);

it('tells an amount with a sign marker from a plain one', function () {
    expect(array_map(AmountParser::isMarked(...), ['45.00CR', '45.00 DR', 'DR45.00', '50.00D']))->each->toBeTrue()
        ->and(array_map(AmountParser::isMarked(...), ['45.00', '-45.00', 'C$45.00', 'CAD 45.00', null]))->each->toBeFalse();
});

it('tells a blank cell from one it can’t read', function () {
    expect(array_map(AmountParser::isBlank(...), [null, '', ' ', '-', "\u{2014}", '$ -', 'n/a', 'N/A']))->each->toBeTrue()
        ->and(array_map(AmountParser::isBlank(...), ['0', '0.00', 'abc', '-5', '?']))->each->toBeFalse();
});

it('finds the decimal separator a value gives away', function (string $value, ?string $separator) {
    expect(AmountParser::decimalSeparatorIn($value))->toBe($separator);
})->with([
    ['-1.250,00', ','],
    ['1,250.00', '.'],
    ['-45,00', ','],
    ['45,5', ','],
    ['45.5', '.'],
    ['1.234.567', ','],
    ['1234.500', '.'],
    ['1.250', null],
    ['1,250', null],
    ['1250', null],
    ['', null],
]);
