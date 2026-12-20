<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\RecordCustomerRefund;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\BillPaymentStatus;
use App\Enums\BillType;
use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * A payment can be larger than what it applies: the rest stays on account with
 * the vendor. The Pay bills form adds up its Apply column, so it can't record
 * such a payment, but it opens one the API recorded, and must keep its amount.
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    ExchangeRate::create(['company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD', 'rate' => '1.40', 'rate_date' => '2026-03-01', 'source' => ExchangeRate::SOURCE_API]);
    $this->company->refresh();
    actAsCompanyOwner($this->company);

    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $this->bank = $account(AccountSubtype::Bank);
    $this->expense = $account(AccountSubtype::Expense);
    $this->income = $account(AccountSubtype::Income);
    $this->vendor = Contact::create(['display_name' => 'Prepaid Vendor', 'is_vendor' => true]);

    $this->bill = function (int $cents, ?Contact $payee = null, BillType $type = BillType::Vendor): Bill {
        $bill = app(SaveBill::class)->handle([
            'contact_id' => ($payee ?? $this->vendor)->id, 'bill_type' => $type->value, 'bill_date' => '2026-03-01',
            'lines' => [['account_id' => $this->expense->id, 'description' => 'Goods', 'quantity' => '1', 'unit_price_cents' => $cents]],
        ]);
        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    };

    // 100.00 paid, as the API records it, applied as given.
    $this->pay = function (array $applications, ?Contact $payee = null, BillType $type = BillType::Vendor, bool $post = true): BillPayment {
        $payment = app(SaveBillPayment::class)->handle([
            'contact_id' => ($payee ?? $this->vendor)->id, 'payment_type' => $type->value, 'payment_date' => '2026-03-20',
            'paid_from_account_id' => $this->bank->id, 'amount_cents' => 10000, 'memo' => 'Deposit with order',
            'applications' => array_map(fn (array $a): array => ['bill_id' => $a[0]->id, 'amount_cents' => $a[1]], $applications),
        ]);
        $post && app(BillPaymentPoster::class)->post($payment);

        return $payment->fresh();
    };

    $this->form = fn (BillPayment $payment) => Livewire::test('pages::bill-payments.form', ['company' => $this->company, 'payment' => $payment->fresh()]);

    // The amount, what each bill was given, and the entry's lines.
    $this->books = fn (BillPayment $payment): array => [
        (int) $payment->fresh()->amount_cents,
        $payment->fresh()->applications->groupBy('bill_id')->map(fn ($rows): int => (int) $rows->sum('amount_cents'))->sortKeys()->all(),
        DB::table('journal_lines')->where('journal_entry_id', $payment->fresh()->journal_entry_id)->orderBy('line_order')
            ->get(['account_id', 'contact_id', 'debit_cents', 'credit_cents', 'foreign_debit_cents', 'foreign_credit_cents'])->toArray(),
    ];
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('changes nothing in the books when a payment that is partly on account is opened and saved', function (string $kind) {
    $payee = match ($kind) {
        'in a foreign currency' => Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']),
        'to an employee' => Contact::create(['display_name' => 'Employee', 'is_employee' => true]),
        default => $this->vendor,
    };
    $type = $kind === 'to an employee' ? BillType::Reimbursement : BillType::Vendor;
    $bill = ($this->bill)(20000, $payee, $type);
    $payment = ($this->pay)(match ($kind) {
        'applied to nothing' => [],
        'naming a bill twice' => [[$bill, 2500], [$bill, 3500]],
        default => [[$bill, 6000]],
    }, $payee, $type);
    $before = ($this->books)($payment);
    $onAccount = $kind === 'applied to nothing' ? '100.00' : '40.00';

    ($this->form)($payment)
        ->assertSet('amount', '100.00')
        ->assertSeeInOrder(['Unapplied', $onAccount, 'Payment total', '100.00'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect(($this->books)($payment))->toEqual($before)
        ->and((int) $bill->fresh()->amount_paid_cents)->toBe($kind === 'applied to nothing' ? 0 : 6000);
})->with(['to a vendor', 'to an employee', 'in a foreign currency', 'applied to nothing', 'naming a bill twice']);

it('keeps every application of a payment that names a bill twice and leaves nothing on account', function () {
    $bill = ($this->bill)(20000);
    $payment = ($this->pay)([[$bill, 3000], [$bill, 7000]]);
    $before = ($this->books)($payment);

    ($this->form)($payment)->assertSet('applyTable.0.apply', '100.00')->assertSet('keepsAmount', false)->call('save')->assertHasNoErrors();

    expect(($this->books)($payment))->toEqual($before);
});

it('posts a draft payment for its whole amount', function () {
    $payment = ($this->pay)([[($this->bill)(20000), 6000]], post: false);

    ($this->form)($payment)->call('save')->assertHasNoErrors();

    expect($payment->fresh()->status)->toBe(BillPaymentStatus::Posted)
        ->and((int) $payment->fresh()->amount_cents)->toBe(10000)
        ->and((int) DB::table('journal_lines')->where('journal_entry_id', $payment->fresh()->journal_entry_id)->sum('credit_cents'))->toBe(10000);
});

it('moves money between the bills and the account when the Apply column changes, in view', function () {
    $bill = ($this->bill)(20000);
    $payment = ($this->pay)([[$bill, 6000]]);

    // More on the bill, then none: the payment stays 100.00.
    foreach (['75.00' => '25.00', '0.00' => '100.00', '60.00' => '40.00'] as $apply => $left) {
        ($this->form)($payment)
            ->set('applyTable.0.apply', $apply)
            ->assertSeeInOrder(['Total applied', $apply, 'Unapplied', $left, 'Payment total', '100.00'])
            ->call('save')
            ->assertHasNoErrors();

        expect((int) $payment->fresh()->amount_cents)->toBe(10000)
            ->and((int) $bill->fresh()->amount_paid_cents)->toBe((int) round((float) $apply * 100));
    }

    // More than the payment: refused, until the amount is raised too.
    $before = ($this->books)($payment);
    $form = ($this->form)($payment)->set('applyTable.0.apply', '120.00')->call('save')->assertHasErrors('applyTable');
    expect(($this->books)($payment))->toEqual($before);

    $form->set('amount', '120.00')->assertDontSee('Unapplied')->call('save')->assertHasNoErrors();
    expect((int) $payment->fresh()->amount_cents)->toBe(12000)
        ->and((int) $bill->fresh()->amount_paid_cents)->toBe(12000);
});

it('refuses an amount of zero or one it can\'t read', function (string $amount) {
    $payment = ($this->pay)([]);

    ($this->form)($payment)->set('amount', $amount)->call('save')->assertHasErrors('amount');

    expect((int) $payment->fresh()->amount_cents)->toBe(10000);
})->with(['', '0.00', '-5', 'abc']);

it('keeps the amount when the payment moves to another vendor', function () {
    $payment = ($this->pay)([[($this->bill)(20000), 6000]]);
    $other = Contact::create(['display_name' => 'Right Vendor', 'is_vendor' => true]);
    $theirs = ($this->bill)(3000, $other);

    ($this->form)($payment)
        ->set('contact_id', $other->id)
        ->assertSeeInOrder(['Unapplied', '100.00'])
        ->set('applyTable.0.apply', '30.00')
        ->call('save')
        ->assertHasNoErrors();

    expect(($this->books)($payment)[0])->toBe(10000)
        ->and(($this->books)($payment)[1])->toBe([$theirs->id => 3000]);
});

it('shows and keeps a payment on account to a vendor with no open bills', function () {
    $payment = ($this->pay)([]);
    $before = ($this->books)($payment);

    ($this->form)($payment)
        ->assertSee('No open bills for this contact.')
        ->assertSeeHtml('data-test="payment-amount-input"')
        ->assertSee('100.00 of this payment isn\'t applied to a bill')
        ->set('memo', 'Reworded')
        ->call('save')
        ->assertHasNoErrors();

    expect(($this->books)($payment))->toEqual($before)
        ->and($payment->fresh()->memo)->toBe('Reworded');
});

it('still adds up a payment that is all applied, whatever the browser sends', function () {
    $bill = ($this->bill)(20000);
    $payment = ($this->pay)([[$bill, 10000]]);

    ($this->form)($payment)
        ->assertDontSeeHtml('data-test="payment-amount-input"')
        ->assertDontSee('Unapplied')
        ->set('amount', '500.00')
        ->set('applyTable.0.apply', '90.00')
        ->call('save')
        ->assertHasNoErrors();

    expect((int) $payment->fresh()->amount_cents)->toBe(9000)
        ->and(fn () => ($this->form)($payment)->set('keepsAmount', true))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('keeps the amount of a payment matched to a bank statement line', function () {
    $payment = ($this->pay)([[($this->bill)(20000), 6000]]);
    $bankLine = $payment->journalEntry->lines->firstWhere('account_id', $this->bank->id);
    $import = BankStatementImport::factory()->create(['company_id' => $this->company->id, 'account_id' => $this->bank->id]);
    $statementLine = BankStatementLine::factory()->create([
        'company_id' => $this->company->id, 'bank_statement_import_id' => $import->id, 'account_id' => $this->bank->id, 'txn_date' => '2026-03-20',
        'amount_cents' => -10000, 'match_status' => StatementLineMatchStatus::Matched->value, 'matched_journal_line_id' => $bankLine->id,
    ]);

    ($this->form)($payment)->set('memo', 'Reworded')->call('save')->assertHasNoErrors();

    $now = $payment->fresh()->journalEntry->lines->firstWhere('account_id', $this->bank->id);
    expect((int) $now->debit_cents - (int) $now->credit_cents)->toBe((int) $statementLine->fresh()->amount_cents);
});

it('leaves a reconciled payment alone', function () {
    $payment = ($this->pay)([[($this->bill)(20000), 6000]]);
    $reconciliation = BankReconciliation::factory()->completed()->create(['company_id' => $this->company->id, 'account_id' => $this->bank->id, 'statement_date' => '2026-03-31']);
    DB::table('journal_lines')->where('journal_entry_id', $payment->journal_entry_id)->where('account_id', $this->bank->id)->update(['bank_reconciliation_id' => $reconciliation->id]);
    $before = ($this->books)($payment);

    ($this->form)($payment)->call('save')->assertHasErrors('applyTable')->assertSet('amount', '100.00');

    expect(($this->books)($payment))->toEqual($before);
});

it('changes nothing in the books when a customer payment that is partly on account is opened and saved', function (string $kind) {
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true, 'currency_code' => $kind === 'in a foreign currency' ? 'USD' : null]);
    $invoice = app(SaveInvoice::class)->handle(['contact_id' => $customer->id, 'invoice_date' => '2026-03-01', 'lines' => [['account_id' => $this->income->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 20000]]]);
    app(InvoicePoster::class)->post($invoice);
    $receipt = app(SaveReceipt::class)->handle([
        'contact_id' => $customer->id, 'receipt_date' => '2026-03-20', 'deposit_to_account_id' => $this->bank->id, 'amount_cents' => 10000,
        'applications' => match ($kind) {
            'applied to nothing' => [],
            'naming an invoice twice' => [['invoice_id' => $invoice->id, 'amount_cents' => 2500], ['invoice_id' => $invoice->id, 'amount_cents' => 3500]],
            default => [['invoice_id' => $invoice->id, 'amount_cents' => 6000]],
        },
    ]);
    app(ReceiptPoster::class)->post($receipt);

    if ($kind === 'partly refunded') {
        app(RecordCustomerRefund::class)->handle($receipt->fresh(), ['method' => 'card', 'amount_cents' => 1500, 'refund_date' => '2026-03-25', 'deposit_to_account_id' => $this->bank->id]);
    }

    $books = fn (): array => [
        (int) $receipt->fresh()->amount_cents,
        (int) $receipt->fresh()->applications->sum('amount_cents'),
        (int) Invoice::query()->findOrFail($invoice->id)->amount_paid_cents,
        DB::table('journal_lines')->where('journal_entry_id', $receipt->fresh()->journal_entry_id)->orderBy('line_order')->get(['account_id', 'debit_cents', 'credit_cents', 'foreign_debit_cents', 'foreign_credit_cents'])->toArray(),
    ];
    $before = $books();

    Livewire::test('pages::receipts.form', ['company' => $this->company, 'receipt' => CustomerReceipt::query()->findOrFail($receipt->id)])
        ->assertSet('amount', '100.00')
        ->call('save')
        ->assertHasNoErrors();

    expect($books())->toEqual($before);
})->with(['in the home currency', 'in a foreign currency', 'applied to nothing', 'naming an invoice twice', 'partly refunded']);
