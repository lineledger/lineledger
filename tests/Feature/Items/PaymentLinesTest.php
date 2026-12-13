<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Enums\ItemType;
use App\Enums\ReceiptStatus;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\PaymentMethod;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->user = actAsCompanyOwner($this->company);

    $this->customer = Contact::factory()->customer()->create();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->method = PaymentMethod::query()->firstOrFail();
    $this->deposit = Item::factory()->create([
        'name' => 'Deposit received', 'type' => ItemType::Payment, 'income_account_id' => null,
        'deposit_account_id' => $this->uf->id, 'payment_method_id' => $this->method->id, 'default_price_cents' => 0,
    ]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function invoiceWithPayment(int $paymentCents, int $saleCents = 10000): Invoice
{
    return app(SaveInvoice::class)->handle([
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => test()->income->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => $saleCents],
            ['item_id' => test()->deposit->id, 'unit_price_cents' => $paymentCents],
        ],
    ]);
}

it('keeps a payment line out of the invoice total', function () {
    $invoice = invoiceWithPayment(4000);

    $payment = $invoice->lines()->where('line_type', 'payment')->firstOrFail();

    expect($invoice->total_cents)->toBe(10000)
        ->and($payment)->account_id->toBe($this->uf->id)->unit_price_cents->toBe(4000)->line_total_cents->toBe(0);
});

it('records the payment line as a customer payment applied to the invoice when it posts', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);

    $receipt = CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->firstOrFail();

    expect($receipt)
        ->status->toBe(ReceiptStatus::Posted)
        ->amount_cents->toBe(4000)
        ->deposit_to_account_id->toBe($this->uf->id)
        ->payment_method_id->toBe($this->method->id)
        ->payment_item_id->toBe($this->deposit->id)
        ->reference->toBe($invoice->invoice_no);

    expect($invoice->fresh())
        ->amount_paid_cents->toBe(4000)
        ->status->toBe(InvoiceStatus::Partial)
        ->and($invoice->fresh()->balanceCents())->toBe(6000);
});

it('marks the invoice paid when the payment line covers it', function () {
    $invoice = invoiceWithPayment(10000);
    app(InvoicePoster::class)->post($invoice);

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('refuses a payment line larger than the invoice', function () {
    $invoice = invoiceWithPayment(12000);

    app(InvoicePoster::class)->post($invoice);
})->throws(PostingValidationException::class);

it('offers the payment on the deposit form', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);
    $receipt = CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->firstOrFail();

    $component = Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->set('bank_account_id', $this->bank->id);

    expect(collect($component->get('availableReceipts'))->firstWhere('receipt_id', $receipt->id))->not->toBeNull();
});

it('updates the payment when the posted invoice is edited, and voids it when the line goes', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);
    $receipt = CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->firstOrFail();

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 10000],
            ['item_id' => $this->deposit->id, 'unit_price_cents' => 2500],
        ],
    ], $invoice->fresh());
    app(InvoicePoster::class)->repost($invoice);

    expect($receipt->fresh()->amount_cents)->toBe(2500)
        ->and($invoice->fresh()->amount_paid_cents)->toBe(2500);

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 10000]],
    ], $invoice->fresh());
    app(InvoicePoster::class)->repost($invoice);

    expect($receipt->fresh()->status)->toBe(ReceiptStatus::Void)
        ->and($invoice->fresh())->amount_paid_cents->toBe(0)->status->toBe(InvoiceStatus::Posted);
});

it('lets the invoice total drop to the new payment amount in the same edit', function () {
    $invoice = invoiceWithPayment(8000);
    app(InvoicePoster::class)->post($invoice);

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 5000],
            ['item_id' => $this->deposit->id, 'unit_price_cents' => 5000],
        ],
    ], $invoice->fresh());
    app(InvoicePoster::class)->repost($invoice);

    expect($invoice->fresh())->amount_paid_cents->toBe(5000)->status->toBe(InvoiceStatus::Paid);
});

it('voids the payment with the invoice', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);

    app(InvoicePoster::class)->void($invoice->fresh());

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Void)
        ->and(CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->first()->status)->toBe(ReceiptStatus::Void);
});

it('refuses to change or void a payment that is on a deposit', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);

    Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->set('bank_account_id', $this->bank->id)
        ->call('toggleAllReceipts')
        ->call('save')
        ->assertHasNoErrors();
    expect(Deposit::query()->count())->toBe(1);

    expect(fn () => app(InvoicePoster::class)->void($invoice->fresh()))
        ->toThrow(PostingValidationException::class);

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-06-01',
        'lines' => [
            ['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 10000],
            ['item_id' => $this->deposit->id, 'unit_price_cents' => 3000],
        ],
    ], $invoice->fresh());

    expect(fn () => app(InvoicePoster::class)->repost($invoice))->toThrow(PostingValidationException::class);
});

it('deletes the payment along with the invoice', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);
    $receiptId = CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->value('id');

    app(TransactionDeleter::class)->delete($invoice->fresh());

    expect(Invoice::query()->find($invoice->id))->toBeNull()
        ->and(CustomerReceipt::withTrashed()->find($receiptId))->toBeNull();
});

it('takes a payment line on the invoice form and shows the balance due', function () {
    Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->set('contact_id', $this->customer->id)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.unit_price', '100.00')
        ->call('addLine')
        ->set('lines.1.item_id', $this->deposit->id)
        ->assertSet('lines.1.line_type', 'payment')
        ->set('lines.1.unit_price', '30.00')
        ->assertSet('lines.1.amount', -3000)
        ->assertSeeHtml('data-test="invoice-balance-due"')
        ->call('postInvoice')
        ->assertHasNoErrors();

    expect(Invoice::firstOrFail()->amount_paid_cents)->toBe(3000);
});

it('refuses to edit a payment taken on an invoice from the payment form', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);
    $receipt = CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->firstOrFail();

    $this->get(route('receipts.edit', ['company' => $this->company->slug, 'receipt' => $receipt->id]))
        ->assertRedirect(route('invoices.show', ['company' => $this->company->slug, 'invoice' => $invoice->id]));
});

it('refuses to change, void or delete an invoice’s own payment directly', function () {
    $invoice = invoiceWithPayment(4000);
    app(InvoicePoster::class)->post($invoice);
    $receipt = CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->firstOrFail();

    expect(fn () => app(SaveReceipt::class)->handle([
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-06-01',
        'deposit_to_account_id' => $this->uf->id,
        'amount_cents' => 1000,
        'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 1000]],
    ], $receipt))->toThrow(PostingValidationException::class);

    expect(fn () => app(ReceiptPoster::class)->void($receipt))
        ->toThrow(PostingValidationException::class);

    expect(fn () => app(TransactionDeleter::class)->delete($receipt->fresh()))
        ->toThrow(DeletionBlockedException::class);

    expect($receipt->fresh())->status->toBe(ReceiptStatus::Posted)->amount_cents->toBe(4000);
});

it('records a foreign-currency payment line in the invoice’s currency and rate', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();
    $usCustomer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $usCustomer->id,
        'invoice_date' => '2026-06-01',
        'currency_code' => 'USD',
        'fx_rate' => '1.35',
        'lines' => [
            ['account_id' => $this->income->id, 'description' => 'Export', 'quantity' => '1', 'unit_price_cents' => 100000],
            ['item_id' => $this->deposit->id, 'unit_price_cents' => 40000],
        ],
    ]);
    app(InvoicePoster::class)->post($invoice);

    $receipt = CustomerReceipt::query()->where('paid_on_invoice_id', $invoice->id)->firstOrFail();

    expect($receipt)
        ->currency_code->toBe('USD')
        ->amount_cents->toBe(40000)
        ->and((string) $receipt->fx_rate)->toStartWith('1.35')
        ->and($invoice->fresh())->amount_paid_cents->toBe(40000)->status->toBe(InvoiceStatus::Partial);
});
