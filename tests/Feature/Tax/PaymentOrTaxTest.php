<?php

use App\Actions\Banking\RecordStatementLine;
use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Banking\SplitStatementLine;
use App\Actions\Purchasing\SaveExpense;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;

/*
 * A line typed straight onto an agency's tax payable account is either tax or
 * money paid to the agency, and nothing on the line says which. It is read as
 * tax unless it clearly can't be: tax read as a payment drops off the return
 * without anybody seeing it.
 *
 * Every row gives the reading LineLedger 1.5.8 had and the one it has now. The
 * two differ only where the line is clearly a payment or a refund.
 */

afterEach(fn () => app()->forgetInstance('current_company'));

/** The organization each row belongs to, and the tax code whose agency it is about. */
function filedTaxReadingIn(string $place): TaxAgency
{
    [$attributes, $code] = match ($place) {
        'BC' => [['address_region' => 'BC'], 'GST'],
        'BC, PST' => [['address_region' => 'BC'], 'PST-BC'],
        'US' => [['address_country' => 'US', 'currency_code' => 'USD', 'address_region' => 'CA'], 'TAX'],
        'UK' => [['address_country' => 'GB', 'currency_code' => 'GBP', 'address_region' => 'ENG'], 'VAT'],
    };

    app()->instance('current_company', Company::factory()->create($attributes));

    return TaxCode::query()->where('code', $code)->firstOrFail()->agency;
}

/** An account by the short name a row uses; `tax` is the agency's own payable account. */
function filedTaxReadingAccount(TaxAgency $agency, string $key): int
{
    if ($key === 'tax') {
        return (int) $agency->payable_account_id;
    }

    if ($key === 'other agency') {
        return (int) TaxAgency::query()->whereKeyNot($agency->id)->whereNotNull('payable_account_id')->where('payable_account_id', '!=', $agency->payable_account_id)->firstOrFail()->payable_account_id;
    }

    [$subtype, $name] = match ($key) {
        'bank' => [AccountSubtype::Bank, null],
        'undeposited' => [AccountSubtype::UndepositedFunds, null],
        'sales' => [AccountSubtype::Income, null],
        'supplies' => [AccountSubtype::Expense, null],
        'interest' => [AccountSubtype::Expense, 'Interest and penalties'],
        'bank charges' => [AccountSubtype::Expense, 'Interest and Bank Charges'],
        'brokerage' => [AccountSubtype::Expense, 'Customs brokerage'],
        'payroll' => [AccountSubtype::CurrentLiability, 'Payroll Liabilities'],
        'accrued' => [AccountSubtype::CurrentLiability, 'Accrued liabilities'],
        'customer deposits' => [AccountSubtype::CurrentLiability, 'Customer deposits'],
        'lease' => [AccountSubtype::CurrentLiability, 'Lease obligation'],
    };

    $account = $name === null
        ? Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()
        : Account::query()->firstOrCreate(['name' => $name], ['code' => '9'.random_int(1000, 9999), 'type' => $subtype->type(), 'subtype' => $subtype, 'normal_balance' => $subtype->type()->normalBalance(), 'is_active' => true]);

    return (int) $account->id;
}

/**
 * Post a row and say how the agency's lines read in August, by bucket.
 *
 * @param  list<array{0: string, 1: int, 2?: string}>  $lines  [account, cents (a journal entry's credits negative), description]
 * @return array<string, int>
 */
function filedTaxReading(TaxAgency $agency, string $kind, array $lines, ?string $payee): array
{
    $bank = filedTaxReadingAccount($agency, 'bank');
    $rows = array_map(fn (array $line): array => [
        'account_id' => filedTaxReadingAccount($agency, $line[0]), 'amount_cents' => $line[1], 'description' => $line[2] ?? null,
    ], $lines);
    $total = array_sum(array_column($rows, 'amount_cents'));

    if ($kind === 'journal') {
        $entry = JournalEntry::create(['entry_no' => 'JE-'.uniqid(), 'entry_date' => '2026-08-15', 'memo' => 'Test']);

        foreach ($rows as $i => $row) {
            $entry->lines()->create(['account_id' => $row['account_id'], 'debit_cents' => max($row['amount_cents'], 0), 'credit_cents' => max(-$row['amount_cents'], 0), 'memo' => $row['description'], 'line_order' => $i]);
        }

        app(JournalPoster::class)->post($entry->refresh());
    } else {
        match ($kind) {
            'cheque' => app(ChequePoster::class)->post(app(SaveCheque::class)->handle(['bank_account_id' => $bank, 'cheque_no' => '41', 'cheque_date' => '2026-08-15', 'payee_name' => $payee ?? 'Somebody', 'lines' => $rows])),
            'expense' => app(ExpensePoster::class)->post(app(SaveExpense::class)->handle(['payment_account_id' => $bank, 'expense_date' => '2026-08-15', 'payee_name' => $payee ?? 'Somebody', 'lines' => $rows])),
            'deposit' => app(DepositPoster::class)->post(app(SaveDeposit::class)->handle(['bank_account_id' => $bank, 'deposit_date' => '2026-08-15', 'lines' => $rows])),
            'bank line' => app(RecordStatementLine::class)->handle(BankStatementLine::factory()->create([
                'company_id' => $agency->company_id, 'account_id' => $bank, 'txn_date' => '2026-08-15', 'description' => 'GST 34', 'amount_cents' => -$total,
                'bank_statement_import_id' => BankStatementImport::factory()->create(['company_id' => $agency->company_id, 'account_id' => $bank])->id,
            ]), $rows[0]['account_id'], $payee === null ? null : (int) Contact::create(['display_name' => $payee, 'is_vendor' => true])->id),
            'split bank line' => app(SplitStatementLine::class)->handle(BankStatementLine::factory()->create([
                'company_id' => $agency->company_id, 'account_id' => $bank, 'txn_date' => '2026-08-15', 'description' => $payee ?? 'STAPLES 114', 'amount_cents' => -$total,
                'bank_statement_import_id' => BankStatementImport::factory()->create(['company_id' => $agency->company_id, 'account_id' => $bank])->id,
            ]), $rows),
        };
    }

    return app(ReportCalculator::class)
        ->salesTaxLines($agency, CarbonImmutable::parse('2026-08-01'), CarbonImmutable::parse('2026-08-31'))
        ->groupBy('bucket')
        ->map(fn ($group): int => (int) $group->sum('amount_cents'))
        ->all();
}

dataset('what each line reads as', function () {
    // place, kind, lines, payee, in 1.5.8, now
    $same = fn (string $place, string $kind, array $lines, array $reading, ?string $payee = null): array => [$place, $kind, $lines, $payee, $reading, $reading];

    return [
        // ── Tax, however the rates are set up ──
        'US sale, the seeded code still at 0%' => $same('US', 'journal', [['bank', 108250], ['sales', -100000], ['tax', -8250]], ['collected' => 8250]),
        'US sale in a deposit' => $same('US', 'deposit', [['sales', 100000], ['tax', 8250]], ['collected' => 8250]),
        'BC sale with 10% PST, where the code says 7%' => $same('BC, PST', 'journal', [['bank', 110000], ['sales', -100000], ['tax', -10000]], ['collected' => 10000]),
        'UK sale' => $same('UK', 'journal', [['bank', 12000], ['sales', -10000], ['tax', -2000]], ['collected' => 2000]),
        'a deposit of taken payments with a typed sale' => $same('BC', 'deposit', [['undeposited', 10000], ['sales', 500], ['tax', 525]], ['collected' => 525]),
        'a customer deposit taken with its tax' => $same('BC', 'journal', [['bank', 21000], ['customer deposits', -20000], ['tax', -1000]], ['collected' => 1000]),

        // ── Tax typed on its own line of a purchase ──
        'supplies by cheque' => $same('BC', 'cheque', [['supplies', 10000], ['tax', 500]], ['paid' => 500]),
        'supplies by expense' => $same('BC', 'expense', [['supplies', 10000], ['tax', 500]], ['paid' => 500]),
        'supplies in a split bank line' => $same('BC', 'split bank line', [['supplies', 10000], ['tax', 500]], ['paid' => 500]),
        'supplies by journal entry' => $same('BC', 'journal', [['supplies', 10000], ['tax', 500], ['bank', -10500]], ['paid' => 500]),
        'a customer refunded by cheque' => $same('BC', 'cheque', [['sales', 20000], ['tax', 1000]], ['paid' => 1000]),
        'UK supplies by cheque' => $same('UK', 'cheque', [['supplies', 10000], ['tax', 2000]], ['paid' => 2000]),
        'supplies bought from the agency’s own payee' => $same('BC', 'cheque', [['supplies', 10000], ['tax', 500]], ['paid' => 500], 'Receiver General for Canada'),
        'a customer deposit given back with its tax' => $same('BC', 'cheque', [['customer deposits', 20000], ['tax', 1000]], ['paid' => 1000]),
        'an accrued cost paid with its tax' => $same('BC', 'journal', [['accrued', 100000], ['tax', 5000], ['bank', -105000]], ['paid' => 5000]),
        'a lease payment with its tax' => $same('BC', 'journal', [['lease', 90000], ['interest', 10000], ['tax', 5000], ['bank', -105000]], ['paid' => 5000]),

        // ── Tax on imports: more than what is beside it could bear, and still tax ──
        'customs GST and brokerage by cheque' => $same('BC', 'cheque', [['tax', 50000], ['brokerage', 7500]], ['paid' => 50000], 'Livingston'),
        'customs GST and an unnamed fee by cheque' => $same('BC', 'cheque', [['tax', 50000], ['supplies', 7500]], ['paid' => 50000], 'Livingston'),
        'customs GST and an unnamed fee, to a payee whose name starts like the agency’s' => $same('BC', 'cheque', [['tax', 50000], ['supplies', 7500]], ['paid' => 50000], 'Crane & Sons Forwarding'),
        'customs GST and duty paid to the Receiver General' => $same('BC', 'cheque', [['tax', 50000], ['supplies', 7500, 'Duty']], ['paid' => 50000], 'Receiver General'),
        'customs GST and brokerage by journal entry' => $same('BC', 'journal', [['tax', 50000], ['brokerage', 7500], ['bank', -57500]], ['paid' => 50000]),
        'customs GST and a wire fee' => $same('BC', 'cheque', [['tax', 50000], ['bank charges', 1500, 'Wire fee']], ['paid' => 50000], 'Livingston'),
        'UK import VAT and duty paid to HMRC' => $same('UK', 'cheque', [['tax', 50000], ['supplies', 7500]], ['paid' => 50000], 'HM Revenue & Customs'),

        // ── Could be either, so still tax ──
        'a little tax and a large penalty' => $same('BC', 'cheque', [['tax', 3000], ['interest', 25000, 'Penalty']], ['paid' => 3000], 'Receiver General'),
        'a payment with an unnamed extra by journal entry' => $same('BC', 'journal', [['tax', 50000], ['supplies', 1234], ['bank', -51234]], ['paid' => 50000]),

        // ── Nothing but money: a payment already ──
        'a payment on its own' => $same('BC', 'cheque', [['tax', 50000]], ['payment' => 50000], 'Receiver General'),
        'a bank line added with a payee' => $same('BC', 'bank line', [['tax', 50000]], ['payment' => 50000], 'Canada Revenue Agency'),
        'two agencies in one payment' => $same('BC', 'journal', [['tax', 3000], ['other agency', 70000], ['bank', -73000]], ['payment' => 3000]),

        // ── Clearly a payment or a refund, and read as tax in 1.5.8 ──
        'a bank line added without a payee' => ['BC', 'bank line', [['tax', 50000]], null, ['paid' => 50000], ['payment' => 50000]],
        'a refund added from a bank line' => ['BC', 'bank line', [['tax', -30000]], null, ['collected' => 30000], ['payment' => -30000]],
        'a payment with interest by cheque' => ['BC', 'cheque', [['tax', 50000], ['interest', 1234]], 'Somebody', ['paid' => 50000], ['payment' => 50000]],
        'a payment with interest named on the line' => ['BC', 'expense', [['tax', 50000], ['supplies', 1234, 'Intérêts sur arriérés']], 'Somebody', ['paid' => 50000], ['payment' => 50000]],
        'a payment made out to the agency with an unnamed extra' => ['BC', 'cheque', [['tax', 50000], ['supplies', 1234]], 'Receiver General for Canada', ['paid' => 50000], ['payment' => 50000]],
        'a payment with interest in a split bank line' => ['BC', 'split bank line', [['tax', 50000], ['interest', 1234]], 'CRA', ['paid' => 50000], ['payment' => 50000]],
        'a payment with interest by journal entry' => ['BC', 'journal', [['tax', 50000], ['interest', 1234], ['bank', -51234]], null, ['paid' => 50000], ['payment' => 50000]],
        'a VAT payment with interest' => ['UK', 'cheque', [['tax', 50000], ['interest', 1234]], 'HM Revenue & Customs', ['paid' => 50000], ['payment' => 50000]],
        'two agencies and interest in one payment' => ['BC', 'journal', [['tax', 3000], ['other agency', 70000], ['supplies', 200], ['bank', -73200]], null, ['paid' => 3000], ['payment' => 3000]],
        'payroll and GST in one payment' => ['BC', 'journal', [['payroll', 800000], ['tax', 30000], ['bank', -830000]], null, ['paid' => 30000], ['payment' => 30000]],
        'payroll and GST in one cheque' => ['BC', 'cheque', [['payroll', 800000], ['tax', 30000]], 'Receiver General', ['paid' => 30000], ['payment' => 30000]],
        'a payment rounded to the dollar' => ['BC', 'journal', [['tax', 30040], ['bank', -30000], ['sales', -40]], null, ['paid' => 30040], ['payment' => 30040]],
        'a refund deposited with interest' => ['BC', 'deposit', [['tax', 30000], ['sales', 567]], null, ['collected' => 30000], ['payment' => -30000]],
        'a refund with interest by journal entry' => ['BC', 'journal', [['bank', 30567], ['tax', -30000], ['sales', -567]], null, ['collected' => 30000], ['payment' => -30000]],
    ];
});

it('reads a line on the payable account as tax unless it clearly can’t be', function (string $place, string $kind, array $lines, ?string $payee, array $in158, array $now) {
    expect(filedTaxReading(filedTaxReadingIn($place), $kind, $lines, $payee))->toBe($now);

    // The only change since 1.5.8 is from tax to a payment or a refund.
    if ($now !== $in158) {
        expect(array_keys($in158))->not->toContain('payment')->and(array_keys($now))->toBe(['payment']);
    }
})->with('what each line reads as');

it('keeps its answer when a tax rate is edited', function () {
    $agency = filedTaxReadingIn('BC, PST');
    $lines = [['bank', 107000], ['sales', -100000], ['tax', -7000]];
    expect(filedTaxReading($agency, 'journal', $lines, null))->toBe(['collected' => 7000]);

    TaxCode::query()->where('agency_id', $agency->id)->update(['rate_basis_points' => 500]);

    expect(filedTaxReading($agency->fresh(), 'journal', $lines, null))->toBe(['collected' => 14000]);
});

it('allows for a rate above the usual ones', function () {
    $agency = filedTaxReadingIn('BC, PST');
    TaxCode::query()->where('agency_id', $agency->id)->orderBy('id')->limit(1)->update(['rate_basis_points' => 3500]);

    expect(filedTaxReading($agency, 'journal', [['bank', 13500], ['sales', -10000], ['tax', -3500]], null))->toBe(['collected' => 3500]);
});
