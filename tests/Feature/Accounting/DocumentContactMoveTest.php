<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Banking\SaveCheque;
use App\Actions\Contacts\SaveContact;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\RecordCustomerRefund;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Enums\ItemType;
use App\Enums\RefundMethod;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\VendorCredit;
use App\Services\Currency\ExchangeRateService;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * A document's customer or vendor can be corrected after it is saved, but not
 * while somebody else's money has paid it, nor to a contact in another currency:
 * what they owe is counted, and paid, in their own.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.40', CarbonImmutable::parse('2026-01-01'));

    $contact = fn (string $name, string $role, ?string $currency = null): Contact => Contact::create(['display_name' => $name, $role => true, 'currency_code' => $currency]);
    $this->customer = $contact('First Customer', 'is_customer');
    $this->otherCustomer = $contact('Second Customer', 'is_customer');
    $this->usCustomer = $contact('US Customer', 'is_customer', 'USD');
    $this->vendor = $contact('First Vendor', 'is_vendor');
    $this->otherVendor = $contact('Second Vendor', 'is_vendor');
    $this->usVendor = $contact('US Vendor', 'is_vendor', 'USD');

    $first = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->whereNull('currency_code')->orderBy('code')->firstOrFail();
    $this->income = $first(AccountSubtype::Income);
    $this->expense = $first(AccountSubtype::Expense);
    $this->bank = $first(AccountSubtype::Bank);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** The fields of a 100.00 document for a contact: what every one of them needs. */
function contactMoveData(Contact $contact, array $extra = []): array
{
    $sale = $contact->is_customer;

    return [
        'contact_id' => $contact->id,
        'invoice_date' => '2026-03-01', 'due_date' => '2026-03-31', 'bill_date' => '2026-03-01',
        'credit_memo_date' => '2026-03-01', 'vendor_credit_date' => '2026-03-01', 'receipt_date' => '2026-03-01', 'payment_date' => '2026-03-01',
        'deposit_to_account_id' => test()->bank->id, 'paid_from_account_id' => test()->bank->id, 'amount_cents' => 100_00,
        'lines' => [['account_id' => ($sale ? test()->income : test()->expense)->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 100_00]],
        ...$extra,
    ];
}

function contactMoveInvoice(Contact $customer, array $extra = []): Invoice
{
    $invoice = app(SaveInvoice::class)->handle(contactMoveData($customer, $extra));
    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

function contactMoveBill(Contact $vendor): Bill
{
    $bill = app(SaveBill::class)->handle(contactMoveData($vendor));
    app(BillPoster::class)->post($bill->fresh());

    return $bill->fresh();
}

function contactMoveReceipt(Contact $customer, array $applications = []): CustomerReceipt
{
    $receipt = app(SaveReceipt::class)->handle(contactMoveData($customer, ['applications' => $applications]));
    app(ReceiptPoster::class)->post($receipt);

    return $receipt->fresh();
}

/** Why a save refuses the contact, or null when it doesn't. */
function contactMoveRefusal(Closure $save): ?string
{
    try {
        $save();
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['contact_id']);

        return $e->errors()['contact_id'][0];
    }

    return null;
}

it('keeps a paid invoice with the customer whose payments paid it', function () {
    $invoice = contactMoveInvoice($this->customer);
    $first = contactMoveReceipt($this->customer, [['invoice_id' => $invoice->id, 'amount_cents' => 60_00]]);
    $second = contactMoveReceipt($this->customer, [['invoice_id' => $invoice->id, 'amount_cents' => 40_00]]);
    $move = fn () => app(SaveInvoice::class)->handle(contactMoveData($this->otherCustomer), $invoice->fresh());

    expect(contactMoveRefusal($move))->toBe("This invoice has payments applied to it ({$first->receipt_no}, {$second->receipt_no}), so it can't move to another customer. Take it off each payment first.")
        ->and($invoice->fresh()->contact_id)->toBe($this->customer->id);

    // Everything else on it can still change.
    $saved = app(SaveInvoice::class)->handle(contactMoveData($this->customer, ['memo' => 'Corrected']), $invoice->fresh());
    app(InvoicePoster::class)->repost($saved);
    expect($saved->fresh()->memo)->toBe('Corrected')->and($saved->fresh()->status)->toBe(InvoiceStatus::Paid);

    // One payment voided, the other taken off: nothing holds it any more.
    app(ReceiptPoster::class)->void($first);
    expect(contactMoveRefusal($move))->toContain("({$second->receipt_no})");
    app(ReceiptPoster::class)->repost(app(SaveReceipt::class)->handle(contactMoveData($this->customer), $second->fresh()));
    app(InvoicePoster::class)->repost($move());

    expect($invoice->fresh()->contact_id)->toBe($this->otherCustomer->id)
        ->and($this->otherCustomer->fresh()->ar_balance_cents)->toBe(100_00)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(-100_00);
});

it('keeps a paid bill with the vendor who was paid', function () {
    $bill = contactMoveBill($this->vendor);
    $payment = app(SaveBillPayment::class)->handle(contactMoveData($this->vendor, ['applications' => [['bill_id' => $bill->id, 'amount_cents' => 100_00]]]));
    app(BillPaymentPoster::class)->post($payment);
    $move = fn () => app(SaveBill::class)->handle(contactMoveData($this->otherVendor), $bill->fresh());

    expect(contactMoveRefusal($move))->toBe("This bill has payments applied to it ({$payment->payment_no}), so it can't move to another payee. Take it off each payment first.")
        ->and($bill->fresh()->contact_id)->toBe($this->vendor->id);

    app(BillPaymentPoster::class)->void($payment->fresh());
    app(BillPoster::class)->repost($move()->fresh());
    expect($bill->fresh()->contact_id)->toBe($this->otherVendor->id)
        ->and($this->vendor->fresh()->ap_balance_cents)->toBe(0)
        ->and($this->otherVendor->fresh()->ap_balance_cents)->toBe(100_00);
});

it('moves an invoice together with the payment taken on it', function () {
    $item = Item::create(['name' => 'Debit card', 'type' => ItemType::Payment, 'deposit_account_id' => $this->bank->id, 'is_active' => true]);
    $lines = [...contactMoveData($this->customer)['lines'], ['item_id' => $item->id, 'account_id' => $this->bank->id, 'description' => 'Paid today', 'quantity' => '1', 'unit_price_cents' => 100_00]];
    $invoice = contactMoveInvoice($this->customer, ['lines' => $lines]);
    expect($invoice->status)->toBe(InvoiceStatus::Paid);

    app(InvoicePoster::class)->repost(app(SaveInvoice::class)->handle(contactMoveData($this->otherCustomer, ['lines' => $lines]), $invoice));

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and(CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->sole()->contact_id)->toBe($this->otherCustomer->id)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0)
        ->and($this->otherCustomer->fresh()->ar_balance_cents)->toBe(0);
});

it('keeps a document with a contact in its own currency', function (string $action, string $class, string $role, bool $post) {
    $poster = [
        Invoice::class => InvoicePoster::class, Bill::class => BillPoster::class,
        CreditMemo::class => CreditMemoPoster::class, VendorCredit::class => VendorCreditPoster::class,
        CustomerReceipt::class => ReceiptPoster::class, BillPayment::class => BillPaymentPoster::class,
    ][$class];
    [$home, $otherHome, $us] = $role === 'customer'
        ? [$this->customer, $this->otherCustomer, $this->usCustomer]
        : [$this->vendor, $this->otherVendor, $this->usVendor];

    $save = fn (Contact $contact, ?Model $document = null): Model => app($action)->handle(contactMoveData($contact), $document);
    $create = function (Contact $contact) use ($save, $poster, $post): Model {
        $document = $save($contact)->fresh();
        $post && app($poster)->post($document);

        return $document->fresh();
    };

    $inHome = $create($home);
    expect(contactMoveRefusal(fn () => $save($us, $inHome->fresh())))
        ->toBe("{$us->display_name} uses USD and this is in CAD, so it can't move to them. Choose someone who uses CAD, or enter it again for {$us->display_name}.")
        ->and($inHome->fresh()->contact_id)->toBe($home->id);

    $inUsd = $create($us);
    expect($inUsd->currency_code)->toBe('USD')
        ->and(contactMoveRefusal(fn () => $save($home, $inUsd->fresh())))->toContain('uses CAD and this is in USD')
        ->and($inUsd->fresh()->contact_id)->toBe($us->id);

    // To somebody in the same currency it moves as before.
    $moved = $save($otherHome, $inHome->fresh());
    $post && app($poster)->repost($moved->fresh());
    expect($inHome->fresh()->contact_id)->toBe($otherHome->id);

    // One an earlier version moved across can still be saved as it is, and moved back.
    $inUsd->forceFill(['contact_id' => $home->id])->save();
    expect(contactMoveRefusal(fn () => $save($home, $inUsd->fresh())))->toBeNull()
        ->and(contactMoveRefusal(fn () => $save($us, $inUsd->fresh())))->toBeNull()
        ->and($inUsd->fresh()->contact_id)->toBe($us->id);
})->with([
    'invoice' => [SaveInvoice::class, Invoice::class, 'customer'],
    'bill' => [SaveBill::class, Bill::class, 'vendor'],
    'credit memo' => [SaveCreditMemo::class, CreditMemo::class, 'customer'],
    'vendor credit' => [SaveVendorCredit::class, VendorCredit::class, 'vendor'],
    'customer payment' => [SaveReceipt::class, CustomerReceipt::class, 'customer'],
    'bill payment' => [SaveBillPayment::class, BillPayment::class, 'vendor'],
])->with(['posted' => [true], 'draft' => [false]]);

it('lets a sales receipt move to a customer in another currency, which owes nothing', function () {
    $receipt = app(SaveSalesReceipt::class)->handle(contactMoveData($this->customer));

    expect(contactMoveRefusal(fn () => app(SaveSalesReceipt::class)->handle(contactMoveData($this->usCustomer), $receipt)))->toBeNull()
        ->and($receipt->fresh()->contact_id)->toBe($this->usCustomer->id)
        ->and($receipt->fresh()->currency_code)->toBeNull();
});

it('keeps the currency of a contact who has a credit memo or a vendor credit', function (string $action, string $contact, string $role) {
    app($action)->handle(contactMoveData($this->{$contact}));

    app(SaveContact::class)->handle(['display_name' => 'Renamed', 'currency_code' => 'USD'], $role, $this->{$contact}->fresh());

    expect($this->{$contact}->fresh()->display_name)->toBe('Renamed')
        ->and($this->{$contact}->fresh()->currency_code)->toBeNull();
})->with([
    'credit memo' => [SaveCreditMemo::class, 'customer', 'is_customer'],
    'vendor credit' => [SaveVendorCredit::class, 'vendor', 'is_vendor'],
]);

it('keeps a refund cheque on the customer whose credit it pays back', function () {
    $memo = app(SaveCreditMemo::class)->handle(contactMoveData($this->customer));
    app(CreditMemoPoster::class)->post($memo);
    $cheque = app(RecordCustomerRefund::class)->handle($memo->fresh(), ['method' => RefundMethod::Cheque, 'amount_cents' => 100_00, 'refund_date' => '2026-03-02', 'bank_account_id' => $this->bank->id]);
    app(ChequePoster::class)->post($cheque);

    $ar = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->whereNull('currency_code')->firstOrFail();
    $data = fn (Contact $payee, Contact $owedTo): array => [
        'bank_account_id' => $this->bank->id, 'cheque_no' => $cheque->fresh()->cheque_no, 'cheque_date' => '2026-03-02', 'payee_contact_id' => $payee->id,
        'lines' => [['account_id' => $ar->id, 'contact_id' => $owedTo->id, 'amount_cents' => 100_00]],
    ];
    $save = function (array $data) use ($cheque): void {
        app(ChequePoster::class)->repost(app(SaveCheque::class)->handle($data, $cheque->fresh()));
    };

    expect(fn () => $save($data($this->customer, $this->otherCustomer)))
        ->toThrow(PostingValidationException::class, 'First Customer')
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0);

    // It can be made out to somebody else.
    $save($data($this->otherCustomer, $this->customer));
    expect($cheque->fresh()->payee_contact_id)->toBe($this->otherCustomer->id)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0)
        ->and($this->otherCustomer->fresh()->ar_balance_cents)->toBe(0);
});

it('answers an API request with the field that is wrong', function (string $path, string $contact, string $other, string $us) {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $headers = ['Authorization' => 'Bearer '.$plain];
    $payload = fn (string $contact, array $extra = []): array => array_intersect_key(contactMoveData($this->{$contact}, $extra), array_flip([
        'contact_id', 'lines', 'applications',
        ...['invoices' => ['invoice_date', 'due_date'], 'bills' => ['bill_date'], 'receipts' => ['receipt_date', 'amount_cents', 'deposit_to_account_id'], 'bill-payments' => ['payment_date', 'amount_cents', 'paid_from_account_id']][$path],
    ]));
    if (in_array($path, ['receipts', 'bill-payments'], true)) {
        $payload = fn (string $contact, array $extra = []): array => array_diff_key($payload($contact, $extra), ['lines' => 1]);
    }
    app()->forgetInstance('current_company');

    $id = $this->postJson("/api/v1/{$path}", $payload($contact), $headers)->assertCreated()->json('data.id');

    $refused = $this->putJson("/api/v1/{$path}/{$id}", $payload($us), $headers);
    $refused->assertUnprocessable()->assertJsonValidationErrors(['contact_id' => 'uses USD']);
    expect($refused->json('type'))->toEndWith('/validation-failed');

    if ($path === 'invoices') {
        $this->postJson('/api/v1/receipts', contactMoveData($this->{$contact}, ['applications' => [['invoice_id' => $id, 'amount_cents' => 100_00]]]), $headers)->assertCreated();
        $refused = $this->putJson("/api/v1/{$path}/{$id}", $payload($other), $headers);
        $refused->assertUnprocessable()->assertJsonValidationErrors(['contact_id' => 'has payments applied to it']);
        expect($refused->json('type'))->toEndWith('/validation-failed');
    }
})->with([
    'invoice' => ['invoices', 'customer', 'otherCustomer', 'usCustomer'],
    'bill' => ['bills', 'vendor', 'otherVendor', 'usVendor'],
    'customer payment' => ['receipts', 'customer', 'otherCustomer', 'usCustomer'],
    'bill payment' => ['bill-payments', 'vendor', 'otherVendor', 'usVendor'],
]);

it('shows the reason under the customer or vendor on the form', function (string $page, string $parameter, string $save, string $contact, string $us, Model $document) {
    $this->actingAs(actAsCompanyOwner($this->company));
    $record = $document;

    Livewire::test("pages::{$page}.form", ['company' => $this->company, $parameter => $record])
        ->call('selectContact', $this->{$us}->id)
        ->call($save)
        ->assertHasErrors('contact_id')
        ->assertSee('uses USD');

    expect($record->fresh()->contact_id)->toBe($this->{$contact}->id);
})->with([
    'invoice' => ['invoices', 'invoice', 'postInvoice', 'customer', 'usCustomer', fn (): Model => contactMoveInvoice(test()->customer)],
    'draft invoice' => ['invoices', 'invoice', 'saveDraft', 'customer', 'usCustomer', fn (): Model => app(SaveInvoice::class)->handle(contactMoveData(test()->customer))],
    'bill' => ['bills', 'bill', 'postBill', 'vendor', 'usVendor', fn (): Model => contactMoveBill(test()->vendor)],
    'credit memo' => ['credit-memos', 'credit_memo', 'postCreditMemo', 'customer', 'usCustomer', fn (): Model => app(SaveCreditMemo::class)->handle(contactMoveData(test()->customer))],
    'vendor credit' => ['vendor-credits', 'vendor_credit', 'postVendorCredit', 'vendor', 'usVendor', fn (): Model => app(SaveVendorCredit::class)->handle(contactMoveData(test()->vendor))],
    'customer payment' => ['receipts', 'receipt', 'save', 'customer', 'usCustomer', fn (): Model => contactMoveReceipt(test()->customer)],
]);

it('shows the reason under the vendor when a bill payment can\'t move', function () {
    $this->actingAs(actAsCompanyOwner($this->company));
    $payment = app(SaveBillPayment::class)->handle(contactMoveData($this->vendor));
    app(BillPaymentPoster::class)->post($payment);
    contactMoveBill($this->usVendor);

    Livewire::test('pages::bill-payments.form', ['company' => $this->company, 'payment' => $payment->fresh()])
        ->set('contact_id', $this->usVendor->id)
        ->set('applyTable.0.apply', '100.00')
        ->call('save')
        ->assertHasErrors('contact_id')
        ->assertSee('uses USD');

    expect($payment->fresh()->contact_id)->toBe($this->vendor->id);
});
