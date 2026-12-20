<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\RunHomeCurrencyAdjustment;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CurrencyRevaluation;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Services\Posting\InvoicePoster;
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
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail();
    $invoice = Invoice::create([
        'contact_id' => $this->alice->id, 'invoice_no' => 'INV-1', 'invoice_date' => '2026-03-05', 'due_date' => '2026-03-31',
        'currency_code' => 'USD', 'fx_rate' => '1.35',
    ]);
    $invoice->lines()->create([
        'account_id' => $income->id, 'description' => 'Sale', 'quantity' => '1', 'unit_price_cents' => 100_000,
        'line_subtotal_cents' => 100_000, 'line_tax_cents' => 0, 'line_total_cents' => 100_000, 'line_order' => 0,
    ]);
    app(InvoicePoster::class)->post($invoice);

    $payment = fn (array $applications): array => [
        'contact_id' => $this->alice->id, 'receipt_date' => '2026-03-10', 'amount_cents' => 100_000, 'fx_rate' => '1.30',
        'deposit_to_account_id' => $this->accounts['USD bank']->id, 'applications' => $applications,
    ];
    $receipt = app(SaveReceipt::class)->handle($payment([]));
    app(ReceiptPoster::class)->post($receipt);

    ($this->revalue)('2026-03-31', ['USD' => '1.30']);

    expect(($this->home)($this->accounts['USD AR'], '2026-03-31'))->toBe(0)
        ->and(($this->home)($this->unrealized, '2026-03-31'))->toBe(5_000)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(0);

    // Applied in April, the payment realizes the difference once.
    $saved = app(SaveReceipt::class)->handle($payment([['invoice_id' => $invoice->id, 'amount_cents' => 100_000]]), $receipt->fresh());
    app(ReceiptPoster::class)->repost($saved);

    expect(($this->home)($this->accounts['USD AR'], '2026-12-31'))->toBe(0)
        ->and(($this->home)($this->exchange, '2026-12-31'))->toBe(5_000)
        ->and(($this->home)($this->unrealized, '2026-12-31'))->toBe(0);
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
