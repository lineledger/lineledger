<?php

use App\Support\Money;

it('parses decimal strings to cents', function (string $input, int $cents) {
    expect(Money::fromString($input)->cents)->toBe($cents);
})->with([
    ['0', 0],
    ['1', 100],
    ['1.5', 150],
    ['1.55', 155],
    ['1234.56', 123456],
    ['1,234.56', 123456],
    ['-12.34', -1234],
    ['  10.10  ', 1010],
    'bare cents' => ['.05', 5],
    'bare tenths' => ['.5', 50],
    'negative bare cents' => ['-.25', -25],
    'thousands comma' => ['1,234', 123400],
    'two thousands commas' => ['1,234,567.89', 123456789],
    'decimal comma' => ['50,00', 5000],
    'decimal comma, one digit' => ['50,5', 5050],
    'decimal comma, bare cents' => [',50', 50],
    'negative decimal comma' => ['-1234,56', -123456],
    'French thousands, space' => ['1 234,56', 123456],
    'French thousands, no-break space' => ["1\u{00A0}234,56", 123456],
    'French thousands, narrow no-break space' => ["1\u{202F}234\u{202F}567,89", 123456789],
    'European thousands' => ['1.234.567,89', 123456789],
]);

it('rejects invalid money strings', function () {
    Money::fromString('not money');
})->throws(InvalidArgumentException::class);

it('returns null instead of throwing for unparseable input', function (string $input) {
    expect(Money::tryFromString($input))->toBeNull();
})->with([
    'half-typed decimal' => ['6.'],
    'too many decimals' => ['6.789'],
    'non-numeric' => ['not money'],
    'empty' => [''],
    'lone dot' => ['.'],
    'half-typed decimal comma' => ['6,'],
    'decimal comma after a thousands comma' => ['1,234,56'],
    'comma in the wrong place' => ['1,2345'],
    'point thousands without cents' => ['1.234'],
    'not UTF-8' => ["12\xA0345"],
]);

it('treats an amount too large for integer cents as unparseable', function (string $input) {
    expect(Money::tryFromString($input))->toBeNull()
        ->and(fn () => Money::fromString($input))->toThrow(InvalidArgumentException::class);
})->with([
    'one cent past the limit' => ['10000000000000'],
    'past what an integer holds' => ['92233720368547758.08'],
    'pasted digits' => ['99999999999999999999'],
    'negative' => ['-123456789012345678'],
    'with separators' => ['99,999,999,999,999,999,999.99'],
]);

it('parses the largest amount it takes exactly, whatever zeros lead it', function () {
    expect(Money::tryFromString('9,999,999,999,999.99')?->cents)->toBe(Money::MAX_CENTS)
        ->and(Money::tryFromString('-9999999999999.99')?->cents)->toBe(-Money::MAX_CENTS)
        ->and(Money::tryFromString('00000000000000000000001.25')?->cents)->toBe(125);
});

it('parses valid input the same as fromString', function () {
    expect(Money::tryFromString('1,234.56')?->cents)->toBe(123456);
    expect(Money::tryFromString('6')?->cents)->toBe(600);
});

it('adds and subtracts exactly without floats', function () {
    $a = Money::fromCents(123456);
    $b = Money::fromCents(7644);

    expect($a->add($b)->cents)->toBe(131100);
    expect($a->sub($b)->cents)->toBe(115812);
});

it('refuses to mix currencies', function () {
    Money::fromCents(100, 'CAD')->add(Money::fromCents(100, 'USD'));
})->throws(InvalidArgumentException::class);

it('formats to decimal string', function () {
    expect(Money::fromCents(123456)->toDecimalString())->toBe('1234.56');
    expect(Money::fromCents(0)->toDecimalString())->toBe('0.00');
    expect(Money::fromCents(-50)->toDecimalString())->toBe('-0.50');
    expect(Money::fromCents(5)->toDecimalString())->toBe('0.05');
});

it('round trips fromString to toDecimalString', function () {
    expect(Money::fromString('99.99')->toDecimalString())->toBe('99.99');
    expect(Money::fromString('0.01')->toDecimalString())->toBe('0.01');
});

it('formats English currency as main does and honors an explicit locale argument', function () {
    expect(Money::fromCents(123456, 'USD')->format('en'))->toBe('$1,234.56')
        ->and(Money::fromCents(123456, 'CAD')->format('en'))->toBe('CA$1,234.56')
        ->and(Money::fromCents(123456, 'CAD')->format('en_CA'))->toBe('$1,234.56');
});

it('localizes the cheque words connector in English and French', function () {
    expect(Money::fromCents(123456, 'CAD')->toWords('en'))
        ->toBe('One Thousand Two Hundred Thirty-Four and 56/100')
        ->and(Money::fromCents(123456, 'CAD')->toWords('fr'))
        ->toBe('Mille Deux Cent Trente-Quatre et 56/100');
});
