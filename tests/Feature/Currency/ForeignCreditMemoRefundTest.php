<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Banking\SaveCheque;
use App\Actions\Sales\RecordCustomerRefund;
use App\Actions\Sales\SaveCreditMemo;
use App\Enums\AccountSubtype;
use App\Enums\ChequeStatus;
use App\Enums\ReceiptStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\FrankfurterProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\CurrencyRevaluationService;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\ReceiptPoster;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Paying back a credit memo in a foreign currency. The credit sits on that
 * currency's own receivable at the credit memo's rate, so the refund has to
 * take it off there, at that rate, while the money leaves the bank at its own
 * rate; the difference is a realized exchange gain or loss, as it is when a
 * foreign invoice is paid.
 *
 * A credit memo of 1,000.00 USD at 1.35 (1,350.00 CAD), refunded on a day whose
 * rate on file is 1.40.
 */

beforeEach(function () {
    // No test here may reach the real rate provider.
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    app(EnableCompanyCurrency::class)->handle($this->company, 'EUR');
    $this->company->refresh();

    $this->owner = actAsCompanyOwner($this->company);
    $this->actingAs($this->owner);

    $this->arUsd = Account::query()->findOrFail($this->company->currencies()->where('currency_code', 'USD')->value('ar_account_id'));
    $this->arHome = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->whereNull('currency_code')->firstOrFail();
    $this->exchange = Account::query()->findOrFail($this->company->exchange_gain_loss_account_id);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();

    $this->accounts = [
        'CAD bank' => Account::query()->where('subtype', AccountSubtype::Bank->value)->whereNull('currency_code')->orderBy('code')->firstOrFail(),
        'USD bank' => app(SaveAccount::class)->handle(['code' => '1015', 'name' => 'USD Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']),
        'EUR bank' => app(SaveAccount::class)->handle(['code' => '1016', 'name' => 'EUR Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'EUR']),
        'Undeposited Funds' => Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail(),
    ];

    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);

    ExchangeRate::create([
        'company_id' => null, 'base_code' => 'USD', 'quote_code' => 'CAD',
        'rate' => '1.40', 'rate_date' => '2026-04-01', 'source' => ExchangeRate::SOURCE_API,
    ]);

    // A posted USD credit memo.
    $this->memo = function (int $cents = 100_000, string $rate = '1.35'): CreditMemo {
        $memo = app(SaveCreditMemo::class)->handle([
            'contact_id' => $this->customer->id,
            'credit_memo_date' => '2026-03-01',
            'fx_rate' => $rate,
            'lines' => [['account_id' => $this->income->id, 'description' => 'Returned goods', 'quantity' => '1', 'unit_price_cents' => $cents]],
        ]);

        app(CreditMemoPoster::class)->post($memo);

        return $memo->fresh();
    };

    // A refund of it, posted: a cheque's draft is posted as its form would.
    $this->refund = function (CreditMemo $memo, string $method, string $from, ?int $cents = null, array $data = []): Cheque|CustomerReceipt {
        $refund = app(RecordCustomerRefund::class)->handle($memo->fresh(), [
            'method' => $method,
            'amount_cents' => $cents ?? (int) $memo->total_cents,
            'refund_date' => '2026-04-01',
            'bank_account_id' => $this->accounts[$from]->id,
            'deposit_to_account_id' => $this->accounts[$from]->id,
            ...$data,
        ]);

        if ($refund instanceof Cheque) {
            app(ChequePoster::class)->post($refund);
        }

        return $refund->fresh();
    };

    // An entry's lines, to read against what it should be.
    $this->lines = fn (JournalEntry $entry): array => $entry->lines()->with('account')->get()->map(fn (JournalLine $line): array => [
        $line->account->name,
        (int) $line->debit_cents - (int) $line->credit_cents,
        $line->currency_code === null ? null : $line->currency_code.' '.Currency::normalizeRate($line->fx_rate),
        (int) $line->foreign_debit_cents - (int) $line->foreign_credit_cents,
    ])->all();

    // [home, foreign] left on the USD receivable, and the customer's own share of it.
    $this->receivable = fn (): array => [
        'home' => (int) $this->arUsd->fresh()->balance_cents,
        'foreign' => $this->arUsd->fresh()->foreignBalanceCents(),
        'customer' => (int) $this->customer->fresh()->ar_balance_cents,
        'home control' => (int) $this->arHome->fresh()->balance_cents,
    ];

    $this->settled = ['home' => 0, 'foreign' => 0, 'customer' => 0, 'home control' => 0];

    // A refund as 1.5 booked it: the USD amount as CAD, on the CAD receivable.
    $this->misbooked = function (CreditMemo $memo): CustomerReceipt {
        $refund = CustomerReceipt::create([
            'contact_id' => $memo->contact_id, 'credit_memo_id' => $memo->id, 'receipt_no' => 'REC-OLD', 'receipt_date' => '2026-04-01',
            'deposit_to_account_id' => $this->accounts['CAD bank']->id, 'amount_cents' => -(int) $memo->total_cents, 'status' => ReceiptStatus::Draft,
        ]);

        $entry = JournalEntry::create(['entry_no' => 'JE-OLD', 'entry_date' => '2026-04-01', 'source_type' => CustomerReceipt::class, 'source_id' => $refund->id]);
        $entry->lines()->create(['account_id' => $this->accounts['CAD bank']->id, 'debit_cents' => 0, 'credit_cents' => (int) $memo->total_cents, 'line_order' => 0]);
        $entry->lines()->create(['account_id' => $this->arHome->id, 'debit_cents' => (int) $memo->total_cents, 'credit_cents' => 0, 'contact_id' => $memo->contact_id, 'line_order' => 1]);
        app(JournalPoster::class)->post($entry->refresh());

        $refund->forceFill(['status' => ReceiptStatus::Posted, 'journal_entry_id' => $entry->id, 'posted_at' => now()])->save();
        $refund->contact->recomputeArBalance();

        return $refund->fresh();
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

// ── What a refund posts ──────────────────────────────────────────────────────

it('pays a USD credit memo back out of a USD bank account by cheque', function () {
    $cheque = ($this->refund)(($this->memo)(), 'cheque', 'USD bank');

    expect($cheque->amount_cents)->toBe(100_000)
        ->and(Currency::normalizeRate($cheque->fx_rate))->toBe('1.4')
        ->and($cheque->home_amount_cents)->toBe(140_000)
        ->and(($this->lines)($cheque->journalEntry))->toBe([
            ['Accounts Receivable (USD)', 135_000, 'USD 1.35', 100_000],
            ['USD Chequing', -140_000, 'USD 1.4', -100_000],
            ['Exchange Gain or Loss', 5_000, null, 0],
        ])
        ->and($cheque->journalEntry->isBalanced())->toBeTrue()
        ->and(($this->receivable)())->toBe($this->settled);
});

it('pays a USD credit memo back out of a USD bank account by card', function () {
    $receipt = ($this->refund)(($this->memo)(), 'card', 'USD bank');

    expect($receipt->amount_cents)->toBe(-100_000)
        ->and($receipt->currency_code)->toBe('USD')
        ->and(Currency::normalizeRate($receipt->fx_rate))->toBe('1.4')
        ->and($receipt->home_amount_cents)->toBe(-140_000)
        ->and(($this->lines)($receipt->journalEntry))->toBe([
            ['USD Chequing', -140_000, 'USD 1.4', -100_000],
            ['Accounts Receivable (USD)', 135_000, 'USD 1.35', 100_000],
            ['Exchange Gain or Loss', 5_000, null, 0],
        ])
        ->and($receipt->journalEntry->isBalanced())->toBeTrue()
        ->and(($this->receivable)())->toBe($this->settled);
});

it('pays a USD credit memo back out of a CAD bank account by card, as a USD payment would be received into one', function () {
    $receipt = ($this->refund)(($this->memo)(), 'card', 'CAD bank');

    expect(($this->lines)($receipt->journalEntry))->toBe([
        ['Chequing', -140_000, null, 0],
        ['Accounts Receivable (USD)', 135_000, 'USD 1.35', 100_000],
        ['Exchange Gain or Loss', 5_000, null, 0],
    ])->and(($this->receivable)())->toBe($this->settled);
});

it('books the rate the bank used, and the gain, loss or nothing that leaves', function (string $method, string $from, string $rate, int $bankHome, int $exchange) {
    $memo = ($this->memo)();
    $refund = ($this->refund)($memo, $method, $from, data: ['fx_rate' => $rate]);

    expect((int) $this->accounts[$from]->fresh()->balance_cents)->toBe(-$bankHome)
        // A debit on the account is a loss: more went out than the credit was booked at.
        ->and((int) $refund->journalEntry->lines->where('account_id', $this->exchange->id)->sum(fn ($line) => $line->debit_cents - $line->credit_cents))->toBe($exchange)
        ->and($refund->journalEntry->isBalanced())->toBeTrue()
        ->and(($this->receivable)())->toBe($this->settled)
        ->and($memo->fresh()->isFullyRefunded())->toBeTrue();
})->with([
    ['cheque', 'USD bank'],
    ['card', 'USD bank'],
    ['card', 'CAD bank'],
])->with([
    'the credit memo\'s own rate' => ['1.35', 135_000, 0],
    'a higher rate, a loss' => ['1.40', 140_000, 5_000],
    'a lower rate, a gain' => ['1.30', 130_000, -5_000],
]);

it('leaves nothing on the receivable once a credit is refunded in parts that round', function () {
    // 100.01 USD at 1.33333333 is 133.35 CAD; its thirds round to 44.44, 44.44 and 44.45 or more.
    $memo = ($this->memo)(10_001, '1.33333333');
    expect($memo->home_total_cents)->toBe(13_335);

    ($this->refund)($memo, 'card', 'CAD bank', 3_333);
    expect(($this->receivable)())->toBe(['home' => -(13_335 - 4_444), 'foreign' => -6_668, 'customer' => -(13_335 - 4_444), 'home control' => 0])
        ->and($memo->fresh()->remainingRefundableCents())->toBe(6_668)
        ->and($memo->fresh()->isFullyRefunded())->toBeFalse();

    $middle = ($this->refund)($memo, 'cheque', 'USD bank', 3_333);
    ($this->refund)($memo, 'card', 'USD bank', 3_335);
    expect(($this->receivable)())->toBe($this->settled);

    // Taken out of the middle and recorded again, it still comes to zero.
    app(ChequePoster::class)->void($middle);
    expect($memo->fresh()->remainingRefundableCents())->toBe(3_333)
        ->and(($this->receivable)()['foreign'])->toBe(-3_333);

    ($this->refund)($memo, 'card', 'CAD bank', 3_333);
    expect(($this->receivable)())->toBe($this->settled);
});

it('clears the same amount when a refund already posted is posted again', function () {
    $memo = ($this->memo)(10_001, '1.33333333');
    $first = ($this->refund)($memo, 'card', 'CAD bank', 5_000);
    ($this->refund)($memo, 'cheque', 'USD bank', 5_001);

    $before = ($this->lines)($first->journalEntry);
    app(ReceiptPoster::class)->repost($first);

    expect(($this->lines)($first->fresh()->journalEntry))->toBe($before)
        ->and(($this->receivable)())->toBe($this->settled);
});

it('leaves a revaluation nothing to book on a credit that has been refunded', function () {
    ($this->refund)(($this->memo)(), 'card', 'CAD bank');

    // No USD is left anywhere, so no closing rate can make a gain or loss.
    expect(app(CurrencyRevaluationService::class)->revalue($this->company, CarbonImmutable::parse('2026-04-30'), ['USD' => '1.50']))->toBeNull();
});

it('revalues only the bank account once the credit has been refunded from it', function () {
    ($this->refund)(($this->memo)(), 'cheque', 'USD bank');

    $revaluation = app(CurrencyRevaluationService::class)->revalue($this->company, CarbonImmutable::parse('2026-04-30'), ['USD' => '1.50']);

    // 1,000.00 USD out of the bank, carried at 1.40, at 1.50: 100.00 CAD.
    expect(($this->lines)(JournalEntry::query()->findOrFail($revaluation->journal_entry_id)))->toBe([
        ['USD Chequing', -10_000, null, 0],
        ['Unrealized Gain or Loss', 10_000, null, 0],
    ]);
});

// ── Undoing one ──────────────────────────────────────────────────────────────

it('gives the credit back at its own rate when the refund is voided or deleted', function (string $method, string $from, string $undo) {
    $memo = ($this->memo)();
    $refund = ($this->refund)($memo, $method, $from);

    match (true) {
        $undo === 'delete' => app(TransactionDeleter::class)->delete($refund),
        $refund instanceof Cheque => app(ChequePoster::class)->void($refund),
        default => app(ReceiptPoster::class)->void($refund),
    };

    expect(($this->receivable)())->toBe(['home' => -135_000, 'foreign' => -100_000, 'customer' => -135_000, 'home control' => 0])
        ->and((int) $this->accounts[$from]->fresh()->balance_cents)->toBe(0)
        ->and($this->accounts[$from]->fresh()->foreignBalanceCents())->toBe(0)
        ->and((int) $this->exchange->fresh()->balance_cents)->toBe(0)
        ->and($memo->fresh()->remainingRefundableCents())->toBe(100_000);

    ($this->refund)($memo, $method, $from);
    expect(($this->receivable)())->toBe($this->settled);
})->with([
    ['cheque', 'USD bank'],
    ['card', 'USD bank'],
    ['card', 'CAD bank'],
])->with(['void', 'delete']);

// ── What is refused ──────────────────────────────────────────────────────────

it('refuses an account the credit can\'t be paid from, and writes nothing', function (string $method, string $from, string $field, string $message) {
    $memo = ($this->memo)();

    expect(fn () => ($this->refund)($memo, $method, $from))->toThrow(function (ValidationException $e) use ($memo, $field, $message) {
        expect($e->errors())->toBe([$field => [str_replace(':no', $memo->credit_memo_no, $message)]]);
    });

    expect(Cheque::query()->count() + CustomerReceipt::query()->count())->toBe(0)
        ->and($memo->fresh()->remainingRefundableCents())->toBe(100_000)
        ->and(($this->receivable)()['foreign'])->toBe(-100_000);
})->with([
    'a cheque on a CAD bank account' => ['cheque', 'CAD bank', 'bank_account_id', 'Credit memo :no is in USD, so a cheque that refunds it has to be drawn on a bank account in USD. To pay it from a bank account in CAD, refund it by card instead, at the rate your bank used.'],
    'a cheque on a EUR bank account' => ['cheque', 'EUR bank', 'bank_account_id', 'Credit memo :no is in USD, so a cheque that refunds it has to be drawn on a bank account in USD. To pay it from a bank account in CAD, refund it by card instead, at the rate your bank used.'],
    'a card refund out of Undeposited Funds' => ['card', 'Undeposited Funds', 'deposit_to_account_id', 'Credit memo :no is in USD, and a deposit from Undeposited Funds only takes receipts in CAD, so a refund from there could never be deposited. Choose the bank account the money leaves.'],
    'a card refund out of a EUR bank account' => ['card', 'EUR bank', 'deposit_to_account_id', 'Credit memo :no is in USD. Refund it from a bank account in USD or in CAD.'],
]);

it('asks for the rate when none is on file for the refund date', function () {
    $memo = ($this->memo)();

    expect(fn () => ($this->refund)($memo, 'card', 'CAD bank', data: ['refund_date' => '2026-03-15']))->toThrow(function (ValidationException $e) {
        expect($e->errors())->toBe(['fx_rate' => ['No USD exchange rate is on file for this date. Enter the rate your bank used.']]);
    });

    expect(CustomerReceipt::query()->count())->toBe(0);

    $refund = ($this->refund)($memo, 'card', 'CAD bank', data: ['refund_date' => '2026-03-15', 'fx_rate' => '1.36']);
    expect($refund->home_amount_cents)->toBe(-136_000)
        ->and(($this->receivable)())->toBe($this->settled);
});

it('refuses more than the credit left, in the credit memo\'s own currency', function () {
    $memo = ($this->memo)();
    ($this->refund)($memo, 'card', 'CAD bank', 60_000);

    expect(fn () => ($this->refund)($memo, 'cheque', 'USD bank', 40_001))->toThrow(ValidationException::class, '400.00');
});

it('holds a draft refund cheque to the credit\'s currency and receivable', function () {
    $memo = ($this->memo)();
    $draft = app(RecordCustomerRefund::class)->handle($memo, [
        'method' => 'cheque', 'amount_cents' => 100_000, 'refund_date' => '2026-04-01', 'bank_account_id' => $this->accounts['USD bank']->id,
    ]);

    $save = fn (string $bank, Account $receivable) => app(SaveCheque::class)->handle([
        'bank_account_id' => $this->accounts[$bank]->id, 'cheque_no' => $draft->cheque_no, 'cheque_date' => '2026-04-01', 'payee_contact_id' => $this->customer->id,
        'lines' => [['account_id' => $receivable->id, 'contact_id' => $this->customer->id, 'amount_cents' => 100_000]],
    ], $draft->fresh());

    expect(fn () => $save('CAD bank', $this->arUsd))->toThrow(PostingValidationException::class, 'This refund would pay out CAD, but the credit it pays back is in USD.')
        ->and(fn () => $save('USD bank', $this->arHome))->toThrow(PostingValidationException::class, 'its receivable line has to be on the USD Accounts Receivable account')
        ->and($draft->fresh()->bank_account_id)->toBe($this->accounts['USD bank']->id)
        ->and($save('USD bank', $this->arUsd)->lines)->toHaveCount(1);
});

it('splits a refund cheque between the credit and a fee without mixing their rates', function () {
    $memo = ($this->memo)(10_001, '1.33333333');
    $draft = app(RecordCustomerRefund::class)->handle($memo, [
        'method' => 'cheque', 'amount_cents' => 10_001, 'refund_date' => '2026-04-01', 'bank_account_id' => $this->accounts['USD bank']->id,
    ]);
    $charges = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $cheque = app(SaveCheque::class)->handle([
        'bank_account_id' => $draft->bank_account_id, 'cheque_no' => $draft->cheque_no, 'cheque_date' => '2026-04-01', 'payee_contact_id' => $this->customer->id,
        'lines' => [
            ['account_id' => $this->arUsd->id, 'contact_id' => $this->customer->id, 'amount_cents' => 9_001],
            ['account_id' => $charges->id, 'amount_cents' => 1_000],
        ],
    ], $draft);
    app(ChequePoster::class)->post($cheque);

    // 90.01 USD comes off the credit at 1.33333333; the fee converts at the cheque's 1.40.
    expect(($this->lines)($cheque->fresh()->journalEntry))->toBe([
        ['Accounts Receivable (USD)', 12_001, 'USD 1.33333333', 9_001],
        [$charges->name, 1_400, 'USD 1.4', 1_000],
        ['USD Chequing', -14_001, 'USD 1.4', -10_001],
        ['Exchange Gain or Loss', 600, null, 0],
    ]);
});

it('clears a credit at its own rate after the credit memo has moved to another customer', function () {
    $memo = ($this->memo)();
    $first = ($this->refund)($memo, 'cheque', 'USD bank', 33_333, data: ['fx_rate' => '1.40']);
    $second = app(RecordCustomerRefund::class)->handle($memo->fresh(), ['method' => 'cheque', 'amount_cents' => 33_333, 'refund_date' => '2026-04-01', 'bank_account_id' => $this->accounts['USD bank']->id]);

    // As books can hold it: the credit moved, its refunds still with the customer who was paid.
    $other = Contact::create(['display_name' => 'Other US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $memo->forceFill(['contact_id' => $other->id])->save();

    app(ChequePoster::class)->repost($first->fresh());
    app(ChequePoster::class)->post($second->fresh());
    ($this->refund)($memo->fresh(), 'card', 'CAD bank', 33_334, data: ['fx_rate' => '1.38']);

    expect((int) $this->arUsd->fresh()->balance_cents)->toBe(0)
        ->and($this->arUsd->fresh()->foreignBalanceCents())->toBe(0);
});

it('keeps the credit memo\'s rate while a posted refund has cleared the credit at it', function () {
    $memo = ($this->memo)();
    $refund = ($this->refund)($memo, 'card', 'CAD bank', 50_000);

    $edit = fn (string $rate) => app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'credit_memo_date' => '2026-03-01', 'fx_rate' => $rate,
        'lines' => [['account_id' => $this->income->id, 'description' => 'Returned goods', 'quantity' => '1', 'unit_price_cents' => 100_000]],
    ], $memo->fresh());

    expect(fn () => $edit('1.38'))->toThrow(PostingValidationException::class, 'This credit memo has been refunded at its exchange rate, so the rate can\'t change. Remove its refunds first.');

    $edit('1.35');

    app(ReceiptPoster::class)->void($refund);
    expect(Currency::normalizeRate($edit('1.38')->fx_rate))->toBe('1.38');
});

it('still refuses to refund a foreign-currency payment', function () {
    $payment = CustomerReceipt::create([
        'contact_id' => $this->customer->id, 'receipt_no' => 'REC-USD', 'receipt_date' => '2026-03-01', 'deposit_to_account_id' => $this->accounts['USD bank']->id,
        'amount_cents' => 50_000, 'currency_code' => 'USD', 'fx_rate' => '1.35', 'status' => ReceiptStatus::Draft,
    ]);
    app(ReceiptPoster::class)->post($payment);

    expect(fn () => app(RecordCustomerRefund::class)->handle($payment->fresh(), [
        'method' => 'card', 'amount_cents' => 50_000, 'refund_date' => '2026-04-01', 'deposit_to_account_id' => $this->accounts['USD bank']->id,
    ]))->toThrow(ValidationException::class, 'Refunding a foreign-currency payment isn\'t supported yet.');
});

it('asks for the rate when the rate provider can\'t be reached', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));
    app()->instance(ExchangeRateProvider::class, new FrankfurterProvider('https://rates.invalid/v1'));

    expect(fn () => ($this->refund)(($this->memo)(), 'card', 'CAD bank', data: ['refund_date' => '2026-03-15']))
        ->toThrow(ValidationException::class, 'No USD exchange rate is on file for this date.');

    expect(CustomerReceipt::query()->count())->toBe(0);
});

// ── Home-currency credit memos ───────────────────────────────────────────────

it('posts a home-currency refund as it always has', function (string $method, string $from) {
    $this->customer->update(['currency_code' => null]);
    $memo = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'credit_memo_date' => '2026-03-01',
        'lines' => [['account_id' => $this->income->id, 'description' => 'Returned goods', 'quantity' => '1', 'unit_price_cents' => 100_000]],
    ]);
    app(CreditMemoPoster::class)->post($memo);

    $refund = ($this->refund)($memo->fresh(), $method, $from);
    $lines = ($this->lines)($refund->journalEntry);

    expect($lines)->toHaveCount(2)
        ->and($lines)->toContain([$this->accounts[$from]->name, -100_000, null, 0], ['Accounts Receivable', 100_000, null, 0])
        ->and($refund->fx_rate)->toBeNull()
        ->and($refund->home_amount_cents)->toBeNull()
        ->and(($this->receivable)())->toBe($this->settled);

    if ($refund instanceof CustomerReceipt) {
        expect($refund->currency_code)->toBeNull();
    }
})->with([['cheque', 'CAD bank'], ['card', 'CAD bank'], ['card', 'Undeposited Funds']]);

it('takes no exchange rate and no foreign bank account on a home-currency refund', function () {
    $this->customer->update(['currency_code' => null]);
    $memo = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->customer->id, 'credit_memo_date' => '2026-03-01',
        'lines' => [['account_id' => $this->income->id, 'description' => 'Returned goods', 'quantity' => '1', 'unit_price_cents' => 100_000]],
    ]);
    app(CreditMemoPoster::class)->post($memo);

    expect(fn () => ($this->refund)($memo, 'card', 'CAD bank', data: ['fx_rate' => '1.40']))->toThrow(PostingValidationException::class, 'home currency')
        ->and(fn () => ($this->refund)($memo, 'cheque', 'USD bank'))->toThrow(ValidationException::class, 'Refund from a bank account in CAD.')
        ->and(fn () => ($this->refund)($memo, 'card', 'USD bank'))->toThrow(ValidationException::class, 'Select an account to refund from.')
        ->and(CustomerReceipt::query()->count())->toBe(0);
});

// ── Refunds booked before 1.5.8 ──────────────────────────────────────────────

it('finds a refund booked in the wrong currency, which undoing and recording again puts right', function (string $undo, int $leftInApril) {
    $memo = ($this->memo)();
    $old = ($this->misbooked)($memo);

    // The customer looks 350.00 in credit, and 1,000.00 USD stays on the receivable.
    expect(($this->receivable)())->toBe(['home' => -135_000, 'foreign' => -100_000, 'customer' => -35_000, 'home control' => 100_000]);

    $this->artisan('integrity:check', ['company' => $this->company->id, '--no-alert' => true])
        ->expectsOutputToContain("Card refund REC-OLD (#{$old->id}) pays back credit memo {$memo->credit_memo_no}, which is in USD, but was booked as CAD. Void it and refund the credit memo again.")
        ->assertFailed();

    // Posting it again as it is would repeat the mistake.
    expect(fn () => app(ReceiptPoster::class)->repost($old))->toThrow(PostingValidationException::class, 'This refund would pay out CAD, but the credit it pays back is in USD.');

    $undo === 'void' ? app(ReceiptPoster::class)->void($old->fresh()) : app(TransactionDeleter::class)->delete($old->fresh());
    ($this->refund)($memo, 'card', 'CAD bank', data: ['fx_rate' => '1.38']);

    expect(($this->receivable)())->toBe($this->settled)
        ->and((int) $this->accounts['CAD bank']->fresh()->balance_cents)->toBe(-138_000);

    // A void is dated today, so reports up to yesterday still count the wrong refund; a delete takes it out of its own date.
    $april = JournalLine::query()->where('account_id', $this->arHome->id)->where('is_posted', true)->whereDate('entry_date', '<=', '2026-04-30');
    expect((int) $april->sum('debit_cents') - (int) (clone $april)->sum('credit_cents'))->toBe($leftInApril);

    $this->artisan('integrity:check', ['company' => $this->company->id, '--no-alert' => true])->assertSuccessful();
})->with([['void', 100_000], ['delete', 0]]);

it('refuses to post a draft refund cheque left from before', function () {
    $memo = ($this->memo)();
    $old = app(SaveCheque::class)->handle([
        'bank_account_id' => $this->accounts['CAD bank']->id, 'cheque_no' => '900', 'cheque_date' => '2026-04-01', 'payee_contact_id' => $this->customer->id,
        'lines' => [['account_id' => $this->arHome->id, 'contact_id' => $this->customer->id, 'amount_cents' => 100_000]],
    ]);
    $old->forceFill(['credit_memo_id' => $memo->id])->save();

    expect(fn () => app(ChequePoster::class)->post($old->fresh()))->toThrow(PostingValidationException::class, 'This refund would pay out CAD, but the credit it pays back is in USD.')
        ->and($old->fresh()->status)->toBe(ChequeStatus::Draft)
        ->and((int) $this->arHome->fresh()->balance_cents)->toBe(0);
});

// ── The pages ────────────────────────────────────────────────────────────────

it('offers the accounts that can pay the credit memo back, with the rate for the day', function () {
    $memo = ($this->memo)();

    $page = Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.show', ['company' => $this->company, 'credit_memo' => $memo])
        ->call('openRefund')
        ->assertSet('refundMethod', 'cheque')
        ->assertSet('refundBankAccountId', $this->accounts['USD bank']->id)
        ->assertSet('refundDepositToAccountId', $this->accounts['USD bank']->id)
        ->assertSee('Amount (USD)')
        ->set('refundMethod', 'card')
        ->set('refundDate', '2026-04-01')
        ->assertSet('fx_rate', '1.4')
        ->assertSeeHtml('data-test="fx-rate-field"')
        ->assertSee('1,000.00 USD is 1,400.00 CAD at this rate.');

    expect($page->instance()->refundBankAccounts->pluck('id')->all())->toBe([$this->accounts['USD bank']->id])
        ->and($page->instance()->refundDepositAccounts->pluck('id')->first())->toBe($this->accounts['USD bank']->id)
        ->and($page->instance()->refundDepositAccounts->pluck('id')->all())->toContain($this->accounts['CAD bank']->id)
        ->not->toContain($this->accounts['EUR bank']->id)
        ->not->toContain($this->accounts['Undeposited Funds']->id);

    // The bank's own rate, for a refund out of the CAD account.
    $page->set('refundDepositToAccountId', $this->accounts['CAD bank']->id)
        ->set('fx_rate', '1.3725')
        ->call('submitRefund')
        ->assertHasNoErrors()
        ->assertSee('1,000.00 USD');

    $refund = CustomerReceipt::query()->where('credit_memo_id', $memo->id)->firstOrFail();

    expect(($this->lines)($refund->journalEntry))->toBe([
        ['Chequing', -137_250, null, 0],
        ['Accounts Receivable (USD)', 135_000, 'USD 1.35', 100_000],
        ['Exchange Gain or Loss', 2_250, null, 0],
    ])->and(($this->receivable)())->toBe($this->settled);
});

it('asks for a rate on the page when none is on file, and names an account it can\'t use', function () {
    $memo = ($this->memo)();

    Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.show', ['company' => $this->company, 'credit_memo' => $memo])
        ->call('openRefund')
        ->set('refundMethod', 'card')
        ->set('refundDate', '2026-03-15')
        ->assertSet('fx_rate', '')
        ->call('submitRefund')
        ->assertHasErrors(['fx_rate'])
        ->set('fx_rate', '1.36')
        ->set('refundDepositToAccountId', $this->accounts['Undeposited Funds']->id)
        ->call('submitRefund')
        ->assertHasErrors(['refundDepositToAccountId']);

    expect(CustomerReceipt::query()->count())->toBe(0);
});

it('starts with the card when there is no bank account to draw a cheque on', function () {
    $this->accounts['USD bank']->update(['is_active' => false]);

    Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.show', ['company' => $this->company, 'credit_memo' => ($this->memo)()])
        ->call('openRefund')
        ->assertSet('refundMethod', 'card')
        ->assertSet('refundDepositToAccountId', $this->accounts['CAD bank']->id)
        ->set('refundMethod', 'cheque')
        ->assertSee('there is no bank account in USD to draw a cheque on');
});

it('posts the draft refund cheque from its form, at the rate typed there', function () {
    $memo = ($this->memo)();

    Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.show', ['company' => $this->company, 'credit_memo' => $memo])
        ->call('openRefund')
        ->set('refundDate', '2026-04-01')
        ->call('submitRefund')
        ->assertHasNoErrors()
        ->assertRedirect();

    $draft = Cheque::query()->where('credit_memo_id', $memo->id)->firstOrFail();
    expect($draft->status)->toBe(ChequeStatus::Draft);

    Livewire::actingAs($this->owner)
        ->test('pages::cheques.form', ['company' => $this->company, 'cheque' => $draft])
        ->assertSet('lines.0.account_id', $this->arUsd->id)
        ->assertSet('lines.0.contact_id', $this->customer->id)
        ->assertSet('fx_rate', '1.4')
        ->set('fx_rate', '1.32')
        ->call('postCheque')
        ->assertHasNoErrors();

    expect(($this->lines)($draft->fresh()->journalEntry))->toBe([
        ['Accounts Receivable (USD)', 135_000, 'USD 1.35', 100_000],
        ['USD Chequing', -132_000, 'USD 1.32', -100_000],
        ['Exchange Gain or Loss', -3_000, null, 0],
    ])->and(($this->receivable)())->toBe($this->settled);
});

it('shows what each refund was paid in', function () {
    $memo = ($this->memo)();
    ($this->misbooked)($memo);

    Livewire::actingAs($this->owner)
        ->test('pages::credit-memos.show', ['company' => $this->company, 'credit_memo' => $memo->fresh()])
        ->assertSee('Refunded 1,000.00 of 1,000.00 USD')
        ->assertSee('1,000.00 CAD');
});
