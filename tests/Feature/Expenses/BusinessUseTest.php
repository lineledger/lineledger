<?php

use App\Actions\Accounting\SaveAccount;
use App\Actions\Banking\SaveCheque;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveExpense;
use App\Enums\AccountSubtype;
use App\Enums\BillType;
use App\Enums\Country;
use App\Enums\ItemType;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\TaxCode;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\ExpensePoster;
use App\Support\Tax\BusinessUseShare;
use Livewire\Livewire;

/*
 * Business use of mixed-use expenses: a Quebec sole proprietor's phone is 60%
 * business. The line keeps the $100 receipt and books only 60% of it, and of
 * its GST and QST, so the input tax credits are prorated too (Option A: the
 * personal 40% is never booked, not even as a draw).
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'QC')->create();
    app()->instance('current_company', $this->company);

    $this->company->setBusinessUseTracking(true);

    $this->gst = TaxCode::where('code', 'GST')->firstOrFail();
    $this->qst = TaxCode::where('code', 'QST-QC')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->phone = Account::query()->where('code', '6080')->firstOrFail();
    $this->gstPayable = Account::query()->where('code', '2200')->firstOrFail();
    $this->qstPayable = Account::query()->where('code', '2210')->firstOrFail();
    $this->ap = Account::query()->where('code', '2000')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * The debits (positive) or credits (negative) a journal entry puts on an account.
 */
function businessUseNet(JournalEntry $entry, Account $account): int
{
    $lines = JournalLine::withoutGlobalScopes()->where('journal_entry_id', $entry->id)->where('account_id', $account->id);

    return (int) (clone $lines)->sum('debit_cents') - (int) (clone $lines)->sum('credit_cents');
}

/**
 * @param  array<string, mixed>  $line
 */
function businessUseExpense(array $line): Expense
{
    return app(SaveExpense::class)->handle([
        'payment_account_id' => test()->bank->id,
        'expense_date' => now()->toDateString(),
        'payee_name' => 'Bell',
        'lines' => [array_merge([
            'account_id' => test()->phone->id,
            'description' => 'Home phone',
            'amount_cents' => 10000,
            'tax_code_id' => test()->gst->id,
            'secondary_tax_code_id' => test()->qst->id,
            'business_use_percent' => '60',
        ], $line)],
    ]);
}

describe('BusinessUseShare', function () {
    it('normalizes percents, treating blank and 100 as untracked', function () {
        expect(BusinessUseShare::normalize(null))->toBeNull()
            ->and(BusinessUseShare::normalize(''))->toBeNull()
            ->and(BusinessUseShare::normalize('100'))->toBeNull()
            ->and(BusinessUseShare::normalize(100.0))->toBeNull()
            ->and(BusinessUseShare::normalize('60'))->toBe('60.00')
            ->and(BusinessUseShare::normalize(33.333))->toBe('33.33');
    });

    it('refuses a percent out of range', function (mixed $percent) {
        BusinessUseShare::normalize($percent);
    })->with(['0', '-5', '100.01', '101', 'abc'])->throws(PostingValidationException::class);

    it('rounds the share half up in integer cents', function () {
        expect(BusinessUseShare::of(10000, '60.00'))->toBe(6000)
            ->and(BusinessUseShare::of(998, '60.00'))->toBe(599)   // 598.8
            ->and(BusinessUseShare::of(10, '33.33'))->toBe(3)      // 3.333
            ->and(BusinessUseShare::of(15, '50.00'))->toBe(8)      // 7.5 rounds up
            ->and(BusinessUseShare::of(-15, '50.00'))->toBe(-8)
            ->and(BusinessUseShare::of(12345, null))->toBe(12345);
    });

    it('labels a percent without trailing zeros', function () {
        expect(BusinessUseShare::label('60.00'))->toBe('60')
            ->and(BusinessUseShare::label('12.50'))->toBe('12.5')
            ->and(BusinessUseShare::label('33.33'))->toBe('33.33');
    });
});

describe('expenses', function () {
    it('books the business share of the receipt and of each tax', function () {
        $expense = businessUseExpense([]);
        $line = $expense->lines->first();

        // $100 + GST $5.00 + QST $9.98 at 60%.
        expect($line->full_amount_cents)->toBe(10000)
            ->and($line->business_use_percent)->toBe('60.00')
            ->and($line->amount_cents)->toBe(6000)
            ->and($line->tax_cents)->toBe(300)
            ->and($line->secondary_tax_cents)->toBe(599)
            ->and($expense->amount_cents)->toBe(6899);
    });

    it('posts the expense, the input tax credits and the payment at the business share', function () {
        $expense = businessUseExpense([]);

        $entry = app(ExpensePoster::class)->post($expense);

        expect(businessUseNet($entry, $this->phone))->toBe(6000)
            ->and(businessUseNet($entry, $this->gstPayable))->toBe(300)
            ->and(businessUseNet($entry, $this->qstPayable))->toBe(599)
            ->and(businessUseNet($entry, $this->bank))->toBe(-6899)
            ->and($entry->fresh()->isBalanced())->toBeTrue();

        // The ledger says what share was booked.
        $memo = JournalLine::withoutGlobalScopes()->where('journal_entry_id', $entry->id)->where('account_id', $this->phone->id)->value('memo');
        expect($memo)->toBe('Home phone (60% business use)');
    });

    it('scales typed taxes, which are the receipt figures', function () {
        $expense = businessUseExpense(['tax_override_cents' => 510, 'secondary_tax_override_cents' => 1000]);
        $line = $expense->lines->first();

        expect($line->tax_override_cents)->toBe(510)
            ->and($line->tax_cents)->toBe(306)
            ->and($line->secondary_tax_override_cents)->toBe(1000)
            ->and($line->secondary_tax_cents)->toBe(600);
    });

    it('splits a tax-inclusive receipt before taking the share', function () {
        $expense = businessUseExpense(['amount_cents' => 11498, 'amount_includes_tax' => true]);
        $line = $expense->lines->first();

        expect($line->full_amount_cents)->toBe(10000)
            ->and($line->amount_cents)->toBe(6000)
            ->and($line->tax_cents)->toBe(300)
            ->and($line->secondary_tax_cents)->toBe(599);
    });

    it('stores a 100% or blank share as untracked', function (mixed $percent) {
        $line = businessUseExpense(['business_use_percent' => $percent])->lines->first();

        expect($line->business_use_percent)->toBeNull()
            ->and($line->full_amount_cents)->toBeNull()
            ->and($line->amount_cents)->toBe(10000)
            ->and($line->tax_cents)->toBe(500);
    })->with([null, '', '100']);

    it('refuses a share on an account that is not an expense account', function () {
        businessUseExpense(['account_id' => Account::query()->where('code', '1400')->value('id')]);
    })->throws(PostingValidationException::class, 'Business use applies to expense accounts only.');
});

describe('cheques', function () {
    it('books and posts the business share', function () {
        $cheque = app(SaveCheque::class)->handle([
            'bank_account_id' => $this->bank->id,
            'cheque_no' => '501',
            'cheque_date' => now()->toDateString(),
            'payee_name' => 'Hydro-Québec',
            'lines' => [[
                'account_id' => Account::query()->where('code', '6100')->value('id'),
                'description' => 'Electricity',
                'amount_cents' => 20000,
                'tax_code_id' => $this->gst->id,
                'business_use_percent' => '20',
            ]],
        ]);

        $line = $cheque->lines->first();
        expect($line->full_amount_cents)->toBe(20000)
            ->and($line->amount_cents)->toBe(4000)
            ->and($line->tax_cents)->toBe(200)
            ->and($cheque->amount_cents)->toBe(4200);

        $entry = app(ChequePoster::class)->post($cheque);

        expect(businessUseNet($entry, $this->gstPayable))->toBe(200)
            ->and(businessUseNet($entry, $this->bank))->toBe(-4200);
    });
});

describe('bills and reimbursements', function () {
    it('takes the share of quantity × price less the discount', function () {
        $vendor = Contact::create(['display_name' => 'Vidéotron', 'is_vendor' => true]);

        $bill = app(SaveBill::class)->handle([
            'contact_id' => $vendor->id,
            'bill_date' => now()->toDateString(),
            'lines' => [[
                'account_id' => $this->phone->id,
                'description' => 'Internet',
                'quantity' => '2',
                'unit_price_cents' => 5000,
                'line_discount_pct' => '10',
                'tax_code_id' => $this->gst->id,
                'business_use_percent' => '60',
            ]],
        ]);

        $line = $bill->lines->first();

        // 2 × $50 − 10% = $90 on the bill; 60% of it is booked.
        expect($line->full_amount_cents)->toBe(9000)
            ->and($line->line_subtotal_cents)->toBe(5400)
            ->and($line->line_tax_cents)->toBe(270)
            ->and($line->line_total_cents)->toBe(5670)
            ->and($bill->total_cents)->toBe(5670);

        $entry = app(BillPoster::class)->post($bill);

        expect(businessUseNet($entry, $this->phone))->toBe(5400)
            ->and(businessUseNet($entry, $this->gstPayable))->toBe(270)
            ->and(businessUseNet($entry, $this->ap))->toBe(-5670);
    });

    it('owes an employee only the business share of a reimbursed cost', function () {
        $employee = Contact::create(['display_name' => 'Dana Employee', 'is_employee' => true]);

        $bill = app(SaveBill::class)->handle([
            'contact_id' => $employee->id,
            'bill_type' => BillType::Reimbursement->value,
            'bill_date' => now()->toDateString(),
            'lines' => [[
                'account_id' => $this->phone->id,
                'description' => 'Cell phone',
                'quantity' => '1',
                'unit_price_cents' => 10000,
                'tax_code_id' => $this->gst->id,
                'secondary_tax_code_id' => $this->qst->id,
                'business_use_percent' => '60',
            ]],
        ]);

        expect($bill->total_cents)->toBe(6899);

        $entry = app(BillPoster::class)->post($bill);

        // Owed to the employee on Employee Reimbursements Payable.
        $payable = Account::query()->employeeReimbursementsPayable()->firstOrFail();

        expect(businessUseNet($entry, $payable))->toBe(-6899)
            ->and(businessUseNet($entry, $this->phone))->toBe(6000);
    });

    it('refuses a share on a stocked item', function () {
        $vendor = Contact::create(['display_name' => 'Supplier', 'is_vendor' => true]);
        $item = Item::create(['name' => 'Widget', 'type' => ItemType::Inventory, 'expense_account_id' => $this->phone->id]);

        app(SaveBill::class)->handle([
            'contact_id' => $vendor->id,
            'bill_date' => now()->toDateString(),
            'lines' => [[
                'item_id' => $item->id,
                'account_id' => $this->phone->id,
                'quantity' => '1',
                'unit_price_cents' => 1000,
                'business_use_percent' => '50',
            ]],
        ]);
    })->throws(PostingValidationException::class, 'Business use does not apply to inventory items.');
});

describe('accounts', function () {
    it('keeps a business use percent on an expense account only', function () {
        $account = app(SaveAccount::class)->handle([
            'code' => '6081',
            'name' => 'Cell phone',
            'subtype' => AccountSubtype::Expense->value,
            'business_use_percent' => '60',
        ]);

        expect($account->fresh()->business_use_percent)->toBe('60.00');

        // A key left out keeps it; 100 clears it.
        app(SaveAccount::class)->handle(['code' => '6081', 'name' => 'Cell', 'subtype' => AccountSubtype::Expense->value], $account);
        expect($account->fresh()->business_use_percent)->toBe('60.00');

        app(SaveAccount::class)->handle(['code' => '6081', 'name' => 'Cell', 'subtype' => AccountSubtype::Expense->value, 'business_use_percent' => '100'], $account);
        expect($account->fresh()->business_use_percent)->toBeNull();

        $asset = app(SaveAccount::class)->handle([
            'code' => '1450',
            'name' => 'Prepaid',
            'subtype' => AccountSubtype::CurrentAsset->value,
            'business_use_percent' => '60',
        ]);
        expect($asset->fresh()->business_use_percent)->toBeNull();
    });

    it('edits the percent in the Chart of Accounts modal while tracking is on', function () {
        Livewire::actingAs(actAsCompanyOwner($this->company));

        Livewire::test('pages::accounts.index', ['company' => $this->company])
            ->call('openEdit', $this->phone->id)
            ->assertSee('data-test="account-business-use-input"', false)
            ->set('form_business_use_percent', '60')
            ->call('save')
            ->assertHasNoErrors();

        expect($this->phone->fresh()->business_use_percent)->toBe('60.00');
    });

    it('hides the field, and keeps the stored percent, once tracking is off', function () {
        $this->phone->forceFill(['business_use_percent' => '60'])->save();
        $this->company->setBusinessUseTracking(false);

        Livewire::actingAs(actAsCompanyOwner($this->company));

        Livewire::test('pages::accounts.index', ['company' => $this->company])
            ->call('openEdit', $this->phone->id)
            ->assertDontSee('data-test="account-business-use-input"', false)
            ->call('save')
            ->assertHasNoErrors();

        expect($this->phone->fresh()->business_use_percent)->toBe('60.00');
    });
});

describe('forms', function () {
    beforeEach(function () {
        $this->phone->forceFill([
            'business_use_percent' => '60',
            'default_tax_code_id' => $this->gst->id,
            'default_secondary_tax_code_id' => $this->qst->id,
        ])->save();

        Livewire::actingAs(actAsCompanyOwner($this->company));
    });

    it('pre-fills the account percent on an expense line and previews the share', function () {
        $component = Livewire::test('pages::expenses.form', ['company' => $this->company])
            ->set('payment_account_id', $this->bank->id)
            ->set('payee_name', 'Bell')
            ->set('lines.0.account_id', $this->phone->id)
            ->set('lines.0.amount', '100.00')
            ->assertSet('lines.0.business_use_percent', '60')
            ->assertSet('lines.0.business_cents', 6000)
            ->assertSet('lines.0.total', 6899)
            ->assertSee('data-test="line-business-use-hint"', false);

        $component->call('saveDraft')->assertHasNoErrors();

        $expense = Expense::query()->latest('id')->firstOrFail();
        $line = $expense->lines->first();
        expect($line->amount_cents)->toBe(6000)
            ->and($line->full_amount_cents)->toBe(10000)
            ->and($expense->amount_cents)->toBe(6899);

        // Reopening shows the receipt, not the share.
        Livewire::test('pages::expenses.form', ['company' => $this->company, 'expense' => $expense])
            ->assertSet('lines.0.amount', '100.00')
            ->assertSet('lines.0.business_use_percent', '60')
            ->assertSet('lines.0.total', 6899);
    });

    it('lets the line override the account percent', function () {
        Livewire::test('pages::expenses.form', ['company' => $this->company])
            ->set('lines.0.account_id', $this->phone->id)
            ->set('lines.0.amount', '100.00')
            ->set('lines.0.business_use_percent', '')
            ->assertSet('lines.0.total', 11498);
    });

    it('pre-fills the percent on a reimbursement line', function () {
        Livewire::test('pages::reimbursements.form', ['company' => $this->company])
            ->set('lines.0.account_id', $this->phone->id)
            ->set('lines.0.unit_price', '100.00')
            ->assertSet('lines.0.business_use_percent', '60')
            ->assertSet('lines.0.subtotal', 6000)
            ->assertSet('lines.0.total', 6899);
    });

    it('pre-fills the percent on bill and cheque lines', function () {
        Livewire::test('pages::bills.form', ['company' => $this->company])
            ->set('lines.0.account_id', $this->phone->id)
            ->set('lines.0.unit_price', '100.00')
            ->assertSet('lines.0.business_use_percent', '60')
            ->assertSet('lines.0.total', 6899);

        Livewire::test('pages::cheques.form', ['company' => $this->company])
            ->set('lines.0.account_id', $this->phone->id)
            ->set('lines.0.amount', '100.00')
            ->assertSet('lines.0.business_use_percent', '60')
            ->assertSet('lines.0.total', 6899);
    });

    it('shows no Business % column and pre-fills nothing while tracking is off', function () {
        $this->company->setBusinessUseTracking(false);

        Livewire::test('pages::expenses.form', ['company' => $this->company->fresh()])
            ->assertDontSee('data-test="line-business-use"', false)
            ->set('lines.0.account_id', $this->phone->id)
            ->set('lines.0.amount', '100.00')
            ->assertSet('lines.0.business_use_percent', '')
            ->assertSet('lines.0.total', 11498);
    });
});

describe('company setting', function () {
    it('is off by default and saved with the company features', function () {
        $company = Company::factory()->create();
        expect($company->tracksBusinessUse())->toBeFalse();

        app()->instance('current_company', $company);
        Livewire::actingAs(actAsCompanyOwner($company));

        Livewire::test('pages::companies.edit', ['company' => $company])
            ->assertSet('businessUse', false)
            ->set('businessUse', true)
            ->call('updateCompany')
            ->assertHasNoErrors();

        expect($company->fresh()->tracksBusinessUse())->toBeTrue();
    });
});

describe('API', function () {
    beforeEach(function () {
        ['plaintext' => $this->plain] = CompanyApiKey::mint($this->company, 'Test');
        $this->vendor = Contact::create(['display_name' => 'Vidéotron', 'is_vendor' => true]);
        app()->forgetInstance('current_company');
    });

    afterEach(fn () => app()->forgetInstance('current_api_key'));

    it('saves and exposes a bill line share', function () {
        $response = $this->postJson('/api/v1/bills', [
            'contact_id' => $this->vendor->id,
            'bill_date' => '2026-12-01',
            'lines' => [[
                'account_id' => $this->phone->id,
                'quantity' => '1',
                'unit_price_cents' => 10000,
                'tax_code_id' => $this->gst->id,
                'business_use_percent' => 60,
            ]],
        ], ['Authorization' => 'Bearer '.$this->plain]);

        $response->assertStatus(201)
            ->assertJsonPath('data.lines.0.business_use_percent', '60.00')
            ->assertJsonPath('data.lines.0.full_amount_cents', 10000)
            ->assertJsonPath('data.lines.0.line_subtotal_cents', 6000)
            ->assertJsonPath('data.total_cents', 6300);
    });

    it('rejects a share out of range', function (mixed $percent) {
        $this->postJson('/api/v1/bills', [
            'contact_id' => $this->vendor->id,
            'bill_date' => '2026-12-01',
            'lines' => [[
                'account_id' => $this->phone->id,
                'quantity' => '1',
                'unit_price_cents' => 10000,
                'business_use_percent' => $percent,
            ]],
        ], ['Authorization' => 'Bearer '.$this->plain])->assertStatus(422);
    })->with([0, 101, -1]);

    it('saves and exposes an account default', function () {
        $this->patchJson("/api/v1/accounts/{$this->phone->id}", [
            'code' => '6080',
            'name' => 'Telephone & Internet',
            'subtype' => AccountSubtype::Expense->value,
            'business_use_percent' => 60,
        ], ['Authorization' => 'Bearer '.$this->plain])
            ->assertStatus(200)
            ->assertJsonPath('data.business_use_percent', '60.00');
    });
});
