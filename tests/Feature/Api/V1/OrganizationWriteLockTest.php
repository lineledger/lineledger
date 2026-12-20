<?php

use App\Actions\Accounting\SaveAccount;
use App\Actions\Companies\PurgeCompany;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\DepositStatus;
use App\Enums\InvoiceStatus;
use App\Enums\StockAdjustmentReason;
use App\Enums\TaxReturnPaymentDirection;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\PaymentTerm;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\Posting\InvoicePoster;
use App\Support\Api\OrganizationWriteLock;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Api\WatchApiWriteLocks;
use Tests\Support\Backup\BackupRoundTrip;
use Tests\Support\Connect\ConnectLink;

/*
 * API writes are taken one at a time per organization: each begins its
 * transaction by locking the organization's row in api_write_locks
 * (OrganizationWriteLock). Two connections can't race on SQLite, so these pin
 * what the race depends on: that the lock is the first statement, on the right
 * row, for every write route; that nothing else touches that row; and what
 * happens to a request that waited while its record changed.
 *
 * WatchApiWriteLocks checks the first part for every request of the whole
 * Feature/Api/V1 suite. The walk below makes sure each write route is in it.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['costing_method' => 'weighted_average', 'currency_code' => 'CAD']);
    $this->headers = ['Authorization' => 'Bearer '.CompanyApiKey::mint($this->company, 'Test')['plaintext']];

    app()->instance('current_company', $this->company);
    $account = fn (AccountSubtype $subtype): int => (int) Account::query()->where('subtype', $subtype->value)->where('name', '!=', 'Accumulated Depreciation')->orderBy('code')->firstOrFail()->id;
    $this->income = $account(AccountSubtype::Income);
    $this->expense = $account(AccountSubtype::Expense);
    $this->bank = $account(AccountSubtype::Bank);
    $this->uf = $account(AccountSubtype::UndepositedFunds);
    $this->fixedAsset = $account(AccountSubtype::FixedAsset);
    $this->savings = (int) app(SaveAccount::class)->handle(['code' => '1011', 'name' => 'Savings', 'subtype' => AccountSubtype::Bank->value])->id;
    $this->customer = (int) Contact::create(['display_name' => 'Acme', 'is_customer' => true])->id;
    $this->vendor = (int) Contact::create(['display_name' => 'Supply Co', 'is_vendor' => true])->id;
    $this->tracked = (int) Item::factory()->tracked()->create(['inventory_asset_account_id' => $account(AccountSubtype::Inventory), 'cogs_account_id' => $account(AccountSubtype::CostOfGoodsSold)])->id;
    $this->agency = (int) TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id;
    app()->forgetInstance('current_company');

    $this->line = ['description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income];
    $this->invoice = ['contact_id' => $this->customer, 'invoice_date' => '2026-05-20', 'lines' => [$this->line]];

    // Send a write and return its data, failing with the answer if it was refused.
    $this->write = function (string $method, string $path, array $data = [], array $headers = []): array {
        $response = $this->json($method, "/api/v1/{$path}", $data, $headers + $this->headers);
        expect($response->isSuccessful())->toBeTrue("{$method} {$path} answered {$response->status()}: ".mb_substr((string) $response->getContent(), 0, 400));

        return $response->status() === 204 ? [] : (array) $response->json('data');
    };
    $this->draftInvoice = fn (): int => (int) ($this->write)('POST', 'invoices', ['post' => false] + $this->invoice)['id'];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('begins every write route of the API with the organization\'s lock', function () {
    RateLimiter::for('api', fn () => Limit::none());
    fakeWebhookDns();
    Queue::fake([DeliverWebhook::class]);
    $write = $this->write;
    $payment = ['contact_id' => $this->customer, 'receipt_date' => '2026-05-21', 'deposit_to_account_id' => $this->uf, 'amount_cents' => 5000];
    $refund = ['refund_date' => '2026-05-22', 'deposit_to_account_id' => $this->uf, 'amount_cents' => 1000];
    $draft = ['post' => false];

    // What each resource is created with, and the actions that follow its update.
    $walk = [
        'customers' => [['display_name' => 'New customer']],
        'vendors' => [['display_name' => 'New vendor']],
        'employees' => [['display_name' => 'New employee']],
        'accounts' => [['code' => '4999', 'name' => 'Other sales', 'subtype' => AccountSubtype::Income->value]],
        'items' => [['name' => 'Widget', 'sku' => 'W-1', 'type' => 'service', 'income_account_id' => $this->income]],
        'tax-agencies' => [['name' => 'Agency', 'payable_account_id' => (int) DB::table('tax_agencies')->where('id', $this->agency)->value('payable_account_id')]],
        'tax-codes' => [['code' => 'ZZ', 'name' => 'Zed', 'rate_basis_points' => 500, 'applies_to' => 'both', 'agency_id' => $this->agency]],
        'payment-terms' => [['name' => 'Net 45', 'days' => 45]],
        'payment-methods' => [['name' => 'Barter']],
        'asset-categories' => [['name' => 'Vehicles']],
        'assets' => [['name' => 'Van', 'asset_account_id' => $this->fixedAsset, 'acquired_date' => '2026-01-15', 'cost_cents' => 4500000]],
        'invoices' => [$draft + $this->invoice, ['post', 'void']],
        'receipts' => [$draft + $payment, ['post', 'void']],
        'sales-receipts' => [$draft + ['receipt_date' => '2026-05-20', 'deposit_to_account_id' => $this->uf, 'lines' => [$this->line]], ['post', 'void']],
        'credit-memos' => [$draft + ['contact_id' => $this->customer, 'credit_memo_date' => '2026-05-20', 'lines' => [$this->line]], ['post', 'void']],
        'bills' => [$draft + ['contact_id' => $this->vendor, 'bill_date' => '2026-05-20', 'lines' => [['account_id' => $this->expense] + $this->line]], ['post', 'void']],
        'cheques' => [$draft + ['bank_account_id' => $this->bank, 'cheque_no' => '1001', 'cheque_date' => '2026-05-20', 'payee_name' => 'Hydro', 'lines' => [['account_id' => $this->expense, 'amount_cents' => 7500]]], ['post', 'void']],
        'deposits' => [$draft + ['bank_account_id' => $this->bank, 'deposit_date' => '2026-05-20', 'lines' => [['account_id' => $this->income, 'amount_cents' => 7500]]], ['post', 'void']],
        'transfers' => [$draft + ['from_account_id' => $this->bank, 'to_account_id' => $this->savings, 'transfer_date' => '2026-05-20', 'from_amount_cents' => 2500, 'to_amount_cents' => 2500], ['post', 'void']],
        'journal-entries' => [$draft + ['entry_date' => '2026-05-20', 'lines' => [['account_id' => $this->bank, 'debit_cents' => 100, 'credit_cents' => 0], ['account_id' => $this->income, 'debit_cents' => 0, 'credit_cents' => 100]]], ['post', 'void']],
        'stock-adjustments' => [$draft + ['adjustment_date' => '2026-05-20', 'reason' => StockAdjustmentReason::OpeningBalance->value, 'lines' => [['item_id' => $this->tracked, 'qty_change' => '10', 'unit_cost_cents' => 500]]], ['post', 'void']],
        'sales-orders' => [['contact_id' => $this->customer, 'order_date' => '2026-05-20', 'lines' => [$this->line]], ['cancel']],
        'tax-returns' => [['tax_agency_id' => $this->agency, 'period_start' => '2026-01-01', 'period_end' => '2026-03-31']],
        'webhook-endpoints' => [['url' => 'https://hooks.example.com/lineledger', 'events' => ['items.*']], ['ping', 'rotate']],
    ];

    foreach ($walk as $uri => $steps) {
        [$data, $actions] = $steps + [1 => []];

        $id = $write('POST', $uri, $data)['id'];
        $write('PUT', "{$uri}/{$id}", $data);

        foreach ($actions as $action) {
            $write('POST', "{$uri}/{$id}/{$action}");
        }

        $write('DELETE', "{$uri}/{$id}?permanent=true");
    }

    // The ones that need something to work on.
    $invoice = $write('POST', 'invoices', $this->invoice)['id'];
    $receipt = $write('POST', 'receipts', $payment + ['applications' => []])['id'];
    $applied = $write('POST', 'receipts', ['amount_cents' => 6000, 'applications' => [['invoice_id' => $invoice, 'amount_cents' => 5000]]] + $payment)['id'];
    $write('POST', "invoices/{$invoice}/refund", ['refunded_receipt_id' => $applied] + $refund);
    $write('PUT', "receipts/{$receipt}", $payment);

    $memo = $write('POST', 'credit-memos', ['contact_id' => $this->customer, 'credit_memo_date' => '2026-05-20', 'lines' => [$this->line]])['id'];
    $write('POST', "credit-memos/{$memo}/refund", $refund);

    $sale = $write('POST', 'sales-receipts', ['receipt_date' => '2026-05-20', 'deposit_to_account_id' => $this->uf, 'lines' => [$this->line]])['id'];
    $write('POST', "sales-receipts/{$sale}/refund", ['refund_date' => '2026-05-22', 'contact_id' => $this->customer]);

    $order = $write('POST', 'sales-orders', $walk['sales-orders'][0]);
    $write('POST', "sales-orders/{$order['id']}/fulfill", ['lines' => [(string) $order['lines'][0]['id'] => 1]]);

    $bill = $write('POST', 'bills', ['contact_id' => $this->vendor, 'bill_date' => '2026-05-20', 'lines' => [['account_id' => $this->expense] + $this->line]])['id'];
    $billPayment = $draft + ['contact_id' => $this->vendor, 'payment_date' => '2026-05-21', 'paid_from_account_id' => $this->bank, 'amount_cents' => 4000, 'applications' => [['bill_id' => $bill, 'amount_cents' => 4000]]];
    $id = $write('POST', 'bill-payments', $billPayment)['id'];
    $write('PUT', "bill-payments/{$id}", $billPayment);
    $write('POST', "bill-payments/{$id}/post");
    $write('POST', "bill-payments/{$id}/void");
    $write('DELETE', "bill-payments/{$id}?permanent=true");

    $return = $write('POST', 'tax-returns', $walk['tax-returns'][0])['id'];
    $write('POST', "tax-returns/{$return}/file");
    $taxPayment = $draft + ['tax_return_id' => $return, 'payment_date' => '2026-06-15', 'direction' => TaxReturnPaymentDirection::Outgoing->value, 'bank_account_id' => $this->bank, 'net_amount_cents' => 500];
    $id = $write('POST', 'tax-return-payments', $taxPayment)['id'];
    $write('PUT', "tax-return-payments/{$id}", $taxPayment);
    $write('POST', "tax-return-payments/{$id}/post");
    $write('POST', "tax-return-payments/{$id}/void");
    $write('DELETE', "tax-return-payments/{$id}?permanent=true");
    $write('POST', "tax-returns/{$return}/void", ['void_reason' => 'Walk']);

    $reconciliation = $write('POST', 'bank-reconciliations', ['account_id' => $this->savings, 'statement_date' => '2026-05-31', 'ending_balance_cents' => 0])['id'];
    $write('PUT', "bank-reconciliations/{$reconciliation}", ['marked_line_ids' => []]);
    $write('POST', "bank-reconciliations/{$reconciliation}/complete");
    $write('DELETE', "bank-reconciliations/{$reconciliation}");

    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    $write('POST', 'connect/token', ConnectLink::exchange(ConnectLink::approve($this->company, $owner)));
    $write('POST', 'batch', ['operations' => [['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'In a batch']]]]);

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->uri(), 'api/') && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== []);

    expect($routes->map->getName()->diff(WatchApiWriteLocks::writtenRoutes())->values()->all())->toBe([], 'write routes this walk leaves out: add them')
        ->and($routes->reject(fn ($route) => in_array('api.write_lock', $route->gatherMiddleware(), true))->map->uri()->values()->all())
        // No key says whose it is, so ExchangeConnectCode takes the lock once the code has.
        ->toBe(['api/v1/connect/token'])
        ->and(WatchApiWriteLocks::violations())->toBe([]);
});

it('opens one transaction for a write, beginning with the lock', function (Closure $send) {
    $send->call($this);

    expect(WatchApiWriteLocks::firstStatements())->toHaveCount(1)
        ->and(WatchApiWriteLocks::isTheLock(WatchApiWriteLocks::firstStatements()[0]['sql']))->toBeTrue()
        ->and(WatchApiWriteLocks::firstStatements()[0]['bindings'])->toBe([$this->company->id]);
})->with([
    'a create' => [fn () => ($this->write)('POST', 'invoices', $this->invoice)],
    'a create with an Idempotency-Key' => [fn () => ($this->write)('POST', 'invoices', $this->invoice, ['Idempotency-Key' => 'k1'])],
    'an update that posts' => [fn () => ($this->write)('PUT', 'invoices/'.($this->draftInvoice)(), $this->invoice)],
    'an update of a list record' => [fn () => ($this->write)('PUT', "customers/{$this->customer}", ['display_name' => 'Renamed'])],
    'an action' => [fn () => ($this->write)('POST', 'invoices/'.($this->draftInvoice)().'/post')],
    'a permanent delete' => [fn () => ($this->write)('DELETE', 'invoices/'.($this->draftInvoice)().'?permanent=true')],
    'a list record deleted' => [fn () => ($this->write)('DELETE', "customers/{$this->customer}")],
]);

it('takes the lock for each write of a batch by itself, never for the batch', function () {
    $invoice = ($this->draftInvoice)();
    $outside = DB::transactionLevel();
    $order = [];
    DB::listen(function (QueryExecuted $query) use (&$order): void {
        if (WatchApiWriteLocks::isTheLock($query->sql)) {
            $order[] = 'lock';
        }
    });
    Event::listen(TransactionCommitted::class, function () use (&$order, $outside): void {
        if (DB::transactionLevel() === $outside) {
            $order[] = 'commit';
        }
    });

    // The invoice is written twice: the second time it is at another version
    // than when the batch began, and that is the one its own operation read.
    $this->postJson('/api/v1/batch', ['operations' => [
        ['method' => 'PATCH', 'path' => "/invoices/{$invoice}", 'body' => $this->invoice],
        ['method' => 'GET', 'path' => "/invoices/{$invoice}"],
        ['method' => 'POST', 'path' => "/invoices/{$invoice}/post"],
        ['method' => 'POST', 'path' => '/invoices', 'body' => ['lines' => []]],
        ['method' => 'DELETE', 'path' => "/customers/{$this->vendor}"],
        ['method' => 'POST', 'path' => '/invoices', 'body' => $this->invoice, 'idempotency_key' => 'order-1'],
    ]], $this->headers)->assertOk()->assertJsonPath('data.*.status', [200, 200, 200, 422, 404, 201]);

    // One turn each, over before the next begins, so another request can have
    // its own in between. A create takes one even when it is refused (its
    // transaction is around the validation too); a read, and a record that
    // isn't there, take none.
    expect($order)->toBe(['lock', 'commit', 'lock', 'commit', 'lock', 'commit', 'lock', 'commit']);
});

it('locks only its own organization, and nothing for a read', function () {
    $other = Company::factory()->create();
    $headers = ['Authorization' => 'Bearer '.CompanyApiKey::mint($other, 'Other')['plaintext']];

    $this->postJson('/api/v1/customers', ['display_name' => 'Theirs'], $headers)->assertCreated();
    expect(WatchApiWriteLocks::firstStatements()[0]['bindings'])->toBe([$other->id]);

    $this->getJson('/api/v1/invoices', $this->headers)->assertOk();
    $this->getJson("/api/v1/customers/{$this->customer}", $this->headers)->assertOk();
    expect(WatchApiWriteLocks::firstStatements())->toBe([])
        ->and(WatchApiWriteLocks::violations())->toBe([]);
});

it('is over with the request, and locks nothing for a transaction of no organization', function () {
    $queries = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    ($this->write)('PUT', "customers/{$this->customer}", ['display_name' => 'Renamed']);
    expect(OrganizationWriteLock::isActive())->toBeFalse();
    app()->forgetInstance('current_company');
    $queries = [];
    DB::transaction(fn () => PaymentTerm::withoutGlobalScopes()->count());

    expect($queries)->toHaveCount(1)->and($queries[0])->not->toContain('api_write_locks');
});

it('makes the row to lock once, before any transaction of the request', function () {
    // What setting this up has saved took turns of its own.
    DB::table('api_write_locks')->delete();
    $level = DB::transactionLevel();
    $made = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$made): void {
        if (preg_match('/^insert .*[`"]api_write_locks[`"]/i', $query->sql) === 1) {
            $made[] = ['transactions' => DB::transactionLevel(), 'sql' => $query->sql];
        }
    });

    $this->getJson('/api/v1/invoices', $this->headers)->assertOk();
    expect($made)->toBe([]);

    ($this->write)('POST', 'invoices', $this->invoice, ['Idempotency-Key' => 'first']);
    ($this->write)('PUT', "customers/{$this->customer}", ['display_name' => 'Renamed']);

    // In no transaction, what the insert locks is let go as soon as it has run.
    // Two first requests may both get here: the second insert has to do nothing.
    expect($made)->toHaveCount(1)
        ->and($made[0]['transactions'])->toBe($level)
        ->and(strtolower($made[0]['sql']))->toContain('ignore')
        ->and(DB::table('api_write_locks')->pluck('company_id')->all())->toBe([$this->company->id]);
});

it('writes nothing when there is no row to lock', function () {
    $level = DB::transactionLevel();

    expect(fn () => OrganizationWriteLock::during($this->company->id, request(), function (): void {
        DB::table('api_write_locks')->delete();
        DB::transaction(fn () => DB::table('contacts')->delete());
    }))->toThrow(DeadlockException::class);

    expect(DB::transactionLevel())->toBe($level)
        ->and(DB::table('contacts')->count())->toBe(2);
});

it('locks a row that no foreign key points to', function () {
    // An insert takes a shared lock on each row its foreign keys name. One that
    // named this row would wait for an API write, and hold the next one up.
    $pointing = collect(Schema::getTableListing(schemaQualified: false))
        ->filter(fn (string $table): bool => collect(Schema::getForeignKeys($table))->contains('foreign_table', 'api_write_locks'));

    expect($pointing->values()->all())->toBe([]);
});

it('is gone with a purged organization, and a restored one gets its own', function () {
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    ($this->write)('POST', 'invoices', $this->invoice);

    app()->instance('current_company', $this->company);
    $copy = BackupRoundTrip::restore(BackupRoundTrip::bundle($this->company, $owner), $owner)->companyId;
    app()->forgetInstance('current_company');
    expect(DB::table('api_write_locks')->pluck('company_id')->all())->toContain($this->company->id)->not->toContain($copy);

    $headers = ['Authorization' => 'Bearer '.CompanyApiKey::mint(Company::findOrFail($copy), 'Copy')['plaintext']];
    $this->postJson('/api/v1/customers', ['display_name' => 'New there'], $headers)->assertCreated();
    expect(WatchApiWriteLocks::firstStatements()[0]['bindings'])->toBe([$copy]);

    $this->company->delete();
    app(PurgeCompany::class)->handle(Company::withTrashed()->findOrFail($this->company->id));
    expect(DB::table('api_write_locks')->pluck('company_id')->all())->toContain($copy)->not->toContain($this->company->id);
});

/*
 * Run something else at the moment a request gets the lock: what another
 * request did while this one waited for it.
 */
function whileWaitingForTheOrganization(Closure $other): void
{
    $waited = false;

    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($other, &$waited): void {
        if (! $waited && WatchApiWriteLocks::isTheLock($query->sql)) {
            $waited = true;
            WatchApiWriteLocks::asSomeoneElse($other);
        }
    });
}

it('does not post an invoice twice when two requests post it at the same moment', function () {
    $id = ($this->draftInvoice)();
    $level = DB::transactionLevel();
    whileWaitingForTheOrganization(fn () => app(InvoicePoster::class)->post(Invoice::findOrFail($id)));

    $response = $this->postJson("/api/v1/invoices/{$id}/post", [], ['Idempotency-Key' => 'post-1'] + $this->headers);

    // Nothing of it was saved (the other's posting is rolled back with it here,
    // on the one connection there is), and no transaction is left open.
    $response->assertServerError();
    expect(JournalEntry::query()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe($level)
        ->and(ApiIdempotencyKey::query()->count())->toBe(0);

    // The same request again starts from the invoice as it now is.
    $this->postJson("/api/v1/invoices/{$id}/post", [], ['Idempotency-Key' => 'post-1'] + $this->headers)->assertOk();
    expect(JournalEntry::query()->count())->toBe(1);
});

it('stops a write whose record changed while it waited, and takes it when it is sent again', function (string $method, string $path, Closure $data, int $status) {
    $id = ($this->draftInvoice)();
    whileWaitingForTheOrganization(fn () => Invoice::withoutGlobalScopes()->findOrFail($id)->update(['memo' => 'Theirs']));
    $send = fn () => $this->json($method, "/api/v1/invoices/{$id}{$path}", $data->call($this), $this->headers);

    $send()->assertServerError();
    expect(Invoice::withoutGlobalScopes()->findOrFail($id)->status)->toBe(InvoiceStatus::Draft);
    $send()->assertStatus($status);
})->with([
    'an update' => ['PUT', '', fn () => $this->invoice, 200],
    'an action' => ['POST', '/post', fn () => [], 200],
    'a delete' => ['DELETE', '?permanent=true', fn () => [], 204],
]);

it('answers 412 when the record moved past the If-Match version while it waited', function (string $method, string $query) {
    $id = ($this->draftInvoice)();
    $etag = $this->getJson("/api/v1/invoices/{$id}", $this->headers)->assertOk()->headers->get('ETag');
    whileWaitingForTheOrganization(fn () => Invoice::withoutGlobalScopes()->findOrFail($id)->update(['memo' => 'Theirs']));

    $this->json($method, "/api/v1/invoices/{$id}{$query}", $method === 'PUT' ? $this->invoice : [], ['If-Match' => $etag] + $this->headers)->assertStatus(412);
    expect(Invoice::withoutGlobalScopes()->whereKey($id)->exists())->toBeTrue();
})->with([['PUT', ''], ['DELETE', '?permanent=true']]);

it('stops a write about a deposit that changed while it waited, once its receipts are locked', function (string $method, string $path, bool $posted, bool $matching) {
    $payment = ($this->write)('POST', 'receipts', ['contact_id' => $this->customer, 'receipt_date' => '2026-05-21', 'deposit_to_account_id' => $this->uf, 'amount_cents' => 5000])['id'];
    $data = ['bank_account_id' => $this->bank, 'deposit_date' => '2026-05-22', 'lines' => [['customer_receipt_id' => $payment, 'amount_cents' => 5000]]];
    $id = ($this->write)('POST', 'deposits', ['post' => $posted] + $data)['id'];
    $etag = $this->getJson("/api/v1/deposits/{$id}", $this->headers)->assertOk()->headers->get('ETag');
    $now = fn (): ?Deposit => Deposit::withoutGlobalScopes()->find($id);
    whileWaitingForTheOrganization(fn () => $now()->update(['memo' => 'Theirs']));

    $response = $this->json($method, "/api/v1/deposits/{$id}{$path}", $method === 'PUT' ? $data : [], ($matching ? ['If-Match' => $etag] : []) + $this->headers);

    $response->assertStatus($matching ? 412 : 503);
    expect($now()?->status)->toBe($posted ? DepositStatus::Posted : DepositStatus::Draft);

    $this->json($method, "/api/v1/deposits/{$id}{$path}", $method === 'PUT' ? $data : [], $this->headers)->assertSuccessful();
})->with([
    'an update' => ['PUT', '', true],
    'a post' => ['POST', '/post', false],
    'a void' => ['POST', '/void', true],
    'a delete that voids' => ['DELETE', '', true],
    'a delete of a draft' => ['DELETE', '', false],
    'a permanent delete' => ['DELETE', '?permanent=true', true],
])->with(['without If-Match' => false, 'with If-Match' => true]);

it('stops a write about a refund of a sale that changed while it waited, once the sale is locked', function (string $method, string $path, string $document, bool $matching) {
    $sale = ($this->write)('POST', 'sales-receipts', ['contact_id' => $this->customer, 'receipt_date' => '2026-05-20', 'deposit_to_account_id' => $this->uf, 'lines' => [$this->line]])['id'];
    $refund = ($this->write)('POST', "sales-receipts/{$sale}/refund", ['refund_date' => '2026-05-21']);
    $uri = ($document === 'receipt' ? 'receipts/' : 'credit-memos/').$refund[$document]['id'];
    $table = $document === 'receipt' ? 'customer_receipts' : 'credit_memos';

    if ($document === 'credit_memo') {
        ($this->write)('DELETE', "receipts/{$refund['receipt']['id']}?permanent=true");
    }

    $etag = $this->getJson("/api/v1/{$uri}", $this->headers)->assertOk()->headers->get('ETag');
    whileWaitingForTheOrganization(fn () => DB::table($table)->where('id', $refund[$document]['id'])->increment('row_version'));
    $send = fn (array $headers) => $this->json($method, "/api/v1/{$uri}{$path}", [], $headers + $this->headers);

    $send($matching ? ['If-Match' => $etag] : [])->assertStatus($matching ? 412 : 503);
    expect(DB::table($table)->where('id', $refund[$document]['id'])->value('voided_at'))->toBeNull();

    $send([])->assertSuccessful();
})->with([
    'the credit memo, voided' => ['POST', '/void', 'credit_memo'],
    'the credit memo, deleted' => ['DELETE', '?permanent=true', 'credit_memo'],
    'the payment back, voided' => ['POST', '/void', 'receipt'],
    'the payment back, deleted' => ['DELETE', '?permanent=true', 'receipt'],
])->with(['without If-Match' => false, 'with If-Match' => true]);

it('leaves no transaction open when the lock itself is given up to a deadlock', function () {
    $level = DB::transactionLevel();
    whileWaitingForTheOrganization(fn () => throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));

    $headers = ['Idempotency-Key' => 'create-1'] + $this->headers;
    $this->postJson('/api/v1/invoices', $this->invoice, $headers)->assertServerError();
    expect(DB::transactionLevel())->toBe($level)
        ->and(Invoice::withoutGlobalScopes()->count())->toBe(0);

    $this->postJson('/api/v1/invoices', $this->invoice, $headers)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
    expect(Invoice::withoutGlobalScopes()->count())->toBe(1);
});
