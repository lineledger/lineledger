<?php

use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\TaxCode;
use App\Rules\LineAmountFits;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\TaxCalculator;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| A line is at most 9,999,999,999.99, the limit the API has. Past it, quantity times
| price leaves the integers the line maths is done in, so every form that has lines
| says so on the line, while typing and when saving.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));
    $this->tooMuch = 'Quantity times price comes to more than 9,999,999,999.99, the most one line can be.';
});

afterEach(fn () => app()->forgetInstance('current_company'));

dataset('forms with lines', [
    'invoices', 'sales-receipts', 'credit-memos', 'estimates', 'sales-orders', 'invoice-templates', 'recurring',
    'bills', 'vendor-credits', 'purchase-orders', 'reimbursements',
]);

it('says on the line that it comes to too much, and clears that once it fits', function (string $form) {
    $page = Livewire::test("pages::{$form}.form", ['company' => $this->company]);

    if ($page->get('lines') === []) {
        $page->call('addLine');
    }

    $page->set('lines.0.unit_price', '9,999,999,999,999.99')->assertOk()->assertHasErrors('lines.0.quantity')->assertSee($this->tooMuch)
        ->assertSet('lines.0.total', 0);
    $page->set('lines.0.unit_price', '9,999,999,999.99')->assertOk()->assertHasNoErrors()->assertDontSee($this->tooMuch)
        ->assertSet('lines.0.total', 999_999_999_999);
    $page->set('lines.0.quantity', '1000')->assertOk()->assertHasErrors('lines.0.quantity')->assertSee($this->tooMuch);
    $page->set('lines.0.unit_price', '9999999.99')->assertOk()->assertHasNoErrors()
        ->assertSet('lines.0.total', 999_999_999_000);
    $page->set('lines.0.quantity', '99999999999999999999')->assertOk()->assertHasErrors('lines.0.quantity')->assertSee('The quantity is too large.');
})->with('forms with lines');

it('refuses to save a line that comes to too much', function () {
    $page = Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('contact_id', Contact::create(['display_name' => 'Acme', 'is_customer' => true])->id)
        ->set('lines.0.account_id', Account::query()->where('type', 'income')->firstOrFail()->id)
        ->set('lines.0.description', 'Bridge')
        ->set('lines.0.quantity', '1000')
        ->set('lines.0.unit_price', '10,000,000,000.00')
        ->call('saveDraft')
        ->assertHasErrors('lines.0.quantity')
        ->assertSee($this->tooMuch);
    expect(Invoice::query()->count())->toBe(0);

    $page->set('lines.0.quantity', '0.5')->call('saveDraft')->assertHasNoErrors();
    expect((int) Invoice::query()->sole()->total_cents)->toBe(500_000_000_000);
});

it('still opens and voids an invoice saved with a larger line, and asks to split the line when it is edited', function () {
    $invoice = Invoice::create(['contact_id' => Contact::create(['display_name' => 'Acme', 'is_customer' => true])->id, 'invoice_no' => 'INV-BIG', 'invoice_date' => now()->toDateString(), 'due_date' => now()->toDateString()]);
    $invoice->lines()->create([
        'account_id' => Account::query()->where('type', 'income')->firstOrFail()->id, 'description' => 'Bridge', 'quantity' => '1', 'unit_price_cents' => 5_000_000_000_000,
        'line_subtotal_cents' => 5_000_000_000_000, 'line_tax_cents' => 0, 'line_total_cents' => 5_000_000_000_000, 'line_order' => 0,
    ]);
    app(InvoicePoster::class)->post($invoice);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice->fresh()])
        ->assertOk()->assertHasNoErrors()->assertSet('lines.0.total', 5_000_000_000_000)
        ->call('postInvoice')->assertHasErrors('lines.0.quantity')->assertSee($this->tooMuch);
    Livewire::test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice->fresh()])->assertOk()->assertSee('50,000,000,000.00');
    $this->get(route('invoices.print', ['company' => $this->company->slug, 'invoice' => $invoice->id]))->assertOk();

    app(InvoicePoster::class)->void($invoice->fresh());
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Void);
});

it('holds a discount line to the same limit', function () {
    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('lines.0.line_type', 'discount')
        ->set('lines.0.rate', '9999999999999.99')
        ->assertOk()
        ->assertHasErrors('lines.0.quantity');
});

it('keeps other errors on the quantity while a line is typed', function () {
    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('lines.0.quantity', '')
        ->call('saveDraft')
        ->assertHasErrors(['lines.0.quantity' => 'required'])
        ->assertDontSeeHtml('data-test="line-amount-error"')
        ->set('lines.0.unit_price', '9999999999999.99')
        ->assertHasErrors(['lines.0.quantity' => 'The lines.0.quantity field is required.']);
});

it('takes a quantity that is too large on a line whose tax came with it, or that was prefilled from an invoice', function () {
    $invoice = Invoice::create(['contact_id' => Contact::create(['display_name' => 'Acme', 'is_customer' => true])->id, 'invoice_no' => 'INV-1', 'invoice_date' => '2026-05-01', 'due_date' => '2026-05-31']);
    $invoice->lines()->create([
        'account_id' => Account::query()->where('type', 'income')->firstOrFail()->id, 'description' => 'Coupon sale', 'quantity' => '2', 'unit_price_cents' => 10_000,
        'line_discount_cents' => 500, 'tax_code_id' => TaxCode::query()->where('code', 'GST')->firstOrFail()->id, 'tax_override_cents' => 900,
        'line_subtotal_cents' => 19_500, 'line_tax_cents' => 900, 'line_total_cents' => 20_400, 'line_order' => 0,
    ]);

    Livewire::test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])
        ->set('lines.0.quantity', '99999999999999999999')->assertOk()->assertSee('The quantity is too large.');
    Livewire::withQueryParams(['invoice' => $invoice->id])->test('pages::credit-memos.form', ['company' => $this->company])
        ->assertSet('lines.0.discount_cents', 500)
        ->set('lines.0.quantity', '99999999999999999999')->assertOk()->assertSee('The quantity is too large.');
});

it('checks the limit on every page that validates line quantities', function () {
    $missing = collect(File::allFiles(resource_path('views/pages')))
        ->filter(fn (SplFileInfo $file): bool => str_contains($source = File::get($file->getPathname()), "'lines.*.quantity' =>")
            && preg_match("/'lines\.\*\.quantity' => \[[^\n]*new LineAmountFits/", $source) !== 1)
        ->map(fn (SplFileInfo $file): string => $file->getPathname())
        ->values()->all();

    expect($missing)->toBe([]);
});

it('works the amount out exactly', function (string $quantity, int $cents, bool $fits) {
    expect(LineAmountFits::problem($quantity, $cents) === null)->toBe($fits);
})->with([
    'the most one line can be' => ['1', 999_999_999_999, true],
    'a cent more' => ['1', 1_000_000_000_000, false],
    'the same as a credit' => ['-1', 1_000_000_000_000, false],
    'a hundredth of a cent more' => ['1.0000', 1_000_000_000_000, false],
    'a small part of a large price' => ['0.0001', 999_999_999_999_999, true],
    'a quantity with an exponent' => ['1e6', 1_000_000, false],
    'not a number' => ['abc', 999_999_999_999_999, true],
    'blank' => ['', 999_999_999_999_999, true],
]);

it('refuses what it cannot multiply instead of failing', function (string $quantity, int $cents) {
    app(TaxCalculator::class)->line($quantity, $cents);
})->with([
    'a product no integer holds' => ['1000000', 999_999_999_999],
    'a quantity no integer holds' => ['1e30', 0],
])->throws(ValidationException::class);

it('answers a bill over the API that is too large to work out with a 422', function () {
    $vendor = Contact::create(['display_name' => 'Builder', 'is_vendor' => true]);
    $account = Account::query()->where('type', 'expense')->firstOrFail();

    $this->postJson('/api/v1/bills', [
        'contact_id' => $vendor->id, 'bill_date' => '2026-05-01',
        'lines' => [['account_id' => $account->id, 'description' => 'Bridge', 'quantity' => 1000000, 'unit_price_cents' => 999999999999]],
    ], ['Authorization' => 'Bearer '.CompanyApiKey::mint($this->company, 'Test')['plaintext']])->assertStatus(422)->assertJsonPath('errors.lines.0', $this->tooMuch);
});
