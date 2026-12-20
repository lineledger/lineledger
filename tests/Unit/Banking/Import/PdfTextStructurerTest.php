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

    // The balance still proves the row after it, whatever its name.
    expect(statementReadingAmounts($result))->toBe(['COFFEE' => -450, 'TOTAL WINE' => -2000])
        ->and(array_map(fn ($row) => $row->problem, $result['unread']))->toBe([StatementRowProblem::Amount]);
});

/** @return array<string, int> description => cents */
function statementReadingAmounts(array $result): array
{
    return array_combine(
        array_map(fn ($txn) => $txn->description, $result['transactions']),
        array_map(fn ($txn) => $txn->amountCents, $result['transactions']),
    );
}

/** @return list<array{0: string, 1: string}> [description, problem] */
function statementReadingUnread(array $result): array
{
    return array_map(fn ($row) => [$row->description, $row->problem->value], $result['unread']);
}

it('holds a row with one number until a printed balance proves it', function () {
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
        Jan 01  Opening balance              1,000.00
        Jan 05  COFFEE              4.50
        Jan 05  LUNCH              12.00       983.50
        TXT);

    expect(statementReadingAmounts($result))->toBe(['COFFEE' => -450, 'LUNCH' => -1200])
        ->and(array_map(fn ($txn) => $txn->balanceCents, $result['transactions']))->toBe([null, 98350])
        ->and($result['unread'])->toBe([]);
});

it('reports held rows that don’t add up to the next balance, and reads the ones after it', function () {
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
        Jan 01  Opening balance              1,000.00
        Jan 05  COFFEE              4.50
        Jan 05  LUNCH              12.00       900.00
        Jan 06  PARKING             3.00       897.00
        Jan 07  BOOKS              20.00
        TXT);

    expect(statementReadingAmounts($result))->toBe(['PARKING' => -300])
        ->and(statementReadingUnread($result))->toBe([['COFFEE 4.50', 'balance'], ['LUNCH 12.00 900.00', 'balance'], ['BOOKS 20.00', 'direction']])
        ->and($result['endBalanceCents'])->toBeNull();
});

it('does not pick one of two ways to add up', function () {
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
        Jan 01  Opening balance              1,000.00
        Jan 05  TRANSFER A         10.00
        Jan 05  TRANSFER B         10.00     1,000.00
        Jan 06  PARKING             3.00       997.00
        TXT);

    expect(statementReadingAmounts($result))->toBe(['PARKING' => -300])
        ->and(array_column(statementReadingUnread($result), 1))->toBe(['balance', 'balance']);
});

it('uses the columns of a busy day, where many combinations would add up', function () {
    $lines = ['Statement period January 1, 2026 to January 31, 2026', 'Jan 01  Opening balance'.str_repeat(' ', 47).'10,000.00'];
    $balance = 1000000;
    $expected = [];

    foreach (range(1, 24) as $n) {
        $cents = $n % 5 === 0 ? $n * 2500 : -$n * 700;
        $balance += $cents;
        $expected["ROW {$n}"] = $cents;
        $lines[] = str_pad("Jan 05  ROW {$n}", 24)
            .str_pad($cents < 0 ? number_format(-$cents / 100, 2) : '', 14, ' ', STR_PAD_LEFT)
            .str_pad($cents > 0 ? number_format($cents / 100, 2) : '', 14, ' ', STR_PAD_LEFT)
            .($n === 24 ? str_pad(number_format($balance / 100, 2), 14, ' ', STR_PAD_LEFT) : '');
    }

    expect(statementReadingAmounts(structure(implode("\n", $lines))))->toBe($expected);
});

it('takes the date above a row without one when the figures add up, and reports it when they don’t', function () {
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
                Opening balance                          1,000.00
        05 Jan  COFFEE                       4.50
                TRANSFER                    12.00          983.50
        15 Jan  HOTEL                      200.00
                Foreign currency 150.00 USD
                PARKING                      8.00          775.50
        16 Jan  BOOKS                       20.00
                SHOES                       60.00          500.00
        TXT);

    expect(array_map(fn ($txn) => [$txn->date->toDateString(), $txn->description, $txn->amountCents], $result['transactions']))->toBe([
        ['2026-01-05', 'COFFEE', -450],
        ['2026-01-05', 'TRANSFER', -1200],
        ['2026-01-15', 'HOTEL', -20000],
        ['2026-01-15', 'PARKING', -800],
    ])
        ->and(statementReadingUnread($result))->toBe([['BOOKS 20.00', 'balance'], ['SHOES 60.00 500.00', 'missing_date']]);
});

it('signs withdrawals from an opening balance without a date', function (string $opening) {
    $result = structure(<<<TXT
        Statement period 2026-01-01 to 2026-01-31
        {$opening}  1,000.00
        2026-01-05 COFFEE  4.50  995.50
        2026-01-06 LUNCH  12.00  983.50
        2026-01-15 PAYROLL  1,000.00  1,983.50
        Closing balance 1,983.50
        TXT);

    expect(statementReadingAmounts($result))->toBe(['COFFEE' => -450, 'LUNCH' => -1200, 'PAYROLL' => 100000])
        ->and($result['endBalanceCents'])->toBe(198350);
})->with(['Opening balance', 'Beginning Balance', 'Your opening balance on January 1, 2026', 'Starting balance', 'Solde d’ouverture']);

it('checks the last rows against the closing balance', function () {
    $result = structure(<<<'TXT'
        Statement period 2026-01-01 to 2026-01-31
        2026-01-01 BALANCE BROUGHT FORWARD  1,000.00
        2026-01-05 VIS COFFEE  4.50
        2026-01-05 VIS LUNCH  12.00  983.50
        2026-01-15 CR PAYROLL  1,000.00
        2026-01-31 BALANCE CARRIED FORWARD  1,983.50
        TXT);

    expect(statementReadingAmounts($result))->toBe(['VIS COFFEE' => -450, 'VIS LUNCH' => -1200, 'CR PAYROLL' => 100000])
        ->and($result['unread'])->toBe([])
        ->and($result['endBalanceCents'])->toBe(198350);
});

it('never makes deposits of amounts that nothing signs', function () {
    $result = structure(<<<'TXT'
        Statement period 2026-01-01 to 2026-01-31
        Opening balance  1,000.00
        2026-01-05 COFFEE  4.50
        2026-01-15 PAYROLL  1,000.00
        TXT);

    expect($result['transactions'])->toBe([])
        ->and(statementReadingUnread($result))->toBe([['COFFEE 4.50', 'direction'], ['PAYROLL 1,000.00', 'direction']]);
});

it('reports the first rows of a statement without an opening balance, unless it prints signs', function () {
    $plain = structure("Period 2026-01-01 to 2026-01-31\n2026-01-05 COFFEE 4.50 995.50\n2026-01-06 LUNCH 12.00 983.50\n2026-01-15 PAYROLL 1,000.00 1,983.50\n");
    $signed = structure("Period 2026-01-01 to 2026-01-31\n2026-01-05 PAYROLL 1,000.00 1,983.50\n2026-01-06 LUNCH -12.00 1,971.50\n");

    expect(statementReadingAmounts($plain))->toBe(['LUNCH' => -1200, 'PAYROLL' => 100000])
        ->and(statementReadingUnread($plain))->toBe([['COFFEE 4.50 995.50', 'direction']])
        ->and(statementReadingAmounts($signed))->toBe(['PAYROLL' => 100000, 'LUNCH' => -1200]);
});

it('does not take a card’s previous balance for the start of a running one', function () {
    $result = app(PdfTextStructurer::class)->structure(<<<'TXT'
        Statement date January 31, 2026
        Jan 01  PREVIOUS BALANCE      500.00
        Jan 05  STORE                  45.00
        Jan 08  NEW BALANCE VANCOUVER 120.00
        Jan 15  PAYMENT THANK YOU    -500.00
        TXT, creditCard: true);

    expect(statementReadingAmounts($result))->toBe(['STORE' => -4500, 'NEW BALANCE VANCOUVER' => -12000, 'PAYMENT THANK YOU' => 50000])
        ->and($result['endBalanceCents'])->toBeNull();
});

it('reports a row without a date that stands in the amount column', function () {
    $result = app(PdfTextStructurer::class)->structure(<<<'TXT'
        Statement date January 31, 2026
        Jan 05  STORE                  45.00
                USD 33.10 at 1.3595
                BOOKSHOP               20.00
        Jan 15  PAYMENT THANK YOU    -500.00
        Credit limit 5,000.00
        TXT, creditCard: true);

    expect(statementReadingAmounts($result))->toBe(['STORE' => -4500, 'PAYMENT THANK YOU' => 50000])
        ->and(statementReadingUnread($result))->toBe([['BOOKSHOP 20.00', 'missing_date']]);
});

it('reports a row that may be a total when no balance tells', function () {
    $result = structure("2026-01-13   COFFEE          -4.50\n2026-01-15   TOTAL WINE      -20.00\n2026-01-31   Total withdrawals   -24.50\n");

    expect(statementReadingAmounts($result))->toBe(['COFFEE' => -450])
        ->and(statementReadingUnread($result))->toBe([['TOTAL WINE -20.00', 'maybe_total']]);
});

it('reads a statement listed newest first', function (string $rows, array $expected) {
    $result = structure("Statement period January 1, 2026 to January 31, 2026\n".$rows);

    expect(statementReadingAmounts($result))->toBe($expected)
        ->and($result['unread'])->toBe([])
        ->and($result['endBalanceCents'])->toBe(array_key_exists('B', $expected) ? 99100 : 198350);
})->with([
    'without signs' => [
        "Jan 15 PAYROLL  1,000.00  1,983.50\nJan 06 LUNCH       12.00    983.50\nJan 05 COFFEE       4.50    995.50\nJan 01 Opening balance    1,000.00\n",
        ['PAYROLL' => 100000, 'LUNCH' => -1200, 'COFFEE' => -450],
    ],
    'with signs, no opening balance' => [
        "Jan 15 PAYROLL  1,000.00  1,983.50\nJan 06 LUNCH      -12.00    983.50\nJan 05 COFFEE      -4.50    995.50\n",
        ['PAYROLL' => 100000, 'LUNCH' => -1200, 'COFFEE' => -450],
    ],
    'with the same amount twice' => [
        "Jan 15 B    -4.50    991.00\nJan 06 A    -4.50    995.50\nJan 05 COFFEE  -100.00  1,000.00\n",
        ['B' => -450, 'A' => -450, 'COFFEE' => -10000],
    ],
]);

it('never takes a number in the balance column for an amount', function () {
    // 983.50 and 4.50 happen to add up to the difference, too.
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
        Jan 01 Opening balance    1,983.50
        Jan 06 LUNCH       12.00    983.50
        Jan 07 COFFEE       4.50    995.50
        Jan 08 PARKING      1.00    994.50
        TXT);

    expect(statementReadingAmounts($result))->toBe(['PARKING' => -100])
        ->and(array_column(statementReadingUnread($result), 1))->toBe(['balance', 'balance']);
});

it('accepts a first row that prints its own sign', function () {
    expect(statementReadingAmounts(structure("Period 2026-01-01 to 2026-01-31\n2026-01-05 BAKERY -4,50 995,50\n2026-01-15 PAYROLL 1 000,00 1 995,50\n")))
        ->toBe(['BAKERY' => -450, 'PAYROLL' => 100000]);
});

it('follows the balance over a page break', function () {
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
        Jan 01 Opening balance 1,000.00
        Jan 05 COFFEE 4.50
        Balance carried forward 995.50
        Account 2026.01 page 2
        Balance brought forward 995.50
        Jan 05 LUNCH 12.00 983.50
        TXT);

    expect(statementReadingAmounts($result))->toBe(['COFFEE' => -450, 'LUNCH' => -1200])
        ->and($result['unread'])->toBe([]);
});

it('keeps reading signed amounts whose second number is no balance', function () {
    $result = structure("Statement period January 1, 2026 to January 31, 2026\nJan 05 HOTEL -200.00 150.00\nJan 06 BOOKS -20.00 15.00\nJan 07 SHOES -60.00 45.00\nJan 08 COFFEE -5.00 40.00\nJan 09 CLIENT 90.00 70.00\n");

    expect(statementReadingAmounts($result))->toBe(['HOTEL' => -20000, 'BOOKS' => -2000, 'SHOES' => -6000, 'COFFEE' => -500, 'CLIENT' => 9000]);
});

it('does not trust the date above once a row before it is missing', function () {
    // The row that opened 6 January isn't in the text.
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
                Opening balance               1,000.00
        05 Jan  COFFEE             4.50         995.50
                LUNCH             12.00         950.00
                PARKING            3.00         947.00
        07 Jan  BOOKS             20.00         927.00
        TXT);

    expect(statementReadingAmounts($result))->toBe(['COFFEE' => -450, 'BOOKS' => -2000])
        ->and(array_column(statementReadingUnread($result), 1))->toBe(['missing_date', 'missing_date']);
});

it('reports rows that come before any date', function () {
    $result = structure(<<<'TXT'
        Statement period January 1, 2026 to January 31, 2026
                Opening balance               1,000.00
                COFFEE             4.50         995.50
        07 Jan  BOOKS             20.00         975.50
        TXT);

    expect(statementReadingAmounts($result))->toBe(['BOOKS' => -2000])
        ->and(statementReadingUnread($result))->toBe([['COFFEE 4.50 995.50', 'missing_date']]);
});
