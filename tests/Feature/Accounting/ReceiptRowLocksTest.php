<?php

use App\Actions\Banking\SaveDeposit;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\DepositStatus;
use App\Enums\ReceiptStatus;
use App\Enums\SalesReceiptStatus;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Exceptions\Posting\PostingValidationException;
use App\Exceptions\Posting\ReceiptOnDepositException;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Services\Deletion\TransactionDeleter;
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

    // The receipts and deposits a write locks, each table where it first locks it.
    $this->lockOrder = fn (array $statements): array => array_values(array_unique(array_map(
        fn (array $s): string => $s[1],
        array_filter($statements, fn (array $s): bool => $s[2] && in_array($s[1], ['sales_receipts', 'customer_receipts', 'deposits'], true)),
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
