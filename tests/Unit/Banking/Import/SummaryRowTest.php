<?php

use App\Services\Banking\Import\Support\SummaryRow;

it('knows an opening or closing balance from a transaction that mentions one', function (string $text, bool $isBalance) {
    expect(SummaryRow::isOnlyBalance($text))->toBe($isBalance);
})->with([
    ['Opening balance', true],
    ['Your opening balance on January 1, 2026', true],
    ['Closing Balance (CAD)', true],
    ['CLOSING BALANCE ($)', true],
    ['Previous balance 31 Dec 2025', true],
    ['Ending balance, January 31st, 2026', true],
    ['Solde au 1er février 2026', true],
    ['Opening balance on account of J. May', false],
    ['Balance forward', true],
    ['Solde d’ouverture au 1 janvier 2026', true],
    ['NOUVEAU SOLDE', true],
    ['BALANCE TRANSFER', false],
    ['Balance transfer fee', false],
    ['Opening balance transfer', false],
    ['Closing balance fee', false],
    ['New balance', false],
    ['NEW BALANCE 1234 TORONTO', false],
    ['Paid previous balance', false],
    ['SOLDE DE COMPTE TRANSFERT', false],
    ['Soldes d’été', false],
    ['', false],
]);

it('leaves the rows it can’t tell from a total for a person', function (string $text, bool $mayBe) {
    expect(SummaryRow::mayBeTotal($text))->toBe($mayBe);
})->with([
    ['Total', true],
    ['Total withdrawals', true],
    ['Sous-total', true],
    ['New balance', true],
    ['Solde', true],
    ['TOTAL WINE', false],
    ['NEW BALANCE VANCOUVER', false],
    ['Opening balance transfer', false],
    ['SOLDE DE COMPTE TRANSFERT', false],
]);
