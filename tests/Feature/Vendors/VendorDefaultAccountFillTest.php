<?php

use App\Enums\AccountSubtype;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\TaxCode;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    [$this->rent, $this->other] = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->take(2)->get()->all();
    [$this->vendorTax, $this->accountTax] = TaxCode::query()->usableForPurchases()->orderBy('id')->take(2)->get()->all();

    $this->vendor = Contact::factory()->vendor()->create([
        'display_name' => 'Landlord',
        'default_expense_account_id' => $this->rent->id,
        'default_tax_code_id' => null,
    ]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * The six purchase forms, each with the action that picks the vendor.
 */
dataset('purchase forms', [
    'bill' => ['pages::bills.form', 'selectContact', []],
    'expense' => ['pages::expenses.form', 'selectPayee', []],
    'cheque' => ['pages::cheques.form', 'selectPayee', []],
    'purchase order' => ['pages::purchase-orders.form', 'selectContact', []],
    'vendor credit' => ['pages::vendor-credits.form', 'selectContact', []],
    'recurring bill' => ['pages::recurring.form', 'selectContact', ['type' => 'bill']],
]);

function vendorFillForm(object $test, string $page, array $query): Testable
{
    return Livewire::withQueryParams($query)->test($page, ['company' => $test->company]);
}

it('fills blank lines with the vendor default account and leaves a chosen one', function (string $page, string $pick, array $query) {
    vendorFillForm($this, $page, $query)
        ->call('addLine')
        ->set('lines.1.account_id', $this->other->id)
        ->call($pick, $this->vendor->id)
        ->assertSet('lines.0.account_id', $this->rent->id)
        ->assertSet('lines.1.account_id', $this->other->id);
})->with('purchase forms');

it('brings the account default tax, unless the vendor has its own', function (string $page, string $pick, array $query) {
    $this->rent->update(['default_tax_code_id' => $this->accountTax->id]);

    vendorFillForm($this, $page, $query)
        ->call($pick, $this->vendor->id)
        ->assertSet('lines.0.tax_code_id', $this->accountTax->id)
        ->assertSet('lines.0.tax_code_ids', [$this->accountTax->id]);

    $this->vendor->update(['default_tax_code_id' => $this->vendorTax->id]);

    vendorFillForm($this, $page, $query)
        ->call($pick, $this->vendor->id)
        ->assertSet('lines.0.account_id', $this->rent->id)
        ->assertSet('lines.0.tax_code_id', $this->vendorTax->id)
        ->assertSet('lines.0.tax_code_ids', [$this->vendorTax->id]);
})->with('purchase forms');

it('skips a default account a purchase line cannot use', function (string $page, string $pick, array $query) {
    $this->rent->update(['is_active' => false]);

    vendorFillForm($this, $page, $query)
        ->call($pick, $this->vendor->id)
        ->assertSet('lines.0.account_id', null);

    $this->vendor->update(['default_expense_account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->value('id')]);

    vendorFillForm($this, $page, $query)
        ->call($pick, $this->vendor->id)
        ->assertSet('lines.0.account_id', null);
})->with('purchase forms');

it('never applies a sales-only vendor tax', function (string $page, string $pick, array $query) {
    $this->vendorTax->update(['applies_to' => TaxAppliesTo::SaleOnly]);
    $this->vendor->update(['default_tax_code_id' => $this->vendorTax->id]);

    vendorFillForm($this, $page, $query)
        ->call($pick, $this->vendor->id)
        ->assertSet('lines.0.account_id', $this->rent->id)
        ->assertSet('lines.0.tax_code_id', null);
})->with('purchase forms');

it('keeps tax off a receivable line of a cheque when the payee is picked', function () {
    $this->vendor->update(['default_tax_code_id' => $this->vendorTax->id]);
    $receivable = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->firstOrFail();

    vendorFillForm($this, 'pages::cheques.form', [])
        ->set('lines.0.account_id', $receivable->id)
        ->set('lines.0.amount', '50.00')
        ->call('selectPayee', $this->vendor->id)
        ->assertSet('lines.0.account_id', $receivable->id)
        ->assertSet('lines.0.tax_code_id', null)
        ->assertSet('lines.0.total', 5000);
});

it('brings the account business-use percent with it', function () {
    $this->company->update(['settings' => [...($this->company->settings ?? []), 'expenses' => ['business_use' => true]]]);
    $this->rent->update(['business_use_percent' => 60]);

    vendorFillForm($this, 'pages::expenses.form', [])
        ->set('lines.0.amount', '100.00')
        ->call('selectPayee', $this->vendor->id)
        ->assertSet('lines.0.business_use_percent', '60')
        ->assertSet('lines.0.total', 6000);
});

it('does not fill a recurring invoice from the vendor default', function () {
    $this->vendor->update(['is_customer' => true]);

    vendorFillForm($this, 'pages::recurring.form', ['type' => 'invoice'])
        ->call('selectContact', $this->vendor->id)
        ->assertSet('lines.0.account_id', null);
});
