<?php

use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalLine;
use App\Models\TaxCode;
use App\Models\VendorCredit;
use App\Services\Posting\BillPoster;
use App\Services\Posting\VendorCreditPoster;
use App\Services\Tax\TaxReturnCalculator;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * A vendor credit undoes a bill leg for leg. Tax that can't be claimed back
 * (BC, SK or MB provincial sales tax, US sales tax) is part of a bill's cost, so
 * the credit takes it back out of the expense. It was never owed to, or claimed
 * from, the tax agency, whose account and return the credit must leave alone.
 */

beforeEach(function () {
    discountTaxPurchasing(Country::Canada, 'BC');
});

afterEach(fn () => app()->forgetInstance('current_company'));

function discountTaxPurchasing(Country $country, ?string $region): void
{
    $t = test();
    $t->company = Company::factory()->forCountry($country, $region)->create();
    actAsCompanyOwner($t->company);
    app()->instance('current_company', $t->company);

    $t->vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
    $t->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
}

function discountTaxPurchase(string $kind, array $line, string $date): void
{
    $t = test();
    $line = ['account_id' => $t->expense->id, 'description' => 'Supplies', 'quantity' => '1', 'unit_price_cents' => 10000, ...$line];

    $kind === 'bill'
        ? app(BillPoster::class)->post(app(SaveBill::class)->handle(['contact_id' => $t->vendor->id, 'bill_date' => $date, 'lines' => [$line]]))
        : app(VendorCreditPoster::class)->post(app(SaveVendorCredit::class)->handle(['contact_id' => $t->vendor->id, 'vendor_credit_date' => $date, 'lines' => [$line]]));
}

/** @return array<string, int> each account the books touch, by code, and its debits less credits; accounts at zero left out */
function discountTaxBalances(): array
{
    return JournalLine::query()->where('is_posted', true)->with('account')->get()
        ->groupBy(fn (JournalLine $leg): string => $leg->account->code)
        ->map(fn ($legs): int => (int) $legs->sum('debit_cents') - (int) $legs->sum('credit_cents'))
        ->filter()->sortKeys()->all();
}

it('takes tax that can\'t be claimed back out of the expense, as the bill put it in', function () {
    $taxes = [
        'tax_code_id' => TaxCode::query()->where('code', 'GST')->value('id'),
        'secondary_tax_code_id' => TaxCode::query()->where('code', 'PST-BC')->value('id'),
    ];

    discountTaxPurchase('bill', $taxes, '2026-03-01');
    // 100.00 and 7.00 of PST; 5.00 of GST to claim back.
    expect(discountTaxBalances())->toBe(['2000' => -11200, '2200' => 500, $this->expense->code => 10700]);

    discountTaxPurchase('vendor credit', $taxes, '2026-03-10');
    expect(discountTaxBalances())->toBe([]);
});

it('leaves the agency\'s return at nothing', function () {
    $pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();

    discountTaxPurchase('bill', ['tax_code_id' => $pst->id], '2026-03-01');
    discountTaxPurchase('vendor credit', ['tax_code_id' => $pst->id], '2026-03-10');

    $return = app(TaxReturnCalculator::class)->calculate($pst->agency, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'));

    expect([$return->collectedCents, $return->paidCents, $return->netCents])->toBe([0, 0, 0])
        ->and(discountTaxBalances())->toBe([]);
});

it('does the same for US sales tax', function () {
    discountTaxPurchasing(Country::UnitedStates, 'WA');
    $salesTax = tap(TaxCode::query()->where('code', 'TAX')->firstOrFail())->update(['rate_basis_points' => 875]);

    discountTaxPurchase('vendor credit', ['tax_code_id' => $salesTax->id], '2026-03-10');

    expect(discountTaxBalances())->toBe(['2000' => 10875, $this->expense->code => -10875]);
});

it('leaves a credit posted the old way alone until it is saved again', function () {
    $pst = TaxCode::query()->where('code', 'PST-BC')->firstOrFail();
    discountTaxPurchase('vendor credit', ['tax_code_id' => $pst->id], '2026-03-10');
    $credit = VendorCredit::query()->sole();

    // As versions before 1.6.0 posted it: the 7.00 of PST on the agency's account.
    $credit->journalEntry->lines()->where('account_id', $this->expense->id)->update(['credit_cents' => 10000]);
    $credit->journalEntry->lines()->create(['account_id' => $pst->agency->payable_account_id, 'credit_cents' => 700, 'debit_cents' => 0, 'line_order' => 9, 'is_posted' => true, 'entry_date' => '2026-03-10']);

    expect(discountTaxBalances())->toBe(['2000' => 10700, '2210' => -700, $this->expense->code => -10000]);

    Livewire::test('pages::vendor-credits.form', ['company' => $this->company, 'vendor_credit' => $credit->fresh()])
        ->call('postVendorCredit')->assertHasNoErrors();

    expect(discountTaxBalances())->toBe(['2000' => 10700, $this->expense->code => -10700])
        ->and($credit->fresh()->total_cents)->toBe(10700);
});
