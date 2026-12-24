<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\BankReconciliationStatus;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\BankReconciliation;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * A foreign invoice or bill that has been settled leaves nothing behind on its
 * currency's receivable or payable account: not a cent of rounding when it is
 * paid in parts, and not the exchange difference when an earlier payment is
 * applied to it automatically.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD', 'auto_apply_customer_credits' => true]);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $usd = $this->company->currencies()->where('currency_code', 'USD')->sole();
    $this->ar = Account::query()->findOrFail($usd->ar_account_id);
    $this->ap = Account::query()->findOrFail($usd->ap_account_id);
    $this->exchange = Account::query()->findOrFail($this->company->exchange_gain_loss_account_id);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->whereNull('currency_code')->orderBy('code')->firstOrFail();
    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->vendor = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);

    $this->invoice = function (string $no, int $cents, string $rate, string $date = '2026-03-10', array $extra = []): Invoice {
        $invoice = Invoice::create([
            'contact_id' => $this->customer->id, 'invoice_no' => $no, 'invoice_date' => $date, 'due_date' => $date,
            'currency_code' => 'USD', 'fx_rate' => $rate, ...$extra,
        ]);
        $invoice->lines()->create([
            'account_id' => $this->income->id, 'description' => 'Export', 'quantity' => '1', 'unit_price_cents' => $cents,
            'line_subtotal_cents' => $cents, 'line_tax_cents' => 0, 'line_total_cents' => $cents, 'line_order' => 0,
        ]);
        app(InvoicePoster::class)->post($invoice);

        return $invoice->fresh();
    };

    // Record or edit a customer payment the way the form and the API do.
    $this->receive = function (int $cents, string $rate, array $applications = [], ?CustomerReceipt $receipt = null, string $date = '2026-03-01'): CustomerReceipt {
        $saved = app(SaveReceipt::class)->handle([
            'contact_id' => $this->customer->id, 'receipt_date' => $date, 'deposit_to_account_id' => $this->bank->id,
            'amount_cents' => $cents, 'fx_rate' => $rate,
            'applications' => collect($applications)->map(fn (int $amount, int $invoiceId): array => ['invoice_id' => $invoiceId, 'amount_cents' => $amount])->values()->all(),
        ], $receipt);
        $receipt === null ? app(ReceiptPoster::class)->post($saved) : app(ReceiptPoster::class)->repost($saved);

        return $saved->fresh();
    };

    $this->bill = function (string $no, int $cents, string $rate): Bill {
        $bill = Bill::create([
            'contact_id' => $this->vendor->id, 'bill_type' => 'vendor', 'bill_no' => $no, 'bill_date' => '2026-03-10', 'due_date' => '2026-04-09',
            'currency_code' => 'USD', 'fx_rate' => $rate,
        ]);
        $bill->lines()->create([
            'account_id' => $this->expense->id, 'description' => 'Import', 'quantity' => '1', 'unit_price_cents' => $cents,
            'line_subtotal_cents' => $cents, 'line_tax_cents' => 0, 'line_total_cents' => $cents, 'line_order' => 0,
        ]);
        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    };

    $this->pay = function (int $cents, string $rate, array $applications = [], ?BillPayment $payment = null): BillPayment {
        $saved = app(SaveBillPayment::class)->handle([
            'contact_id' => $this->vendor->id, 'payment_type' => 'vendor', 'payment_date' => '2026-03-12', 'paid_from_account_id' => $this->bank->id,
            'amount_cents' => $cents, 'fx_rate' => $rate,
            'applications' => collect($applications)->map(fn (int $amount, int $billId): array => ['bill_id' => $billId, 'amount_cents' => $amount])->values()->all(),
        ], $payment);
        $payment === null ? app(BillPaymentPoster::class)->post($saved) : app(BillPaymentPoster::class)->repost($saved);

        return $saved->fresh();
    };

    $this->balances = fn (Account $account): array => [$account->fresh()->recomputeBalance(), $account->fresh()->foreignBalanceCents()];
});

afterEach(fn () => app()->forgetInstance('current_company'));

// ── An earlier payment applied automatically when the invoice posts ──────────

it('books the exchange difference when a prepayment is applied as the invoice posts', function () {
    $receipt = ($this->receive)(100_000, '1.30');
    $invoice = ($this->invoice)('INV-1', 100_000, '1.35');

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and(($this->balances)($this->ar))->toBe([0, 0])
        // Worth 1,300 when it arrived, against a receivable of 1,350: a loss.
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(5_000)
        ->and($this->bank->fresh()->recomputeBalance())->toBe(130_000)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0)
        ->and($receipt->fresh()->journalEntry->isBalanced())->toBeTrue();

    $log = AccountingAuditLog::withoutGlobalScopes()->where('action', AuditAction::CustomerReceiptReposted)->sole();
    expect($log->auditable_id)->toBe($receipt->id);

    $this->artisan('audit:verify', ['company' => $this->company->id])->assertSuccessful();
});

it('books the same entry as a payment recorded against the invoice by hand', function () {
    $receipt = ($this->receive)(150_000, '1.30');
    $invoice = ($this->invoice)('INV-1', 100_000, '1.35');

    $automatic = $receipt->fresh()->journalEntry->lines()->orderBy('line_order')->get(['account_id', 'debit_cents', 'credit_cents', 'foreign_debit_cents', 'foreign_credit_cents', 'memo'])->toArray();

    // Saving the payment again rebuilds its whole entry.
    ($this->receive)(150_000, '1.30', [$invoice->id => 100_000], $receipt->fresh());
    $byHand = $receipt->fresh()->journalEntry->lines()->orderBy('line_order')->get(['account_id', 'debit_cents', 'credit_cents', 'foreign_debit_cents', 'foreign_credit_cents', 'memo'])->toArray();

    expect($automatic)->toBe($byHand)
        // 500 USD is still on account, at the payment's rate.
        ->and(($this->balances)($this->ar))->toBe([-65_000, -50_000])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(5_000);
});

it('uses several prepayments, each at its own rate', function () {
    ($this->receive)(40_000, '1.30', date: '2026-03-01');
    ($this->receive)(80_000, '1.40', date: '2026-03-02');
    ($this->invoice)('INV-1', 100_000, '1.35');

    // 400 lost 5 cents a dollar; 600 gained 5. 200 USD stays on account at 1.40.
    expect(($this->balances)($this->ar))->toBe([-28_000, -20_000])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(2_000 - 3_000);
});

it('takes the exchange difference back when the prepayment is unapplied or voided', function () {
    $receipt = ($this->receive)(100_000, '1.30');
    ($this->invoice)('INV-1', 100_000, '1.35');

    ($this->receive)(100_000, '1.30', [], $receipt->fresh());

    expect(($this->balances)($this->ar))->toBe([5_000, 0])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(0)
        ->and(Invoice::query()->sole()->status)->toBe(InvoiceStatus::Posted);

    app(ReceiptPoster::class)->void($receipt->fresh(), CarbonImmutable::parse('2026-03-31'));

    expect(($this->balances)($this->ar))->toBe([135_000, 100_000]);
});

it('voids an applied prepayment with its exchange difference', function () {
    $receipt = ($this->receive)(100_000, '1.30');
    ($this->invoice)('INV-1', 100_000, '1.35');

    app(ReceiptPoster::class)->void($receipt->fresh(), CarbonImmutable::parse('2026-03-31'));

    expect(($this->balances)($this->ar))->toBe([135_000, 100_000])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(0)
        ->and($this->bank->fresh()->recomputeBalance())->toBe(0);
});

it('applies a prepayment whose bank line is already reconciled, and leaves that line alone', function () {
    $receipt = ($this->receive)(100_000, '1.30');
    $bankLine = $receipt->journalEntry->lines()->where('account_id', $this->bank->id)->sole();
    $reconciliation = BankReconciliation::create([
        'account_id' => $this->bank->id, 'statement_date' => '2026-03-05', 'beginning_balance_cents' => 0,
        'ending_balance_cents' => 130_000, 'status' => BankReconciliationStatus::Completed, 'completed_at' => '2026-03-06',
    ]);
    $bankLine->forceFill(['bank_reconciliation_id' => $reconciliation->id, 'cleared_at' => '2026-03-05'])->save();

    ($this->invoice)('INV-1', 100_000, '1.35');

    expect(($this->balances)($this->ar))->toBe([0, 0])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(5_000)
        ->and($bankLine->fresh()->bank_reconciliation_id)->toBe($reconciliation->id)
        ->and($bankLine->fresh()->debit_cents)->toBe(130_000);
});

it('leaves a prepayment from a closed period on account', function () {
    $receipt = ($this->receive)(100_000, '1.30');
    $this->company->update(['lock_date' => '2026-03-05']);

    $invoice = ($this->invoice)('INV-1', 100_000, '1.35');

    expect($invoice->status)->toBe(InvoiceStatus::Posted)
        ->and($invoice->amount_paid_cents)->toBe(0)
        ->and($receipt->applications()->count())->toBe(0)
        ->and(($this->balances)($this->ar))->toBe([5_000, 0])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(0);
});

it('applies a prepayment from a closed period at the same rate, changing nothing in that period', function () {
    $receipt = ($this->receive)(100_000, '1.35');
    $lines = $receipt->journalEntry->lines()->pluck('credit_cents', 'id')->all();
    $this->company->update(['lock_date' => '2026-03-05']);

    $invoice = ($this->invoice)('INV-1', 100_000, '1.35');

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($receipt->journalEntry->lines()->pluck('credit_cents', 'id')->all())->toBe($lines)
        ->and(($this->balances)($this->ar))->toBe([0, 0]);
});

it('does not pay a foreign invoice with credit in another currency', function () {
    $receipt = CustomerReceipt::create([
        'contact_id' => $this->customer->id, 'receipt_no' => 'REC-CAD', 'receipt_date' => '2026-03-01',
        'deposit_to_account_id' => $this->bank->id, 'amount_cents' => 100_000,
    ]);
    app(ReceiptPoster::class)->post($receipt);

    $invoice = ($this->invoice)('INV-1', 100_000, '1.35');

    expect($invoice->status)->toBe(InvoiceStatus::Posted)
        ->and($receipt->applications()->count())->toBe(0);
});

it('still applies a home-currency prepayment without touching its entry', function () {
    $this->customer->update(['currency_code' => null]);
    $receipt = CustomerReceipt::create([
        'contact_id' => $this->customer->id, 'receipt_no' => 'REC-CAD', 'receipt_date' => '2026-03-01',
        'deposit_to_account_id' => $this->bank->id, 'amount_cents' => 100_000,
    ]);
    app(ReceiptPoster::class)->post($receipt);
    $lineIds = $receipt->journalEntry->lines()->pluck('id')->all();

    $invoice = ($this->invoice)('INV-1', 100_000, '1.35', extra: ['currency_code' => null, 'fx_rate' => null]);

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($receipt->fresh()->journalEntry->lines()->pluck('id')->all())->toBe($lineIds)
        ->and(AccountingAuditLog::withoutGlobalScopes()->where('action', AuditAction::CustomerReceiptReposted)->exists())->toBeFalse();
});

// ── Paid in parts ────────────────────────────────────────────────────────────

it('clears the receivable to the cent when an invoice is paid in parts', function () {
    // 1.00 USD at 1.005 is booked at 1.01 CAD; the three parts alone round to 1.00.
    $invoice = ($this->invoice)('INV-1', 100, '1.005');

    foreach ([33, 33, 34] as $part) {
        ($this->receive)($part, '1.005', [$invoice->id => $part], date: '2026-03-11');
    }

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and(($this->balances)($this->ar))->toBe([0, 0])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(1)
        ->and($this->customer->fresh()->ar_balance_cents)->toBe(0);
});

it('stays at zero when one of the payments is saved again, or voided and replaced', function () {
    $invoice = ($this->invoice)('INV-1', 100, '1.005');
    $parts = collect([33, 33, 34])->map(fn (int $part): CustomerReceipt => ($this->receive)($part, '1.005', [$invoice->id => $part], date: '2026-03-11'));

    foreach ($parts as $i => $receipt) {
        ($this->receive)((int) $receipt->amount_cents, '1.005', [$invoice->id => (int) $receipt->amount_cents], $receipt->fresh(), '2026-03-11');
        expect(($this->balances)($this->ar))->toBe([0, 0]);
    }

    app(ReceiptPoster::class)->void($parts[2]->fresh(), CarbonImmutable::parse('2026-03-12'));
    ($this->receive)(10, '1.005', [$invoice->id => 10], date: '2026-03-13');
    ($this->receive)(24, '1.20', [$invoice->id => 24], date: '2026-03-13');

    expect(($this->balances)($this->ar))->toBe([0, 0]);
});

it('clears what is left when the earlier parts were posted before each kept its home amount', function () {
    $invoice = ($this->invoice)('INV-1', 100, '1.005');
    ($this->receive)(33, '1.005', [$invoice->id => 33], date: '2026-03-11');
    ($this->receive)(33, '1.005', [$invoice->id => 33], date: '2026-03-11');
    DB::table('receipt_applications')->update(['home_amount_cents' => null]);

    ($this->receive)(34, '1.005', [$invoice->id => 34], date: '2026-03-12');

    expect(($this->balances)($this->ar))->toBe([0, 0]);
});

it('clears the receivable when prepayments applied automatically pay an invoice in parts', function () {
    foreach ([33, 33, 34] as $part) {
        ($this->receive)($part, '1.005');
    }

    $invoice = ($this->invoice)('INV-1', 100, '1.005');

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and(($this->balances)($this->ar))->toBe([0, 0]);
});

it('clears the payable to the cent when a bill is paid in parts', function () {
    $bill = ($this->bill)('BILL-1', 100, '1.005');

    $payments = collect([33, 33, 34])->map(fn (int $part): BillPayment => ($this->pay)($part, '1.005', [$bill->id => $part]));

    expect(($this->balances)($this->ap))->toBe([0, 0])
        ->and($this->vendor->fresh()->ap_balance_cents)->toBe(0);

    // Saving the first one again keeps it there.
    ($this->pay)(33, '1.005', [$bill->id => 33], $payments[0]->fresh());

    expect(($this->balances)($this->ap))->toBe([0, 0]);
});

it('books the exchange difference when a vendor prepayment is applied to a later bill', function () {
    $payment = ($this->pay)(100_000, '1.30');
    $bill = ($this->bill)('BILL-1', 100_000, '1.35');

    ($this->pay)(100_000, '1.30', [$bill->id => 100_000], $payment);

    // Paid 1,300 for a payable of 1,350: a gain.
    expect(($this->balances)($this->ap))->toBe([0, 0])
        ->and($this->exchange->fresh()->recomputeBalance())->toBe(-5_000);

    // Unapplied again, the payable is owed again and the gain is gone.
    ($this->pay)(100_000, '1.30', [], $payment->fresh());

    expect($this->exchange->fresh()->recomputeBalance())->toBe(0)
        ->and($bill->fresh()->amount_paid_cents)->toBe(0);
});
