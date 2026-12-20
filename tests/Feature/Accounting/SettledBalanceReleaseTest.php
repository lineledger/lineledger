<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BillStatus;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\VendorCredit;
use App\Services\Currency\ExchangeRateService;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * "Close settled balance" closes an invoice or a bill against credit the ledger
 * already holds: a credit memo, an unapplied payment, a write-off entry. When
 * that credit shrinks or goes, whatever did it, the document opens again by as
 * much as the ledger no longer covers, and by no more.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Settled Customer', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Settled Vendor', 'is_vendor' => true]);

    $first = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $this->income = $first(AccountSubtype::Income);
    $this->expense = $first(AccountSubtype::Expense);
    $this->bank = $first(AccountSubtype::Bank);
    $this->undeposited = $first(AccountSubtype::UndepositedFunds);
    $this->ar = $first(AccountSubtype::AccountsReceivable);
    $this->ap = $first(AccountSubtype::AccountsPayable);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function settledBalanceInvoice(int $cents, string $date = '2026-03-01', ?Contact $customer = null, array $extra = []): Invoice
{
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => ($customer ?? test()->customer)->id, 'invoice_date' => $date, 'due_date' => $date,
        'lines' => [['account_id' => test()->income->id, 'quantity' => '1', 'unit_price_cents' => $cents]],
        ...$extra,
    ]);
    app(InvoicePoster::class)->post($invoice);

    return $invoice->fresh();
}

function settledBalanceCreditMemo(int $cents, ?CreditMemo $memo = null, ?Contact $customer = null): CreditMemo
{
    $saved = app(SaveCreditMemo::class)->handle([
        'contact_id' => ($customer ?? test()->customer)->id, 'credit_memo_date' => '2026-03-05',
        'lines' => [['account_id' => test()->income->id, 'quantity' => '1', 'unit_price_cents' => $cents]],
    ], $memo);
    $memo === null ? app(CreditMemoPoster::class)->post($saved) : app(CreditMemoPoster::class)->repost($saved);

    return $saved->fresh();
}

/** @param  array<int, int>  $applications  invoice id => cents */
function settledBalanceReceipt(int $cents, array $applications = [], ?CustomerReceipt $receipt = null, string $date = '2026-03-05', ?Contact $customer = null): CustomerReceipt
{
    $saved = app(SaveReceipt::class)->handle([
        'contact_id' => ($customer ?? test()->customer)->id, 'receipt_date' => $date,
        'deposit_to_account_id' => test()->undeposited->id, 'amount_cents' => $cents,
        'applications' => collect($applications)->map(fn (int $applied, int $id): array => ['invoice_id' => $id, 'amount_cents' => $applied])->values()->all(),
    ], $receipt);
    $receipt === null ? app(ReceiptPoster::class)->post($saved) : app(ReceiptPoster::class)->repost($saved);

    return $saved->fresh();
}

function settledBalanceBill(int $cents, string $date = '2026-03-01', ?Contact $vendor = null): Bill
{
    $bill = app(SaveBill::class)->handle([
        'contact_id' => ($vendor ?? test()->vendor)->id, 'bill_date' => $date,
        'lines' => [['account_id' => test()->expense->id, 'quantity' => '1', 'unit_price_cents' => $cents]],
    ]);
    app(BillPoster::class)->post($bill->fresh());

    return $bill->fresh();
}

function settledBalanceVendorCredit(int $cents, ?VendorCredit $credit = null, ?Contact $vendor = null): VendorCredit
{
    $saved = app(SaveVendorCredit::class)->handle([
        'contact_id' => ($vendor ?? test()->vendor)->id, 'vendor_credit_date' => '2026-03-05',
        'lines' => [['account_id' => test()->expense->id, 'quantity' => '1', 'unit_price_cents' => $cents]],
    ], $credit);
    $credit === null ? app(VendorCreditPoster::class)->post($saved->fresh()) : app(VendorCreditPoster::class)->repost($saved->fresh());

    return $saved->fresh();
}

/** A write-off: credit the customer's receivable, or debit the vendor's payable when $cents is negative. */
function settledBalanceWriteOff(Account $control, Contact $contact, int $cents, ?JournalEntry $entry = null): JournalEntry
{
    $saved = app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-03-06', 'memo' => 'Write off',
        'lines' => [
            ['account_id' => test()->expense->id, 'debit_cents' => max($cents, 0), 'credit_cents' => max(-$cents, 0)],
            ['account_id' => $control->id, 'debit_cents' => max(-$cents, 0), 'credit_cents' => max($cents, 0), 'contact_id' => $contact->id],
        ],
    ], $entry);

    if ($entry === null) {
        app(JournalPoster::class)->post($saved);
    }

    return $saved->fresh();
}

function settledBalanceClose(Invoice|Bill $document): int
{
    return $document instanceof Invoice
        ? app(InvoiceReconciler::class)->reconcileInvoice($document->fresh())
        : app(BillReconciler::class)->reconcileBill($document->fresh());
}

it('re-opens an invoice when the credit memo that closed it is edited down', function () {
    $invoice = settledBalanceInvoice(10000);
    $memo = settledBalanceCreditMemo(10000);
    expect(settledBalanceClose($invoice))->toBe(10000);

    settledBalanceCreditMemo(4000, $memo);

    expect($invoice->fresh()->balanceCents())->toBe(6000)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Partial);
});

it('re-opens an invoice when the credit memo that closed it moves to another customer', function () {
    $invoice = settledBalanceInvoice(10000);
    $memo = settledBalanceCreditMemo(10000);
    settledBalanceClose($invoice);

    settledBalanceCreditMemo(10000, $memo, Contact::create(['display_name' => 'The Right Customer', 'is_customer' => true]));

    expect($invoice->fresh()->balanceCents())->toBe(10000)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Posted);
});

it('re-opens an invoice when the unapplied payment that closed it is voided', function () {
    $invoice = settledBalanceInvoice(10000);
    $receipt = settledBalanceReceipt(10000);
    settledBalanceClose($invoice);

    app(ReceiptPoster::class)->void($receipt);

    expect($invoice->fresh()->balanceCents())->toBe(10000)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Posted);
});

it('re-opens an invoice when the payment credit that closed it is applied to another invoice', function () {
    $closed = settledBalanceInvoice(10000);
    $receipt = settledBalanceReceipt(10000);
    settledBalanceClose($closed);

    $other = settledBalanceInvoice(7000, '2026-03-10');
    settledBalanceReceipt(10000, [$other->id => 7000], $receipt);

    expect($other->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($closed->fresh()->balanceCents())->toBe(7000);
});

it('re-opens an invoice when the write-off entry that closed it is voided', function () {
    $invoice = settledBalanceInvoice(10000);
    $entry = settledBalanceWriteOff($this->ar, $this->customer, 10000);
    settledBalanceClose($invoice);

    app(JournalPoster::class)->void($entry);

    expect($invoice->fresh()->balanceCents())->toBe(10000)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Posted);
});

it('re-opens an invoice when the write-off entry that closed it is edited down', function () {
    $invoice = settledBalanceInvoice(10000);
    $entry = settledBalanceWriteOff($this->ar, $this->customer, 10000);
    settledBalanceClose($invoice);

    settledBalanceWriteOff($this->ar, $this->customer, 2500, $entry);

    expect($invoice->fresh()->balanceCents())->toBe(7500);
});

it('re-opens an invoice when the write-off entry that closed it is deleted', function () {
    $invoice = settledBalanceInvoice(10000);
    $entry = settledBalanceWriteOff($this->ar, $this->customer, 10000);
    settledBalanceClose($invoice);

    app(TransactionDeleter::class)->delete($entry);

    expect($invoice->fresh()->balanceCents())->toBe(10000);
});

it('re-opens a bill when the vendor credit that closed it is edited down or moves to another vendor', function () {
    $bill = settledBalanceBill(10000);
    $credit = settledBalanceVendorCredit(10000);
    expect(settledBalanceClose($bill))->toBe(10000);

    $credit = settledBalanceVendorCredit(4000, $credit);

    expect($bill->fresh()->balanceCents())->toBe(6000)
        ->and($bill->fresh()->status)->toBe(BillStatus::Partial);

    settledBalanceVendorCredit(4000, $credit, Contact::create(['display_name' => 'The Right Vendor', 'is_vendor' => true]));

    expect($bill->fresh()->balanceCents())->toBe(10000)
        ->and($bill->fresh()->status)->toBe(BillStatus::Posted);
});

it('re-opens a bill when the unapplied payment, entry or expense that closed it is voided', function (Closure $credit) {
    $bill = settledBalanceBill(10000);
    $void = $credit->call($this);
    expect(settledBalanceClose($bill))->toBe(10000)
        ->and($bill->fresh()->status)->toBe(BillStatus::Paid);

    $void();

    expect($bill->fresh()->balanceCents())->toBe(10000)
        ->and($bill->fresh()->status)->toBe(BillStatus::Posted);
})->with([
    'an unapplied payment' => [function () {
        $payment = app(SaveBillPayment::class)->handle([
            'contact_id' => $this->vendor->id, 'payment_date' => '2026-03-05', 'paid_from_account_id' => $this->bank->id,
            'amount_cents' => 10000, 'applications' => [],
        ]);
        app(BillPaymentPoster::class)->post($payment);

        return fn () => app(BillPaymentPoster::class)->void($payment->fresh());
    }],
    'a journal entry' => [function () {
        $entry = settledBalanceWriteOff($this->ap, $this->vendor, -10000);

        return fn () => app(JournalPoster::class)->void($entry);
    }],
    'an expense on Accounts Payable' => [function () {
        $expense = app(SaveExpense::class)->handle([
            'payment_account_id' => $this->bank->id, 'expense_date' => '2026-03-05', 'payee_contact_id' => $this->vendor->id,
            'payee_name' => $this->vendor->display_name,
            'lines' => [['account_id' => $this->ap->id, 'description' => 'On account', 'amount_cents' => 10000]],
        ]);
        app(ExpensePoster::class)->post($expense->fresh());

        return fn () => app(ExpensePoster::class)->void($expense->fresh());
    }],
]);

it('re-opens a foreign-currency invoice by the foreign amount', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $usd = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $usdAr = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->where('currency_code', 'USD')->firstOrFail();

    $invoice = settledBalanceInvoice(10000, customer: $usd, extra: ['fx_rate' => '1.35']);
    expect($invoice->currency_code)->toBe('USD');

    $writeOff = fn (int $cents, ?JournalEntry $entry = null): JournalEntry => app(SaveJournalEntry::class)->handle([
        'entry_date' => '2026-03-06', 'memo' => 'Write off',
        'lines' => [
            ['account_id' => $this->expense->id, 'debit_cents' => (int) ($cents * 1.35), 'credit_cents' => 0],
            ['account_id' => $usdAr->id, 'debit_cents' => 0, 'credit_cents' => (int) ($cents * 1.35), 'foreign_credit_cents' => $cents, 'fx_rate' => '1.35', 'contact_id' => $usd->id],
        ],
    ], $entry);

    $entry = $writeOff(10000);
    app(JournalPoster::class)->post($entry);
    expect(settledBalanceClose($invoice))->toBe(10000);

    $writeOff(4000, $entry->fresh());

    expect($invoice->fresh()->balanceCents())->toBe(6000)
        ->and($usd->fresh()->ar_balance_cents)->toBe(8100);

    app(JournalPoster::class)->void($entry->fresh());

    expect($invoice->fresh()->balanceCents())->toBe(10000)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Posted);
});

it('re-opens a foreign-currency bill by the foreign amount', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $usd = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);
    app(ExchangeRateService::class)->setManualRate($this->company, 'USD', '1.35', CarbonImmutable::parse('2026-01-01'));

    $bill = settledBalanceBill(10000, vendor: $usd);
    $credit = settledBalanceVendorCredit(10000, vendor: $usd);
    expect(settledBalanceClose($bill))->toBe(10000);

    settledBalanceVendorCredit(4000, $credit, $usd);

    expect($bill->fresh()->balanceCents())->toBe(6000)
        ->and($bill->fresh()->status)->toBe(BillStatus::Partial);
});

it('re-opens the newest invoice first, and only as much as the ledger no longer covers', function () {
    $old = settledBalanceInvoice(5000, '2026-01-10');
    $middle = settledBalanceInvoice(5000, '2026-02-10');
    $new = settledBalanceInvoice(5000, '2026-03-01');
    $memo = settledBalanceCreditMemo(15000);
    expect(app(InvoiceReconciler::class)->reconcileCompany($this->company))->toBe(['invoices' => 3, 'cents' => 15000]);

    settledBalanceCreditMemo(8000, $memo);

    expect($new->fresh()->balanceCents())->toBe(5000)
        ->and($middle->fresh()->balanceCents())->toBe(2000)
        ->and($old->fresh()->balanceCents())->toBe(0)
        ->and($old->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('leaves closed invoices alone while other documents come and go', function () {
    $closed = settledBalanceInvoice(10000);
    settledBalanceCreditMemo(10000);
    settledBalanceClose($closed);

    // Each of these moves the customer's receivable, but never what the credit covers.
    $other = settledBalanceInvoice(7000, '2026-03-10');
    $receipt = settledBalanceReceipt(7000, [$other->id => 7000]);
    app(ReceiptPoster::class)->void($receipt);
    settledBalanceReceipt(3000, [$other->id => 3000]);
    // A payment dated ahead has paid its invoice already, though not the ledger as of today.
    settledBalanceReceipt(4000, [$other->id => 4000], date: now()->addMonth()->toDateString());
    $void = settledBalanceInvoice(2000, '2026-03-12');
    app(InvoicePoster::class)->void($void);

    expect($closed->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($closed->fresh()->reconciled_cents)->toBe(10000)
        ->and($other->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('does not re-open another invoice for credit an edited-down one no longer needs', function () {
    $reduced = settledBalanceInvoice(10000);
    settledBalanceCreditMemo(10000);
    settledBalanceClose($reduced);

    // Edited down after it was closed: 60.00 of the credit is free again.
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id, 'invoice_date' => '2026-03-01', 'due_date' => '2026-03-01',
        'lines' => [['account_id' => $this->income->id, 'quantity' => '1', 'unit_price_cents' => 4000]],
    ], $reduced->fresh());
    app(InvoicePoster::class)->repost($invoice);

    $other = settledBalanceInvoice(6000, '2026-03-10');
    expect(settledBalanceClose($other))->toBe(6000);

    settledBalanceInvoice(1000, '2026-03-15');

    expect($other->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($reduced->fresh()->balanceCents())->toBe(0)
        ->and($reduced->fresh()->reconciled_cents)->toBe(4000);
});

it('does not close a balance that an entry dated ahead will still claim', function () {
    $credited = settledBalanceInvoice(10000);
    settledBalanceCreditMemo(10000);
    $ahead = settledBalanceInvoice(5000, now()->addMonth()->toDateString());

    expect(settledBalanceClose($ahead))->toBe(5000)
        ->and(settledBalanceClose($credited))->toBe(5000);

    settledBalanceInvoice(1000);

    expect($ahead->fresh()->balanceCents() + $credited->fresh()->balanceCents())->toBe(5000);
});

it('records each re-opening in the audit trail, with the entry that caused it', function () {
    $invoice = settledBalanceInvoice(10000);
    $memo = settledBalanceCreditMemo(10000);
    settledBalanceClose($invoice);

    settledBalanceCreditMemo(4000, $memo);

    $log = AccountingAuditLog::query()->where('action', AuditAction::InvoiceReconciled->value)->orderByDesc('sequence')->firstOrFail();

    expect($log->auditable_id)->toBe($invoice->id)
        ->and($log->payload['released'])->toBeTrue()
        ->and($log->payload['reconciled_cents'])->toBe(-6000)
        ->and((int) $log->journal_entry_id)->toBe((int) $memo->journal_entry_id);

    $this->artisan('audit:verify', ['company' => $this->company->id, '--full' => true, '--no-alert' => true])->assertSuccessful();
});

it('waits for the whole save before it looks, and does nothing for one that is undone', function () {
    $invoice = settledBalanceInvoice(10000);
    $receipt = settledBalanceReceipt(10000);
    settledBalanceClose($invoice);

    DB::transaction(function () use ($receipt): void {
        app(ReceiptPoster::class)->void($receipt);
        settledBalanceReceipt(10000);
    });

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid);

    try {
        DB::transaction(function (): void {
            app(ReceiptPoster::class)->void(CustomerReceipt::query()->latest('id')->firstOrFail());

            throw new RuntimeException('undone');
        });
    } catch (RuntimeException) {
    }

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0);
});
