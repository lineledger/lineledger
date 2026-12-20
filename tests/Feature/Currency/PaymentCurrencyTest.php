<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Portal\RecordStripePayment;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ItemType;
use App\Exceptions\Posting\PostingValidationException;
use App\Mcp\Tools\Write\ConfirmProposalTool;
use App\Mcp\Tools\Write\ProposeBillTool;
use App\Mcp\Tools\Write\ProposeInvoiceTool;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\BillPaymentApplication;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalLine;
use App\Models\McpWriteProposal;
use App\Models\ReceiptApplication;
use App\Services\Currency\ExchangeRateService;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Livewire\Livewire;

/*
 * 100.00 USD is not paid by 100.00 CAD. Money is only ever applied to a document in
 * its own currency. Earlier releases could leave a document in another currency than
 * its customer's or vendor's, whose payments are in theirs.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();
    app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.40', CarbonImmutable::parse('2026-01-01'));

    $contact = fn (string $name, string $role, ?string $currency = null): Contact => Contact::create(['display_name' => $name, $role => true, 'currency_code' => $currency]);
    $this->customer = $contact('Home Customer', 'is_customer');
    $this->usCustomer = $contact('US Customer', 'is_customer', 'USD');
    $this->vendor = $contact('Home Vendor', 'is_vendor');
    $this->usVendor = $contact('US Vendor', 'is_vendor', 'USD');

    $first = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->whereNull('currency_code')->orderBy('code')->firstOrFail();
    $this->income = $first(AccountSubtype::Income);
    $this->expense = $first(AccountSubtype::Expense);
    $this->bank = $first(AccountSubtype::Bank);
    $this->ar = $first(AccountSubtype::AccountsReceivable);
    $this->ap = $first(AccountSubtype::AccountsPayable);

    Livewire::actingAs(actAsCompanyOwner($this->company));
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** The fields of a 100.00 document for a contact: what every one of them needs. */
function paymentCurrencyData(Contact $contact, array $extra = []): array
{
    return [
        'contact_id' => $contact->id,
        'invoice_date' => '2026-03-01', 'due_date' => '2026-03-31', 'bill_date' => '2026-03-01',
        'credit_memo_date' => '2026-03-01', 'vendor_credit_date' => '2026-03-01', 'receipt_date' => '2026-03-01', 'payment_date' => '2026-03-01',
        'deposit_to_account_id' => test()->bank->id, 'paid_from_account_id' => test()->bank->id, 'amount_cents' => 100_00,
        'lines' => [['account_id' => ($contact->is_customer ? test()->income : test()->expense)->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 100_00]],
        ...$extra,
    ];
}

function paymentCurrencyInvoice(Contact $customer, array $extra = []): Invoice
{
    $invoice = app(SaveInvoice::class)->handle(paymentCurrencyData($customer, $extra));
    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

function paymentCurrencyBill(Contact $vendor, array $extra = []): Bill
{
    $bill = app(SaveBill::class)->handle(paymentCurrencyData($vendor, $extra));
    app(BillPoster::class)->post($bill->fresh());

    return $bill->fresh();
}

/** A document in USD under somebody who uses the home currency, as earlier releases could leave one. */
function paymentCurrencyMixed(Invoice|Bill $document, Contact $contact): Invoice|Bill
{
    $document->forceFill(['contact_id' => $contact->id])->saveQuietly();
    JournalLine::query()->where('journal_entry_id', $document->journal_entry_id)->whereNotNull('contact_id')->update(['contact_id' => $contact->id]);

    return $document->fresh();
}

function paymentCurrencyMixedInvoice(): Invoice
{
    return paymentCurrencyMixed(paymentCurrencyInvoice(test()->usCustomer), test()->customer);
}

function paymentCurrencyMixedBill(): Bill
{
    return paymentCurrencyMixed(paymentCurrencyBill(test()->usVendor), test()->vendor);
}

function paymentCurrencyInvoiceReason(Invoice $invoice): string
{
    return "Invoice {$invoice->invoice_no} is in USD and the payment is in CAD, so it can't be applied. Void the invoice and enter it again for a customer who uses USD.";
}

function paymentCurrencyBillReason(Bill $bill): string
{
    return "Bill {$bill->bill_no} is in USD and the payment is in CAD, so it can't be applied. Void the bill and enter it again for a vendor who uses USD.";
}

it('refuses to apply a payment to a document in another currency', function () {
    $invoice = paymentCurrencyMixedInvoice();
    $bill = paymentCurrencyMixedBill();

    expect(fn () => app(SaveReceipt::class)->handle(paymentCurrencyData($this->customer, ['applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_00]]])))
        ->toThrow(PostingValidationException::class, paymentCurrencyInvoiceReason($invoice))
        ->and(fn () => app(SaveBillPayment::class)->handle(paymentCurrencyData($this->vendor, ['applications' => [['bill_id' => $bill->id, 'amount_cents' => 100_00]]])))
        ->toThrow(PostingValidationException::class, paymentCurrencyBillReason($bill))
        ->and([CustomerReceipt::count(), BillPayment::count()])->toBe([0, 0]);

    // Nor when a payment saved earlier is changed to pay it.
    $receipt = app(SaveReceipt::class)->handle(paymentCurrencyData($this->customer));
    app(ReceiptPoster::class)->post($receipt);
    expect(fn () => app(SaveReceipt::class)->handle(paymentCurrencyData($this->customer, ['applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 1]]]), $receipt->fresh()))
        ->toThrow(PostingValidationException::class, paymentCurrencyInvoiceReason($invoice));

    // Or when a draft saved by an earlier release is posted.
    $draft = app(SaveReceipt::class)->handle(paymentCurrencyData($this->customer));
    ReceiptApplication::create(['customer_receipt_id' => $draft->id, 'invoice_id' => $invoice->id, 'amount_cents' => 100_00]);
    $draftPayment = app(SaveBillPayment::class)->handle(paymentCurrencyData($this->vendor));
    BillPaymentApplication::create(['bill_payment_id' => $draftPayment->id, 'bill_id' => $bill->id, 'amount_cents' => 100_00]);
    expect(fn () => app(ReceiptPoster::class)->post($draft->fresh()))->toThrow(PostingValidationException::class, paymentCurrencyInvoiceReason($invoice))
        ->and(fn () => app(BillPaymentPoster::class)->post($draftPayment->fresh()))->toThrow(PostingValidationException::class, paymentCurrencyBillReason($bill))
        ->and($invoice->fresh()->amount_paid_cents)->toBe(0)
        ->and($bill->fresh()->amount_paid_cents)->toBe(0);
});

it('says so the other way round, and for a reimbursement', function () {
    $invoice = paymentCurrencyMixed(paymentCurrencyInvoice($this->customer), $this->usCustomer);
    $employee = Contact::create(['display_name' => 'Pat', 'is_employee' => true]);
    $usEmployee = Contact::create(['display_name' => 'Sam', 'is_employee' => true, 'currency_code' => 'USD']);
    $reimbursement = paymentCurrencyMixed(paymentCurrencyBill($usEmployee, ['bill_type' => 'reimbursement']), $employee);

    expect(fn () => app(SaveReceipt::class)->handle(paymentCurrencyData($this->usCustomer, ['applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_00]]])))
        ->toThrow(PostingValidationException::class, "Invoice {$invoice->invoice_no} is in CAD and the payment is in USD, so it can't be applied. Void the invoice and enter it again for a customer who uses CAD.")
        ->and(fn () => app(SaveBillPayment::class)->handle(paymentCurrencyData($employee, ['payment_type' => 'reimbursement', 'applications' => [['bill_id' => $reimbursement->id, 'amount_cents' => 100_00]]])))
        ->toThrow(PostingValidationException::class, "Reimbursement {$reimbursement->bill_no} is in USD and the payment is in CAD, so it can't be applied. Void the reimbursement and enter it again in CAD.");
});

it('still takes a payment in the document\'s own currency', function () {
    $usdBank = app(SaveAccount::class)->handle(['code' => '1015', 'name' => 'USD Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']);
    $invoice = paymentCurrencyMixedInvoice();
    $bill = paymentCurrencyMixedBill();

    // As a line of a US dollar bank statement records them.
    $receipt = app(SaveReceipt::class)->handle(paymentCurrencyData($this->customer, ['currency_code' => 'USD', 'deposit_to_account_id' => $usdBank->id, 'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_00]]]));
    app(ReceiptPoster::class)->post($receipt);
    $payment = app(SaveBillPayment::class)->handle(paymentCurrencyData($this->vendor, ['currency_code' => 'usd', 'paid_from_account_id' => $usdBank->id, 'applications' => [['bill_id' => $bill->id, 'amount_cents' => 100_00]]]));
    app(BillPaymentPoster::class)->post($payment);

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($bill->fresh()->status)->toBe(BillStatus::Paid)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0)
        ->and($this->vendor->fresh()->ap_balance_cents)->toBe(0);

    // And an invoice's own Payment line is in the invoice's currency.
    $deposit = Item::create(['type' => ItemType::Payment, 'sku' => 'PAY', 'name' => 'Paid by card', 'deposit_account_id' => $usdBank->id, 'is_active' => true]);
    $withLine = paymentCurrencyMixedInvoice();
    $line = $withLine->lines()->sole();
    app(InvoicePoster::class)->repost(app(SaveInvoice::class)->handle(paymentCurrencyData($this->customer, ['lines' => [
        ['account_id' => $line->account_id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 100_00],
        ['item_id' => $deposit->id, 'quantity' => '1', 'unit_price_cents' => 100_00],
    ]]), $withLine));
    expect($withLine->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('keeps a payment an earlier release applied that way usable', function () {
    $invoice = paymentCurrencyMixedInvoice();
    $bill = paymentCurrencyMixedBill();
    $post = function () use ($invoice, $bill): array {
        $receipt = app(SaveReceipt::class)->handle(paymentCurrencyData($this->customer));
        app(ReceiptPoster::class)->post($receipt);
        ReceiptApplication::create(['customer_receipt_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount_cents' => 100_00]);
        $invoice->forceFill(['amount_paid_cents' => 100_00, 'status' => InvoiceStatus::Paid])->saveQuietly();
        $payment = app(SaveBillPayment::class)->handle(paymentCurrencyData($this->vendor));
        app(BillPaymentPoster::class)->post($payment);
        BillPaymentApplication::create(['bill_payment_id' => $payment->id, 'bill_id' => $bill->id, 'amount_cents' => 100_00]);
        $bill->forceFill(['amount_paid_cents' => 100_00, 'status' => BillStatus::Paid])->saveQuietly();

        return [$receipt->fresh(), $payment->fresh()];
    };
    [$receipt, $payment] = $post();

    $this->get(route('receipts.show', [$this->company, $receipt]))->assertOk();
    $this->get(route('bill-payments.show', [$this->company, $payment]))->assertOk();

    // It opens with what it pays, and something else on it can change.
    Livewire::test('pages::receipts.form', ['company' => $this->company, 'receipt' => $receipt])
        ->assertSet('applyTable.0.invoice_id', $invoice->id)->assertSet('applyTable.0.apply', '100.00')
        ->set('memo', 'Corrected')->call('save')->assertHasNoErrors();
    Livewire::test('pages::bill-payments.form', ['company' => $this->company, 'payment' => $payment])
        ->assertSet('applyTable.0.bill_id', $bill->id)->assertSet('applyTable.0.apply', '100.00')
        ->set('memo', 'Corrected')->call('save')->assertHasNoErrors();
    expect($receipt->fresh()->memo)->toBe('Corrected')->and($payment->fresh()->memo)->toBe('Corrected')
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)->and($bill->fresh()->status)->toBe(BillStatus::Paid);

    app(ReceiptPoster::class)->void($receipt->fresh());
    app(BillPaymentPoster::class)->void($payment->fresh());
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Posted)->and($bill->fresh()->status)->toBe(BillStatus::Posted);

    [$receipt, $payment] = $post();
    app(TransactionDeleter::class)->delete($receipt);
    app(TransactionDeleter::class)->delete($payment);
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Posted)->and($bill->fresh()->status)->toBe(BillStatus::Posted);
});

it('does not offer such an invoice on the payment form, and says why', function () {
    $mixed = paymentCurrencyMixedInvoice();
    $own = paymentCurrencyInvoice($this->customer);

    Livewire::test('pages::receipts.form', ['company' => $this->company])
        ->assertSee($own->invoice_no)->assertDontSee($mixed->invoice_no)
        ->call('selectContact', $this->customer->id)
        ->assertCount('applyTable', 1)->assertSet('applyTable.0.invoice_id', $own->id)
        ->assertSee(paymentCurrencyInvoiceReason($mixed));

    // Opened from the invoice itself, its amount isn't filled in as money received.
    Livewire::withQueryParams(['invoice' => $mixed->id])->test('pages::receipts.form', ['company' => $this->company])
        ->assertSet('contact_id', $this->customer->id)->assertSet('amount', '')
        ->assertSee(paymentCurrencyInvoiceReason($mixed));
});

it('does not offer such a bill to pay, alone or with others, and says why', function () {
    $mixed = paymentCurrencyMixedBill();
    $own = paymentCurrencyBill($this->vendor);
    $foreign = paymentCurrencyBill($this->usVendor);

    Livewire::withQueryParams(['bill' => $mixed->id])->test('pages::bill-payments.form', ['company' => $this->company])
        ->assertCount('applyTable', 1)->assertSet('applyTable.0.bill_id', $own->id)
        ->assertSee(paymentCurrencyBillReason($mixed));

    $batch = Livewire::test('pages::bill-payments.batch', ['company' => $this->company])
        ->assertCount('rows', 2)->assertSet('rows.0.bill_id', $own->id)->assertSet('rows.1.bill_id', $foreign->id)
        ->assertSee(paymentCurrencyBillReason($mixed));
    $batch->set('paid_from_account_id', $this->bank->id)->call('payInFull', 0)->call('payInFull', 1)->call('pay')->assertHasNoErrors();

    expect($own->fresh()->status)->toBe(BillStatus::Paid)->and($foreign->fresh()->status)->toBe(BillStatus::Paid)
        ->and($mixed->fresh()->status)->toBe(BillStatus::Posted);
});

it('answers 422 over the API, naming both currencies', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $headers = ['Authorization' => "Bearer {$plain}"];
    $invoice = paymentCurrencyMixedInvoice();
    $bill = paymentCurrencyMixedBill();

    $this->postJson('/api/v1/receipts', paymentCurrencyData($this->customer, ['applications' => [['invoice_id' => $invoice->id, 'amount_cents' => 100_00]]]), $headers)
        ->assertUnprocessable()->assertJsonPath('detail', paymentCurrencyInvoiceReason($invoice));
    $this->postJson('/api/v1/bill-payments', paymentCurrencyData($this->vendor, ['applications' => [['bill_id' => $bill->id, 'amount_cents' => 100_00]]]), $headers)
        ->assertUnprocessable()->assertJsonPath('detail', paymentCurrencyBillReason($bill));
});

it('leaves a customer\'s credit on account when a new invoice is in another currency', function () {
    $this->company->forceFill(['auto_apply_customer_credits' => true])->save();
    $receipt = app(SaveReceipt::class)->handle(paymentCurrencyData($this->customer));
    app(ReceiptPoster::class)->post($receipt);

    $draft = app(SaveInvoice::class)->handle(paymentCurrencyData($this->usCustomer));
    $draft->forceFill(['contact_id' => $this->customer->id])->saveQuietly();
    app(InvoicePoster::class)->post($draft->fresh());
    expect($draft->fresh()->amount_paid_cents)->toBe(0)->and(ReceiptApplication::count())->toBe(0);

    expect(paymentCurrencyInvoice($this->customer)->status)->toBe(InvoiceStatus::Paid);
});

it('records a card payment in full, and leaves an invoice in another currency out of it', function () {
    Notification::fake();
    $this->company->forceFill(['stripe_account_id' => 'acct_test123'])->save();
    $mixed = paymentCurrencyMixedInvoice();
    $own = paymentCurrencyInvoice($this->customer);

    $receipt = app(RecordStripePayment::class)->handle($this->company, 'pi_mixed', 200_00, 0, $this->customer->id, [$mixed->id, $own->id]);

    expect((int) $receipt->amount_cents)->toBe(200_00)->and($receipt->currency_code)->toBeNull()
        ->and($receipt->applications->pluck('amount_cents', 'invoice_id')->all())->toBe([$own->id => 100_00])
        ->and($mixed->fresh()->status)->toBe(InvoiceStatus::Posted);
});

/** Credit on account in the contact's own currency, or through the other currency's control account. */
function paymentCurrencyCredit(Contact $contact, string $currency): void
{
    $sale = (bool) $contact->is_customer;

    if ($currency === 'CAD') {
        $sale
            ? app(CreditMemoPoster::class)->post(app(SaveCreditMemo::class)->handle(paymentCurrencyData($contact)))
            : app(VendorCreditPoster::class)->post(app(SaveVendorCredit::class)->handle(paymentCurrencyData($contact))->fresh());

        return;
    }

    $control = Account::query()->where('subtype', ($sale ? AccountSubtype::AccountsReceivable : AccountSubtype::AccountsPayable)->value)->where('currency_code', 'USD')->firstOrFail();
    $side = fn (bool $debit, int $cents): array => ['debit_cents' => $debit ? $cents : 0, 'credit_cents' => $debit ? 0 : $cents];
    $entry = app(SaveJournalEntry::class)->handle(['entry_date' => '2026-03-02', 'memo' => 'Write off', 'lines' => [
        ['account_id' => test()->expense->id, ...$side($sale, 140_00)],
        ['account_id' => $control->id, 'contact_id' => $contact->id, ...$side(! $sale, 140_00)],
    ]]);
    app(JournalPoster::class)->post($entry);
}

it('closes a settled balance only with credit in the document\'s currency', function (string $kind) {
    $sale = $kind === 'invoice';
    $contact = $sale ? $this->customer : $this->vendor;
    $reconciler = app($sale ? InvoiceReconciler::class : BillReconciler::class);
    $close = fn (Invoice|Bill $document): int => $document instanceof Invoice ? $reconciler->reconcileInvoice($document->fresh()) : $reconciler->reconcileBill($document->fresh());
    $available = fn (): int => $reconciler->availableToReconcile($this->company, $contact->id, CarbonImmutable::parse('2026-12-31'));
    $offered = function (Invoice|Bill $document) use ($kind): int {
        return Livewire::test("pages::{$kind}s.show", ['company' => $this->company, $kind => $document->fresh()])->instance()->reconcilableCents();
    };

    $mixed = $sale ? paymentCurrencyMixedInvoice() : paymentCurrencyMixedBill();
    $own = $sale ? paymentCurrencyInvoice($contact) : paymentCurrencyBill($contact);

    // Credit in US dollars settles nothing in the home currency.
    paymentCurrencyCredit($contact, 'USD');
    expect($available())->toBe(0)->and($offered($own))->toBe(0)->and($close($own))->toBe(0);

    // Credit in the home currency closes its own document, in full, and not the other.
    paymentCurrencyCredit($contact, 'CAD');
    expect($available())->toBe(100_00)->and($offered($mixed))->toBe(0)->and($close($mixed))->toBe(0)
        ->and($offered($own))->toBe(100_00);
    $reconciler->reconcileCompany($this->company);
    expect($own->fresh()->reconciled_cents)->toBe(100_00)->and($mixed->fresh()->reconciled_cents)->toBe(0);

    // What is closed stays closed: the other document takes none of its credit.
    expect($reconciler->excessReconciliation($this->company))->toBe([]);
})->with(['invoice', 'bill']);

it('does not re-open a closed document for what is owed in another currency', function () {
    $own = paymentCurrencyBill($this->vendor);
    paymentCurrencyCredit($this->vendor, 'CAD');
    app(BillReconciler::class)->reconcileBill($own);
    expect($own->fresh()->status)->toBe(BillStatus::Paid);

    paymentCurrencyMixedBill();
    expect(app(BillReconciler::class)->excessReconciliation($this->company))->toBe([]);

    // A US dollar vendor's own documents are held against their US dollars, as before.
    $foreign = paymentCurrencyBill($this->usVendor);
    $credit = app(SaveVendorCredit::class)->handle(paymentCurrencyData($this->usVendor));
    app(VendorCreditPoster::class)->post($credit->fresh());
    expect(app(BillReconciler::class)->reconcileBill($foreign))->toBe(100_00);
    app(VendorCreditPoster::class)->void($credit->fresh());
    expect($foreign->fresh()->status)->toBe(BillStatus::Posted)->and($own->fresh()->status)->toBe(BillStatus::Paid);
});

/*
 * Where such documents came from: a new invoice or bill takes the currency of its
 * customer or vendor, so amounts said to be in another one are refused, not relabelled.
 */

it('refuses an invoice or bill whose amounts are in another currency than its contact\'s', function (string $path, string $contact) {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $headers = ['Authorization' => "Bearer {$plain}"];
    $home = $this->{$contact};
    $us = $this->{'us'.ucfirst($contact)};
    $body = fn (Contact $for, array $extra = []): array => paymentCurrencyData($for, $extra);

    $this->postJson("/api/v1/{$path}", $body($home, ['currency_code' => 'USD']), $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.currency_code.0', "These amounts are in USD, but {$home->display_name} uses CAD. Choose someone who uses USD, or enter the amounts in CAD.");
    $this->postJson("/api/v1/{$path}", $body($us, ['currency_code' => 'CAD']), $headers)->assertUnprocessable()->assertJsonValidationErrors('currency_code');
    expect([Invoice::count(), Bill::count()])->toBe([0, 0]);

    // Its own is accepted, and what a request that names none gets.
    $this->postJson("/api/v1/{$path}", $body($home, ['currency_code' => 'cad']), $headers)->assertCreated()->assertJsonPath('data.currency_code', null);
    $this->postJson("/api/v1/{$path}", $body($us), $headers)->assertCreated()->assertJsonPath('data.currency_code', 'USD');
    $id = $this->postJson("/api/v1/{$path}", $body($us, ['currency_code' => 'USD']), $headers)->assertCreated()->assertJsonPath('data.currency_code', 'USD')->json('data.id');

    // An update may send the same one back, and can't change it.
    $this->putJson("/api/v1/{$path}/{$id}", $body($us, ['currency_code' => 'USD', 'memo' => 'Corrected']), $headers)->assertOk()->assertJsonPath('data.memo', 'Corrected');
    $this->putJson("/api/v1/{$path}/{$id}", $body($us, ['currency_code' => 'CAD']), $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.currency_code.0', 'This is in USD, the currency it was created in, and can\'t change to CAD. Enter it again instead.');
})->with([['invoices', 'customer'], ['bills', 'vendor']]);

it('proposes no invoice or bill whose amounts are in another currency than its contact\'s', function (string $tool, string $contact) {
    config(['mcp.write_enabled' => true]);
    $this->company->forceFill(['settings' => ['mcp' => ['agentic_writes' => true]]])->save();
    bindMcpTenant($this->company);
    $home = $this->{$contact};
    $propose = fn (Contact $for, ?string $currency): Response => app($tool)->handle(new Request([
        'contact_id' => $for->id, 'invoice_date' => '2026-03-01', 'bill_date' => '2026-03-01', 'currency' => $currency,
        'lines' => [['account' => ($contact === 'customer' ? $this->income : $this->expense)->id, 'description' => 'Work', 'unit_price' => 100]],
    ]));

    $refused = $propose($home, 'USD');
    expect($refused->isError())->toBeTrue()
        ->and((string) $refused->content())->toContain("These amounts are in USD, but {$home->display_name} uses CAD.")
        ->and(McpWriteProposal::count())->toBe(0);

    expect($propose($home, 'CAD')->isError())->toBeFalse()->and($propose($home, null)->isError())->toBeFalse();

    // What was approved in one currency isn't committed in another.
    $us = $this->{'us'.ucfirst($contact)};
    expect($propose($us, 'USD')->isError())->toBeFalse();
    $us->forceFill(['currency_code' => null])->save();
    $confirmed = app(ConfirmProposalTool::class)->handle(new Request(['token' => McpWriteProposal::query()->latest('id')->firstOrFail()->idempotency_key]));
    expect($confirmed->isError())->toBeTrue()->and([Invoice::count(), Bill::count()])->toBe([0, 0]);
})->with([[ProposeInvoiceTool::class, 'customer'], [ProposeBillTool::class, 'vendor']]);

/*
 * What an earlier version applied, or closed, across currencies stays where the
 * documents count it: no other document looks settled by it, nor short of credit.
 */

/** A payment in $currency for $contact that an earlier version applied to $document. */
function paymentCurrencyAppliedAcross(Invoice|Bill $document, Contact $contact, string $currency): void
{
    $sale = $document instanceof Invoice;
    $payer = $currency === 'CAD' ? $contact : ($sale ? test()->usCustomer : test()->usVendor);
    $payment = $sale ? app(SaveReceipt::class)->handle(paymentCurrencyData($payer)) : app(SaveBillPayment::class)->handle(paymentCurrencyData($payer));
    $sale ? app(ReceiptPoster::class)->post($payment) : app(BillPaymentPoster::class)->post($payment);
    $payment = $payment->fresh();

    if ($payer->isNot($contact)) {
        $payment->forceFill(['contact_id' => $contact->id])->saveQuietly();
        JournalLine::query()->where('journal_entry_id', $payment->journal_entry_id)->whereNotNull('contact_id')->update(['contact_id' => $contact->id]);
    }

    $sale
        ? ReceiptApplication::create(['customer_receipt_id' => $payment->id, 'invoice_id' => $document->id, 'amount_cents' => 100_00])
        : BillPaymentApplication::create(['bill_payment_id' => $payment->id, 'bill_id' => $document->id, 'amount_cents' => 100_00]);
    $document->forceFill(['amount_paid_cents' => 100_00, 'status' => $sale ? InvoiceStatus::Paid : BillStatus::Paid])->saveQuietly();
}

it('does not close an unpaid document because of a payment an earlier version applied across currencies', function (string $kind) {
    $sale = $kind === 'invoice';
    $contact = $sale ? $this->customer : $this->vendor;
    $reconciler = app($sale ? InvoiceReconciler::class : BillReconciler::class);

    paymentCurrencyAppliedAcross($sale ? paymentCurrencyMixedInvoice() : paymentCurrencyMixedBill(), $contact, 'CAD');
    $unpaid = $sale ? paymentCurrencyInvoice($contact) : paymentCurrencyBill($contact);

    expect($reconciler->closableCents($unpaid->fresh()))->toBe(0)
        ->and(Livewire::test("pages::{$kind}s.show", ['company' => $this->company, $kind => $unpaid->fresh()])->instance()->reconcilableCents())->toBe(0)
        ->and($reconciler->reconcileCompany($this->company)['cents'])->toBe(0)
        ->and($unpaid->fresh()->balanceCents())->toBe(100_00);
})->with(['invoice', 'bill']);

it('does not flag a document closed correctly beside one paid across currencies', function (string $kind) {
    $sale = $kind === 'invoice';
    $contact = $sale ? $this->customer : $this->vendor;
    $reconciler = app($sale ? InvoiceReconciler::class : BillReconciler::class);

    paymentCurrencyAppliedAcross($sale ? paymentCurrencyInvoice($contact) : paymentCurrencyBill($contact), $contact, 'USD');
    $closed = $sale ? paymentCurrencyInvoice($contact, ['memo' => 'Second']) : paymentCurrencyBill($contact, ['memo' => 'Second']);
    paymentCurrencyCredit($contact, 'CAD');

    // Closed by an earlier version against the credit, as it would be today.
    expect($sale ? $reconciler->reconcileInvoice($closed->fresh()) : $reconciler->reconcileBill($closed->fresh()))->toBe(100_00)
        ->and($reconciler->excessReconciliation($this->company))->toBe([])
        ->and($reconciler->releaseExcessReconciliation($this->company, $contact->id))->toBe(0)
        ->and($closed->fresh()->balanceCents())->toBe(0);

    $third = $sale ? paymentCurrencyInvoice($contact, ['memo' => 'Third']) : paymentCurrencyBill($contact, ['memo' => 'Third']);

    expect($reconciler->closableCents($third->fresh()))->toBe(0);
})->with(['invoice', 'bill']);

it('does not count a payment from another currency on a voided document', function (string $kind) {
    $sale = $kind === 'invoice';
    $contact = $sale ? $this->customer : $this->vendor;
    $reconciler = app($sale ? InvoiceReconciler::class : BillReconciler::class);

    $voided = $sale ? paymentCurrencyInvoice($contact) : paymentCurrencyBill($contact);
    $sale ? app(InvoicePoster::class)->void($voided->fresh()) : app(BillPoster::class)->void($voided->fresh());
    paymentCurrencyAppliedAcross($voided->fresh(), $contact, 'USD');
    $voided->forceFill(['status' => $sale ? InvoiceStatus::Void : BillStatus::Void])->saveQuietly();
    $unpaid = $sale ? paymentCurrencyInvoice($contact, ['memo' => 'Second']) : paymentCurrencyBill($contact, ['memo' => 'Second']);

    expect($reconciler->closableCents($unpaid->fresh()))->toBe(0)
        ->and($reconciler->reconcileCompany($this->company)['cents'])->toBe(0);
})->with(['invoice', 'bill']);

it('leaves a payment applied to another contact\'s document out of both', function (string $kind) {
    $sale = $kind === 'invoice';
    $contact = $sale ? $this->customer : $this->vendor;
    $other = Contact::create(['display_name' => 'Other Contact', $sale ? 'is_customer' : 'is_vendor' => true]);
    $reconciler = app($sale ? InvoiceReconciler::class : BillReconciler::class);

    paymentCurrencyAppliedAcross($sale ? paymentCurrencyInvoice($other) : paymentCurrencyBill($other), $contact, 'USD');
    $unpaid = $sale ? paymentCurrencyInvoice($contact) : paymentCurrencyBill($contact);

    expect($reconciler->closableCents($unpaid->fresh()))->toBe(0)
        ->and($reconciler->reconcileCompany($this->company)['cents'])->toBe(0);
})->with(['invoice', 'bill']);

it('counts what an earlier version closed across currencies as credit used', function () {
    $mixed = paymentCurrencyMixedBill();
    $mixed->forceFill(['reconciled_cents' => 100_00, 'status' => BillStatus::Paid])->saveQuietly();
    $credit = app(SaveVendorCredit::class)->handle(paymentCurrencyData($this->vendor, ['lines' => [['account_id' => $this->expense->id, 'description' => 'Credit', 'quantity' => '1', 'unit_price_cents' => 140_00]]]));
    app(VendorCreditPoster::class)->post($credit->fresh());

    $unpaid = paymentCurrencyBill($this->vendor);

    expect(app(BillReconciler::class)->closableCents($unpaid))->toBe(0)
        ->and(app(BillReconciler::class)->excessReconciliation($this->company))->toBe([]);
});
