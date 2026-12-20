<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\RunHomeCurrencyAdjustment;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Banking\SaveCheque;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CurrencyRevaluation;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * The period-end revaluation clears an account, customer or vendor that is at
 * zero in its own currency but still holds home cents. That difference is
 * realized, so it goes to Exchange Gain or Loss and stays there, unlike the
 * unrealized estimate on open balances that the next day reverses.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();

    $control = fn (string $code, string $column): Account => Account::query()->findOrFail($this->company->currencies()->where('currency_code', $code)->value($column));
    $this->accounts = [
        'USD AR' => $control('USD', 'ar_account_id'), 'USD AP' => $control('USD', 'ap_account_id'),
        'EUR AR' => $control('EUR', 'ar_account_id'), 'EUR AP' => $control('EUR', 'ap_account_id'),
        'USD bank' => app(SaveAccount::class)->handle(['code' => '1015', 'name' => 'USD Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']),
        'EUR bank' => app(SaveAccount::class)->handle(['code' => '1016', 'name' => 'EUR Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'EUR']),
        'USD card' => app(SaveAccount::class)->handle(['code' => '2115', 'name' => 'USD Visa', 'subtype' => AccountSubtype::CreditCard->value, 'currency_code' => 'USD']),
    ];
    $this->exchange = Account::query()->findOrFail($this->company->exchange_gain_loss_account_id);
    $this->unrealized = Account::query()->findOrFail($this->company->unrealized_gain_loss_account_id);
    $this->equity = Account::query()->where('subtype', AccountSubtype::Equity->value)->orderBy('code')->firstOrFail();
    $this->alice = Contact::create(['display_name' => 'Alice Inc.', 'is_customer' => true, 'is_vendor' => true, 'currency_code' => 'USD']);
    $this->bob = Contact::create(['display_name' => 'Bob LLC', 'is_customer' => true, 'is_vendor' => true, 'currency_code' => 'USD']);

    // Move foreign cents (debit positive) on an account at a rate, against equity.
    $this->move = function (string $account, int $foreign, string $rate, ?Contact $contact = null, string $date = '2026-03-05'): void {
        $entry = app(SaveJournalEntry::class)->handle(['entry_date' => $date, 'memo' => 'Move', 'lines' => [
            ['account_id' => $this->accounts[$account]->id, 'contact_id' => $contact?->id, 'fx_rate' => $rate, 'foreign_debit_cents' => max($foreign, 0), 'foreign_credit_cents' => max(-$foreign, 0)],
        ]]);
        $line = $entry->lines()->sole();
        $entry->lines()->create(['account_id' => $this->equity->id, 'debit_cents' => $line->credit_cents, 'credit_cents' => $line->debit_cents, 'line_order' => 1]);
        app(JournalPoster::class)->post($entry->fresh());
    };

    // A line with a home amount only, as entries made before foreign amounts were kept have.
    $this->homeOnly = function (string $account, int $home, string $date = '2026-03-05', ?Contact $contact = null): void {
        $entry = JournalEntry::create(['entry_no' => 'OLD-'.$date.'-'.$home, 'entry_date' => $date]);
        $entry->lines()->create(['account_id' => $this->accounts[$account]->id, 'contact_id' => $contact?->id, 'debit_cents' => max($home, 0), 'credit_cents' => max(-$home, 0), 'line_order' => 0]);
        $entry->lines()->create(['account_id' => $this->equity->id, 'debit_cents' => max(-$home, 0), 'credit_cents' => max($home, 0), 'line_order' => 1]);
        app(JournalPoster::class)->post($entry);
    };

    // An invoice to Alice or a bill from her, USD 1,000 at 1.35.
    $this->document = function (string $kind, string $date = '2026-03-05'): Invoice|Bill {
        $common = ['contact_id' => $this->alice->id, 'due_date' => '2026-03-31', 'currency_code' => 'USD', 'fx_rate' => '1.35'];
        $document = $kind === 'AR'
            ? Invoice::create([...$common, 'invoice_no' => 'INV-1', 'invoice_date' => $date])
            : Bill::create([...$common, 'bill_type' => 'vendor', 'bill_no' => 'BILL-1', 'bill_date' => $date]);
        $document->lines()->create([
            'account_id' => Account::query()->where('subtype', $kind === 'AR' ? AccountSubtype::Income->value : AccountSubtype::Expense->value)->orderBy('code')->value('id'),
            'description' => 'Goods', 'quantity' => '1', 'unit_price_cents' => 100_000,
            'line_subtotal_cents' => 100_000, 'line_tax_cents' => 0, 'line_total_cents' => 100_000, 'line_order' => 0,
        ]);
        app($kind === 'AR' ? InvoicePoster::class : BillPoster::class)->post($document);

        return $document->fresh();
    };

    // USD 1,000 from Alice, left on account or applied to an invoice.
    $this->receive = function (string $date, string $rate, ?Invoice $invoice = null, ?CustomerReceipt $receipt = null): CustomerReceipt {
        $saved = app(SaveReceipt::class)->handle([
            'contact_id' => $this->alice->id, 'receipt_date' => $date, 'amount_cents' => 100_000, 'fx_rate' => $rate, 'deposit_to_account_id' => $this->accounts['USD bank']->id,
            'applications' => $invoice === null ? [] : [['invoice_id' => $invoice->id, 'amount_cents' => 100_000]],
        ], $receipt?->fresh());
        $receipt === null ? app(ReceiptPoster::class)->post($saved) : app(ReceiptPoster::class)->repost($saved);

        return $saved->fresh();
    };

    $this->pay = function (string $date, string $rate, Bill $bill): void {
        app(BillPaymentPoster::class)->post(app(SaveBillPayment::class)->handle([
            'contact_id' => $this->alice->id, 'payment_type' => 'vendor', 'payment_date' => $date, 'amount_cents' => 100_000, 'fx_rate' => $rate,
            'paid_from_account_id' => $this->accounts['USD bank']->id, 'applications' => [['bill_id' => $bill->id, 'amount_cents' => 100_000]],
        ]));
    };

    $this->revalue = fn (string $date, array $rates = []): ?CurrencyRevaluation => app(RunHomeCurrencyAdjustment::class)->handle($this->company, CarbonImmutable::parse($date), $rates);

    $this->home = fn (Account $account, string $date, ?Contact $contact = null): int => (int) DB::table('journal_lines')
        ->where('account_id', $account->id)->where('is_posted', true)->where('entry_date', '<=', $date)
        ->when($contact !== null, fn ($q) => $q->where('contact_id', $contact->id))
        ->sum(DB::raw('debit_cents - credit_cents'));
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('clears an account at zero in its currency, for good', function (string $account, bool $hasContact) {
    $contact = $hasContact ? $this->alice : null;
    ($this->move)($account, 100_000, '1.35', $contact);
    ($this->move)($account, -100_000, '1.30', $contact, '2026-03-20');

    // No rate is needed: none is on file, and none is asked for.
    $revaluation = ($this->revalue)('2026-03-31');

    expect(($this->home)($this->accounts[$account], '2026-03-31'))->toBe(0)
        ->and(($this->home)($this->accounts[$account], '2026-12-31'))->toBe(0)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(5_000)
        ->and(($this->home)($this->unrealized, '2026-12-31'))->toBe(0)
        ->and($revaluation->journalEntry->entry_date->toDateString())->toBe('2026-03-31')
        ->and($revaluation->journalEntry->isBalanced())->toBeTrue()
        ->and($revaluation->reversal_entry_id)->toBeNull()
        ->and($this->accounts[$account]->fresh()->balance_cents)->toBe(0);

    // Nothing is left for the next period.
    expect(($this->revalue)('2026-04-30'))->toBeNull();
})->with([
    'USD receivable' => ['USD AR', true], 'USD payable' => ['USD AP', true], 'USD bank' => ['USD bank', false],
    'USD card' => ['USD card', false], 'EUR receivable' => ['EUR AR', true], 'EUR payable' => ['EUR AP', true], 'EUR bank' => ['EUR bank', false],
]);

it('posts nothing when an account is at zero in both currencies, or has no activity', function () {
    ($this->move)('USD AR', 100_000, '1.35', $this->alice);
    ($this->move)('USD AR', -100_000, '1.35', $this->alice, '2026-03-20');

    expect(($this->revalue)('2026-03-31'))->toBeNull()
        ->and(CurrencyRevaluation::query()->count())->toBe(0);
});

it('clears a settled customer while another still owes, and reverses only the estimate', function () {
    ($this->move)('USD AR', 100_000, '1.35', $this->alice);
    ($this->move)('USD AR', -100_000, '1.30', $this->alice, '2026-03-20');
    ($this->move)('USD AR', 200_000, '1.35', $this->bob);
    $this->alice->recomputeArBalance();

    $revaluation = ($this->revalue)('2026-03-31', ['USD' => '1.40']);

    expect(($this->home)($this->accounts['USD AR'], '2026-03-31'))->toBe(280_000)
        ->and(($this->home)($this->accounts['USD AR'], '2026-03-31', $this->alice))->toBe(0)
        ->and($this->alice->fresh()->ar_balance_cents)->toBe(0)
        ->and(($this->home)($this->exchange, '2026-03-31'))->toBe(5_000)
        ->and(($this->home)($this->unrealized, '2026-03-31'))->toBe(-10_000)
        // The day after, only the estimate on Bob's balance has gone.
        ->and(($this->home)($this->accounts['USD AR'], '2026-04-01'))->toBe(270_000)
        ->and(($this->home)($this->exchange, '2026-04-01'))->toBe(5_000)
        ->and(($this->home)($this->unrealized, '2026-04-01'))->toBe(0)
        ->and($revaluation->reversalEntry->lines()->where('account_id', $this->exchange->id)->exists())->toBeFalse();
});

it('treats customers who only net to zero together as open', function () {
    ($this->move)('USD AR', 100_000, '1.35', $this->alice);
    ($this->move)('USD AR', -100_000, '1.30', $this->bob, '2026-03-20');

    ($this->revalue)('2026-03-31');

    expect(($this->home)($this->accounts['USD AR'], '2026-03-31'))->toBe(0)
        ->and(($this->home)($this->unrealized, '2026-03-31'))->toBe(5_000)
        ->and(($this->home)($this->exchange, '2026-03-31'))->toBe(0)
        // Both are still to be settled, at their own rates.
        ->and(($this->home)($this->accounts['USD AR'], '2026-04-01'))->toBe(5_000);
});

it('leaves a home balance alone when its foreign amount was never recorded', function (string $account) {
    $contact = str_ends_with($account, 'AR') ? $this->alice : null;
    ($this->homeOnly)($account, 1_350_000, contact: $contact);

    expect(($this->revalue)('2026-03-31'))->toBeNull()
        ->and(($this->home)($this->accounts[$account], '2026-03-31'))->toBe(1_350_000);
})->with(['USD bank', 'USD AR']);

it('clears what a home-only correction left of a settled customer, but not on a bank account', function () {
    foreach (['USD AR' => $this->alice, 'USD bank' => null] as $account => $contact) {
        ($this->move)($account, 100_000, '1.35', $contact);
        ($this->move)($account, -100_000, '1.30', $contact, '2026-03-20');
        ($this->homeOnly)($account, -4_990, $contact === null ? '2026-03-21' : '2026-03-22', $contact);
    }

    ($this->revalue)('2026-03-31');

    expect(($this->home)($this->accounts['USD AR'], '2026-12-31'))->toBe(0)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(10)
        // A home-only line on a bank account may be money nobody recorded in USD.
        ->and(($this->home)($this->accounts['USD bank'], '2026-12-31'))->toBe(10);
});

it('treats a customer whose credit is still to be applied to an invoice as open', function () {
    $invoice = ($this->document)('AR');
    $receipt = ($this->receive)('2026-03-10', '1.30');

    ($this->revalue)('2026-03-31', ['USD' => '1.30']);

    expect(($this->home)($this->accounts['USD AR'], '2026-03-31'))->toBe(0)
        ->and(($this->home)($this->unrealized, '2026-03-31'))->toBe(5_000)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(0);

    // Applied in April, the payment realizes the difference once.
    ($this->receive)('2026-03-10', '1.30', $invoice, $receipt);

    expect(($this->home)($this->accounts['USD AR'], '2026-12-31'))->toBe(0)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(5_000)
        ->and(($this->home)($this->unrealized, '2026-12-31'))->toBe(0);
});

describe('an invoice or bill settled only after the date', function () {
    // USD 1,000 owing at 1.35 and an unapplied payment of USD 1,000 at 1.30, both in March.
    beforeEach(function () {
        $this->sign = fn (string $kind): int => $kind === 'AR' ? 1 : -1;
        $this->owingWithCredit = function (string $kind): Invoice|Bill {
            ($this->move)("USD {$kind}", -100_000 * ($this->sign)($kind), '1.30', $this->alice, '2026-03-10');

            return ($this->document)($kind);
        };
    });

    it('is an estimate on that date, and leaves the credit at its own rate', function (string $kind, string $how) {
        $document = ($this->owingWithCredit)($kind);

        match (true) {
            $how === 'void' => app($kind === 'AR' ? InvoicePoster::class : BillPoster::class)->void($document, CarbonImmutable::parse('2026-04-05')),
            $kind === 'AR' => ($this->receive)('2026-04-05', '1.35', $document),
            default => ($this->pay)('2026-04-05', '1.35', $document),
        };

        ($this->revalue)('2026-03-31', ['USD' => '1.30']);

        expect(($this->home)($this->accounts["USD {$kind}"], '2026-03-31'))->toBe(0)
            ->and(($this->home)($this->unrealized, '2026-03-31'))->toBe(5_000 * ($this->sign)($kind))
            ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(0)
            // Only the payment is left, at the rate it was made at.
            ->and(($this->home)($this->accounts["USD {$kind}"], '2026-12-31'))->toBe(-130_000 * ($this->sign)($kind));
    })->with(['AR', 'AP'])->with(['void', 'another payment']);

    it('is cleared for good from the day its balance was closed against the ledger', function (string $kind) {
        $document = ($this->owingWithCredit)($kind);
        $this->travelTo('2026-04-05 12:00:00');
        $closed = $kind === 'AR' ? app(InvoiceReconciler::class)->reconcileInvoice($document) : app(BillReconciler::class)->reconcileBill($document);
        expect($closed)->toBe(100_000);

        ($this->revalue)('2026-03-31', ['USD' => '1.30']);
        expect(($this->home)($this->exchange, '2026-12-31'))->toBe(0)
            ->and(($this->home)($this->accounts["USD {$kind}"], '2026-12-31'))->toBe(5_000 * ($this->sign)($kind));

        ($this->revalue)('2026-04-30');
        expect(($this->home)($this->exchange, '2026-12-31'))->toBe(5_000 * ($this->sign)($kind))
            ->and(($this->home)($this->accounts["USD {$kind}"], '2026-12-31'))->toBe(0);
    })->with(['AR', 'AP']);

    it('goes by the day the balance was closed where the organization is', function () {
        $this->company->update(['timezone' => 'America/Vancouver']);
        $invoice = ($this->owingWithCredit)('AR');

        // Still 31 March in Vancouver.
        $this->travelTo(CarbonImmutable::parse('2026-04-01 05:00:00', 'UTC'));
        app(InvoiceReconciler::class)->reconcileInvoice($invoice);
        $this->company->refresh();
        ($this->revalue)('2026-03-31');

        expect(($this->home)($this->accounts['USD AR'], '2026-12-31'))->toBe(0)
            ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(5_000);
    });

    it('treats a credit voided after the date the same way', function () {
        ($this->move)('USD AR', 100_000, '1.35', $this->alice);
        ($this->move)('USD AR', -100_000, '1.30', $this->alice, '2026-03-10');
        app(JournalPoster::class)->void(JournalEntry::query()->whereDate('entry_date', '2026-03-10')->sole(), CarbonImmutable::parse('2026-04-05'));

        ($this->revalue)('2026-03-31', ['USD' => '1.30']);

        expect(($this->home)($this->exchange, '2026-12-31'))->toBe(0)
            ->and(($this->home)($this->accounts['USD AR'], '2026-12-31'))->toBe(135_000);
    });
});

it('leaves an advance paid by a home-currency cheque alone, until the cheque is voided', function () {
    ($this->move)('USD AP', -100_000, '1.35', $this->alice);
    ($this->move)('USD AP', 100_000, '1.30', $this->alice, '2026-03-10');

    $cheque = app(SaveCheque::class)->handle([
        'bank_account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->whereNull('currency_code')->orderBy('code')->value('id'),
        'payee_contact_id' => $this->alice->id, 'cheque_date' => '2026-03-15', 'cheque_no' => '101',
        'lines' => [['account_id' => $this->accounts['USD AP']->id, 'contact_id' => $this->alice->id, 'description' => 'Advance', 'amount_cents' => 3_000]],
    ]);
    app(ChequePoster::class)->post($cheque);

    expect(($this->revalue)('2026-03-31'))->toBeNull()
        ->and(($this->home)($this->accounts['USD AP'], '2026-03-31'))->toBe(-2_000);

    app(ChequePoster::class)->void($cheque->fresh(), CarbonImmutable::parse('2026-04-05'));
    ($this->revalue)('2026-04-30');

    expect(($this->home)($this->accounts['USD AP'], '2026-12-31'))->toBe(0)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(-5_000);
});

it('does not clear the same balance twice when an earlier date is run after a later one', function () {
    ($this->move)('USD AR', 100_000, '1.35', $this->alice, '2026-02-05');
    ($this->move)('USD AR', -100_000, '1.30', $this->alice, '2026-02-20');

    ($this->revalue)('2026-03-31');
    ($this->revalue)('2026-02-28');

    expect(($this->home)($this->accounts['USD AR'], '2026-02-28'))->toBe(0)
        ->and(($this->home)($this->accounts['USD AR'], '2026-03-31'))->toBe(0)
        ->and(($this->home)($this->accounts['USD AR'], '2026-12-31'))->toBe(0)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(5_000)
        ->and(($this->home)($this->unrealized, '2026-12-31'))->toBe(0);
});

it('counts only what was posted by the date', function () {
    ($this->move)('USD AR', 100_000, '1.35', $this->alice);
    ($this->move)('USD AR', -100_000, '1.30', $this->alice, '2026-04-02');

    // Still open at the end of March, so it is an estimate that reverses.
    ($this->revalue)('2026-03-31', ['USD' => '1.40']);
    expect(($this->home)($this->exchange, '2026-03-31'))->toBe(0)
        ->and(($this->home)($this->unrealized, '2026-03-31'))->toBe(-5_000);

    ($this->revalue)('2026-04-30');
    expect(($this->home)($this->accounts['USD AR'], '2026-04-30'))->toBe(0)
        ->and(($this->home)($this->exchange, '2026-04-30'))->toBe(5_000)
        ->and(($this->home)($this->unrealized, '2026-04-30'))->toBe(0);
});
