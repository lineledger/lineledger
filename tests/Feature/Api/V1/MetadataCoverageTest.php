<?php

use App\Concerns\HasMetadata;
use App\Enums\AccountSubtype;
use App\Enums\TaxReturnPaymentDirection;
use App\Enums\TaxReturnStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\AcceptsMetadata;
use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Jobs\DeliverWebhook;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Item;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\WebhookDelivery;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Api\ApiTombstones;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route as RoutedTo;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Every record the API serves has `metadata`
|--------------------------------------------------------------------------
| The model, its column, its resource, its Store and Update requests and the
| two controller methods each have a part, so a resource added later is held
| to all of them here. MetadataTest covers what metadata does.
*/

/** Every resource the API serves; metadataCoverageBody() makes one of each. */
const METADATA_COVERAGE_RESOURCES = [
    'customers', 'vendors', 'employees', 'sales-orders', 'invoices', 'receipts', 'sales-receipts', 'credit-memos',
    'bills', 'bill-payments', 'cheques', 'deposits', 'transfers', 'bank-reconciliations', 'accounts', 'journal-entries',
    'items', 'tax-codes', 'tax-agencies', 'payment-terms', 'payment-methods', 'webhook-endpoints', 'tax-returns',
    'tax-return-payments', 'assets', 'asset-categories', 'stock-adjustments',
];

beforeEach(function () {
    Queue::fake([DeliverWebhook::class]);
    fakeWebhookDns();

    $this->company = Company::factory()->create(['costing_method' => 'weighted_average']);
    $this->owner = actAsCompanyOwner($this->company);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Online store', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * A body that creates one of each resource. The same body updates it, except
 * where metadataCoverageUpdate() says otherwise.
 *
 * @return array<string, mixed>
 */
function metadataCoverageBody(string $resource, Company $company): array
{
    app()->instance('current_company', $company);

    $account = fn (AccountSubtype $subtype): int => (int) Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail()->id;
    $contact = fn (string $role): int => (int) Contact::create(['display_name' => 'Someone', $role => true])->id;
    $line = fn (AccountSubtype $subtype): array => ['description' => 'A line', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $account($subtype)];

    $body = match ($resource) {
        'customers', 'vendors', 'employees' => ['display_name' => 'Acme'],
        'sales-orders' => ['contact_id' => $contact('is_customer'), 'order_date' => '2026-05-20', 'lines' => [$line(AccountSubtype::Income)]],
        'invoices' => ['contact_id' => $contact('is_customer'), 'invoice_date' => '2026-05-20', 'lines' => [$line(AccountSubtype::Income)]],
        'receipts' => ['contact_id' => $contact('is_customer'), 'receipt_date' => '2026-05-20', 'deposit_to_account_id' => $account(AccountSubtype::Bank), 'amount_cents' => 5000],
        'sales-receipts' => ['receipt_date' => '2026-05-20', 'deposit_to_account_id' => $account(AccountSubtype::Bank), 'lines' => [$line(AccountSubtype::Income)]],
        'credit-memos' => ['contact_id' => $contact('is_customer'), 'credit_memo_date' => '2026-05-20', 'lines' => [$line(AccountSubtype::Income)]],
        'bills' => ['contact_id' => $contact('is_vendor'), 'bill_date' => '2026-05-20', 'lines' => [$line(AccountSubtype::Expense)]],
        'bill-payments' => metadataCoverageBillPayment($company, $contact('is_vendor'), $account(AccountSubtype::Expense), $account(AccountSubtype::Bank)),
        'cheques' => ['bank_account_id' => $account(AccountSubtype::Bank), 'cheque_no' => '1001', 'cheque_date' => '2026-05-20', 'payee_name' => 'Hydro One', 'lines' => [['account_id' => $account(AccountSubtype::Expense), 'amount_cents' => 7500]]],
        'deposits' => ['bank_account_id' => $account(AccountSubtype::Bank), 'deposit_date' => '2026-05-20', 'lines' => [['account_id' => $account(AccountSubtype::Income), 'amount_cents' => 2500]]],
        // Not editable once posted, so a draft.
        'transfers' => ['post' => false, 'from_account_id' => $account(AccountSubtype::Bank), 'to_account_id' => (int) expensePaidFromAccount('1011', 'Savings', AccountSubtype::Bank)->id, 'transfer_date' => '2026-05-20', 'from_amount_cents' => 2500, 'to_amount_cents' => 2500],
        'bank-reconciliations' => ['account_id' => $account(AccountSubtype::Bank), 'statement_date' => '2026-05-31', 'ending_balance_cents' => 0],
        'accounts' => ['code' => '7777', 'name' => 'Consulting', 'subtype' => AccountSubtype::Income->value],
        'journal-entries' => ['entry_date' => '2026-05-20', 'lines' => [
            ['account_id' => $account(AccountSubtype::Expense), 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $account(AccountSubtype::Bank), 'debit_cents' => 0, 'credit_cents' => 5000],
        ]],
        'items' => ['name' => 'Widget', 'income_account_id' => $account(AccountSubtype::Income), 'default_price_cents' => 1500],
        'tax-codes' => ['code' => 'HST', 'name' => 'Harmonized Sales Tax', 'rate_basis_points' => 1300, 'applies_to' => 'both', 'agency_id' => (int) TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id],
        'tax-agencies' => ['name' => 'Another agency', 'payable_account_id' => $account(AccountSubtype::TaxPayable)],
        'payment-terms' => ['name' => 'Net 45', 'days' => 45],
        'payment-methods' => ['name' => 'Online store card'],
        'webhook-endpoints' => ['url' => 'https://hooks.example.com/lineledger'],
        'tax-returns' => ['tax_agency_id' => (int) TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id, 'period_start' => '2026-01-01', 'period_end' => '2026-03-31'],
        'tax-return-payments' => ['post' => false, 'tax_return_id' => metadataCoverageFiledReturn(), 'payment_date' => '2026-04-15', 'direction' => TaxReturnPaymentDirection::Outgoing->value, 'bank_account_id' => $account(AccountSubtype::Bank), 'net_amount_cents' => 500],
        'assets' => ['name' => 'Delivery van', 'asset_account_id' => $account(AccountSubtype::FixedAsset), 'acquired_date' => '2026-01-15', 'cost_cents' => 4500000],
        'asset-categories' => ['name' => 'Vehicles'],
        'stock-adjustments' => ['post' => false, 'adjustment_date' => '2026-05-20', 'reason' => 'opening_balance', 'lines' => [[
            'item_id' => (int) Item::factory()->tracked()->create([
                'inventory_asset_account_id' => $account(AccountSubtype::Inventory),
                'cogs_account_id' => $account(AccountSubtype::CostOfGoodsSold),
            ])->id,
            'qty_change' => '10',
            'unit_cost_cents' => 500,
        ]]],
    };

    app()->forgetInstance('current_company');

    return $body;
}

/**
 * @return array<string, mixed>
 */
function metadataCoverageBillPayment(Company $company, int $vendorId, int $expenseId, int $bankId): array
{
    $bill = test()->postJson('/api/v1/bills', [
        'contact_id' => $vendorId,
        'bill_date' => '2026-05-01',
        'lines' => [['description' => 'Supplies', 'quantity' => '1', 'unit_price_cents' => 4000, 'account_id' => $expenseId]],
    ], test()->h)->assertCreated()->json('data.id');
    app()->instance('current_company', $company);

    expect(Bill::query()->whereKey($bill)->value('metadata'))->toBeNull();

    return [
        'contact_id' => $vendorId,
        'payment_date' => '2026-05-20',
        'paid_from_account_id' => $bankId,
        'amount_cents' => 4000,
        'applications' => [['bill_id' => $bill, 'amount_cents' => 4000]],
    ];
}

/**
 * The newest webhook event about a record: its type and row_version.
 *
 * @return array{string, int}|null
 */
function metadataCoverageLastEvent(string $resource, int $id): ?array
{
    $event = WebhookDelivery::query()->withoutGlobalScopes()->orderByDesc('id')->get()
        ->map(fn (WebhookDelivery $delivery): array => $delivery->payloadData())
        ->first(fn (array $payload): bool => $payload['data']['resource'] === $resource && $payload['data']['id'] === $id);

    return $event === null ? null : [$event['type'], $event['data']['row_version']];
}

function metadataCoverageFiledReturn(): int
{
    $return = new TaxReturn;
    $return->forceFill([
        'tax_agency_id' => TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id,
        'tax_return_no' => 'TR-1',
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'status' => TaxReturnStatus::Filed,
        'net_cents' => 500,
    ])->save();

    return (int) $return->id;
}

/** Whether the request a route's controller method is given accepts metadata. */
function metadataCoverageAccepts(RoutedTo $route): bool
{
    foreach ($route->signatureParameters(['subClass' => FormRequest::class]) as $parameter) {
        if (isset(class_uses_recursive($parameter->getType()->getName())[AcceptsMetadata::class])) {
            return true;
        }
    }

    return false;
}

/**
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function metadataCoverageUpdate(string $resource, array $body): array
{
    unset($body['post']);

    return $resource === 'bank-reconciliations' ? ['marked_line_ids' => []] : $body;
}

it('keeps metadata on :dataset through create, read, list, an update without it, a replacement and a clear', function (string $resource) {
    $body = metadataCoverageBody($resource, $this->company);
    // Events are sent for every resource but the endpoints themselves.
    $event = function (string $type, array $record) use ($resource): void {
        expect(metadataCoverageLastEvent($resource, $record['id']))->toBe($resource === 'webhook-endpoints' ? null : ["{$resource}.{$type}", $record['row_version']]);
    };
    if ($resource !== 'webhook-endpoints') {
        makeWebhookEndpoint($this->company);
    }
    $order = ['woo_order_id' => '10482', 'woo.site:1' => 'shop.example.com'];

    $created = $this->postJson("/api/v1/{$resource}", $body + ['metadata' => $order], $this->h)->assertCreated()->json('data');
    expect(byKey($created['metadata']))->toBe(byKey($order));
    $event('created', $created);

    $url = "/api/v1/{$resource}/{$created['id']}";
    expect(byKey($this->getJson($url, $this->h)->assertOk()->json('data.metadata')))->toBe(byKey($order))
        ->and(byKey(collect($this->getJson("/api/v1/{$resource}?per_page=100", $this->h)->assertOk()->json('data'))->firstWhere('id', $created['id'])['metadata']))->toBe(byKey($order));

    // A client that doesn't know the field can't wipe it.
    $update = metadataCoverageUpdate($resource, $body);
    $kept = $this->patchJson($url, $update, $this->h)->assertOk()->json('data');
    expect(byKey($kept['metadata']))->toBe(byKey($order));

    // A change to it is a change to the record.
    $this->travel(5)->minutes();
    $replaced = $this->patchJson($url, $update + ['metadata' => ['synced' => 'yes']], $this->h)->assertOk();
    expect($replaced->json('data.metadata'))->toBe(['synced' => 'yes'])
        ->and($replaced->json('data.row_version'))->toBeGreaterThan($kept['row_version'])
        ->and($replaced->json('data.updated_at'))->toBeGreaterThan($kept['updated_at']);
    $replaced->assertHeader('ETag', '"'.$replaced->json('data.row_version').'"');
    // The event carries the version the metadata was saved at, not the one before it.
    $event('updated', $replaced->json('data'));

    $cleared = $this->patchJson($url, $update + ['metadata' => null], $this->h)->assertOk();
    expect($cleared->getContent())->toContain('"metadata":{}')
        ->and($this->getJson($url, $this->h)->assertOk()->getContent())->toContain('"metadata":{}');
})->with(METADATA_COVERAGE_RESOURCES);

it('runs the test above on every resource the API serves', function () {
    expect(METADATA_COVERAGE_RESOURCES)->toEqualCanonicalizing(array_keys(ApiRoutePermissionMap::RESOURCES));
});

it('gives every model the API serves a metadata column, read as an array', function () {
    foreach (array_keys(ApiTombstones::MODELS) as $class) {
        $model = new $class;

        expect(class_uses_recursive($class))->toHaveKey(HasMetadata::class, message: "{$class} lacks HasMetadata")
            ->and(Schema::hasColumn($model->getTable(), 'metadata'))->toBeTrue("{$model->getTable()} has no metadata column: add a nullable json one in the migration that makes it an API resource")
            ->and($model->getCasts()['metadata'] ?? null)->toBe('array', $class)
            ->and($model->isFillable('metadata'))->toBeFalse("{$class}: only RecordMetadata writes it, so it must not be fillable");
    }
});

it('gives every Store and Update request and every record resource their part in it', function () {
    $requests = array_merge(
        glob(app_path('Http/Requests/Api/V1/Store*Request.php')) ?: [],
        glob(app_path('Http/Requests/Api/V1/Update*Request.php')) ?: [],
    );
    expect(count($requests))->toBeGreaterThanOrEqual(50);

    foreach ($requests as $file) {
        $class = 'App\\Http\\Requests\\Api\\V1\\'.basename($file, '.php');
        $hook = new ReflectionMethod($class, 'createDefaultValidator');

        // The trait's method, not one of the class's own that hides it.
        expect(class_uses_recursive($class))->toHaveKey(AcceptsMetadata::class, message: "{$class} lacks AcceptsMetadata")
            ->and(basename((string) $hook->getFileName()))->toBe('AcceptsMetadata.php', $class)
            ->and(method_exists($class, 'validator'))->toBeFalse("{$class}::validator() would bypass AcceptsMetadata");
    }

    foreach (ApiTombstones::MODELS as $model => [$resource]) {
        $name = match ($resource) {
            null => 'Contact',
            'receipts' => 'Receipt',
            default => class_basename($model),
        };

        expect(class_uses_recursive("App\\Http\\Resources\\Api\\V1\\{$name}Resource"))->toHaveKey(HasVersionFields::class);
    }
});

it('takes metadata on every action that creates a record, and on no other', function () {
    // Answers 201 with something that isn't a record.
    $notARecord = ['/connect/token' => 'an API key, in exchange for a code'];

    $spec = $this->getJson('/api/v1/openapi.json')->assertOk()->json('paths');
    $creating = [];

    foreach (Route::getRoutes() as $route) {
        $path = '/'.Str::after($route->uri(), 'api/v1/');
        $action = $route->getActionMethod();

        if (! str_starts_with($route->uri(), 'api/v1/') || ! in_array('POST', $route->methods(), true) || $action === 'store') {
            continue;
        }

        // The contract suite holds each route to the statuses its operation documents.
        $creates = isset($spec[$path]['post']['responses']['201']) && ! isset($notARecord[$path]);

        expect(metadataCoverageAccepts($route))->toBe($creates, "POST {$path}: an action that creates a record takes metadata for it (use AcceptsMetadata in its request, return the record from posting(), and add MetadataInput to its body in the spec); one that creates nothing doesn't");

        if ($creates) {
            $creating[] = $path;
        }
    }

    expect($creating)->toEqualCanonicalizing([
        '/credit-memos/{creditMemo}/refund',
        '/invoices/{invoice}/refund',
        '/sales-orders/{salesOrder}/fulfill',
        '/sales-receipts/{salesReceipt}/refund',
    ]);
});

it('stores metadata in every method that accepts it, by writing through writing() or posting()', function () {
    $checked = 0;

    foreach (Route::getRoutes() as $route) {
        $controller = $route->getControllerClass();

        if (! str_starts_with($route->uri(), 'api/v1/') || $controller === null || ! is_subclass_of($controller, ApiController::class)
            || (! in_array($route->getActionMethod(), ['store', 'update'], true) && ! metadataCoverageAccepts($route))) {
            continue;
        }

        $method = new ReflectionMethod($controller, $route->getActionMethod());
        $lines = array_slice(file((string) $method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);

        expect(metadataCoverageAccepts($route))->toBeTrue("{$controller}::{$route->getActionMethod()}() takes no metadata")
            ->and(preg_match('/\$this->(writing|posting)\(/', implode('', $lines)))->toBe(1, "{$controller}::{$route->getActionMethod()}() must save through writing() or posting(), or the metadata it accepts is dropped");
        $checked++;
    }

    expect($checked)->toBe(2 * count(ApiRoutePermissionMap::RESOURCES) + 4);
});
