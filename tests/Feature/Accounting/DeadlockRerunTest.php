<?php

use App\Actions\Banking\SaveDeposit;
use App\Actions\Sales\RefundSalesReceipt;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\AuditAction;
use App\Enums\DepositStatus;
use App\Enums\ReceiptStatus;
use App\Enums\SalesReceiptStatus;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\PeriodLockOverride;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\ReceiptRowLocks;
use App\Services\Posting\SalesReceiptPoster;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\OwnDatabase;

/*
 * MySQL gives a write up when it and another wait for each other. The Actions
 * and posters of receipts and deposits run theirs again (ReceiptRowLocks), once,
 * and it has to come out as if nothing had happened. An API write is never run
 * again: it closes over the route's model, which the first run leaves looking
 * saved, so a second one would skip the header and still answer 200.
 *
 * Only an outermost transaction is run again, and RefreshDatabase wraps every
 * test in one, so these have a database of their own.
 */

beforeEach(function () {
    OwnDatabase::open();
    $this->travelTo('2026-04-10 12:00:00');

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->uf = Account::query()->where('subtype', AccountSubtype::UndepositedFunds->value)->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    $this->saleData = fn (int $cents, string $memo): array => [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'memo' => $memo,
        'lines' => [['description' => $memo, 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id]],
    ];
    $this->paymentData = fn (int $cents, string $memo, ?int $invoiceId = null): array => [
        'contact_id' => $this->customer->id,
        'receipt_date' => '2026-04-01',
        'deposit_to_account_id' => $this->uf->id,
        'memo' => $memo,
        'amount_cents' => $cents,
        'applications' => $invoiceId === null ? [] : [['invoice_id' => $invoiceId, 'amount_cents' => $cents]],
    ];
    $this->depositData = fn (string $memo, int ...$saleIds): array => [
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-04-02',
        'memo' => $memo,
        'lines' => array_map(fn (int $id): array => [
            'sales_receipt_id' => $id, 'description' => $memo, 'amount_cents' => (int) SalesReceipt::findOrFail($id)->total_cents,
        ], $saleIds),
    ];

    $this->sale = function (int $cents = 5000): SalesReceipt {
        $sale = app(SaveSalesReceipt::class)->handle(($this->saleData)($cents, 'First'));
        app(SalesReceiptPoster::class)->post($sale);

        return $sale;
    };
    $this->invoice = function (int $cents = 9000): Invoice {
        $invoice = app(SaveInvoice::class)->handle([
            'contact_id' => $this->customer->id, 'invoice_date' => '2026-04-01', 'memo' => 'First',
            'lines' => [['description' => 'First', 'quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => $this->income->id]],
        ]);
        app(InvoicePoster::class)->post($invoice);

        return $invoice;
    };
    $this->payment = function (?int $invoiceId = null): CustomerReceipt {
        $payment = app(SaveReceipt::class)->handle(($this->paymentData)(3000, 'First', $invoiceId));
        app(ReceiptPoster::class)->post($payment);

        return $payment;
    };
    $this->deposit = function (int ...$saleIds): Deposit {
        $deposit = app(SaveDeposit::class)->handle(($this->depositData)('First', ...$saleIds));
        app(DepositPoster::class)->post($deposit);

        return $deposit;
    };

    $this->refund = fn (int $saleId): array => app(RefundSalesReceipt::class)->handle(SalesReceipt::findOrFail($saleId), ['refund_date' => '2026-04-03']);

    $this->audited = fn (AuditAction $action): int => AccountingAuditLog::query()->where('action', $action->value)->count();

    /*
     * Run a write that the database gives up to a deadlock at one statement of
     * its first run: the statement's number, or the first that matches a
     * pattern. Returns the statements of the first run and how many runs began.
     */
    $this->givenUp = function (int|string|null $at, Closure $write): array {
        $statements = [];
        $runs = 0;
        $died = false;

        Event::listen(TransactionBeginning::class, function () use (&$runs): void {
            $runs += DB::transactionLevel() === 1 ? 1 : 0;
        });
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($at, &$statements, &$runs, &$died): void {
            if ($runs !== 1 || DB::transactionLevel() === 0 || $died) {
                return;
            }

            $statements[] = $query->sql;

            if ($at !== null && (is_int($at) ? count($statements) === $at : preg_match($at, $query->sql) === 1)) {
                $died = true;

                throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        try {
            return [$write(), $statements, $runs];
        } finally {
            Event::forget(TransactionBeginning::class);
            Event::forget(QueryExecuted::class);
            expect($died)->toBe($at !== null, 'the write was to die at '.$at);
        }
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
    OwnDatabase::close();
});

/*
 * Each write: what there is before it, the write (given the ids, so that it
 * starts from models read before the transaction, as a page or a job does), the
 * statement that saves its header, and what has to be there afterwards.
 */
dataset('writes that are run again', [
    'a sales receipt is edited' => [
        fn () => ['sale' => ($this->sale)()->id],
        fn (array $ids) => app(SaveSalesReceipt::class)->handle(($this->saleData)(7000, 'Edited'), SalesReceipt::findOrFail($ids['sale'])),
        '/^update "sales_receipts" set .*"memo"/',
        function (array $ids) {
            $sale = SalesReceipt::findOrFail($ids['sale']);
            expect($sale->memo)->toBe('Edited')->and((int) $sale->total_cents)->toBe(7000)
                ->and($sale->lines->pluck('description')->all())->toBe(['Edited']);
        },
        // A sales receipt's own save writes no audit entry; its repost does.
        null,
    ],
    'a sales receipt is created' => [
        fn () => [],
        fn () => app(SaveSalesReceipt::class)->handle(($this->saleData)(7000, 'New')),
        '/^insert into "sales_receipts"/',
        function () {
            $sale = SalesReceipt::query()->sole();
            expect($sale->memo)->toBe('New')->and($sale->lines->pluck('description')->all())->toBe(['New'])
                ->and($sale->sales_receipt_no)->toBe('SR-000001');
        },
        null,
    ],
    'a payment is edited' => [
        fn () => ['invoice' => $invoice = ($this->invoice)()->id, 'other' => ($this->invoice)()->id, 'payment' => ($this->payment)($invoice)->id],
        fn (array $ids) => app(SaveReceipt::class)->handle(($this->paymentData)(4000, 'Edited', $ids['other']), CustomerReceipt::findOrFail($ids['payment'])),
        '/^update "customer_receipts" set .*"memo"/',
        function (array $ids, CustomerReceipt $saved) {
            $payment = CustomerReceipt::findOrFail($ids['payment']);
            expect($payment->memo)->toBe('Edited')->and((int) $payment->amount_cents)->toBe(4000)
                ->and($payment->applications->pluck('invoice_id')->all())->toBe([$ids['other']])
                // What the repost goes by: where it was applied before the edit.
                ->and($saved->previousApplicationInvoiceIds())->toBe([$ids['invoice']]);
        },
        AuditAction::CustomerReceiptUpdated,
    ],
    'a payment is created' => [
        fn () => ['invoice' => ($this->invoice)()->id],
        fn (array $ids) => app(SaveReceipt::class)->handle(($this->paymentData)(4000, 'New', $ids['invoice'])),
        '/^insert into "customer_receipts"/',
        function (array $ids) {
            $payment = CustomerReceipt::query()->sole();
            expect($payment->memo)->toBe('New')->and($payment->applications->pluck('invoice_id')->all())->toBe([$ids['invoice']]);
        },
        AuditAction::CustomerReceiptCreated,
    ],
    'a deposit is edited' => [
        fn () => ['sale' => $sale = ($this->sale)()->id, 'other' => ($this->sale)()->id, 'deposit' => ($this->deposit)($sale)->id],
        fn (array $ids) => app(SaveDeposit::class)->handle(($this->depositData)('Edited', $ids['other']), Deposit::findOrFail($ids['deposit'])),
        '/^update "deposits" set .*"memo"/',
        function (array $ids) {
            $deposit = Deposit::findOrFail($ids['deposit']);
            expect($deposit->memo)->toBe('Edited')->and($deposit->lines->pluck('sales_receipt_id')->all())->toBe([$ids['other']]);
        },
        AuditAction::DepositUpdated,
    ],
    'a deposit is created' => [
        fn () => ['sale' => ($this->sale)()->id],
        fn (array $ids) => app(SaveDeposit::class)->handle(($this->depositData)('New', $ids['sale'])),
        '/^insert into "deposits"/',
        function (array $ids) {
            $deposit = Deposit::query()->sole();
            expect($deposit->memo)->toBe('New')->and($deposit->lines->pluck('sales_receipt_id')->all())->toBe([$ids['sale']]);
        },
        AuditAction::DepositCreated,
    ],
    'an edited sales receipt is reposted' => [
        function () {
            $sale = ($this->sale)();
            app(SaveSalesReceipt::class)->handle(($this->saleData)(7000, 'Edited'), $sale);

            return ['sale' => $sale->id];
        },
        fn (array $ids) => app(SalesReceiptPoster::class)->repost(SalesReceipt::findOrFail($ids['sale'])),
        '/^delete from "journal_lines"/',
        fn (array $ids) => expect(SalesReceipt::findOrFail($ids['sale'])->journalEntry->totalDebitsCents())->toBe(7000)
            ->and(JournalEntry::query()->count())->toBe(1),
        AuditAction::SalesReceiptReposted,
    ],
    'a sales receipt is voided' => [
        fn () => ['sale' => ($this->sale)()->id],
        fn (array $ids) => app(SalesReceiptPoster::class)->void(SalesReceipt::findOrFail($ids['sale'])),
        '/^update "sales_receipts" set "status"/',
        fn (array $ids) => expect(SalesReceipt::findOrFail($ids['sale'])->status)->toBe(SalesReceiptStatus::Void)
            ->and(JournalEntry::query()->count())->toBe(2),
        AuditAction::SalesReceiptVoided,
    ],
    'an edited payment is reposted' => [
        function () {
            $payment = ($this->payment)($invoice = ($this->invoice)()->id);
            app(SaveReceipt::class)->handle(($this->paymentData)(4000, 'Edited', $invoice), $payment);

            return ['payment' => $payment->id, 'invoice' => $invoice];
        },
        fn (array $ids) => app(ReceiptPoster::class)->repost(CustomerReceipt::findOrFail($ids['payment'])),
        '/^delete from "journal_lines"/',
        fn (array $ids) => expect(CustomerReceipt::findOrFail($ids['payment'])->journalEntry->totalDebitsCents())->toBe(4000)
            ->and((int) Invoice::findOrFail($ids['invoice'])->amount_paid_cents)->toBe(4000),
        AuditAction::CustomerReceiptReposted,
    ],
    'a payment is voided' => [
        fn () => ['invoice' => $invoice = ($this->invoice)()->id, 'payment' => ($this->payment)($invoice)->id],
        fn (array $ids) => app(ReceiptPoster::class)->void(CustomerReceipt::findOrFail($ids['payment'])),
        '/^update "customer_receipts" set "status"/',
        fn (array $ids) => expect(CustomerReceipt::findOrFail($ids['payment'])->status)->toBe(ReceiptStatus::Void)
            ->and((int) Invoice::findOrFail($ids['invoice'])->amount_paid_cents)->toBe(0),
        AuditAction::CustomerReceiptVoided,
    ],
    "a sale's refund is voided" => [
        fn () => ['sale' => $sale = ($this->sale)()->id, 'refund' => ($this->refund)($sale)['receipt']->id],
        fn (array $ids) => app(ReceiptPoster::class)->void(CustomerReceipt::findOrFail($ids['refund'])),
        '/^update "customer_receipts" set "status"/',
        fn (array $ids) => expect(CustomerReceipt::findOrFail($ids['refund'])->status)->toBe(ReceiptStatus::Void)
            ->and(SalesReceipt::findOrFail($ids['sale'])->status)->toBe(SalesReceiptStatus::Posted),
        AuditAction::CustomerReceiptVoided,
    ],
    'a draft deposit is posted' => [
        fn () => ['deposit' => app(SaveDeposit::class)->handle(($this->depositData)('First', ($this->sale)()->id))->id],
        fn (array $ids) => app(DepositPoster::class)->post(Deposit::findOrFail($ids['deposit'])),
        '/^update "deposits" set "status"/',
        fn (array $ids) => expect(Deposit::findOrFail($ids['deposit'])->status)->toBe(DepositStatus::Posted)
            ->and(Deposit::findOrFail($ids['deposit'])->journalEntry->totalDebitsCents())->toBe(5000),
        AuditAction::DepositPosted,
    ],
    'an edited deposit is reposted' => [
        function () {
            $deposit = ($this->deposit)(($this->sale)()->id);
            app(SaveDeposit::class)->handle(($this->depositData)('Edited', ($this->sale)(700)->id), $deposit);

            return ['deposit' => $deposit->id];
        },
        fn (array $ids) => app(DepositPoster::class)->repost(Deposit::findOrFail($ids['deposit'])),
        '/^delete from "journal_lines"/',
        fn (array $ids) => expect(Deposit::findOrFail($ids['deposit'])->journalEntry->totalDebitsCents())->toBe(700),
        AuditAction::DepositReposted,
    ],
    'a deposit is voided' => [
        fn () => ['deposit' => ($this->deposit)(($this->sale)()->id)->id],
        fn (array $ids) => app(DepositPoster::class)->void(Deposit::findOrFail($ids['deposit'])),
        '/^update "deposits" set "status"/',
        fn (array $ids) => expect(Deposit::findOrFail($ids['deposit'])->status)->toBe(DepositStatus::Void),
        AuditAction::DepositVoided,
    ],
]);

it('runs a write again after a deadlock, and leaves every row as it would have been without one', function (Closure $before, Closure $write, string $header, Closure $after, ?AuditAction $action) {
    $ids = $before->call($this);
    $auditedBefore = $action === null ? 0 : ($this->audited)($action);

    $restore = OwnDatabase::snapshot();
    [, $statements, $runs] = ($this->givenUp)(null, fn () => $write->call($this, $ids));
    $undisturbed = OwnDatabase::rows();
    expect($runs)->toBe(1);

    // Once with the header saved and once when all of it is written.
    foreach ([$header, count($statements)] as $at) {
        $restore();

        [$result, , $runs] = ($this->givenUp)($at, fn () => $write->call($this, $ids));

        expect($runs)->toBe(2)->and(OwnDatabase::rows())->toEqual($undisturbed);
        $after->call($this, $ids, $result);

        if ($action !== null) {
            expect(($this->audited)($action) - $auditedBefore)->toBe(1);
        }
    }
})->with('writes that are run again');

it('runs a write once unless it may be run again', function (Closure $run, int $times) {
    $runs = 0;
    $write = function () use (&$runs): never {
        $runs++;

        throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
    };

    expect(fn () => $run->call($this, app(ReceiptRowLocks::class), $write))->toThrow(PDOException::class, 'Deadlock found')
        ->and($runs)->toBe($times);
})->with([
    'asked to, for a document that is reloaded' => [fn (ReceiptRowLocks $locks, Closure $write) => $locks->transaction(($this->sale)(), $write, rerun: true), 2],
    'asked to, for a new document' => [fn (ReceiptRowLocks $locks, Closure $write) => $locks->transaction(null, $write, rerun: true), 2],
    'not asked to' => [fn (ReceiptRowLocks $locks, Closure $write) => $locks->transaction(($this->sale)(), $write), 1],
    'a document that is not reloaded' => [fn (ReceiptRowLocks $locks, Closure $write) => $locks->transaction(($this->invoice)(), $write, rerun: true), 1],
    'a document not saved yet' => [fn (ReceiptRowLocks $locks, Closure $write) => $locks->transaction(new SalesReceipt, $write, rerun: true), 1],
    'inside a transaction of the caller' => [fn (ReceiptRowLocks $locks, Closure $write) => DB::transaction(fn () => $locks->transaction(($this->sale)(), $write, rerun: true)), 1],
    'while a closed period is overridden' => [fn (ReceiptRowLocks $locks, Closure $write) => PeriodLockOverride::run($this->company, fn () => $locks->transaction(($this->sale)(), $write, rerun: true)), 1],
]);

it('refunds a sale once, and keeps nothing of a refund lost to a deadlock', function () {
    $sale = ($this->sale)();
    $before = OwnDatabase::rows();
    $runs = 0;
    Event::listen(TransactionBeginning::class, function () use (&$runs): void {
        $runs += DB::transactionLevel() === 1 ? 1 : 0;
    });

    // It writes a credit memo and a receipt through other Actions and posters,
    // so it doesn't ask to be run again: the person or the client sends it again.
    expect(fn () => ($this->givenUp)('/^insert into "customer_receipts"/', fn () => ($this->refund)($sale->id)))->toThrow(PDOException::class, 'Deadlock found')
        ->and($runs)->toBe(1)
        ->and(OwnDatabase::rows())->toEqual($before);

    ($this->refund)($sale->id);
    expect($sale->fresh()->refundedCents())->toBe(5000);
});

it('never answers an API update with success when its header was lost to a deadlock', function (string $kind) {
    $headers = ['Authorization' => 'Bearer '.CompanyApiKey::mint($this->company, 'Test', $this->owner->id)['plaintext']];
    [$model, $path, $data] = match ($kind) {
        'invoice' => [($this->invoice)(), 'invoices', ['invoice_date' => '2026-04-01'] + ($this->saleData)(7000, 'Edited')],
        'sales receipt' => [($this->sale)(), 'sales-receipts', ($this->saleData)(7000, 'Edited')],
    };
    $url = "/api/v1/{$path}/{$model->id}";
    $table = $model->getTable();
    app()->forgetInstance('current_company');

    [$response, , $runs] = ($this->givenUp)("/^update \"{$table}\" set .*\"memo\"/", fn () => $this->putJson($url, $data, $headers));

    $response->assertServerError();
    expect($runs)->toBe(1)
        ->and(DB::table($table)->where('id', $model->id)->value('memo'))->toBe('First');

    // Nothing was kept of it, so the same request can simply be sent again.
    $this->putJson($url, $data, $headers)->assertOk()->assertJsonPath('data.memo', 'Edited')->assertJsonPath('data.total_cents', 7000);
    expect(DB::table($table)->where('id', $model->id)->value('memo'))->toBe('Edited');
})->with(['invoice', 'sales receipt']);

it('lets an API action lost to a deadlock be sent again with its Idempotency-Key', function () {
    $headers = ['Authorization' => 'Bearer '.CompanyApiKey::mint($this->company, 'Test', $this->owner->id)['plaintext'], 'Idempotency-Key' => 'void-1'];
    $sale = ($this->sale)();
    app()->forgetInstance('current_company');
    $void = fn () => $this->postJson("/api/v1/sales-receipts/{$sale->id}/void", [], $headers);

    [$response, , $runs] = ($this->givenUp)('/^update "sales_receipts" set "status"/', $void);

    // Not a 422 about the document, which would be stored and replayed.
    $response->assertServerError();
    expect($runs)->toBe(1)->and(DB::table('sales_receipts')->value('status'))->toBe(SalesReceiptStatus::Posted->value);

    $void()->assertOk()->assertHeaderMissing('Idempotent-Replayed');
    $void()->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    expect(DB::table('sales_receipts')->value('status'))->toBe(SalesReceiptStatus::Void->value)
        ->and(DB::table('journal_entries')->count())->toBe(2);
});
