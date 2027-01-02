<?php

use App\Enums\AssetStatus;
use App\Enums\BillStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Enums\SalesReceiptStatus;
use App\Enums\TaxReturnStatus;
use App\Http\Api\ListConfig;
use App\Http\Api\ListFilter;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Api\ApiTombstones;
use App\Support\Api\RecordMetadata;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\OpenApi\SpecValidator;

/**
 * Every /api/v1 route as the spec would name it: the path relative to the
 * spec's server (/api/v1), with each route parameter normalised to {param}
 * so a spec author's parameter naming can't mask a missing path item.
 *
 * @return array<string, list<string>> path => sorted list of lower-case HTTP methods
 */
function apiV1RoutesBySpecPath(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();

        if (! str_starts_with($uri, 'api/v1/')) {
            continue;
        }

        // The spec's own endpoint documents the surface; it isn't part of it.
        if ($uri === 'api/v1/openapi.json') {
            continue;
        }

        $path = normaliseSpecPath(substr($uri, strlen('api/v1')));

        foreach ($route->methods() as $method) {
            $method = strtolower($method);

            if (in_array($method, ['head', 'options'], true)) {
                continue;
            }

            // PUT is registered as an alias of PATCH; the spec documents PATCH.
            $routes[$path][] = $method === 'put' ? 'patch' : $method;
        }
    }

    foreach ($routes as &$methods) {
        $methods = array_values(array_unique($methods));
        sort($methods);
    }

    ksort($routes);

    return $routes;
}

function normaliseSpecPath(string $path): string
{
    return (string) preg_replace('/\{[^}]+\}/', '{param}', $path);
}

/**
 * The operations that take no API key, as "METHOD /path". There is exactly
 * one: swapping a connect code for a key, which is how an app gets a key in
 * the first place. So it differs from every other operation in three ways,
 * each checked where the rule is:
 *
 *  - it declares `security: []` (nothing else may);
 *  - it can't answer 401, because there is no key to be missing or wrong;
 *  - it takes no Idempotency-Key: claims are kept per API key, and a code
 *    works once anyway.
 *
 * Adding to this list is adding an unauthenticated write to the API.
 *
 * @return list<string>
 */
function specKeylessOperations(): array
{
    return ['POST /connect/token'];
}

it('serves a valid dereferenced OpenAPI spec without auth', function () {
    $response = $this->getJson('/api/v1/openapi.json');

    $response->assertStatus(200)
        ->assertJsonPath('openapi', '3.2.1')
        ->assertJsonPath('$self', 'http://localhost/api/v1/openapi.json')
        ->assertJsonPath('info.title', 'LineLedger REST API');

    $spec = $response->json();

    // Reusable operation fragments were inlined, not left as $refs.
    expect($spec['components']['x-ops'] ?? null)->toBeNull();

    $refsLeft = 0;
    foreach ($spec['paths'] as $item) {
        foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
            if (isset($item[$method]['$ref'])) {
                $refsLeft++;
            }
        }
    }
    expect($refsLeft)->toBe(0);

    // Spot-check a couple of representative operations resolved correctly,
    // including a sibling `summary` overriding the fragment's.
    expect($spec['paths']['/customers']['get']['summary'])->toBe('List contacts')
        ->and($spec['paths']['/vendors']['get']['summary'])->toBe('List vendors')
        ->and($spec['paths']['/vendors']['get']['parameters'])->toBe($spec['paths']['/customers']['get']['parameters'])
        ->and($spec['paths']['/invoices']['post']['summary'])->toBe('Create (and post) an invoice')
        ->and(count($spec['paths']))->toBeGreaterThan(40);
});

it('reports the application version', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    expect($spec['info']['version'])->toBe(config('version.app'));
});

it('documents every /api/v1 route and no phantom paths', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    $documented = [];
    foreach ($spec['paths'] as $path => $item) {
        $methods = array_values(array_intersect(array_keys($item), ['get', 'post', 'put', 'patch', 'delete']));
        sort($methods);
        $documented[normaliseSpecPath($path)] = $methods;
    }
    ksort($documented);

    $routes = apiV1RoutesBySpecPath();

    expect(array_keys($documented))->toBe(array_keys($routes), 'Spec path items differ from the registered /api/v1 routes.');

    foreach ($routes as $path => $methods) {
        expect($documented[$path])->toBe($methods, "Operations on {$path} differ from the registered route methods.");
    }
});

it('resolves every $ref inside the served document', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    $refs = [];
    $walk = function (mixed $node) use (&$walk, &$refs): void {
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value)) {
                $refs[] = $value;
            } else {
                $walk($value);
            }
        }
    };
    $walk($spec);

    $unresolved = [];
    foreach (array_unique($refs) as $ref) {
        $cursor = $spec;
        foreach (explode('/', ltrim(substr($ref, 1), '/')) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                $unresolved[] = $ref;

                continue 2;
            }
            $cursor = $cursor[$segment];
        }
    }

    expect($unresolved)->toBe([]);
});

it('documents the 423 edit-lock response on lockable writes only', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    expect($spec['components']['responses'])->toHaveKey('Locked')
        ->and($spec['components']['responses']['Locked']['headers'])->toHaveKey('Retry-After')
        ->and($spec['paths']['/invoices/{invoice}']['patch']['responses'])->toHaveKey('423')
        ->and($spec['paths']['/invoices/{invoice}']['patch']['responses']['423']['$ref'])->toBe('#/components/responses/Locked')
        // Inlined shared fragments carry it too…
        ->and($spec['paths']['/bills/{bill}/post']['post']['responses'])->toHaveKey('423')
        ->and($spec['paths']['/customers/{contact}']['delete']['responses'])->toHaveKey('423')
        ->and($spec['paths']['/transfers/{transfer}']['patch']['responses'])->toHaveKey('423')
        // …but resources with no web editor never answer 423.
        ->and($spec['paths']['/stock-adjustments/{stockAdjustment}/post']['post']['responses'])->not->toHaveKey('423')
        ->and($spec['paths']['/tax-return-payments/{taxReturnPayment}']['delete']['responses'])->not->toHaveKey('423')
        ->and($spec['paths']['/bank-reconciliations/{bankReconciliation}']['patch']['responses'])->not->toHaveKey('423')
        ->and($spec['paths']['/webhook-endpoints/{webhookEndpoint}/rotate']['post']['responses'])->not->toHaveKey('423');

    // Every update / delete / action on a lockable resource documents 423 and
    // every non-lockable one omits it — derived from the same registry the
    // middleware uses, so the spec can't drift from it.
    $unlockable = ['/bank-reconciliations', '/stock-adjustments', '/tax-return-payments', '/webhook-endpoints'];

    foreach ($spec['paths'] as $path => $item) {
        if (! str_contains($path, '{')) {
            continue; // collection endpoints: reads and creates are never refused
        }

        $isUnlockable = collect($unlockable)->contains(fn (string $prefix) => str_starts_with($path, $prefix));

        foreach (['patch', 'delete', 'post'] as $method) {
            if (! isset($item[$method])) {
                continue;
            }

            $has423 = array_key_exists('423', $item[$method]['responses']);

            expect($has423)->toBe(! $isUnlockable, strtoupper($method)." {$path} should ".($isUnlockable ? 'not ' : '').'document 423.');
        }
    }
});

it('gives every list operation sort and direction, and every request body a concrete schema', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    expect($spec['components']['parameters'])->toHaveKey('direction')
        ->and($spec['components']['parameters']['direction']['schema']['enum'])->toBe(['asc', 'desc'])
        ->and($spec['components']['schemas'])->not->toHaveKey('GenericInput');

    foreach ($spec['paths'] as $path => $item) {
        if (! isset($item['get']) || ! specIsResourceList($path)) {
            continue;
        }

        $refs = array_map(fn (array $p) => $p['$ref'] ?? null, $item['get']['parameters'] ?? []);
        $sort = '#/components/parameters/sort'.Str::studly(ListConfig::forPath($path));

        expect(in_array($sort, $refs, true))->toBeTrue("GET {$path} lacks its own sort parameter")
            ->and(in_array('#/components/parameters/direction', $refs, true))->toBeTrue("GET {$path} lacks direction");
    }

    foreach ($spec['paths'] as $path => $item) {
        foreach (['post', 'patch'] as $method) {
            if (! isset($item[$method]['requestBody'])) {
                continue;
            }

            $body = $item[$method]['requestBody'];
            $bodyRef = $body['$ref'] ?? null;
            if ($bodyRef !== null) {
                $body = $spec['components']['requestBodies'][substr($bodyRef, strlen('#/components/requestBodies/'))];
            }

            $schema = $body['content']['application/json']['schema'];

            expect(array_key_exists('$ref', $schema))->toBeTrue(strtoupper($method)." {$path} has an inline / generic body");
        }
    }
});

it('reflects the 1.1.0 schema additions', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $schemas = $spec['components']['schemas'];

    // Transfers are a first-class Banking resource.
    expect($spec['paths'])->toHaveKeys(['/transfers', '/transfers/{transfer}', '/transfers/{transfer}/post'])
        ->and($spec['paths']['/transfers']['get']['tags'])->toBe(['Banking'])
        ->and($schemas['TransferInput']['required'])->toBe(['from_account_id', 'to_account_id', 'transfer_date', 'from_amount_cents', 'to_amount_cents'])
        ->and($schemas['Transfer']['properties'])->toHaveKeys(['from_fx_rate', 'to_fx_rate', 'home_amount_cents', 'journal_entry_id']);

    // Invoice: response and input fields the resource / form request expose.
    expect($schemas['Invoice']['properties'])->toHaveKeys(['terms_id', 'form_style_id', 'memo', 'posted_at', 'balance_cents', 'sales_rep_id'])
        ->and($schemas['DocumentLine']['properties'])->toHaveKey('secondary_tax_code_id')
        ->and($schemas['InvoiceInput']['properties'])->toHaveKeys(['invoice_no', 'form_style_id', 'sales_rep_id'])
        ->and($schemas['InvoiceLineInput']['properties']['unit_price_cents']['minimum'])->toBeLessThan(0)
        ->and($schemas['DocumentLineInput']['properties']['unit_price_cents']['minimum'])->toBe(0);

    // Contacts.
    expect($schemas['Contact']['properties'])->toHaveKeys(['first_name', 'last_name', 'tax_number', 'notes', 'is_active', 'created_at', 'updated_at', 'default_income_account_id'])
        ->and($schemas['ContactInput']['properties'])->toHaveKeys(['account_no', 'first_name', 'last_name']);

    // Accounts, journal entries, receipts, credit memos, refunds.
    expect($schemas['AccountInput']['properties'])->toHaveKeys(['cash_flow_activity', 'default_tax_code_id', 'currency_code'])
        ->and($schemas['JournalEntryInput']['properties'])->toHaveKey('entry_no')
        ->and($schemas['JournalEntryInput']['properties'])->not->toHaveKey('currency_code')
        ->and($schemas['ReceiptInput']['properties'])->toHaveKey('receipt_no')
        ->and($schemas['Receipt']['properties'])->toHaveKey('unapplied_cents')
        ->and($schemas['CreditMemoInput']['properties'])->toHaveKeys(['credit_memo_no', 'sales_rep_id'])
        ->and($schemas['CreditMemoRefundInput']['properties'])->toHaveKey('receipt_no');

    // Cheques have a real schema carrying the 1.1.0 changes.
    expect($schemas['ChequeInput']['properties'])->toHaveKeys(['payee_address', 'cheque_no', 'payee_contact_id', 'payee_name'])
        ->and($schemas['ChequeLineInput']['properties'])->toHaveKeys(['contact_id', 'tax_code_id', 'secondary_tax_code_id'])
        ->and($schemas['ChequeLineInput']['description'])->toContain('ignored')
        ->and($schemas['ChequeInput']['properties']['cheque_no']['description'])->toContain('Not unique')
        ->and($schemas['Cheque']['properties'])->toHaveKeys(['payee_address', 'credit_memo_id'])
        ->and($spec['paths']['/cheques/{cheque}']['patch']['summary'])->toContain('reposted');
});

it('documents overpayment refunds and signed deposit lines', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $schemas = $spec['components']['schemas'];

    expect($spec['paths'])->toHaveKey('/invoices/{invoice}/refund')
        ->and($spec['paths']['/invoices/{invoice}/refund']['post']['responses'])->toHaveKeys(['201', '409', '422', '423'])
        ->and($schemas['InvoiceRefundInput']['required'])->toBe(['refunded_receipt_id', 'refund_date', 'amount_cents', 'deposit_to_account_id'])
        ->and($schemas['Receipt']['properties'])->toHaveKeys(['refunded_cents', 'credit_memo_id', 'refunded_receipt_id', 'from_invoice_id'])
        ->and($schemas['Cheque']['properties'])->toHaveKeys(['refunded_receipt_id', 'from_invoice_id'])
        ->and($schemas['DepositInput']['properties']['lines']['items']['properties']['amount_cents']['minimum'])->toBeLessThan(0);
});

it('documents a payment\'s own exchange rate on receipts and bill payments', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $schemas = $spec['components']['schemas'];

    foreach (['Receipt', 'BillPayment'] as $resource) {
        expect($schemas[$resource]['properties'])->toHaveKeys(['currency_code', 'fx_rate', 'home_amount_cents'])
            ->and($schemas[$resource]['properties']['fx_rate']['type'])->toBe(['string', 'null'])
            ->and($schemas[$resource]['properties']['home_amount_cents']['type'])->toBe(['integer', 'null']);

        // Optional on the way in: a string or a number, never required.
        expect($schemas["{$resource}Input"]['properties'])->toHaveKey('fx_rate')
            ->and($schemas["{$resource}Input"]['properties']['fx_rate']['type'])->toBe(['string', 'number', 'null'])
            ->and($schemas["{$resource}Input"]['properties']['fx_rate']['description'])->toContain('at most 8 decimal places')
            ->and($schemas["{$resource}Input"]['required'])->not->toContain('fx_rate');
    }
});

it('documents a document\'s own exchange rate on invoices, sales receipts, bills, credit memos, cheques and deposits', function (string $resource, string $homeField) {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $schemas = $spec['components']['schemas'];

    expect($schemas[$resource]['properties'])->toHaveKeys(['currency_code', 'fx_rate', $homeField])
        ->and($schemas[$resource]['properties']['fx_rate']['type'])->toBe(['string', 'null'])
        ->and($schemas[$resource]['properties'][$homeField]['type'])->toBe(['integer', 'null']);

    // Optional on the way in: a string or a number, never required.
    expect($schemas["{$resource}Input"]['properties'])->toHaveKey('fx_rate')
        ->and($schemas["{$resource}Input"]['properties']['fx_rate']['type'])->toBe(['string', 'number', 'null'])
        ->and($schemas["{$resource}Input"]['properties']['fx_rate']['description'])->toContain('at most 8 decimal places')
        ->and($schemas["{$resource}Input"]['required'] ?? [])->not->toContain('fx_rate');
})->with([
    'invoices' => ['Invoice', 'home_total_cents'],
    'sales receipts' => ['SalesReceipt', 'home_total_cents'],
    'bills' => ['Bill', 'home_total_cents'],
    'credit memos' => ['CreditMemo', 'home_total_cents'],
    'cheques' => ['Cheque', 'home_amount_cents'],
    'deposits' => ['Deposit', 'home_amount_cents'],
]);

it('documents metadata on every record and on the body of everything that creates or updates one', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $schemas = $spec['components']['schemas'];

    // A record is a schema with a row_version of its own.
    $records = array_keys(array_filter($schemas, fn (array $schema): bool => ($schema['properties']['row_version']['type'] ?? null) === 'integer'));
    expect($records)->toHaveCount(count(ApiTombstones::MODELS));

    foreach ($records as $record) {
        expect($schemas[$record]['properties']['metadata'] ?? null)->toBe(['$ref' => '#/components/schemas/Metadata'], $record);
    }

    $bodies = 0;

    foreach ($spec['paths'] as $path => $item) {
        // An update patches a record. A create posts to a list, or is an action
        // that answers 201 with a record it made; the other actions take none.
        foreach (['post', 'patch'] as $method) {
            if (! isset($item[$method]['requestBody'])) {
                continue;
            }

            $takesMetadata = $method === 'patch'
                || (isset($item['post']['responses']['201']) && ! in_array("POST {$path}", specKeylessOperations(), true));

            $body = $spec['components']['requestBodies'][basename($item[$method]['requestBody']['$ref'])];
            $input = basename($body['content']['application/json']['schema']['$ref']);

            expect($schemas[$input]['properties']['metadata'] ?? null)
                ->toBe($takesMetadata ? ['$ref' => '#/components/schemas/MetadataInput'] : null, strtoupper($method)." {$path} ({$input})");
            $bodies += (int) $takesMetadata;
        }
    }

    expect($bodies)->toBe(2 * count(ApiRoutePermissionMap::RESOURCES) + 4, 'a create and an update per resource, three refunds and a fulfilment');

    // The limits are the ones RecordMetadata holds to.
    expect($schemas['Metadata']['maxProperties'])->toBe(RecordMetadata::MAX_KEYS)
        ->and($schemas['Metadata']['additionalProperties'])->toBe(['type' => 'string', 'maxLength' => RecordMetadata::MAX_VALUE_LENGTH])
        ->and($schemas['Metadata']['propertyNames']['pattern'])->toContain('{1,'.RecordMetadata::MAX_KEY_LENGTH.'}')
        ->and($schemas['MetadataInput']['anyOf'][0])->toBe(['$ref' => '#/components/schemas/Metadata']);
});

it('documents sales receipts, the deposit lines that take them, and what a sales line carries', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $schemas = $spec['components']['schemas'];

    // A first-class Sales resource, beside the receipts it is not.
    expect($spec['paths'])->toHaveKeys(['/sales-receipts', '/sales-receipts/{salesReceipt}', '/sales-receipts/{salesReceipt}/post', '/sales-receipts/{salesReceipt}/void'])
        ->and($spec['paths']['/sales-receipts']['get']['tags'])->toBe(['Sales'])
        ->and($spec['paths']['/sales-receipts']['post']['summary'])->toBe('Create (and post) a sales receipt')
        ->and($spec['paths']['/sales-receipts/{salesReceipt}']['patch']['responses'])->toHaveKeys(['200', '409', '412', '422', '423'])
        ->and(array_keys($spec['paths']))->toContain('/receipts')
        ->and(array_search('/sales-receipts', array_keys($spec['paths']), true))->toBeGreaterThan(array_search('/receipts/{receipt}/void', array_keys($spec['paths']), true))
        ->and(array_search('/sales-receipts', array_keys($spec['paths']), true))->toBeLessThan(array_search('/credit-memos', array_keys($spec['paths']), true));

    // The customer is optional; the number, the currency and the rate are documented.
    expect($schemas['SalesReceiptInput']['required'])->toBe(['receipt_date', 'deposit_to_account_id', 'lines'])
        ->and($schemas['SalesReceiptInput']['properties'])->toHaveKeys(['post', 'sales_receipt_no', 'contact_id', 'payment_method_id', 'reference', 'memo', 'currency_code', 'fx_rate'])
        ->and($schemas['SalesReceiptInput']['properties']['contact_id']['type'])->toBe(['integer', 'null'])
        ->and($schemas['SalesReceipt']['properties']['contact_id']['type'])->toBe(['integer', 'null'])
        ->and($schemas['SalesReceipt']['properties'])->toHaveKeys(['sales_receipt_no', 'reference', 'status', 'total_cents', 'currency_code', 'journal_entry_id', 'row_version'])
        ->and($schemas['SalesReceiptLineInput']['properties'])->toHaveKeys(['line_discount_pct', 'line_discount_cents', 'service_date', 'class_id', 'location_id', 'fund_id', 'rate_pct'])
        ->and($schemas['SalesReceiptLineInput']['properties']['unit_price_cents']['minimum'])->toBeLessThan(0)
        ->and($schemas['Tombstone']['properties']['resource']['enum'])->toContain('sales-receipts');

    // Every sales line reports, and takes back, its discount and the rest.
    expect($schemas['DocumentLine']['properties'])->toHaveKeys(['line_discount_pct', 'line_discount_cents', 'line_markup_pct', 'line_markup_cents', 'service_date', 'class_id', 'location_id', 'fund_id'])
        ->and($schemas['SalesOrder']['properties']['lines']['items']['properties'])->toHaveKeys(['line_discount_pct', 'line_discount_cents', 'service_date', 'class_id', 'location_id']);

    foreach (['InvoiceLineInput', 'CreditMemoLineInput', 'SalesOrderLineInput'] as $input) {
        expect($schemas[$input]['properties'])->toHaveKeys(['line_discount_pct', 'line_discount_cents', 'service_date', 'class_id', 'location_id'], $input);
    }

    expect($schemas['InvoiceLineInput']['properties'])->toHaveKeys(['line_markup_pct', 'line_markup_cents'])
        ->and($schemas['CreditMemoLineInput']['properties'])->not->toHaveKey('line_markup_pct')
        ->and($schemas['Invoice']['properties'])->toHaveKeys(['document_discount_pct', 'document_discount_cents'])
        ->and($schemas['InvoiceInput']['properties'])->toHaveKeys(['document_discount_pct', 'document_discount_cents']);

    // A deposit line names a customer payment, a sales receipt or an account.
    expect($schemas['Deposit']['properties']['lines']['items']['properties'])->toHaveKeys(['customer_receipt_id', 'sales_receipt_id', 'account_id', 'class_id', 'location_id'])
        ->and($schemas['DepositInput']['properties']['lines']['items']['properties'])->toHaveKeys(['customer_receipt_id', 'sales_receipt_id', 'account_id', 'class_id', 'location_id']);

    // A stock adjustment line names what it is tracked under, both ways.
    foreach (['StockAdjustment', 'StockAdjustmentInput'] as $schema) {
        expect($schemas[$schema]['properties']['lines']['items']['properties'])->toHaveKeys(['class_id', 'location_id'], $schema);
    }

    // Both kinds of receipt say which deposit holds them, read-only.
    expect($schemas['SalesReceipt']['properties']['deposit_id']['type'])->toBe(['integer', 'null'])
        ->and($schemas['Receipt']['properties']['deposit_id']['type'])->toBe(['integer', 'null'])
        ->and($schemas['SalesReceiptInput']['properties'])->not->toHaveKey('deposit_id')
        ->and($schemas['ReceiptInput']['properties'])->not->toHaveKey('deposit_id');

    // What a read returns can be sent back: a Subtotal line's null account, a
    // Discount line's negative price, and a sales order's qty_ordered.
    foreach (['InvoiceLineInput', 'SalesReceiptLineInput', 'CreditMemoLineInput', 'SalesOrderLineInput'] as $input) {
        expect($schemas[$input]['properties']['account_id']['type'])->toBe(['integer', 'null'], $input)
            ->and($schemas[$input]['properties']['unit_price_cents']['minimum'])->toBeLessThan(0, $input);
    }

    expect($schemas['SalesOrderLineInput']['properties'])->toHaveKey('qty_ordered')
        ->and($schemas['DocumentLine']['description'])->toContain('an update keeps it')->toContain('sales_order_id');
});

/**
 * Every operation of the served spec as [path, method, operation].
 *
 * @param  array<string, mixed>  $spec
 * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
 */
function specOperations(array $spec): array
{
    $operations = [];

    foreach ($spec['paths'] as $path => $item) {
        foreach (['get', 'post', 'patch', 'delete'] as $method) {
            if (isset($item[$method])) {
                $operations[] = [$path, $method, $item[$method]];
            }
        }
    }

    return $operations;
}

/**
 * A list operation's parameter, resolved from components.parameters by name.
 *
 * @param  array<string, mixed>  $spec
 * @param  array<string, mixed>  $operation
 * @return array<string, mixed>|null
 */
/**
 * A filterable list of one resource (sort, search, status, updated_since): not
 * a record, the key check, the deletions feed, a report or the invoice-line search.
 */
function specIsResourceList(string $path): bool
{
    return ! str_contains($path, '{')
        && $path !== '/me'
        && $path !== '/deletions'
        && $path !== '/invoice-lines'
        && ! str_starts_with($path, '/reports/');
}

function specListParameter(array $spec, array $operation, string $name): ?array
{
    foreach ($operation['parameters'] ?? [] as $parameter) {
        if (isset($parameter['$ref'])) {
            $parameter = $spec['components']['parameters'][substr($parameter['$ref'], strlen('#/components/parameters/'))];
        }

        if (($parameter['name'] ?? null) === $name && ($parameter['in'] ?? null) === 'query') {
            return $parameter;
        }
    }

    return null;
}

it('documents tax as it was charged on invoices, sales receipts, credit memos and bills, and nowhere else', function () {
    $schemas = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json('components.schemas');

    // The three documents that post tax say whether their prices include it.
    foreach (['Invoice', 'SalesReceipt', 'CreditMemo'] as $document) {
        expect($schemas[$document]['properties']['prices_include_tax']['type'])->toBe('boolean', $document)
            // Null on an input is "leave it as it is".
            ->and($schemas["{$document}Input"]['properties']['prices_include_tax']['type'])->toBe(['boolean', 'null'], $document)
            ->and($schemas["{$document}Input"]['required'])->not->toContain('prices_include_tax');
    }

    // Their lines take a stated tax per tax code, either sign, and return it.
    foreach (['InvoiceLineInput', 'SalesReceiptLineInput', 'CreditMemoLineInput'] as $input) {
        foreach (['tax_override_cents', 'secondary_tax_override_cents'] as $field) {
            expect($schemas[$input]['properties'][$field]['type'])->toBe(['integer', 'null'], "{$input}.{$field}")
                ->and($schemas[$input]['properties'][$field]['minimum'])->toBeLessThan(0);
        }

        // An amount with no percentage is a fixed amount off there, not a 422.
        expect($schemas[$input]['properties']['line_discount_cents']['description'])->not->toContain('422', $input);
    }

    expect($schemas['DocumentLine']['properties'])->toHaveKeys(['tax_override_cents', 'secondary_tax_override_cents'])
        ->and($schemas['DocumentLine']['properties']['tax_override_cents']['type'])->toBe(['integer', 'null']);

    // A bill line takes the vendor's tax, zero or more, and returns it. Its prices never
    // include tax, and its discount is a percentage.
    foreach (['tax_override_cents', 'secondary_tax_override_cents'] as $field) {
        expect($schemas['BillLine']['properties'][$field]['type'])->toBe(['integer', 'null'], $field)
            ->and($schemas['BillLineInput']['properties'][$field]['type'])->toBe(['integer', 'null'], $field)
            ->and($schemas['BillLineInput']['properties'][$field]['minimum'])->toBe(0);
    }

    expect($schemas['BillInput']['properties'])->not->toHaveKey('prices_include_tax')
        ->and($schemas['BillLineInput']['properties']['line_discount_cents']['description'])->toContain('422');

    // Sales orders are as they were.
    expect($schemas['SalesOrderInput']['properties'])->not->toHaveKey('prices_include_tax')
        ->and($schemas['SalesOrderLineInput']['properties'])->not->toHaveKey('tax_override_cents')
        ->and($schemas['SalesOrderLineInput']['properties']['line_discount_cents']['description'])->toContain('422')
        ->and($schemas['SalesOrder']['properties']['lines']['items']['properties'])->not->toHaveKey('tax_override_cents');

    // The invoice-lines search says when a line's price includes tax.
    expect($schemas['InvoiceLineMatch']['properties']['invoice']['properties']['prices_include_tax']['type'])->toBe('boolean');
});

it('gives every operation a unique operationId', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    $ids = [];
    foreach (specOperations($spec) as [$path, $method, $operation]) {
        expect($operation['operationId'] ?? null)->toBeString(strtoupper($method)." {$path} has no operationId")
            ->toMatch('/^[a-z][A-Za-z]+$/');
        $ids[] = $operation['operationId'];
    }

    expect(array_diff_assoc($ids, array_unique($ids)))->toBe([], 'operationIds must be unique.');
});

it('documents the standard responses on every operation', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    foreach (specOperations($spec) as [$path, $method, $operation]) {
        $label = strtoupper($method)." {$path}";
        $codes = array_map('strval', array_keys($operation['responses']));

        expect($codes)->toContain('403', '429', '500');

        // No key on the call, so no 401 (specKeylessOperations()).
        expect(in_array('401', $codes, true))->toBe(! in_array($label, specKeylessOperations(), true), "{$label} 401");

        if (str_contains($path, '{')) {
            expect($codes)->toContain('404');
        }

        if ($method !== 'get') {
            expect(in_array('422', $codes, true))->toBeTrue("{$label} should document 422");
        }

        // Two writes can collide, whatever they write (WriteCollision).
        expect(in_array('503', $codes, true))->toBe($method !== 'get', "{$label} 503");
    }

    expect($spec['components']['responses']['WriteCollision']['headers'])->toHaveKey('Retry-After');
    expect($spec['components']['responses']['TooManyRequests']['headers'])->toHaveKeys(['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'])
        ->and($spec['info']['description'])->not->toContain('shown on the list operations only');
});

it('ties each list\'s sort and status enums and searched columns to ListConfig', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $covered = [];

    foreach ($spec['paths'] as $path => $item) {
        if (! isset($item['get']) || ! specIsResourceList($path)) {
            continue;
        }

        $list = ListConfig::forPath($path);
        $config = ListConfig::for($list);
        $covered[] = $list;

        expect(specListParameter($spec, $item['get'], 'sort')['schema']['enum'] ?? null)
            ->toBe($config['sortable'], "GET {$path}: the sort enum differs from ListConfig");

        $statusValues = ListConfig::statusValues($list);
        $status = specListParameter($spec, $item['get'], 'status');
        expect($status['schema']['enum'] ?? null)->toBe($statusValues, "GET {$path}: the status enum differs from ListConfig");

        expect(specListParameter($spec, $item['get'], 'from') !== null)->toBe($config['date_column'] !== null, "GET {$path}: from/to differ from ListConfig");

        $description = $item['get']['description'];
        $config['search'] === []
            ? expect($description)->toContain('No free-text search.')
            : expect($description)->toContain('Searches: '.implode(', ', $config['search']).'.');

        if ($config['date_column'] !== null) {
            expect($description)->toContain("from/to filter {$config['date_column']}.");
        }
    }

    expect(array_values(array_unique($covered)))->toEqualCanonicalizing(ListConfig::lists());
});

it('ties each list\'s exact-match filter parameters and their enums to ListConfig', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    // What every list takes, and the two older per-list filters that stay
    // lenient (an unknown bill_type matches nothing), so ListConfig doesn't declare them.
    $standard = ['page', 'per_page', 'from', 'to', 'status', 'search', 'sort', 'direction', 'updated_since', 'cursor'];
    $lenient = ['/bills' => ['bill_type'], '/bank-reconciliations' => ['account_id']];

    // References a list returns and has no filter for, on purpose: a tax
    // return's is the agency's confirmation of the filing, not a key a client gave it.
    $unfiltered = ['/tax-returns' => ['filing_reference']];

    $resolve = function (array $node) use ($spec): array {
        while (isset($node['$ref'])) {
            $node = data_get($spec, str_replace('/', '.', substr($node['$ref'], 2)));
        }

        return $node;
    };

    $checked = 0;

    foreach ($spec['paths'] as $path => $item) {
        if (! isset($item['get']) || ! specIsResourceList($path)) {
            continue;
        }

        $filters = ListConfig::filters(ListConfig::forPath($path));

        $documented = [];
        foreach ($item['get']['parameters'] ?? [] as $parameter) {
            $parameter = $resolve($parameter);
            $name = $parameter['name'];

            if ($parameter['in'] === 'query' && ! in_array($name, [...$standard, ...($lenient[$path] ?? [])], true)) {
                $documented[$name] = $parameter;
            }
        }

        expect(array_keys($documented))->toEqualCanonicalizing(array_keys($filters), "GET {$path}: the filter parameters differ from ListConfig");

        foreach ($filters as $name => $filter) {
            $parameter = $documented[$name];
            $schema = $resolve($parameter['schema']);
            $label = "GET {$path} ?{$name}";

            if ($filter['kind'] === ListFilter::Enum) {
                // One value or several separated by commas: a non-exploded form array.
                expect($schema['type'])->toBe('array', $label)
                    ->and($parameter['style'] ?? null)->toBe('form', $label)
                    ->and($parameter['explode'] ?? null)->toBeFalse($label)
                    ->and($resolve($schema['items'])['enum'] ?? null)->toBe($filter['values'], "{$label}: the enum differs from ListConfig");
            } else {
                expect($schema['type'])->toBe(match ($filter['kind']) {
                    ListFilter::Boolean => 'boolean',
                    ListFilter::Id => 'integer',
                    ListFilter::Text => 'string',
                }, $label);
            }

            expect(str_contains($parameter['description'], "422 on {$name}"))->toBeTrue("{$label}: the description should say a bad value is a 422 on {$name}");
            $checked++;
        }

        // A list whose records say whether they are active, whose they are,
        // their own number or a reference can be narrowed by it.
        $record = $resolve($resolve($resolve($item['get']['responses']['200'])['content']['application/json']['schema']['properties']['data']['items']));

        $narrowing = array_filter(
            array_keys($record['properties']),
            fn (string $field): bool => preg_match('/^(is_active|contact_id|.+_no|(.+_)?reference)$/', $field) === 1,
        );

        foreach (array_diff($narrowing, $unfiltered[$path] ?? []) as $field) {
            expect($filters)->toHaveKey($field, message: "GET {$path} returns {$field} but ListConfig declares no {$field} filter");
        }
    }

    expect($checked)->toBeGreaterThanOrEqual(48);
});

it('names each status enum after the model\'s own status enum', function (string $list, string $enum) {
    expect(ListConfig::statusValues($list))->toBe(array_map(fn (BackedEnum $case) => $case->value, $enum::cases()));
})->with([
    'invoices' => ['invoices', InvoiceStatus::class],
    'bills' => ['bills', BillStatus::class],
    'receipts' => ['receipts', ReceiptStatus::class],
    'sales receipts' => ['sales-receipts', SalesReceiptStatus::class],
    'tax returns' => ['tax-returns', TaxReturnStatus::class],
    'assets' => ['assets', AssetStatus::class],
]);

it('gives every request body, 2xx response and error response an example that matches its schema', function () {
    $spec = SpecValidator::servedSpec();
    $violations = [];

    $resolveExample = function (array $media) use ($spec): array {
        $values = [];
        if (array_key_exists('example', $media)) {
            $values[] = $media['example'];
        }
        foreach ($media['examples'] ?? [] as $example) {
            if (isset($example['$ref'])) {
                $example = $spec['components']['examples'][substr($example['$ref'], strlen('#/components/examples/'))];
            }
            $values[] = $example['value'];
        }

        return $values;
    };

    $check = function (array $target, string $where, bool $required) use ($spec, $resolveExample, &$violations): void {
        $media = $target['content']['application/json'] ?? null;
        if ($media === null) {
            return; // e.g. 204: no content, nothing to show
        }

        $values = $resolveExample($media);
        if ($values === []) {
            if ($required) {
                $violations[] = "{$where}: no example";
            }

            return;
        }

        foreach ($values as $value) {
            array_push($violations, ...SpecValidator::validateValue($spec, $media['schema'], $value, $where));
        }
    };

    foreach ($spec['components']['requestBodies'] as $name => $body) {
        $check($body, "requestBodies.{$name}", true);
    }
    foreach ($spec['components']['responses'] as $name => $response) {
        $check($response, "responses.{$name}", true);
    }

    // Inline bodies and responses on operations, too.
    foreach (specOperations($spec) as [$path, $method, $operation]) {
        $label = strtoupper($method)." {$path}";
        if (isset($operation['requestBody']['content'])) {
            $check($operation['requestBody'], "{$label} request", true);
        }
        foreach ($operation['responses'] as $status => $response) {
            if (! isset($response['$ref'])) {
                $check($response, "{$label} {$status}", str_starts_with((string) $status, '2'));
            }
        }
    }

    expect($violations)->toBe([]);
});

it('documents Idempotency-Key, its 409 and Idempotent-Replayed on every POST, and nowhere else', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();
    $parameter = '#/components/parameters/IdempotencyKey';

    foreach (specOperations($spec) as [$path, $method, $operation]) {
        $label = strtoupper($method)." {$path}";
        $refs = array_column($operation['parameters'] ?? [], '$ref');

        // A keyless POST has no API key to keep a claim under (specKeylessOperations()).
        if ($method !== 'post' || in_array($label, specKeylessOperations(), true)) {
            expect(in_array($parameter, $refs, true))->toBeFalse("{$label} isn't idempotency-keyed");

            continue;
        }

        // The one POST that refuses the header. A batch is never stored or
        // replayed as a whole, so it has no 409 and no Idempotent-Replayed of
        // its own: each operation carries its key in `idempotency_key`, and
        // runs through the idempotent route it names.
        if ($path === '/batch') {
            expect(in_array($parameter, $refs, true))->toBeFalse("{$label} refuses Idempotency-Key")
                ->and(array_key_exists('409', $operation['responses']))->toBeFalse("{$label} has no 409 of its own")
                ->and($spec['components']['schemas']['BatchOperation']['properties'])->toHaveKey('idempotency_key')
                ->and($spec['components']['schemas']['BatchResult']['properties']['headers']['properties'])->toHaveKey('Idempotent-Replayed');

            continue;
        }

        expect(in_array($parameter, $refs, true))->toBeTrue("{$label} should take Idempotency-Key")
            ->and(array_key_exists('409', $operation['responses']))->toBeTrue("{$label} should document 409");

        foreach ($operation['responses'] as $code => $response) {
            if (str_starts_with((string) $code, '2')) {
                $name = basename((string) $response['$ref']);
                expect($spec['components']['responses'][$name]['headers'] ?? [])->toHaveKey('Idempotent-Replayed', message: "{$label} {$code}");
            }
        }
    }

    expect($spec['components']['parameters']['IdempotencyKey'])->toMatchArray(['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false])
        ->and($spec['components']['responses']['Conflict']['x-problem-types'])->toContain('idempotency-request-in-progress')
        ->and($spec['components']['responses']['ValidationError']['x-problem-types'])->toContain('idempotency-key-reused');
});

it('requires an API key on every operation but the connect code exchange', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    expect($spec['security'])->toBe([['bearerAuth' => []], ['apiKeyHeader' => []]]);

    $keyless = [];
    foreach (specOperations($spec) as [$path, $method, $operation]) {
        // An operation with no `security` of its own inherits the document's.
        if (array_key_exists('security', $operation)) {
            expect($operation['security'])->toBe([], strtoupper($method)." {$path} may only drop the requirement, not change it");
            $keyless[] = strtoupper($method)." {$path}";
        }
    }

    expect($keyless)->toBe(specKeylessOperations());

    // And the route really has no key middleware, where every other one does.
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/') || $route->uri() === 'api/v1/openapi.json') {
            continue;
        }

        $label = implode('|', array_diff($route->methods(), ['HEAD'])).' '.substr($route->uri(), strlen('api/v1'));
        $authenticated = in_array('auth.api_key', $route->gatherMiddleware(), true);

        expect($authenticated)->toBe(! in_array($label, specKeylessOperations(), true), "{$label} auth.api_key");
    }
});

it('documents If-Match and 412 on every update, delete and action, ETag on records, and the sync parameters on every list', function () {
    $spec = $this->getJson('/api/v1/openapi.json')->assertStatus(200)->json();

    foreach (specOperations($spec) as [$path, $method, $operation]) {
        $label = strtoupper($method)." {$path}";
        $refs = array_column($operation['parameters'] ?? [], '$ref');
        $conditional = in_array($method, ['patch', 'delete'], true) || ($method === 'post' && str_contains($path, '{'));

        expect(in_array('#/components/parameters/IfMatch', $refs, true))->toBe($conditional, "{$label} If-Match")
            ->and(array_key_exists('412', $operation['responses']))->toBe($conditional, "{$label} 412");

        if ($method === 'get' && specIsResourceList($path)) {
            expect(in_array('#/components/parameters/updatedSince', $refs, true))->toBeTrue("{$label} updated_since")
                ->and(in_array('#/components/parameters/cursor', $refs, true))->toBeTrue("{$label} cursor");
        }

        // One record (the path ends in its id), not a list nested under one.
        if ($method === 'get' && str_ends_with($path, '}')) {
            $name = basename((string) $operation['responses']['200']['$ref']);
            expect($spec['components']['responses'][$name]['headers'] ?? [])->toHaveKey('ETag', message: "{$label} ETag");
        }
    }

    expect($spec['components']['schemas']['Invoice']['properties'])->toHaveKeys(['row_version', 'created_at', 'updated_at'])
        ->and($spec['paths'])->toHaveKey('/deletions');
});
