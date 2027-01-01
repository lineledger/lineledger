<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AssetCategoryController;
use App\Http\Controllers\Api\V1\AssetController;
use App\Http\Controllers\Api\V1\BankReconciliationController;
use App\Http\Controllers\Api\V1\BatchController;
use App\Http\Controllers\Api\V1\BillController;
use App\Http\Controllers\Api\V1\BillPaymentController;
use App\Http\Controllers\Api\V1\ChequeController;
use App\Http\Controllers\Api\V1\ConnectTokenController;
use App\Http\Controllers\Api\V1\CreditMemoController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\DeletionController;
use App\Http\Controllers\Api\V1\DepositController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\InvoiceLineController;
use App\Http\Controllers\Api\V1\ItemController;
use App\Http\Controllers\Api\V1\JournalEntryController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\PaymentTermController;
use App\Http\Controllers\Api\V1\ReceiptController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SalesOrderController;
use App\Http\Controllers\Api\V1\SalesReceiptController;
use App\Http\Controllers\Api\V1\StockAdjustmentController;
use App\Http\Controllers\Api\V1\TaxAgencyController;
use App\Http\Controllers\Api\V1\TaxCodeController;
use App\Http\Controllers\Api\V1\TaxReturnController;
use App\Http\Controllers\Api\V1\TaxReturnPaymentController;
use App\Http\Controllers\Api\V1\TrackingListController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\Api\V1\VendorController;
use App\Http\Controllers\Api\V1\WebhookEndpointController;
use App\Http\Middleware\EnsureConnectLinkEnabled;
use Illuminate\Support\Facades\Route;

// Public machine-readable spec (no auth — documents the surface, no secrets).
Route::get('v1/openapi.json', OpenApiController::class)->name('api.v1.openapi');

// The last step of the connect link (/connect/authorize): an app swaps the
// one-time code its redirect address received for an API key. The only write
// under /api/v1 without a key, so it has none of the key middleware below (no
// Idempotency-Key either: claims belong to a key, and a code works once
// anyway) and its own, much tighter, limit per address. It takes the
// organization's write lock itself, once the code says which organization.
Route::post('v1/connect/token', ConnectTokenController::class)
    ->middleware([EnsureConnectLinkEnabled::class, 'throttle:connect-token'])
    ->name('api.v1.connect.token');

// api.permission caps every key at what the person who created it may do
// in the organization (EnsureApiPermission), on top of the key's own scopes.
// api.ratelimit_headers wraps the throttle so even a 429 carries the RateLimit fields.
// api.payroll_detail refuses a payroll journal entry that person can't open, before
// anything reads or answers about it.
// api.write_lock takes writes one at a time per organization (OrganizationWriteLock):
// a route that writes belongs in this group.
Route::middleware(['api.ratelimit_headers', 'throttle:api', 'auth.api_key', 'api.permission', 'api.payroll_detail', 'api.etag', 'api.write_lock'])
    ->prefix('v1')
    ->name('api.v1.')
    ->group(function () {
        // ---- Connection ----
        // Test a key: the organization it is for and what it may do. Open to any
        // key, with no ability of its own, so a narrowly scoped key can ask too.
        Route::get('me', [MeController::class, 'show'])->name('me');

        /**
         * Register a full-lifecycle document resource: index/show (read scope),
         * store/update/destroy (write scope), plus any extra write actions
         * (e.g. 'post', 'void', 'file', 'complete') as POST {uri}/{param}/{action}.
         *
         * The ability gate uses the resource-level scope ({uri}:read|write); a
         * key holding the parent domain grain (e.g. sales:write) satisfies it as
         * a superset — see CompanyApiKey::hasAbility. $domain is retained for
         * documentation/grouping.
         *
         * $param must equal the controller method's model variable name so
         * implicit route-model binding resolves (and stays tenant-scoped).
         *
         * $beforeWrite is middleware for work a create or update must have done
         * before its transaction begins. It runs ahead of api.idempotency on a
         * create (which opens one around the controller) and last on an update
         * (whose controller opens its own).
         *
         * @param  array<int, string>  $actions
         * @param  array<int, string>  $beforeWrite
         */
        $resource = function (string $uri, string $param, string $controller, string $domain, array $actions = [], array $beforeWrite = []): void {
            Route::get($uri, [$controller, 'index'])->name("{$uri}.index")->middleware("api.ability:{$uri}:read");
            Route::get("{$uri}/{{$param}}", [$controller, 'show'])->name("{$uri}.show")->middleware("api.ability:{$uri}:read");
            // Every POST honours Idempotency-Key (HandleIdempotencyKey), ahead
            // of the edit lock so a replay never waits on, or disturbs, an editor.
            Route::post($uri, [$controller, 'store'])->name("{$uri}.store")->middleware(["api.ability:{$uri}:write", ...$beforeWrite, 'api.idempotency']);
            // Writes to an existing record also answer 423 while someone is
            // editing it in the web app (RejectEditLockedRecords), and 412 when
            // If-Match names a version it no longer has (CheckIfMatch).
            Route::match(['put', 'patch'], "{$uri}/{{$param}}", [$controller, 'update'])->name("{$uri}.update")->middleware(["api.ability:{$uri}:write", 'api.precondition', 'api.edit_lock', ...$beforeWrite]);
            Route::delete("{$uri}/{{$param}}", [$controller, 'destroy'])->name("{$uri}.destroy")->middleware(["api.ability:{$uri}:write", 'api.precondition', 'api.edit_lock']);

            foreach ($actions as $action) {
                Route::post("{$uri}/{{$param}}/{$action}", [$controller, $action])->name("{$uri}.{$action}")->middleware(["api.ability:{$uri}:write", 'api.idempotency', 'api.precondition', 'api.edit_lock']);
            }
        };

        // ---- AR / Sales ----
        // Contact resources share the {contact} binding (one Contact model, role-filtered).
        $resource('customers', 'contact', CustomerController::class, 'sales');
        $resource('sales-orders', 'salesOrder', SalesOrderController::class, 'sales', ['fulfill', 'cancel']);
        $resource('invoices', 'invoice', InvoiceController::class, 'sales', ['post', 'refund', 'void']);
        $resource('receipts', 'receipt', ReceiptController::class, 'sales', ['post', 'void']);
        // A paid sale with no invoice (receipts, above, are payments against invoices).
        // Its refund writes a credit memo and the card refund that pays it back.
        $resource('sales-receipts', 'salesReceipt', SalesReceiptController::class, 'sales', ['post', 'refund', 'void']);
        $resource('credit-memos', 'creditMemo', CreditMemoController::class, 'sales', ['post', 'refund', 'void']);

        // ---- AP / Purchasing ----
        $resource('vendors', 'contact', VendorController::class, 'purchases');
        $resource('employees', 'contact', EmployeeController::class, 'purchases');
        $resource('bills', 'bill', BillController::class, 'purchases', ['post', 'void']);
        $resource('bill-payments', 'billPayment', BillPaymentController::class, 'purchases', ['post', 'void']);

        // ---- Banking ----
        $resource('cheques', 'cheque', ChequeController::class, 'banking', ['post', 'void']);
        $resource('deposits', 'deposit', DepositController::class, 'banking', ['post', 'void']);
        $resource('transfers', 'transfer', TransferController::class, 'banking', ['post', 'void']);
        $resource('bank-reconciliations', 'bankReconciliation', BankReconciliationController::class, 'banking', ['complete']);

        // ---- GL + Master data ----
        $resource('accounts', 'account', AccountController::class, 'accounting');
        $resource('journal-entries', 'journalEntry', JournalEntryController::class, 'accounting', ['post', 'void']);
        $resource('items', 'item', ItemController::class, 'inventory');
        $resource('tax-codes', 'taxCode', TaxCodeController::class, 'tax');
        $resource('tax-agencies', 'taxAgency', TaxAgencyController::class, 'tax');
        $resource('payment-terms', 'paymentTerm', PaymentTermController::class, 'settings');
        $resource('payment-methods', 'paymentMethod', PaymentMethodController::class, 'settings');

        // The ids a line's class_id, location_id and fund_id take. Read only:
        // the lists themselves are kept in the web app.
        Route::get('classes', [TrackingListController::class, 'classes'])->name('classes.index')->middleware('api.ability:classes:read');
        Route::get('locations', [TrackingListController::class, 'locations'])->name('locations.index')->middleware('api.ability:locations:read');
        Route::get('funds', [TrackingListController::class, 'funds'])->name('funds.index')->middleware('api.ability:funds:read');

        // ---- Webhooks ----
        // The addresses LineLedger calls when a record changes. `ping` queues a
        // test event and `rotate` replaces the signing secret; the delivery log
        // is read-only. No domain scope covers it: a key is given
        // webhook-endpoints:* by name (ApiResource::domain()). Its address is
        // looked up before the write's transaction begins (CheckWebhookAddress).
        // With WEBHOOKS_ENABLED=false every one of these is a 404.
        Route::middleware('webhooks.enabled')->group(function () use ($resource): void {
            $resource('webhook-endpoints', 'webhookEndpoint', WebhookEndpointController::class, 'webhook-endpoints', ['ping', 'rotate'], ['api.webhook_address']);
            Route::get('webhook-endpoints/{webhookEndpoint}/deliveries', [WebhookEndpointController::class, 'deliveries'])
                ->name('webhook-endpoints.deliveries')
                ->middleware('api.ability:webhook-endpoints:read');
        });

        // ---- Tax / Assets / Inventory ----
        $resource('tax-returns', 'taxReturn', TaxReturnController::class, 'tax', ['file', 'void']);
        $resource('tax-return-payments', 'taxReturnPayment', TaxReturnPaymentController::class, 'tax', ['post', 'void']);
        $resource('assets', 'asset', AssetController::class, 'accounting');
        $resource('asset-categories', 'assetCategory', AssetCategoryController::class, 'accounting');
        $resource('stock-adjustments', 'stockAdjustment', StockAdjustmentController::class, 'inventory', ['post', 'void']);

        // ---- Reports (read only) ----
        // Each takes reports:read or the ability of the MCP tool that answers the
        // same question; the activity each needs is in ApiRoutePermissionMap::REPORTS.
        Route::prefix('reports')->name('reports.')->group(function () {
            $report = fn (string $uri, string $method, string $toolAbility) => Route::get($uri, [ReportController::class, $method])
                ->name($uri)
                ->middleware("api.ability:reports:read|{$toolAbility}");

            $report('trial-balance', 'trialBalance', 'accounting:read');
            $report('profit-and-loss', 'profitAndLoss', 'accounting:read');
            $report('balance-sheet', 'balanceSheet', 'accounting:read');
            $report('cash-flow', 'cashFlow', 'accounting:read');
            $report('general-ledger', 'generalLedger', 'accounting:read');
            $report('ar-aging', 'arAging', 'sales:read');
            $report('ap-aging', 'apAging', 'purchases:read');
            $report('sales-tax', 'salesTax', 'tax:read');
        });

        // Lines across invoices, searched like the MCP invoice-lines tool.
        Route::get('invoice-lines', [InvoiceLineController::class, 'index'])->name('invoice-lines.index')->middleware('api.ability:invoices:read');

        // ---- Sync ----
        // Deleted records, for clients syncing with updated_since. Open to any
        // key: each row is filtered to the resources the key can read.
        Route::get('deletions', [DeletionController::class, 'index'])->name('deletions.index');

        // ---- Batch ----
        // Up to fifty operations in one request, each dispatched to its own
        // route above and checked there, so the batch needs no scope of its
        // own. Operations carry their own idempotency keys; the batch refuses
        // one, hence no api.idempotency here. And no api.etag: a batch is a
        // list, which never has one, and looking for one would decode the
        // whole answer, fifty bodies at once.
        Route::post('batch', BatchController::class)->name('batch')->withoutMiddleware('api.etag');
    });
