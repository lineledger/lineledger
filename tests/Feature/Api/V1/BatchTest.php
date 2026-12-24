<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\ApiIdempotencyKey;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\PaymentTerm;
use App\Models\User;
use App\Services\EditLocks\EditLockManager;
use App\Support\Access\ApiViewer;
use App\Support\Access\Grant;
use App\Support\Api\Batch\BatchOperation;
use App\Support\Api\Batch\BatchOperationRequest;
use App\Support\Api\Batch\BatchRunner;
use App\Support\Api\IdempotencyClaims;
use App\Support\Api\ProblemResponse;
use App\Support\Api\ProblemType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/*
|--------------------------------------------------------------------------
| POST /api/v1/batch
|--------------------------------------------------------------------------
| Up to fifty operations in one request, each run through the kernel as the
| request it describes. BatchParityTest sends a spread of operations both
| ways and compares; BatchProductionPathTest runs a batch as a deployment
| does, with cached routes on a real host name.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    // An owner who made the key, and nobody signed in: an API call has no session.
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    ['plaintext' => $plain, 'key' => $this->apiKey] = CompanyApiKey::mint($this->company, 'Storefront sync', $this->owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * POST /api/v1/batch with the test's key.
 *
 * @param  list<mixed>  $operations
 * @param  array<string, string>  $headers
 */
function batchOf(array $operations, array $headers = []): TestResponse
{
    return test()->postJson('/api/v1/batch', ['operations' => $operations], $headers + test()->h);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function batchInvoiceBody(int $cents = 5000, array $extra = []): array
{
    return $extra + [
        'contact_id' => test()->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['quantity' => '1', 'unit_price_cents' => $cents, 'account_id' => test()->income->id]],
    ];
}

function batchInvoiceCount(): int
{
    return Invoice::query()->withoutGlobalScopes()->where('company_id', test()->company->id)->count();
}

function batchCustomerCount(): int
{
    return Contact::query()->withoutGlobalScopes()->where('company_id', test()->company->id)->where('is_customer', true)->count();
}

/** The type slug of the problem an operation answered with. */
function batchProblemOf(TestResponse $response, int $index): ?string
{
    $type = $response->json("data.{$index}.body.type");

    return is_string($type) ? basename($type) : null;
}

/**
 * Records, for every /api/v1 request that passes through the `api` group, what
 * the app held for "the request" on the way in and on the way out.
 */
final class BatchStateProbe
{
    /** @var list<array<string, mixed>> */
    public static array $seen = [];

    public function handle(Request $request, Closure $next): Response
    {
        $in = [
            'path' => request()->path(),
            'same' => request() === $request,
            'bound' => app()->bound('current_company') || app()->bound('current_api_key') || app()->bound(ApiViewer::BINDING),
        ];

        $response = $next($request);

        self::$seen[] = [
            'route' => $request->route()?->getName(),
            'in' => $in,
            'out' => [
                'path' => request()->path(),
                'same' => request() === $request,
                'facade' => Illuminate\Support\Facades\Request::path(),
                'url' => url()->current(),
                'current_route' => Route::currentRouteName(),
                'router_request' => Route::getCurrentRequest() === $request,
                'bound_route' => app(Illuminate\Routing\Route::class)->getName(),
                'key' => app()->bound('current_api_key') ? spl_object_id(app('current_api_key')) : null,
                'company' => app()->bound('current_company') ? spl_object_id(app('current_company')) : null,
            ],
        ];

        return $response;
    }
}

/** A controller that remembers how often this instance has been called. */
final class BatchCountingController
{
    private int $calls = 0;

    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => ['calls' => ++$this->calls]]);
    }
}

// ---- Running ---------------------------------------------------------------

it('runs the operations in order, each succeeding or failing on its own', function () {
    $response = batchOf([
        ['method' => 'POST', 'path' => '/payment-terms', 'body' => ['name' => 'Net 45', 'days' => 45]],
        ['method' => 'POST', 'path' => '/invoices', 'body' => ['memo' => 'No customer, no lines']],
        ['method' => 'GET', 'path' => '/payment-terms?search=Net%2045'],
        ['method' => 'GET', 'path' => '/invoices/999999'],
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody()],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([201, 422, 200, 404, 201])
        ->and($response->json('data.0.body.data.name'))->toBe('Net 45')
        ->and(batchProblemOf($response, 1))->toBe('validation-failed')
        // The third operation sees what the first one wrote.
        ->and($response->json('data.2.body.data.*.name'))->toBe(['Net 45'])
        ->and(batchProblemOf($response, 3))->toBe('not-found')
        // The failures before it didn't stop the last one, and nothing was rolled back.
        ->and($response->json('data.4.body.data.status'))->toBe('posted')
        ->and(batchInvoiceCount())->toBe(1)
        ->and(PaymentTerm::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('name', 'Net 45')->exists())->toBeTrue();
});

it('gives each entry the operation\'s status, the headers a client acts on, and its body', function () {
    $response = batchOf([
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Northwind Traders']],
        ['method' => 'GET', 'path' => '/customers'],
    ])->assertOk();

    $response->assertJsonStructure(['data' => [['status', 'headers', 'body']]]);

    $entries = json_decode($response->getContent())->data;

    expect($entries)->toHaveCount(2)
        ->and((array) $entries[0]->headers)->toBe(['ETag' => '"1"'])
        ->and($entries[0]->body->data->display_name)->toBe('Northwind Traders')
        // A list carries no ETag: the entry's headers are an empty object, not a list.
        ->and($entries[1]->headers)->toBeInstanceOf(stdClass::class)
        ->and((array) $entries[1]->headers)->toBe([])
        ->and($entries[1]->body->meta->total)->toBe(2)
        // The batch itself is a list: it carries no ETag of its own.
        ->and($response->headers->has('ETag'))->toBeFalse();
});

it('repeats each operation\'s body byte for byte', function () {
    $alone = $this->getJson('/api/v1/customers?per_page=5', $this->h)->assertOk();
    $missing = $this->getJson('/api/v1/invoices/999999', $this->h)->assertNotFound();

    $batch = batchOf([
        ['method' => 'GET', 'path' => '/customers?per_page=5'],
        ['method' => 'GET', 'path' => '/invoices/999999'],
    ])->assertOk();

    // Spliced in as the text the operation sent, never decoded and encoded again.
    expect($batch->getContent())->toBe(
        '{"data":[{"status":200,"headers":{},"body":'.$alone->getContent().'},{"status":404,"headers":{},"body":'.$missing->getContent().'}]}'
    );
});

it('sends an empty object body to its operation as an object', function () {
    // {} is a body (a JSON request with nothing in it), unlike no body at all.
    $response = batchOf([['method' => 'POST', 'path' => '/customers', 'body' => new stdClass]])->assertOk();

    expect($response->json('data.0.status'))->toBe(422)
        ->and(array_keys($response->json('data.0.body.errors')))->toBe(['display_name']);
});

it('gives a 204 a null body', function () {
    app()->instance('current_company', $this->company);
    $term = PaymentTerm::create(['name' => 'Unused', 'days' => 10]);
    app()->forgetInstance('current_company');

    $response = batchOf([
        ['method' => 'DELETE', 'path' => "/payment-terms/{$term->id}"],
        ['method' => 'GET', 'path' => "/payment-terms/{$term->id}"],
    ])->assertOk();

    $entry = json_decode($response->getContent())->data[0];

    expect($entry->status)->toBe(204)
        ->and($entry->body)->toBeNull()
        ->and((array) $entry->headers)->toBe([])
        ->and($response->json('data.1.status'))->toBe(404);
});

it('passes a DELETE\'s reason, a query string and a PUT through like any request', function () {
    $draft = $this->postJson('/api/v1/invoices', batchInvoiceBody(extra: ['post' => false]), $this->h)->json('data.id');
    $posted = $this->postJson('/api/v1/invoices', batchInvoiceBody(), $this->h)->json('data.id');
    $term = $this->postJson('/api/v1/payment-terms', ['name' => 'Net 10', 'days' => 10], $this->h)->json('data.id');

    $response = batchOf([
        ['method' => 'DELETE', 'path' => "/invoices/{$posted}?permanent=true", 'body' => ['reason' => 'Duplicate import']],
        ['method' => 'DELETE', 'path' => "/invoices/{$draft}"],
        ['method' => 'PUT', 'path' => "/payment-terms/{$term}", 'body' => ['name' => 'Net 15', 'days' => 15]],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([204, 204, 200])
        ->and($response->json('data.2.body.data.days'))->toBe(15)
        ->and(batchInvoiceCount())->toBe(0);

    $this->assertDatabaseHas('deleted_transactions', ['company_id' => $this->company->id, 'reason' => 'Duplicate import']);
});

it('repeats Deprecation and Link when a DELETE voids a posted document', function () {
    $posted = $this->postJson('/api/v1/invoices', batchInvoiceBody(), $this->h)->json('data.id');

    $response = batchOf([['method' => 'DELETE', 'path' => "/invoices/{$posted}"]])->assertOk();

    expect($response->json('data.0.status'))->toBe(200)
        ->and($response->json('data.0.body.data.status'))->toBe('void')
        ->and($response->json('data.0.headers.Deprecation'))->toBe('true')
        ->and($response->json('data.0.headers.Link'))->toBe("<http://localhost/api/v1/invoices/{$posted}/void>; rel=\"successor-version\"")
        ->and($response->json('data.0.headers.ETag'))->toBeString();
});

// ---- Idempotency -----------------------------------------------------------

it('replays an operation that already ran, by its own idempotency key', function () {
    $operation = ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(), 'idempotency_key' => 'order-1042'];

    $first = batchOf([$operation])->assertOk();
    $retry = batchOf([$operation, ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(7500), 'idempotency_key' => 'order-1043']])->assertOk();

    expect($first->json('data.0.status'))->toBe(201)
        ->and($first->json('data.0.headers'))->toBe(['ETag' => '"3"'])
        // The retried batch replays the one that ran and runs the one that hadn't.
        ->and($retry->json('data.0.status'))->toBe(201)
        ->and($retry->json('data.0.headers'))->toBe(['ETag' => '"3"', 'Idempotent-Replayed' => 'true'])
        ->and($retry->json('data.0.body'))->toBe($first->json('data.0.body'))
        ->and($retry->json('data.1.status'))->toBe(201)
        ->and($retry->json('data.1.headers'))->toBe(['ETag' => '"3"'])
        ->and(batchInvoiceCount())->toBe(2);

    // The claim is the one a request of its own would have made: the same
    // request sent alone with that key is a replay too.
    $alone = $this->postJson('/api/v1/invoices', batchInvoiceBody(), $this->h + ['Idempotency-Key' => 'order-1042'])->assertCreated();

    expect($alone->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($alone->json())->toBe($first->json('data.0.body'))
        ->and(batchInvoiceCount())->toBe(2);

    $claim = ApiIdempotencyKey::query()->withoutGlobalScopes()->where('key', 'order-1042')->sole();

    expect($claim->status)->toBe(ApiIdempotencyKey::COMPLETED)
        ->and($claim->committed_at)->not->toBeNull()
        ->and($claim->company_api_key_id)->toBe($this->apiKey->id)
        ->and($claim->path)->toBe('/api/v1/invoices');
});

it('replays a key repeated inside one batch, and refuses it for a different request', function () {
    $response = batchOf([
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(), 'idempotency_key' => 'same'],
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(), 'idempotency_key' => 'same'],
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(9900), 'idempotency_key' => 'same'],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([201, 201, 422])
        ->and($response->json('data.1.headers.Idempotent-Replayed'))->toBe('true')
        ->and(batchProblemOf($response, 2))->toBe('idempotency-key-reused')
        ->and(batchInvoiceCount())->toBe(1);
});

it('stamps every write an operation commits, as the idempotency rule for this suite requires', function () {
    $draft = $this->postJson('/api/v1/invoices', batchInvoiceBody(extra: ['post' => false]), $this->h)->json('data.id');

    batchOf([
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Stamped'], 'idempotency_key' => 'create'],
        ['method' => 'POST', 'path' => "/invoices/{$draft}/post", 'idempotency_key' => 'action'],
    ])->assertOk()->assertJsonPath('data.0.status', 201)->assertJsonPath('data.1.status', 200);

    expect(IdempotencyClaims::$unstamped)->toBe([])
        ->and(ApiIdempotencyKey::query()->withoutGlobalScopes()->whereNotNull('committed_at')->where('status', ApiIdempotencyKey::COMPLETED)->pluck('key')->sort()->values()->all())
        ->toBe(['action', 'create']);
});

it('still catches an operation whose write was never stamped', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');

    // A write path that skips ApiController::posting(): the rule in
    // tests/Pest.php must see it inside a batch as it would alone.
    Route::post('api/v1/unstamped-write', fn () => response()->json(['data' => ['ok' => true]]))
        ->middleware(['api', 'auth.api_key', 'api.idempotency']);

    batchOf([['method' => 'POST', 'path' => '/unstamped-write']])->assertOk()->assertJsonPath('data.0.status', 200);

    expect(IdempotencyClaims::$unstamped)->toBe(['POST /api/v1/unstamped-write']);

    IdempotencyClaims::$unstamped = [];
});

it('refuses an Idempotency-Key on the batch itself, running nothing', function () {
    $response = batchOf([['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Never created']]], ['Idempotency-Key' => 'whole-batch']);

    assertApiProblem($response, ProblemType::ValidationFailed, 422, 'POST /batch doesn\'t take an Idempotency-Key header. Give each operation its own idempotency_key instead.', [
        'errors' => ['Idempotency-Key' => ['POST /batch doesn\'t take an Idempotency-Key header. Give each operation its own idempotency_key instead.']],
    ]);

    expect(batchCustomerCount())->toBe(1)
        ->and(ApiIdempotencyKey::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('does not hand the batch\'s own conditions to its operations', function () {
    $invoice = $this->postJson('/api/v1/invoices', batchInvoiceBody(extra: ['post' => false]), $this->h)->json('data.id');

    // An If-Match on the batch call is not the operation's: only if_match is.
    $response = batchOf([['method' => 'POST', 'path' => "/invoices/{$invoice}/post"]], ['If-Match' => '"999"'])->assertOk();

    expect($response->json('data.0.status'))->toBe(200);
});

// ---- If-Match and the edit lock --------------------------------------------

it('answers 412 and 423 for the operations they apply to while the others succeed', function () {
    $stale = $this->postJson('/api/v1/invoices', batchInvoiceBody(extra: ['post' => false]), $this->h);
    $fresh = $this->postJson('/api/v1/invoices', batchInvoiceBody(extra: ['post' => false]), $this->h);
    $held = editLockDraftInvoice($this->company);
    app()->forgetInstance('current_company');

    app(EditLockManager::class)->acquire($held, editLockMember($this->company, CompanyRole::Accountant));

    $response = batchOf([
        ['method' => 'POST', 'path' => "/invoices/{$stale->json('data.id')}/post", 'if_match' => '"99"'],
        ['method' => 'POST', 'path' => "/invoices/{$held->id}/post"],
        ['method' => 'POST', 'path' => "/invoices/{$fresh->json('data.id')}/post", 'if_match' => $fresh->headers->get('ETag')],
        ['method' => 'GET', 'path' => "/invoices/{$held->id}"],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([412, 423, 200, 200])
        ->and(batchProblemOf($response, 0))->toBe('precondition-failed')
        // The 412 names the version the record has now.
        ->and($response->json('data.0.headers'))->toBe(['ETag' => $stale->headers->get('ETag')])
        ->and(batchProblemOf($response, 1))->toBe('record-being-edited')
        ->and((int) $response->json('data.1.headers.Retry-After'))->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(config('edit_locks.ttl_seconds'))
        ->and($response->json('data.2.body.data.status'))->toBe('posted')
        ->and(Invoice::query()->withoutGlobalScopes()->findOrFail($stale->json('data.id'))->status)->toBe(InvoiceStatus::Draft)
        ->and(Invoice::query()->withoutGlobalScopes()->findOrFail($held->id)->status)->toBe(InvoiceStatus::Draft);
});

// ---- Scopes and permissions --------------------------------------------------

it('needs no scope of its own, and refuses only the operations the key\'s scopes don\'t cover', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Customers only', $this->owner->id, ['customers:write']);

    $response = batchOf([
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Allowed']],
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody()],
        ['method' => 'GET', 'path' => '/customers'],
    ], ['Authorization' => "Bearer {$plain}"])->assertOk();

    expect($response->json('data.*.status'))->toBe([201, 403, 200])
        ->and(batchProblemOf($response, 1))->toBe('insufficient-scope')
        ->and($response->json('data.1.body.detail'))->toBe('This API key is not permitted to perform the "invoices:write" action.')
        ->and(batchInvoiceCount())->toBe(0);
});

it('refuses only the operations the key\'s creator may not do', function () {
    $clerk = grantedMember($this->company, [Activity::Customers->value => Grant::full()]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Clerk key', $clerk->id);

    $response = batchOf([
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Allowed']],
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody()],
        ['method' => 'GET', 'path' => '/customers'],
    ], ['Authorization' => "Bearer {$plain}"])->assertOk();

    expect($response->json('data.*.status'))->toBe([201, 403, 200])
        ->and(batchProblemOf($response, 1))->toBe('insufficient-permission')
        ->and(batchInvoiceCount())->toBe(0);
});

it('lets a read-only organization\'s key batch its reads and refuses its writes one by one', function () {
    makeCompanyReadOnly($this->company);

    $response = batchOf([
        ['method' => 'GET', 'path' => '/customers'],
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Refused']],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([200, 403])
        ->and(batchProblemOf($response, 1))->toBe('organization-read-only');
});

it('answers 401 without a key, like every other endpoint', function () {
    $response = $this->postJson('/api/v1/batch', ['operations' => [['method' => 'GET', 'path' => '/customers']]]);

    assertApiProblem($response, ProblemType::Unauthenticated, 401, 'Missing API key');
});

// ---- The envelope ----------------------------------------------------------

it('refuses a malformed envelope with errors keyed by operation, running nothing', function (Closure $operations, string $key, string $message) {
    $response = batchOf([
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Never created']],
        ...$operations(),
    ]);

    $response->assertStatus(422)->assertJsonPath('type', ProblemResponse::typeUri(ProblemType::ValidationFailed));

    // Only the operation at fault is named, by its place in the list.
    expect($response->json('errors'))->toBe([$key => [$message]])
        ->and(batchCustomerCount())->toBe(1);
})->with([
    'a nested batch' => [fn () => [['method' => 'POST', 'path' => '/batch', 'body' => ['operations' => []]]], 'operations.1.path', 'A batch can\'t contain another batch.'],
    'a nested batch with a trailing slash and a query' => [fn () => [['method' => 'POST', 'path' => '/batch/?x=1']], 'operations.1.path', 'A batch can\'t contain another batch.'],
    'a nested batch, percent-encoded' => [fn () => [['method' => 'POST', 'path' => '/%62atch']], 'operations.1.path', 'A batch can\'t contain another batch.'],
    'an absolute URL' => [fn () => [['method' => 'GET', 'path' => 'https://ledger.example.com/api/v1/customers']], 'operations.1.path', 'The path must be relative to /api/v1 and start with one slash, such as /invoices or /invoices/901/void. A full URL isn\'t accepted.'],
    'a protocol-relative URL' => [fn () => [['method' => 'GET', 'path' => '//ledger.example.com/api/v1/customers']], 'operations.1.path', 'The path must be relative to /api/v1 and start with one slash, such as /invoices or /invoices/901/void. A full URL isn\'t accepted.'],
    'a path without its slash' => [fn () => [['method' => 'GET', 'path' => 'customers']], 'operations.1.path', 'The path must be relative to /api/v1 and start with one slash, such as /invoices or /invoices/901/void. A full URL isn\'t accepted.'],
    'a traversal' => [fn () => [['method' => 'GET', 'path' => '/customers/../../../admin']], 'operations.1.path', 'The path can\'t contain "..".'],
    'a percent-encoded traversal' => [fn () => [['method' => 'GET', 'path' => '/customers/%2e%2e/batch']], 'operations.1.path', 'The path can\'t contain "..".'],
    'a space in the path' => [fn () => [['method' => 'GET', 'path' => '/customers?search=Acme Studios']], 'operations.1.path', 'The path can\'t contain a space, a control character, a backslash or a # fragment. Percent-encode it as you would in a URL.'],
    'a fragment' => [fn () => [['method' => 'GET', 'path' => '/customers#top']], 'operations.1.path', 'The path can\'t contain a space, a control character, a backslash or a # fragment. Percent-encode it as you would in a URL.'],
    'no path' => [fn () => [['method' => 'GET']], 'operations.1.path', 'The operations.1.path field is required.'],
    'no method' => [fn () => [['path' => '/customers']], 'operations.1.method', 'The operations.1.method field is required.'],
    'a method in lower case' => [fn () => [['method' => 'get', 'path' => '/customers']], 'operations.1.method', 'The method must be one of GET, POST, PUT, PATCH, DELETE, in capitals.'],
    'a method the API has no use for' => [fn () => [['method' => 'OPTIONS', 'path' => '/customers']], 'operations.1.method', 'The method must be one of GET, POST, PUT, PATCH, DELETE, in capitals.'],
    'a body on a GET' => [fn () => [['method' => 'GET', 'path' => '/customers', 'body' => ['search' => 'acme']]], 'operations.1.body', 'A GET operation takes no body. Put its parameters in the path\'s query string.'],
    'a body that is a list' => [fn () => [['method' => 'POST', 'path' => '/customers', 'body' => [['display_name' => 'A']]]], 'operations.1.body', 'The body must be a JSON object.'],
    // In PHP an empty list and an empty object are the same array; in the JSON they are not.
    'a body that is an empty list' => [fn () => [['method' => 'POST', 'path' => '/customers', 'body' => []]], 'operations.1.body', 'The body must be a JSON object.'],
    'a body that is a string' => [fn () => [['method' => 'POST', 'path' => '/customers', 'body' => '{"display_name":"A"}']], 'operations.1.body', 'The body must be a JSON object.'],
    'a misspelt field' => [fn () => [['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'A'], 'idempotencyKey' => 'k']], 'operations.1.idempotencyKey', 'An operation takes method, path, body, idempotency_key, if_match and nothing else.'],
    'headers of its own' => [fn () => [['method' => 'GET', 'path' => '/customers', 'headers' => ['X-Api-Key' => 'another']]], 'operations.1.headers', 'An operation takes method, path, body, idempotency_key, if_match and nothing else.'],
    'an idempotency key that is not a string' => [fn () => [['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'A'], 'idempotency_key' => 1042]], 'operations.1.idempotency_key', 'The operations.1.idempotency_key field must be a string.'],
]);

it('refuses an operation that is not an object', function () {
    $response = batchOf([['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Never created']], 'GET /customers'])->assertStatus(422);

    expect($response->json('errors')['operations.1'])->toBe(['Each operation must be an object with a method and a path.'])
        ->and(batchCustomerCount())->toBe(1);
});

it('refuses a batch with no operations, or more than fifty', function () {
    $this->postJson('/api/v1/batch', [], $this->h)->assertStatus(422)->assertJsonPath('errors.operations.0', 'Send at least one operation in operations.');
    batchOf([])->assertStatus(422)->assertJsonPath('errors.operations.0', 'Send at least one operation in operations.');
    $this->postJson('/api/v1/batch', ['operations' => 'GET /customers'], $this->h)->assertStatus(422)->assertJsonPath('errors.operations.0', 'The operations field must be an array.');

    $create = ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'One of too many']];

    batchOf(array_fill(0, 51, $create))->assertStatus(422)
        ->assertJsonPath('errors.operations.0', 'A batch takes at most 50 operations. Send the rest in another batch.');

    expect(batchCustomerCount())->toBe(1);

    $fifty = batchOf(array_fill(0, 50, ['method' => 'GET', 'path' => '/payment-terms?per_page=1']))->assertOk();

    expect($fifty->json('data.*.status'))->toBe(array_fill(0, 50, 200));
});

it('takes the size of a batch from configuration', function () {
    config(['api.batch.max_operations' => 2]);

    batchOf(array_fill(0, 3, ['method' => 'GET', 'path' => '/customers']))->assertStatus(422)
        ->assertJsonPath('errors.operations.0', 'A batch takes at most 2 operations. Send the rest in another batch.');

    // Never more than a minute's allowance, or a full batch could never run.
    config(['api.batch.max_operations' => 50, 'api.batch.operations_per_minute' => 1]);

    batchOf(array_fill(0, 2, ['method' => 'GET', 'path' => '/customers']))->assertStatus(422)
        ->assertJsonPath('errors.operations.0', 'A batch takes at most 1 operation. Send the rest in another batch.');
});

it('refuses a batch reached from inside a batch, whatever its path looked like', function () {
    // BatchOperationPath stops this at the envelope. Should a path ever get
    // past it, the batch route itself refuses to run as an operation.
    app()->instance('request', Request::create('/api/v1/batch', 'POST', server: ['HTTP_AUTHORIZATION' => $this->h['Authorization']]));

    [$result] = app(BatchRunner::class)->run([
        new BatchOperation('POST', '/batch', json_encode(['operations' => [['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Nested']]]])),
    ], '/api/v1');

    expect($result->status)->toBe(422)
        ->and(json_decode($result->content, true)['detail'])->toBe('A batch can\'t contain another batch.')
        ->and(batchCustomerCount())->toBe(1);
});

// ---- Rate limits -----------------------------------------------------------

it('counts as one request, and its operations draw on their own allowance', function () {
    $response = batchOf(array_fill(0, 50, ['method' => 'GET', 'path' => '/payment-terms?per_page=1']))->assertOk();

    // Fifty operations, one request.
    $response->assertHeader('X-RateLimit-Limit', '60')
        ->assertHeader('X-RateLimit-Remaining', '59')
        ->assertHeader('RateLimit-Policy', '"key";q=60;w=60, "ip";q=120;w=60, "operations";q=600;w=60')
        ->assertHeader('RateLimit', '"key";r=59, "operations";r=550');

    $this->getJson('/api/v1/payment-terms', $this->h)->assertOk()
        ->assertHeader('X-RateLimit-Remaining', '58')
        ->assertHeader('RateLimit-Policy', '"key";q=60;w=60, "ip";q=120;w=60')
        ->assertHeader('RateLimit', '"key";r=58');
});

it('runs its operations even when the key has no requests left after it', function () {
    for ($i = 0; $i < 59; $i++) {
        $this->getJson('/api/v1/payment-terms', $this->h)->assertOk();
    }

    // The sixtieth request of the minute: its operations are not requests.
    $response = batchOf(array_fill(0, 10, ['method' => 'GET', 'path' => '/payment-terms']))->assertOk();

    expect($response->json('data.*.status'))->toBe(array_fill(0, 10, 200));
    $response->assertHeader('X-RateLimit-Remaining', '0');

    // The sixty-first is refused like any other request, before anything runs.
    $refused = batchOf([['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Never created']]]);

    assertApiProblem($refused, ProblemType::RateLimited, 429, 'Too Many Attempts.');
    $refused->assertHeader('RateLimit-Policy', '"key";q=60;w=60, "ip";q=120;w=60');

    expect($refused->headers->get('RateLimit'))->toMatch('/^"key";r=0;t=\d+$/')
        ->and(batchCustomerCount())->toBe(1);
});

it('refuses the whole batch when the operations allowance can\'t cover it, running nothing', function () {
    config(['api.batch.operations_per_minute' => 5]);
    $create = fn (string $name) => ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => $name]];

    batchOf([$create('One'), $create('Two'), $create('Three')])->assertOk()->assertHeader('RateLimit', '"key";r=59, "operations";r=2');

    $refused = batchOf([$create('Four'), $create('Five'), $create('Six')]);

    assertApiProblem($refused, ProblemType::RateLimited, 429, 'This batch has 3 operations, and this key has only 2 left of the 5 it may run a minute. Nothing was run. Wait Retry-After seconds, then send it again.');

    $retryAfter = (int) $refused->headers->get('Retry-After');

    expect($retryAfter)->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(60);
    $refused->assertHeader('RateLimit-Policy', '"key";q=60;w=60, "ip";q=120;w=60, "operations";q=5;w=60')
        // The requests are fine; it is the operations that ran out.
        ->assertHeader('RateLimit', "\"key\";r=58, \"operations\";r=2;t={$retryAfter}");

    expect(batchCustomerCount())->toBe(4);

    // The refusal took nothing: what is left can still be used.
    batchOf([$create('Four'), $create('Five')])->assertOk()->assertHeader('RateLimit', '"key";r=57, "operations";r=0');
    batchOf([$create('Six')])->assertStatus(429)
        ->assertJsonPath('detail', 'This batch has 1 operation, and this key has only 0 left of the 5 it may run a minute. Nothing was run. Wait Retry-After seconds, then send it again.');

    expect(batchCustomerCount())->toBe(6);

    $this->travel(61)->seconds();

    batchOf([$create('Six')])->assertOk()->assertJsonPath('data.0.status', 201);
});

it('keeps each key\'s operations allowance to itself', function () {
    config(['api.batch.operations_per_minute' => 2]);
    ['plaintext' => $other] = CompanyApiKey::mint($this->company, 'Other', $this->owner->id);
    $read = ['method' => 'GET', 'path' => '/customers'];

    batchOf([$read, $read])->assertOk();
    batchOf([$read])->assertStatus(429);
    batchOf([$read, $read], ['Authorization' => "Bearer {$other}"])->assertOk();
});

it('does not let a client mark its own request as an operation', function () {
    skipOpenApiValidation('query parameters and a body the spec does not document, sent to prove they change nothing');

    // Whatever a client sends that looks like the marker, it is a request and counts as one.
    $this->getJson('/api/v1/payment-terms?api.batch.operation=1&'.http_build_query([BatchOperationRequest::ATTRIBUTE => ['method' => 'GET']]), $this->h + [
        'Api-Batch-Operation' => '1',
        'X-Batch-Operation' => '1',
    ])->assertOk()->assertHeader('X-RateLimit-Remaining', '59');

    $this->postJson('/api/v1/payment-terms', ['name' => 'Net 7', 'days' => 7, BatchOperationRequest::ATTRIBUTE => ['method' => 'POST', 'path' => '/payment-terms']], $this->h)
        ->assertCreated()->assertHeader('X-RateLimit-Remaining', '58');

    for ($i = 0; $i < 58; $i++) {
        $this->getJson('/api/v1/payment-terms?'.BatchOperationRequest::ATTRIBUTE.'=1', $this->h)->assertOk();
    }

    $this->getJson('/api/v1/payment-terms?'.BatchOperationRequest::ATTRIBUTE.'=1', $this->h)->assertStatus(429);
});

// ---- One request's state never reaches another -------------------------------

it('keeps each operation\'s input and errors to itself', function () {
    $response = batchOf([
        ['method' => 'POST', 'path' => '/invoices', 'body' => ['contact_id' => 999999, 'invoice_date' => 'not a date', 'lines' => 'none']],
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody()],
        // No body at all: the body of the operation before it is not this one's.
        ['method' => 'POST', 'path' => '/invoices'],
        ['method' => 'POST', 'path' => '/payment-terms', 'body' => ['name' => '', 'days' => -1]],
        // A query string is one operation's too.
        ['method' => 'GET', 'path' => '/customers?per_page=1&search=Acme'],
        ['method' => 'GET', 'path' => '/customers'],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([422, 201, 422, 422, 200, 200])
        ->and(array_keys($response->json('data.0.body.errors')))->toBe(['contact_id', 'invoice_date', 'lines'])
        ->and($response->json('data.1.body'))->not->toHaveKey('errors')
        ->and(array_keys($response->json('data.2.body.errors')))->toBe(['contact_id', 'invoice_date', 'lines'])
        ->and($response->json('data.2.body.errors.contact_id'))->toBe(['The contact id field is required.'])
        ->and(array_keys($response->json('data.3.body.errors')))->toBe(['name', 'days'])
        ->and($response->json('data.4.body.meta.per_page'))->toBe(1)
        ->and($response->json('data.5.body.meta.per_page'))->toBe(25)
        ->and($response->json('data.5.body.meta.path'))->toBe('http://localhost/api/v1/customers')
        ->and(batchInvoiceCount())->toBe(1);
});

it('gives each operation its own request, and puts the batch\'s back afterwards', function () {
    BatchStateProbe::$seen = [];
    // Outermost in the group, so it also sees a request refused by a middleware.
    app('router')->prependMiddlewareToGroup('api', BatchStateProbe::class);

    batchOf([
        ['method' => 'GET', 'path' => '/customers?per_page=1'],
        ['method' => 'POST', 'path' => '/invoices', 'body' => ['memo' => 'Invalid']],
        ['method' => 'GET', 'path' => '/invoices/999999'],
    ])->assertOk();

    $seen = collect(BatchStateProbe::$seen);
    $operations = $seen->where('route', '!==', 'api.v1.batch')->values();
    $batch = $seen->firstWhere('route', 'api.v1.batch');

    // Inside an operation, request() is that operation's request...
    expect($operations->pluck('in.path')->all())->toBe(['api/v1/customers', 'api/v1/invoices', 'api/v1/invoices/999999'])
        ->and($operations->pluck('in.same')->unique()->all())->toBe([true])
        ->and($operations->pluck('out.url')->all())->toBe(['http://localhost/api/v1/customers', 'http://localhost/api/v1/invoices', 'http://localhost/api/v1/invoices/999999'])
        ->and($operations->pluck('out.current_route')->all())->toBe(['api.v1.customers.index', 'api.v1.invoices.store', 'api.v1.invoices.show'])
        // ...and once they have run, everything is the batch's again.
        ->and($batch['in'])->toBe(['path' => 'api/v1/batch', 'same' => true, 'bound' => false])
        ->and($batch['out']['path'])->toBe('api/v1/batch')
        ->and($batch['out']['same'])->toBeTrue()
        ->and($batch['out']['facade'])->toBe('api/v1/batch')
        ->and($batch['out']['url'])->toBe('http://localhost/api/v1/batch')
        ->and($batch['out']['current_route'])->toBe('api.v1.batch')
        ->and($batch['out']['router_request'])->toBeTrue()
        ->and($batch['out']['bound_route'])->toBe('api.v1.batch')
        // The batch is authenticated, but each operation starts with nothing of
        // its organization, key or permissions bound, and authenticates itself:
        // none of them borrowed another's.
        ->and($operations->pluck('in.bound')->unique()->all())->toBe([false])
        ->and($operations->pluck('out.key')->push($batch['out']['key'])->filter()->unique()->count())->toBe(4)
        ->and($operations->pluck('out.company')->push($batch['out']['company'])->filter()->unique()->count())->toBe(4);
});

it('refuses an operation on a route that takes no API key, as that operation\'s own problem', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');

    // What another endpoint under /api/v1 may one day be: no key needed, and
    // an answer that must never be copied anywhere (it sets no-store itself).
    $called = false;
    Route::post('api/v1/connect/token', function () use (&$called) {
        $called = true;

        return response()->json(['data' => ['key' => 'll_live_a-freshly-minted-secret']])->header('Cache-Control', 'no-store');
    })->middleware('api');

    $response = batchOf([
        ['method' => 'GET', 'path' => '/customers'],
        ['method' => 'POST', 'path' => '/connect/token', 'body' => ['code' => 'one-time-code']],
        ['method' => 'GET', 'path' => '/openapi.json'],
        ['method' => 'GET', 'path' => '/customers'],
    ])->assertOk();

    $refusal = 'This path isn\'t an endpoint that takes the API key, so it can\'t be part of a batch. Call it on its own.';

    expect($response->json('data.*.status'))->toBe([200, 422, 422, 200])
        ->and($response->json('data.1.body'))->toBe([
            'type' => ProblemResponse::typeUri(ProblemType::ValidationFailed),
            'title' => 'Validation failed',
            'status' => 422,
            'detail' => $refusal,
            'message' => $refusal,
            'errors' => ['path' => [$refusal]],
        ])
        ->and($response->json('data.2.body.errors.path'))->toBe([$refusal])
        // The route was never run, so there is nothing of it to leak.
        ->and($called)->toBeFalse()
        ->and($response->getContent())->not->toContain('freshly-minted')->not->toContain('"openapi"');

    // Both still answer on their own.
    $this->postJson('/api/v1/connect/token', ['code' => 'one-time-code'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson('/api/v1/openapi.json')->assertOk();
});

it('starts every operation unauthenticated, so a key revoked mid-batch stops the rest', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');

    $key = $this->apiKey;
    Route::post('api/v1/revoke-this-key', function () use ($key) {
        $key->forceFill(['revoked_at' => now()])->save();

        return response()->json(['data' => ['revoked' => true]]);
    })->middleware(['api', 'auth.api_key']);

    $response = batchOf([
        ['method' => 'GET', 'path' => '/customers'],
        ['method' => 'POST', 'path' => '/revoke-this-key'],
        ['method' => 'GET', 'path' => '/customers'],
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Never created']],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([200, 200, 401, 401])
        ->and(batchProblemOf($response, 2))->toBe('unauthenticated')
        ->and(batchCustomerCount())->toBe(1);
});

it('renders what an operation throws as that operation\'s problem, and carries on', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');

    Route::post('api/v1/explodes', function (): never {
        throw new RuntimeException('internal-leak-canary');
    })->middleware(['api', 'auth.api_key']);

    Route::post('api/v1/leaves-a-transaction-open', function () {
        DB::beginTransaction();
        Contact::create(['display_name' => 'Left in an open transaction', 'is_customer' => true]);

        return response()->json(['data' => ['left_open' => true]]);
    })->middleware(['api', 'auth.api_key']);

    $level = DB::transactionLevel();

    $response = batchOf([
        ['method' => 'POST', 'path' => '/explodes'],
        ['method' => 'POST', 'path' => '/leaves-a-transaction-open'],
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'After the failures']],
        ['method' => 'PATCH', 'path' => '/deletions'],
    ])->assertOk();

    expect($response->json('data.*.status'))->toBe([500, 200, 201, 405])
        ->and($response->json('data.0.body'))->toBe([
            'type' => ProblemResponse::typeUri(ProblemType::InternalError),
            'title' => 'Internal error',
            'status' => 500,
            'detail' => 'This request could not be completed.',
            'message' => 'This request could not be completed.',
        ])
        ->and($response->getContent())->not->toContain('internal-leak-canary')
        ->and(batchProblemOf($response, 3))->toBe('method-not-allowed')
        // The transaction an operation left open died with it, as it would
        // with a process of its own, instead of swallowing the next one.
        ->and(DB::transactionLevel())->toBe($level)
        ->and(Contact::query()->withoutGlobalScopes()->where('display_name', 'Left in an open transaction')->exists())->toBeFalse()
        ->and(Contact::query()->withoutGlobalScopes()->where('display_name', 'After the failures')->exists())->toBeTrue();
});

it('gives every operation a controller of its own', function () {
    skipOpenApiValidation('a throwaway route that is not in the spec');

    // Laravel keeps a route's controller for the life of the process, which is
    // one request everywhere else. Here it would carry from one operation to the next.
    Route::get('api/v1/counted', BatchCountingController::class)->middleware(['api', 'auth.api_key']);

    $response = batchOf(array_fill(0, 3, ['method' => 'GET', 'path' => '/counted']))->assertOk();

    expect($response->json('data.*.body.data.calls'))->toBe([1, 1, 1]);
});

// ---- Audit -----------------------------------------------------------------

it('attributes every operation\'s posting to the key that sent the batch', function () {
    batchOf([
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody()],
        ['method' => 'POST', 'path' => '/credit-memos', 'body' => [
            'contact_id' => $this->customer->id,
            'credit_memo_date' => '2026-05-20',
            'lines' => [['quantity' => '1', 'unit_price_cents' => 3000, 'account_id' => $this->income->id]],
        ]],
    ])->assertOk()->assertJsonPath('data.0.status', 201)->assertJsonPath('data.1.status', 201);

    $rows = AccountingAuditLog::query()->withoutGlobalScopes()
        ->whereIn('action', [AuditAction::InvoicePosted->value, AuditAction::CreditMemoPosted->value])
        ->orderBy('id')
        ->get();

    expect($rows->map(fn (AccountingAuditLog $row) => $row->action)->all())->toBe([AuditAction::InvoicePosted, AuditAction::CreditMemoPosted])
        ->and($rows->pluck('api_key_id')->all())->toBe([$this->apiKey->id, $this->apiKey->id])
        ->and($rows->pluck('actor_user_id')->all())->toBe([null, null])
        ->and($rows->pluck('company_id')->unique()->all())->toBe([$this->company->id])
        ->and($rows->pluck('journal_entry_id')->filter()->count())->toBe(2);
});

it('attributes each batch to its own key when two keys take turns', function () {
    ['plaintext' => $other, 'key' => $otherKey] = CompanyApiKey::mint($this->company, 'Second integration', $this->owner->id);

    batchOf([['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody()]])->assertOk();
    batchOf([['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody()]], ['Authorization' => "Bearer {$other}"])->assertOk();

    expect(AccountingAuditLog::query()->withoutGlobalScopes()->where('action', AuditAction::InvoicePosted->value)->orderBy('id')->pluck('api_key_id')->all())
        ->toBe([$this->apiKey->id, $otherKey->id]);
});

it('posts sales that come to 0.00, and refuses the one below it', function () {
    $response = batchOf([
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(0, ['lines' => [['description' => 'Free sample', 'quantity' => '1', 'unit_price_cents' => 0, 'account_id' => $this->income->id]]])],
        ['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(-100)],
    ])->assertOk();

    expect($response->json('data.0.body.data.status'))->toBe('paid')
        ->and($response->json('data.1.status'))->toBe(422)
        ->and(batchInvoiceCount())->toBe(1);
});

it('refuses an item with no price in a batch, as on its own', function () {
    app()->instance('current_company', $this->company);
    $item = Item::factory()->create(['income_account_id' => $this->income->id, 'default_price_cents' => 0]);
    app()->forgetInstance('current_company');

    $response = batchOf([['method' => 'POST', 'path' => '/invoices', 'body' => batchInvoiceBody(0, ['lines' => [['item_id' => $item->id, 'quantity' => '3']]])]])->assertOk();

    expect($response->json('data.0.status'))->toBe(422)
        ->and($response->json('data.0.body.errors'))->toHaveKey('lines.0.unit_price_cents')
        ->and(batchInvoiceCount())->toBe(0);
});
