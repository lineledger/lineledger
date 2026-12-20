<?php

use App\Enums\StatementRowProblem;
use App\Services\Banking\Import\Support\PdfTextStructurer;

function structure(string $text): array
{
    return app(PdfTextStructurer::class)->structure($text);
}

it('structures a typical layout-extracted statement into signed transactions', function () {
    $text = <<<'TXT'
        ACME BANK — Chequing Statement
        Period: 2026-01-01 to 2026-01-31

        Date        Description              Amount      Balance
        2026-01-03  COFFEE SHOP              -4.50       995.50
        2026-01-05  PAYROLL DEPOSIT          2,000.00    2,995.50
        2026-01-06  HYDRO BILL               -120.00     2,875.50

        Closing Balance                                  2,875.50
        TXT;

    $result = structure($text);

    expect($result['transactions'])->toHaveCount(3)
        ->and($result['transactions'][0]->description)->toBe('COFFEE SHOP')
        ->and($result['transactions'][0]->amountCents)->toBe(-450)
        ->and($result['transactions'][0]->balanceCents)->toBe(99550)
        ->and($result['transactions'][1]->amountCents)->toBe(200000)
        ->and($result['transactions'][2]->amountCents)->toBe(-12000)
        ->and($result['beginDate']->toDateString())->toBe('2026-01-03')
        ->and($result['endDate']->toDateString())->toBe('2026-01-06')
        ->and($result['endBalanceCents'])->toBe(287550);
});

it('handles day-first dates and parenthesised negatives', function () {
    $text = <<<'TXT'
        13/01/2026   RENT PAYMENT        (1,500.00)
        15/01/2026   CLIENT INVOICE      3,200.00
        TXT;

    $result = structure($text);

    expect($result['transactions'])->toHaveCount(2)
        ->and($result['transactions'][0]->date->toDateString())->toBe('2026-01-13')
        ->and($result['transactions'][0]->amountCents)->toBe(-150000)
        ->and($result['transactions'][1]->amountCents)->toBe(320000);
});

it('signs unsigned columnar amounts from the running-balance delta (BMO-style)', function () {
    // No year on the rows, separate debit/credit columns with UNSIGNED amounts, an
    // embedded reference decimal ("140610 21.25"), and a closing-totals summary row.
    $text = <<<'TXT'
        For the period ending March 31, 2026
                                                       Amounts debited     Amounts credited
        Date     Description                       from your account ($)  to your account ($)   Balance ($)
        Feb 28   Opening balance                                                                1,000.00
        Mar 09   INTERAC e-Transfer Sent, 140610 21.25      446.25                              553.75
        Mar 20   Payroll Deposit                                          2,000.00              2,553.75
        Mar 31   Plan Fee                                       6.00                            2,547.75
        Mar 31   Closing totals                             452.25        2,000.00
        TXT;

    $result = structure($text);

    expect($result['transactions'])->toHaveCount(3)
        ->and($result['transactions'][0]->date->toDateString())->toBe('2026-03-09')
        ->and($result['transactions'][0]->amountCents)->toBe(-44625)          // the withdrawal, not the embedded 21.25
        ->and($result['transactions'][0]->description)->toBe('INTERAC e-Transfer Sent, 140610')
        ->and($result['transactions'][1]->amountCents)->toBe(200000)          // a deposit, signed positive
        ->and($result['transactions'][2]->amountCents)->toBe(-600)
        ->and($result['endBalanceCents'])->toBe(254775);                      // last running balance, not the totals row
});

it('ignores lines without a leading date', function () {
    $text = <<<'TXT'
        Opening Balance              1,000.00
        2026-02-01  RENT  -1,500.00
        Page 1 of 2
        TXT;

    $result = structure($text);

    expect($result['transactions'])->toHaveCount(1)
        ->and($result['transactions'][0]->amountCents)->toBe(-150000);
});

it('reads trailing minus signs, pound signs and overdrawn markers', function () {
    $text = <<<'TXT'
        13/01/2026   RENT PAYMENT        -£1,500.00
        15/01/2026   PARKING                 45.00-
        16/01/2026   CARD PAYMENT            20.00    1,480.00 OD
        TXT;

    $result = structure($text);

    expect(array_map(fn ($txn) => $txn->amountCents, $result['transactions']))->toBe([-150000, -4500, 2000])
        ->and($result['endBalanceCents'])->toBe(-148000);
});

it('does not take a percentage or the start of a word for an amount or a marker', function () {
    $text = <<<'TXT'
        2026-01-13   INTEREST AT 19.99%        -12.50
        2026-01-14   FARE 21.25 DRUG MART      -45.00      955.00
        TXT;

    expect(array_map(fn ($txn) => $txn->amountCents, structure($text)['transactions']))->toBe([-1250, -4500]);
});

it('uses the year printed on a row over the statement’s', function () {
    $text = <<<'TXT'
        Statement period December 15, 2025 to January 14, 2026
        Dec 28, 2025   GROCERY STORE   -45.00
        Jan 05, 2026   PARKING          -4.50
        TXT;

    expect(array_map(fn ($txn) => $txn->date->toDateString(), structure($text)['transactions']))->toBe(['2025-12-28', '2026-01-05']);
});

it('reports a line with an amount in another number format instead of importing its balance', function () {
    $text = <<<'TXT'
        2026-01-13   COFFEE          -4.50      995.50
        2026-01-14   BAKERY          -12,50     983.00
        2026-01-15   TOTAL WINE      -20.00     963.00
        TXT;

    $result = structure($text);

    expect($result['transactions'])->toHaveCount(1)
        ->and(array_map(fn ($row) => $row->problem, $result['unread']))->toBe([StatementRowProblem::Amount, StatementRowProblem::MaybeTotal]);
});
