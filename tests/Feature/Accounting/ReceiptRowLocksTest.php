<?php

use App\Actions\Banking\SaveDeposit;
use App\Actions\Sales\RecordCustomerRefund;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\CreditMemoStatus;
use App\Enums\DepositStatus;
use App\Enums\ReceiptStatus;
use App\Enums\RefundMethod;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\ReceiptOnDepositException;
use App\Exceptions\Posting\SalesReceiptRefundedException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\ReceiptRowLocks;
use App\Services\Posting\SalesReceiptPoster;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/*
 * Voiding, editing and reposting a receipt, and everything a deposit does with
 * one, start by locking its row (ReceiptRowLocks), and the checks made then
 * read with locking reads. Two connections can't race on SQLite, so these tests
 * pin what the race depends on: which statement comes first in the transaction,
 * the order rows are locked in, and that what is decided comes from the locked
 * row, not from a model read earlier.
 *
 * SQLite has no FOR UPDATE and its grammar leaves it out. The one set here
 * writes it as a comment, so the query log shows which reads lock. On MySQL the
 * log has the real thing.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    $this->saleData = fn (int $cents = 5000): array => [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'lines' => [['description' => 'Order', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id]],
    ];
    $this->sale = function (int $cents = 5000): SalesReceipt {
        $sale = app(SaveSalesReceipt::class)->handle(($this->saleData)($cents));
        app(SalesReceiptPoster::class)->post($sale);

        return $sale->fresh();
    };

    $this->paymentData = fn (int $cents = 3000): array => [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'amount_cents' => $cents,
        'applications' => [],
    ];
    $this->payment = function (int $cents = 3000): CustomerReceipt {
        $payment = app(SaveReceipt::class)->handle(($this->paymentData)($cents));
        app(ReceiptPoster::class)->post($payment);

        return $payment->fresh();
    };

    $this->depositData = fn (SalesReceipt|CustomerReceipt ...$receipts): array => [
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-04-02',
        'lines' => array_map(fn ($receipt): array => $receipt instanceof SalesReceipt
            ? ['sales_receipt_id' => $receipt->id, 'amount_cents' => (int) $receipt->total_cents]
            : ['customer_receipt_id' => $receipt->id, 'amount_cents' => (int) $receipt->amount_cents], $receipts),
    ];
    $this->deposit = function (SalesReceipt|CustomerReceipt ...$receipts): Deposit {
        $deposit = app(SaveDeposit::class)->handle(($this->depositData)(...$receipts));
        app(DepositPoster::class)->post($deposit);

        return $deposit->fresh();
    };

    /*
     * Run a write and return its statements from the moment its transaction
     * begins, each as [verb, table, locks]. A write that changes a row locks it.
     */
    $this->statements = function (Closure $write): array {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value): string
                {
                    return $value === true ? '/* for update */' : '';
                }
            });
        }

        $base = DB::transactionLevel();
        $log = null;

        Event::listen(TransactionBeginning::class, function () use ($base, &$log): void {
            $log ??= DB::transactionLevel() > $base ? [] : null;
        });
        DB::listen(function ($query) use (&$log): void {
            if ($log === null || ! preg_match('/^(select|insert|update|delete)\b.*?(?:from|into|update)?\s*[`"](\w+)[`"]/is', $query->sql, $verb)) {
                return;
            }
            preg_match('/\b(?:from|into|update)\s+[`"](\w+)[`"]/i', $query->sql, $table);

            $log[] = [strtolower($verb[1]), $table[1] ?? '', strtolower($verb[1]) !== 'select' || str_contains(strtolower($query->sql), 'for update')];
        });

        $write();

        return $log ?? [];
    };

    // The credit memo and the receipt that refund a sale, whole or the first $lines of it.
    $this->refund = fn (SalesReceipt $sale, array $data = []): array => app(RefundSalesReceipt::class)->handle($sale, ['refund_date' => '2026-04-03'] + $data);
    $this->memoData = fn (int $cents): array => [
        'contact_id' => $this->customer->id,
        'credit_memo_date' => '2026-04-03',
        'lines' => [['description' => 'Order', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id]],
    ];

    // The receipts, credit memos and deposits a write locks, each table where it first locks it.
    $this->lockOrder = fn (array $statements): array => array_values(array_unique(array_map(
        fn (array $s): string => $s[1],
        array_filter($statements, fn (array $s): bool => $s[2] && in_array($s[1], ['sales_receipts', 'credit_memos', 'customer_receipts', 'deposits'], true)),
    )));
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('locks the sales receipt before anything else', function (Closure $write) {
    $sale = ($this->sale)();

    $statements = ($this->statements)(fn () => $write->call($this, $sale));

    expect($statements[0])->toBe(['select', 'sales_receipts', true]);
})->with([
    'void' => [function (SalesReceipt $sale) {
        app(SalesReceiptPoster::class)->void($sale);
    }],
    'repost' => [function (SalesReceipt $sale) {
        app(SalesReceiptPoster::class)->repost($sale);
    }],
    'save' => [function (SalesReceipt $sale) {
        app(SaveSalesReceipt::class)->handle(($this->saleData)(6000), $sale);
    }],
    'delete' => [function (SalesReceipt $sale) {
        app(TransactionDeleter::class)->delete($sale);
    }],
]);

it('locks the customer payment before anything else', function (Closure $write) {
    $payment = ($this->payment)();

    $statements = ($this->statements)(fn () => $write->call($this, $payment));

    expect($statements[0])->toBe(['select', 'customer_receipts', true]);
})->with([
    'void' => [function (CustomerReceipt $payment) {
        app(ReceiptPoster::class)->void($payment);
    }],
    'repost' => [function (CustomerReceipt $payment) {
        app(ReceiptPoster::class)->repost($payment);
    }],
    'save' => [function (CustomerReceipt $payment) {
        app(SaveReceipt::class)->handle(($this->paymentData)(4000), $payment);
    }],
    'delete' => [function (CustomerReceipt $payment) {
        app(TransactionDeleter::class)->delete($payment);
    }],
]);

it('locks a deposit\'s receipts first, sales receipts then payments, and the deposit after them', function (Closure $write, bool $new = false) {
    $payment = ($this->payment)();
    $sale = ($this->sale)();
    $other = ($this->sale)(700);
    $deposit = $new ? new Deposit : ($this->deposit)($payment, $sale);

    $statements = ($this->statements)(fn () => $write->call($this, $deposit, $payment, $sale, $other));

    expect($statements[0])->toBe(['select', 'sales_receipts', true])
        ->and($statements[1])->toBe(['select', 'customer_receipts', true])
        ->and(($this->lockOrder)($statements))->toBe(['sales_receipts', 'customer_receipts', 'deposits']);
})->with([
    'void' => [function (Deposit $deposit) {
        app(DepositPoster::class)->void($deposit);
    }],
    'repost' => [function (Deposit $deposit) {
        app(DepositPoster::class)->repost($deposit);
    }],
    'save, taking every receipt off' => [function (Deposit $deposit) {
        app(SaveDeposit::class)->handle(['lines' => [['account_id' => $this->income->id, 'amount_cents' => 100]]] + ($this->depositData)(), $deposit);
    }],
    'save, putting another on' => [function (Deposit $deposit, CustomerReceipt $payment, SalesReceipt $sale, SalesReceipt $other) {
        app(SaveDeposit::class)->handle(($this->depositData)($payment, $sale, $other), $deposit);
    }],
    'delete' => [function (Deposit $deposit) {
        app(TransactionDeleter::class)->delete($deposit);
    }],
    'a new deposit' => [function (Deposit $deposit, CustomerReceipt $payment, SalesReceipt $sale) {
        ($this->deposit)($payment, $sale);
    }, true],
]);

it('keeps that order over the API, where If-Match locks the record itself', function (string $verb, string $path) {
    $payment = ($this->payment)();
    $sale = ($this->sale)();
    $deposit = ($this->deposit)($payment, $sale);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);
    $headers = ['Authorization' => "Bearer {$plain}", 'If-Match' => '"'.$deposit->row_version.'"'];
    $body = $verb === 'patch' ? ($this->depositData)($sale) : [];

    $statements = ($this->statements)(function () use ($verb, $path, $deposit, $body, $headers) {
        $this->json(strtoupper($verb), "/api/v1/deposits/{$deposit->id}{$path}", $body, $headers)->assertOk();
    });

    expect($statements[0])->toBe(['select', 'sales_receipts', true])
        ->and(($this->lockOrder)($statements))->toBe(['sales_receipts', 'customer_receipts', 'deposits']);
})->with([
    'update' => ['patch', ''],
    'void' => ['post', '/void'],
]);

it('keeps that order on the deposit form', function () {
    $payment = ($this->payment)();
    $sale = ($this->sale)();
    $deposit = ($this->deposit)($payment, $sale);

    $statements = ($this->statements)(function () use ($deposit) {
        Livewire::test('pages::deposits.form', ['company' => $this->company, 'deposit' => $deposit])
            ->set('memo', 'Counter')
            ->call('save')
            ->assertHasNoErrors();
    });
    $first = array_values(array_filter($statements, fn (array $s): bool => $s[2] && $s[1] !== 'edit_locks'))[0];

    expect($first)->toBe(['select', 'sales_receipts', true])
        ->and(($this->lockOrder)($statements))->toBe(['sales_receipts', 'customer_receipts', 'deposits']);
});

it('looks for the deposit that holds a receipt with a locking read, after locking the receipt', function (string $kind, Closure $write) {
    $receipt = $kind === 'sale' ? ($this->sale)() : ($this->payment)();
    $deposit = ($this->deposit)($receipt);
    $receipt = $receipt->fresh();

    $statements = ($this->statements)(function () use ($write, $receipt, $deposit) {
        expect(fn () => $write->call($this, $receipt))->toThrow(ReceiptOnDepositException::class, $deposit->deposit_no);
    });

    expect($statements)->toContain(['select', 'deposit_lines', true])
        ->and($statements[0][2])->toBeTrue();
})->with([
    'void a sale' => ['sale', function (SalesReceipt $sale) {
        app(SalesReceiptPoster::class)->void($sale);
    }],
    'edit a sale' => ['sale', function (SalesReceipt $sale) {
        app(SaveSalesReceipt::class)->handle(($this->saleData)(6000), $sale);
    }],
    'void a payment' => ['payment', function (CustomerReceipt $payment) {
        app(ReceiptPoster::class)->void($payment);
    }],
    'edit a payment' => ['payment', function (CustomerReceipt $payment) {
        app(SaveReceipt::class)->handle(($this->paymentData)(4000), $payment);
    }],
]);

it('looks for another deposit of the same receipt with a locking read once its own lines are written', function () {
    $sale = ($this->sale)();

    $statements = ($this->statements)(fn () => app(SaveDeposit::class)->handle(($this->depositData)($sale)));

    $onLines = array_values(array_filter($statements, fn (array $s): bool => $s[1] === 'deposit_lines' && $s[2]));

    // Not a delete first either: deleting no rows locks the gap they would be in.
    expect($onLines)->toBe([['insert', 'deposit_lines', true], ['select', 'deposit_lines', true]]);
});

it('refuses a second deposit of a receipt that only the locking read sees', function () {
    $sale = ($this->sale)();
    $first = ($this->deposit)($sale);

    // A draft written without the first check, as it is when that check's
    // snapshot is older than the first deposit.
    $second = Deposit::create(['deposit_no' => 'DEP-RACE', 'deposit_date' => '2026-04-02', 'bank_account_id' => $this->bank->id, 'status' => DepositStatus::Draft]);
    $second->lines()->create(['source_type' => 'customer_receipt', 'sales_receipt_id' => $sale->id, 'amount_cents' => 5000, 'line_order' => 0]);

    expect(fn () => app(DepositPoster::class)->ensureOnNoOtherDeposit($second))
        ->toThrow(PostingValidationException::class, "Receipt {$sale->sales_receipt_no} is already on deposit {$first->deposit_no}.");
});

it('decides on the receipt as it now is, not as it was when it was read', function () {
    $sale = ($this->sale)();
    $staleSale = fn (): SalesReceipt => tap(SalesReceipt::findOrFail($sale->id), fn (SalesReceipt $r) => $r->setRawAttributes(['status' => 'posted', 'voided_at' => null] + $r->getAttributes(), sync: true));
    $payment = ($this->payment)();
    $stalePayment = fn (): CustomerReceipt => tap(CustomerReceipt::findOrFail($payment->id), fn (CustomerReceipt $r) => $r->setRawAttributes(['status' => 'posted', 'voided_at' => null] + $r->getAttributes(), sync: true));

    app(SalesReceiptPoster::class)->void($sale);
    app(ReceiptPoster::class)->void($payment);
    $entries = JournalEntry::query()->count();

    expect(fn () => app(SalesReceiptPoster::class)->void($staleSale()))->toThrow(RuntimeException::class, 'already voided')
        ->and(fn () => app(SalesReceiptPoster::class)->repost($staleSale()))->toThrow(RuntimeException::class, 'voided')
        ->and(fn () => app(SaveSalesReceipt::class)->handle(($this->saleData)(100), $staleSale()))->toThrow(PostingValidationException::class, 'already voided')
        ->and(fn () => app(ReceiptPoster::class)->void($stalePayment()))->toThrow(RuntimeException::class, 'already voided')
        ->and(fn () => app(ReceiptPoster::class)->repost($stalePayment()))->toThrow(RuntimeException::class, 'voided')
        ->and(fn () => app(SaveReceipt::class)->handle(($this->paymentData)(100), $stalePayment()))->toThrow(PostingValidationException::class, 'already voided')
        ->and(JournalEntry::query()->count())->toBe($entries)
        ->and($sale->fresh()->status)->toBe(SalesReceiptStatus::Void)
        ->and((int) $sale->fresh()->total_cents)->toBe(5000)
        ->and($payment->fresh()->status)->toBe(ReceiptStatus::Void);
});

it('compares an edit with the total the deposit banked, not with one read before it changed', function () {
    $sale = ($this->sale)(5000);
    $stale = SalesReceipt::findOrFail($sale->id);

    // Since $stale was read, the sale became 60.00 and a deposit took it.
    app(SaveSalesReceipt::class)->handle(($this->saleData)(6000), $sale);
    app(SalesReceiptPoster::class)->repost($sale);
    ($this->deposit)($sale->fresh());

    expect(fn () => app(SaveSalesReceipt::class)->handle(($this->saleData)(5000), $stale))->toThrow(ReceiptOnDepositException::class)
        ->and((int) $sale->fresh()->total_cents)->toBe(6000);
});

it('decides on the deposit as it now is too', function () {
    $sale = ($this->sale)();
    $deposit = ($this->deposit)($sale);
    $stale = fn (): Deposit => tap(Deposit::findOrFail($deposit->id), fn (Deposit $d) => $d->setRawAttributes(['status' => 'posted', 'voided_at' => null] + $d->getAttributes(), sync: true));

    app(DepositPoster::class)->void($deposit);
    $entries = JournalEntry::query()->count();

    expect(fn () => app(DepositPoster::class)->void($stale()))->toThrow(RuntimeException::class, 'already voided')
        ->and(fn () => app(DepositPoster::class)->repost($stale()))->toThrow(RuntimeException::class, 'voided')
        ->and(fn () => app(SaveDeposit::class)->handle(($this->depositData)($sale), $stale()))->toThrow(PostingValidationException::class, 'already voided')
        ->and($deposit->fresh()->status)->toBe(DepositStatus::Void)
        ->and(JournalEntry::query()->count())->toBe($entries);
});

it('stops when a receipt joins the deposit between reading its lines and locking it', function (Closure $write, string $exception) {
    $deposit = ($this->deposit)(($this->sale)());
    $late = ($this->sale)(700);

    // Put $late on the deposit at the moment the write's transaction begins.
    $joined = false;
    Event::listen(TransactionBeginning::class, function () use ($deposit, $late, &$joined): void {
        if (! $joined) {
            $joined = true;
            $deposit->lines()->create(['source_type' => 'customer_receipt', 'sales_receipt_id' => $late->id, 'amount_cents' => 700, 'line_order' => 9]);
        }
    });

    expect(fn () => $write->call($this, $deposit))->toThrow($exception, 'Someone else opened or changed this deposit')
        ->and($joined)->toBeTrue()
        ->and(Deposit::findOrFail($deposit->id)->status)->toBe(DepositStatus::Posted);
})->with([
    'void' => [function (Deposit $deposit) {
        app(DepositPoster::class)->void($deposit);
    }, PostingValidationException::class],
    'delete' => [function (Deposit $deposit) {
        app(TransactionDeleter::class)->delete($deposit);
    }, DeletionBlockedException::class],
]);

it('refuses a receipt that has been deleted since it was read', function () {
    $sale = ($this->sale)();
    $stale = SalesReceipt::findOrFail($sale->id);
    app(TransactionDeleter::class)->delete($sale);

    expect(fn () => app(SalesReceiptPoster::class)->void($stale))
        ->toThrow(PostingValidationException::class, 'This sales receipt has already been deleted.')
        ->and(app(ReceiptRowLocks::class)->ahead(null))->toBe(['customer' => [], 'sales' => []]);
});

it('runs the write again when the database gives it up to a deadlock', function () {
    // Every test runs in a transaction, and only the outermost can be run
    // again, so this one goes to a connection of its own.
    config(['database.connections.row_locks' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('row_locks');
    $runs = 0;

    try {
        $result = app(ReceiptRowLocks::class)->transaction(null, function () use (&$runs): string {
            if (++$runs === 1) {
                throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }

            return 'written';
        });
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('row_locks');
    }

    expect($result)->toBe('written')
        ->and($runs)->toBe(2);
});

/*
 * The refund of a sales receipt is a credit memo and the receipt that pays it
 * back. Writing to either moves the sale's version, so the sale is locked first
 * there too, as it is by its own void, which then reads the credit memos.
 */

it('locks the sale before the credit memo and the receipt that refund it', function (Closure $write, array $order) {
    $sale = ($this->sale)();
    ['credit_memo' => $memo, 'receipt' => $refund] = ($this->refund)($sale);

    $statements = ($this->statements)(fn () => $write->call($this, $memo->fresh(), $refund->fresh()));

    expect($statements[0])->toBe(['select', 'sales_receipts', true])
        ->and($statements[1][0])->toBe('select')
        ->and($statements[1][2])->toBeTrue()
        ->and(($this->lockOrder)($statements))->toBe($order);
})->with([
    'save the credit memo' => [function (CreditMemo $memo) {
        app(SaveCreditMemo::class)->handle(($this->memoData)(5000), $memo);
    }, ['sales_receipts', 'credit_memos']],
    'repost the credit memo' => [function (CreditMemo $memo) {
        app(CreditMemoPoster::class)->repost($memo);
    }, ['sales_receipts', 'credit_memos']],
    'void the refund' => [function (CreditMemo $memo, CustomerReceipt $refund) {
        app(ReceiptPoster::class)->void($refund);
    }, ['sales_receipts', 'credit_memos', 'customer_receipts']],
    'delete the refund' => [function (CreditMemo $memo, CustomerReceipt $refund) {
        app(TransactionDeleter::class)->delete($refund);
    }, ['sales_receipts', 'credit_memos', 'customer_receipts']],
]);

it('locks the sale before its credit memo once the refund is off it', function (Closure $write) {
    $sale = ($this->sale)();
    ['credit_memo' => $memo, 'receipt' => $refund] = ($this->refund)($sale);
    app(ReceiptPoster::class)->void($refund);

    if ($write->call($this, null) === 'delete') {
        app(TransactionDeleter::class)->delete($refund->fresh());
    }

    $statements = ($this->statements)(fn () => $write->call($this, $memo->fresh()));

    expect($statements[0])->toBe(['select', 'sales_receipts', true])
        ->and(array_slice(($this->lockOrder)($statements), 0, 2))->toBe(['sales_receipts', 'credit_memos']);
})->with([
    'void the credit memo' => [function (?CreditMemo $memo) {
        return $memo === null ? 'void' : app(CreditMemoPoster::class)->void($memo);
    }],
    'delete the credit memo' => [function (?CreditMemo $memo) {
        return $memo === null ? 'delete' : app(TransactionDeleter::class)->delete($memo);
    }],
    'pay it back again' => [function (?CreditMemo $memo) {
        return $memo === null ? 'void' : app(RecordCustomerRefund::class)->handle($memo, [
            'method' => RefundMethod::Card, 'amount_cents' => 5000, 'refund_date' => '2026-04-04', 'deposit_to_account_id' => $this->uf->id,
        ]);
    }],
]);

it('locks the sale first when it is refunded, and counts its refunds with a locking read once the new one is written', function () {
    $sale = ($this->sale)();

    $statements = ($this->statements)(fn () => ($this->refund)($sale));
    $written = array_search(['insert', 'credit_memos', true], $statements, true);
    $before = array_slice($statements, 0, $written);
    $after = array_slice($statements, $written);

    expect($statements[0])->toBe(['select', 'sales_receipts', true])
        // The one lock taken before it is on the newest credit memo, to number
        // this one; a locking read of the sale's refunds would lock a gap.
        ->and(count(array_keys($before, ['select', 'credit_memos', true], true)))->toBe(1)
        ->and(count(array_keys($after, ['select', 'credit_memos', true], true)))->toBeGreaterThan(0)
        ->and(($this->lockOrder)($statements))->toBe(['sales_receipts', 'credit_memos', 'customer_receipts']);
});

it('refuses a refund overtaken by another that only the locking read sees', function () {
    $sale = ($this->sale)();

    // The other refund turns up once this one has read what is left, as it does
    // when a plain read's snapshot is older than that refund.
    $overtaken = false;
    CreditMemo::created(function (CreditMemo $memo) use ($sale, &$overtaken): void {
        if (! $overtaken) {
            $overtaken = true;
            CreditMemo::create(['contact_id' => $memo->contact_id, 'credit_memo_no' => 'CM-OTHER', 'credit_memo_date' => '2026-04-03', 'status' => CreditMemoStatus::Posted])
                ->forceFill(['sales_receipt_id' => $sale->id, 'total_cents' => 5000])->save();
        }
    });

    expect(fn () => ($this->refund)($sale))->toThrow(SalesReceiptRefundedException::class, '0.00 of that sale is left to refund')
        ->and($overtaken)->toBeTrue()
        ->and(CustomerReceipt::query()->count())->toBe(0);
});

it('keeps that order over the API when a credit memo or its refund carries If-Match', function (string $path, Closure $record) {
    $sale = ($this->sale)();
    $refund = ($this->refund)($sale);
    $record = $record($refund)->fresh();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test', $this->owner->id);

    if ($record instanceof CreditMemo) {
        app(ReceiptPoster::class)->void($refund['receipt']);
    }

    $statements = ($this->statements)(function () use ($path, $record, $plain) {
        $this->postJson("/api/v1/{$path}/{$record->id}/void", [], ['Authorization' => "Bearer {$plain}", 'If-Match' => '"'.$record->row_version.'"'])->assertOk();
    });

    expect($statements[0])->toBe(['select', 'sales_receipts', true])
        ->and(($this->lockOrder)($statements)[1])->toBe('credit_memos');
})->with([
    'credit memo' => ['credit-memos', fn (array $refund) => $refund['credit_memo']],
    'refund' => ['receipts', fn (array $refund) => $refund['receipt']],
]);

it('looks for the refunds of a sale with a locking read, after locking the sale', function (Closure $write, int $lockingReads) {
    $sale = ($this->sale)();
    ['credit_memo' => $memo] = ($this->refund)($sale, ['lines' => ($this->memoData)(3000)['lines']]);
    ($this->refund)($sale->fresh(), ['lines' => ($this->memoData)(1000)['lines']]);

    $statements = ($this->statements)(function () use ($write, $sale, $memo) {
        expect(fn () => $write->call($this, $sale->fresh(), $memo->fresh()))->toThrow(SalesReceiptRefundedException::class);
    });

    expect($statements[0])->toBe(['select', 'sales_receipts', true])
        ->and(count(array_keys($statements, ['select', 'credit_memos', true], true)))->toBe($lockingReads);
})->with([
    'void the sale' => [function (SalesReceipt $sale) {
        app(SalesReceiptPoster::class)->void($sale);
    }, 1],
    'shrink the sale' => [function (SalesReceipt $sale) {
        app(SaveSalesReceipt::class)->handle(($this->saleData)(2000), $sale);
    }, 1],
    // Its own row, then its siblings.
    'grow one of them' => [function (SalesReceipt $sale, CreditMemo $memo) {
        app(SaveCreditMemo::class)->handle(($this->memoData)(4500), $memo);
    }, 2],
]);

it('decides on the credit memo as it now is, not as it was when it was read', function () {
    $sale = ($this->sale)();
    ['credit_memo' => $memo, 'receipt' => $refund] = ($this->refund)($sale);
    $stale = fn (): CreditMemo => tap(CreditMemo::findOrFail($memo->id), fn (CreditMemo $m) => $m->setRawAttributes(['status' => 'posted', 'voided_at' => null] + $m->getAttributes(), sync: true));

    app(ReceiptPoster::class)->void($refund);
    app(CreditMemoPoster::class)->void($memo);
    $entries = JournalEntry::query()->count();

    expect(fn () => app(CreditMemoPoster::class)->void($stale()))->toThrow(RuntimeException::class, 'already voided')
        ->and(fn () => app(CreditMemoPoster::class)->repost($stale()))->toThrow(RuntimeException::class, 'voided')
        ->and(fn () => app(SaveCreditMemo::class)->handle(($this->memoData)(100), $stale()))->toThrow(PostingValidationException::class, 'already voided')
        ->and(JournalEntry::query()->count())->toBe($entries)
        ->and($memo->fresh()->status)->toBe(CreditMemoStatus::Void);
});

it('locks a refunded payment before the refund that pays it back', function () {
    $payment = ($this->payment)();
    $refund = app(RecordCustomerRefund::class)->handle($payment, [
        'method' => RefundMethod::Card, 'amount_cents' => 1000, 'refund_date' => '2026-04-03', 'deposit_to_account_id' => $this->uf->id,
    ]);

    expect(app(ReceiptRowLocks::class)->ahead($refund))->toBe(['customer' => [$payment->id], 'sales' => [], 'credit_memos' => []]);
});
