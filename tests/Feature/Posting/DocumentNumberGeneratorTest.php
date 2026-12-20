<?php

use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Posting\DocumentNumberGenerator;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->generator = app(DocumentNumberGenerator::class);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** Create an invoice with the given number; later rows get higher ids. */
function dngMakeInvoice(string $number): Invoice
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

function dngNextInvoiceNo(): string
{
    return test()->generator->next(test()->company, Invoice::class, 'invoice_no', 'INV');
}

it('uses the default prefix when no documents exist', function () {
    expect(dngNextInvoiceNo())->toBe('INV-000001');
});

it('continues the machine default sequence', function () {
    dngMakeInvoice('INV-000001');

    expect(dngNextInvoiceNo())->toBe('INV-000002');
});

it('continues a user-adopted custom format', function (string $last, string $expected) {
    dngMakeInvoice($last);

    expect(dngNextInvoiceNo())->toBe($expected);
})->with([
    ['27/001', '27/002'],
    ['2027-099', '2027-100'],
    ['INV-2027-009', 'INV-2027-010'],
    ['1001', '1002'],
    ['27/999', '27/1000'],
]);

it('falls back to the default numbering when the next number would not fit or cannot be counted', function (string $last) {
    dngMakeInvoice('INV-000041');
    dngMakeInvoice($last);

    expect(dngNextInvoiceNo())->toBe('INV-000042');
})->with([
    'the column is full (40 characters)' => [str_repeat('A', 37).'999'],
    'more digits than an integer holds' => ['ORDER '.str_repeat('9', 25)],
    'the same, behind our own prefix' => ['INV-'.str_repeat('9', 25)],
]);

it('continues the most recent format when the user switches mid-stream', function () {
    dngMakeInvoice('INV-000005');
    dngMakeInvoice('27/001');

    expect(dngNextInvoiceNo())->toBe('27/002');
});

it('keeps BILL and REIM as separate sequences', function () {
    $vendor = Contact::factory()->vendor()->create();
    Bill::create([
        'contact_id' => $vendor->id,
        'bill_type' => BillType::Vendor,
        'bill_no' => 'BILL-000001',
        'bill_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(),
    ]);

    // A machine-format BILL number must not bleed into the REIM sequence.
    expect($this->generator->next($this->company, Bill::class, 'bill_no', 'REIM'))
        ->toBe('REIM-000001');
});

it('skips a number the last-by-id row would have collided with', function () {
    // A common shape: an imported back catalogue whose newest
    // row by id is NOT the highest number. Naively incrementing it lands on a
    // number that already exists and trips the unique index.
    dngMakeInvoice('INV 27/10052');
    dngMakeInvoice('INV 27/10020');
    dngMakeInvoice('INV 27/10019');

    expect(dngNextInvoiceNo())->toBe('INV 27/10053');
});

it('never hands back a number that is already taken', function () {
    dngMakeInvoice('27/001');
    dngMakeInvoice('27/002');
    dngMakeInvoice('27/003');

    // The newest row by id is 27/003, but 27/002 and 27/001 exist too.
    expect(dngNextInvoiceNo())->toBe('27/004');
});

it('only continues numbers of the same shape', function () {
    dngMakeInvoice('INV 27/10052');
    dngMakeInvoice('REF-9000');
    dngMakeInvoice('INV 27/10019');

    // 'REF-9000' shares no stem with 'INV 27/…', so it must not raise the run.
    expect(dngNextInvoiceNo())->toBe('INV 27/10053');
});

it('ignores another company\'s numbers when continuing a sequence', function () {
    // BelongsToCompany forces company_id from the bound company on create, so
    // the other tenant's row has to be written under its own binding.
    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    dngMakeInvoice('27/900');
    app()->instance('current_company', $this->company);

    dngMakeInvoice('27/001');

    expect(dngNextInvoiceNo())->toBe('27/002');
});

it('increments the trailing digit run while preserving format', function (string $value, ?string $expected) {
    expect(DocumentNumberGenerator::incrementFormat($value))->toBe($expected);
})->with([
    ['27/001', '27/002'],
    ['INV-2027-009', 'INV-2027-010'],
    ['1001', '1002'],
    ['99', '100'],
    ['A-100', 'A-101'],
    ['VOID', null],
    ['', null],
]);
