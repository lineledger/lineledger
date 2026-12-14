<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceSetting;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\DocumentNumberGenerator;
use Livewire\Livewire;

/*
 * Settings → Invoices → Numbering: a counter followed by a fixed suffix the
 * user changes by hand (e.g. the year), "876/026" then "877/027". Opt-in per
 * organization; without a suffix the default numbering is unchanged.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);

    $this->generator = app(DocumentNumberGenerator::class);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function insfxInvoice(string $number): Invoice
{
    $customer = Contact::factory()->customer()->create();

    return Invoice::create([
        'contact_id' => $customer->id,
        'invoice_no' => $number,
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(),
        'status' => InvoiceStatus::Draft,
    ]);
}

function insfxNext(string $suffix): string
{
    return test()->generator->nextWithSuffix(test()->company, Invoice::class, 'invoice_no', $suffix);
}

function insfxSetSuffix(Company $company, ?string $suffix): void
{
    InvoiceSetting::updateOrCreate(['company_id' => $company->id], ['number_suffix' => $suffix]);
}

it('starts at 001 when no invoice has the suffix shape', function () {
    expect(insfxNext('/026'))->toBe('001/026');
});

it('counts on from the highest counter with the suffix', function () {
    insfxInvoice('876/026');
    insfxInvoice('875/026');

    expect(insfxNext('/026'))->toBe('877/026');
});

it('continues the counter when the suffix changes', function () {
    insfxInvoice('875/026');
    insfxInvoice('876/026');

    expect(insfxNext('/027'))->toBe('877/027');

    insfxInvoice('877/027');

    expect(insfxNext('/027'))->toBe('878/027');
});

it('ignores numbers in other formats', function () {
    insfxInvoice('INV-000050');
    insfxInvoice('12/34/026');
    insfxInvoice('9001');
    insfxInvoice('004/026');

    expect(insfxNext('/026'))->toBe('005/026');
});

it('counts on from a number typed by hand ahead of the counter', function () {
    insfxInvoice('876/026');
    insfxInvoice('900/027');

    expect(insfxNext('/027'))->toBe('901/027');
});

it('never hands back the number of a deleted invoice', function () {
    insfxInvoice('876/026');
    $deleted = insfxInvoice('877/026');

    app(TransactionDeleter::class)->delete($deleted);

    expect(insfxNext('/026'))->toBe('878/026');
});

it('grows the counter past its padded width', function () {
    insfxInvoice('999/026');

    expect(insfxNext('/026'))->toBe('1000/026');
});

it('matches suffixes holding regex characters literally', function (string $suffix, string $existing, string $expected) {
    insfxInvoice($existing);
    insfxInvoice('41x26');

    expect(insfxNext($suffix))->toBe($expected);
})->with([
    ['.26', '40.26', '41.26'],
    ['(26)', '40(26)', '41(26)'],
    ['-INV', '40-INV', '41-INV'],
]);

it('ignores another organization\'s invoices', function () {
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    insfxInvoice('900/026');
    app()->instance('current_company', $this->company);

    insfxInvoice('010/026');

    expect(insfxNext('/026'))->toBe('011/026');
});

it('keeps the default numbering when no suffix is set', function () {
    insfxInvoice('001/026');

    // The pre-existing behaviour: continue the last number's trailing digits.
    expect($this->generator->nextInvoiceNumber($this->company))->toBe('001/027');

    insfxSetSuffix($this->company, '/026');

    expect($this->generator->nextInvoiceNumber($this->company))->toBe('002/026');
});

it('is set per organization', function () {
    $other = Company::factory()->create();
    insfxSetSuffix($this->company, '/026');

    expect(DocumentNumberGenerator::invoiceNumberSuffix($this->company))->toBe('/026')
        ->and(DocumentNumberGenerator::invoiceNumberSuffix($other))->toBeNull();

    app()->instance('current_company', $other);
    expect($this->generator->nextInvoiceNumber($other))->toBe('INV-000001');
});

it('numbers invoices saved without a number, as the API and recurring invoices do', function () {
    insfxInvoice('876/026');
    insfxSetSuffix($this->company, '/027');

    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $customer = Contact::factory()->customer()->create();

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $customer->id,
        'invoice_date' => '2027-01-04',
        'due_date' => '2027-02-03',
        'lines' => [['account_id' => $income->id, 'quantity' => '1', 'unit_price_cents' => 10000]],
    ]);

    expect($invoice->invoice_no)->toBe('877/027');
});

it('prefills the new invoice form with the suffixed number', function () {
    insfxInvoice('876/026');
    insfxSetSuffix($this->company, '/027');

    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->assertSet('invoice_no', '877/027');
});

it('defaults to the current numbering on the settings page', function () {
    Livewire::test('pages::settings.invoices', ['company' => $this->company])
        ->assertSet('numberingStyle', 'continue')
        ->assertSet('numberSuffix', '')
        ->assertDontSee('Next invoice:');
});

it('saves, reloads and previews a suffix', function () {
    insfxInvoice('876/026');

    Livewire::test('pages::settings.invoices', ['company' => $this->company])
        ->set('numberingStyle', 'suffix')
        ->set('numberSuffix', ' /027 ')
        ->assertSee('Next invoice: 877/027')
        ->call('save')
        ->assertHasNoErrors();

    expect(DocumentNumberGenerator::invoiceNumberSuffix($this->company))->toBe('/027');

    // A fresh model, as a new page load gets: the first one cached its settings.
    Livewire::test('pages::settings.invoices', ['company' => $this->company->fresh()])
        ->assertSet('numberingStyle', 'suffix')
        ->assertSet('numberSuffix', '/027');
});

it('rejects a missing, digit-first or overlong suffix', function (string $suffix, string $rule) {
    Livewire::test('pages::settings.invoices', ['company' => $this->company])
        ->set('numberingStyle', 'suffix')
        ->set('numberSuffix', $suffix)
        ->call('save')
        ->assertHasErrors(['numberSuffix' => $rule]);

    expect(DocumentNumberGenerator::invoiceNumberSuffix($this->company))->toBeNull();
})->with([
    'empty' => ['', 'required'],
    'digit first' => ['026', 'regex'],
    'too long' => ['/'.str_repeat('x', 20), 'max'],
]);

it('goes back to the current numbering, clearing the suffix', function () {
    insfxSetSuffix($this->company, '/026');

    Livewire::test('pages::settings.invoices', ['company' => $this->company])
        ->assertSet('numberingStyle', 'suffix')
        ->set('numberingStyle', 'continue')
        ->call('save')
        ->assertHasNoErrors();

    expect(InvoiceSetting::query()->where('company_id', $this->company->id)->value('number_suffix'))->toBeNull();
});
