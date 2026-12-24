<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\ReceiptPoster;
use Livewire\Livewire;

/*
 * Receive payment and Pay bills count what a saved payment already pays as
 * still open while it is being edited. The credit they show has to be worked
 * out without that payment too, or the payment itself reads as credit.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function editedPaymentContact(string $side, ?string $currency): Contact
{
    return Contact::create(['display_name' => 'Payee', $side === 'customer' ? 'is_customer' : 'is_vendor' => true, 'currency_code' => $currency]);
}

/** An invoice or bill of $cents, in the contact's own currency at $rate. */
function editedPaymentDocument(string $side, Contact $contact, int $cents, string $rate): int
{
    if ($contact->currency_code === null) {
        // Null currency and a rate of 1 is a home-currency document.
        $rate = '1';
    }

    return $side === 'customer'
        ? paymentRateForeignInvoice($contact, $cents, $rate)->id
        : paymentRateForeignBill($contact, $cents, $rate)->id;
}

/** @param  array<int, int>  $applied  document id => cents */
function editedPayment(string $side, Contact $contact, int $cents, array $applied, ?string $rate = null, bool $post = true): CustomerReceipt|BillPayment
{
    $data = [
        'contact_id' => $contact->id,
        'amount_cents' => $cents,
        ...($rate !== null ? ['fx_rate' => $rate] : []),
        'applications' => array_map(
            fn (int $id, int $amount): array => [$side === 'customer' ? 'invoice_id' : 'bill_id' => $id, 'amount_cents' => $amount],
            array_keys($applied), $applied,
        ),
    ];

    if ($side === 'customer') {
        $payment = app(SaveReceipt::class)->handle([...$data, 'receipt_date' => '2026-04-01', 'deposit_to_account_id' => test()->bank->id]);
    } else {
        $payment = app(SaveBillPayment::class)->handle([...$data, 'payment_date' => '2026-04-01', 'paid_from_account_id' => test()->bank->id]);
    }

    if ($post) {
        app($side === 'customer' ? ReceiptPoster::class : BillPaymentPoster::class)->post($payment);
    }

    return $payment->fresh();
}

/** The credit and net the form shows, for a new payment or the one being edited. */
function creditShown(string $side, Contact $contact, CustomerReceipt|BillPayment|null $editing = null): ?array
{
    $page = $side === 'customer'
        ? Livewire::test('pages::receipts.form', array_filter(['company' => test()->company, 'receipt' => $editing]))
        : Livewire::test('pages::bill-payments.form', array_filter(['company' => test()->company, 'payment' => $editing]));

    if ($editing === null) {
        $side === 'customer' ? $page->call('selectContact', $contact->id) : $page->set('contact_id', $contact->id);
    }

    $summary = $page->instance()->creditSummary;

    return $summary === null ? null : [$summary['credit'], $summary['net']];
}

dataset('sides and currencies', [
    'customer, CAD' => ['customer', null, null],
    'vendor, CAD' => ['vendor', null, null],
    'customer, USD' => ['customer', 'USD', '1.35'],
    'vendor, USD' => ['vendor', 'USD', '1.35'],
]);

it('does not take the payment being edited for credit', function (string $side, ?string $currency, ?string $rate) {
    $contact = editedPaymentContact($side, $currency);
    $document = editedPaymentDocument($side, $contact, 100_000, '1.45');
    $part = editedPayment($side, $contact, 40_000, [$document => 40_000], $rate);
    $rest = editedPayment($side, $contact, 60_000, [$document => 60_000], $rate);

    expect(creditShown($side, $contact, $part))->toBeNull()
        ->and(creditShown($side, $contact, $rest))->toBeNull()
        ->and(creditShown($side, $contact))->toBeNull();
})->with('sides and currencies');

it('still shows the credit another payment left', function (string $side, ?string $currency, ?string $rate) {
    $contact = editedPaymentContact($side, $currency);
    $document = editedPaymentDocument($side, $contact, 100_000, '1.40');
    // 100.00 on account, then a payment that applies 400.00 of its 450.00.
    editedPayment($side, $contact, 10_000, [], $currency === null ? null : '1.40');
    $edited = editedPayment($side, $contact, 45_000, [$document => 40_000], $currency === null ? null : '1.40');

    $home = fn (int $cents): int => $currency === null ? $cents : (int) ($cents * 14 / 10);

    // While it is edited, only the other payment's 100.00 is credit against the whole document.
    expect(creditShown($side, $contact, $edited))->toBe([$home(10_000), $home(90_000)])
        // A new payment sees what both left, against what is still open.
        ->and(creditShown($side, $contact))->toBe([$home(15_000), $home(45_000)]);
})->with('sides and currencies');

it('shows the same credit for a draft payment, and once it is voided', function (string $side) {
    $contact = editedPaymentContact($side, null);
    $document = editedPaymentDocument($side, $contact, 100_000, '1');
    editedPayment($side, $contact, 10_000, []);
    $draft = editedPayment($side, $contact, 40_000, [$document => 40_000], post: false);

    expect(creditShown($side, $contact, $draft))->toBe([10_000, 90_000]);

    $poster = app($side === 'customer' ? ReceiptPoster::class : BillPaymentPoster::class);
    $poster->post($draft);
    $poster->void($draft->fresh());

    expect(creditShown($side, $contact))->toBe([10_000, 90_000]);
})->with(['customer', 'vendor']);

it('finds no stray cent of credit on a foreign document paid in parts', function (string $side) {
    $contact = editedPaymentContact($side, 'USD');
    $document = editedPaymentDocument($side, $contact, 30, '1.35');
    // At 1.35 the three parts clear 14, 13 and 14 cents of the 41 owed.
    $parts = array_map(fn (): CustomerReceipt|BillPayment => editedPayment($side, $contact, 10, [$document => 10], '1.35'), range(1, 3));

    foreach ($parts as $part) {
        expect(creditShown($side, $contact, $part))->toBeNull();
    }
})->with(['customer', 'vendor']);

it('leaves the refund of a payment out with the payment', function () {
    $contact = editedPaymentContact('customer', null);
    $invoice = editedPaymentDocument('customer', $contact, 100_000, '1');
    editedPayment('customer', $contact, 10_000, []);
    $edited = editedPayment('customer', $contact, 45_000, [$invoice => 40_000]);

    $refund = CustomerReceipt::create([
        'contact_id' => $contact->id, 'refunded_receipt_id' => $edited->id, 'receipt_no' => 'REF-1',
        'receipt_date' => '2026-04-02', 'deposit_to_account_id' => $this->bank->id, 'amount_cents' => -5_000,
    ]);
    app(ReceiptPoster::class)->post($refund);
    expect(creditShown('customer', $contact, $edited->fresh()))->toBe([10_000, 90_000]);

    app(ReceiptPoster::class)->void($refund->fresh());
    expect(creditShown('customer', $contact, $edited->fresh()))->toBe([10_000, 90_000]);
});
