<?php

use App\Services\Posting\TaxCalculator;
use App\Support\Accounting\LineAmount;

/*
 * Quantity × unit price, rounded half up to the cent and away from zero when it
 * is negative: one rule for every document, form, API call and MCP preview.
 */

it('rounds quantity × price half up, away from zero when it is negative', function (string $quantity, int $price, int $cents) {
    expect(LineAmount::cents($quantity, $price))->toBe($cents)
        ->and((new TaxCalculator)->line($quantity, $price)['subtotal_cents'])->toBe($cents);
})->with([
    'half a cent up' => ['2.5', 333, 833],
    'half a cent up, under a dollar' => ['0.5', 99, 50],
    'under half a cent down' => ['0.3333', 1000, 333],
    'over half a cent up' => ['1.7', 333, 566],
    'a whole number of cents' => ['3', 1999, 5997],
    'a credit comes to what the charge did' => ['-2.5', 333, -833],
    'the same from a negative price' => ['2.5', -333, -833],
    'two negatives' => ['-2.5', -333, 833],
    'nothing' => ['0', 333, 0],
]);

it('agrees with exact decimal arithmetic whatever the quantity and price', function () {
    mt_srand(160);

    for ($i = 0; $i < 5000; $i++) {
        $quantity = number_format(mt_rand(-5000000, 50000000) / 10000, 4, '.', '');
        $price = mt_rand(-5000000, 50000000);
        $exact = bcmul($quantity, (string) $price, 4);
        $half = bccomp($exact, '0', 4) < 0 ? '-0.5' : '0.5';

        expect(LineAmount::cents($quantity, $price))->toBe((int) bcadd($exact, $half, 0));
    }
});
