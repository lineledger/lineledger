<?php

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Support\Api\Batch\BatchOperation;
use App\Support\Api\Batch\BatchOperationRequest;
use App\Support\Api\Batch\BatchResult;
use App\Support\Api\Batch\BatchRunner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/*
|--------------------------------------------------------------------------
| A batch stays inside /api/v1, on routes that take the API key
|--------------------------------------------------------------------------
| Whatever an operation's path looks like, what it reaches is decided by the
| request Symfony builds for it and the route the router matches. BatchRunner
| refuses, as that operation's own problem, one whose request has another
| base URL than the batch's, a path outside /api/v1, or a route without
| `auth.api_key`. The server parameters here are the shapes real web servers
| hand PHP; a test request made by Laravel has none of them.
*/

beforeEach(function () {
    $this->company = Company::factory()->create();
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Storefront sync', $owner->id);
    $this->authorization = "Bearer {$plain}";
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * The batch request as a web server of this shape would hand it to PHP.
 *
 * @param  array<string, string>  $server
 */
function batchRequestServedAs(array $server, string $authorization): Request
{
    return Request::createFromBase(new SymfonyRequest(server: $server + [
        'HTTP_HOST' => 'localhost',
        'SERVER_NAME' => 'localhost',
        'SERVER_PORT' => '80',
        'REMOTE_ADDR' => '127.0.0.1',
        'REQUEST_METHOD' => 'POST',
        'QUERY_STRING' => '',
        'HTTP_AUTHORIZATION' => $authorization,
        'HTTP_ACCEPT' => 'application/json',
    ], content: '{}'));
}

/**
 * Run one operation of a batch that arrived as $batch.
 */
function batchOperationServedAs(Request $batch, string $method, string $path): BatchResult
{
    app()->instance('request', $batch);

    return app(BatchRunner::class)->run([new BatchOperation($method, $path)], '/api/v1')[0];
}

dataset('how a web server serves the app', [
    'nginx and php-fpm, or FrankenPHP: the document root is public/' => [[
        'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/app/public/index.php', 'PHP_SELF' => '/index.php', 'REQUEST_URI' => '/api/v1/batch',
    ]],
    'in a subdirectory' => [[
        'SCRIPT_NAME' => '/ledger/index.php', 'SCRIPT_FILENAME' => '/var/www/ledger/index.php', 'PHP_SELF' => '/ledger/index.php', 'REQUEST_URI' => '/ledger/api/v1/batch',
    ]],
    'with index.php in the address' => [[
        'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/app/public/index.php', 'PHP_SELF' => '/index.php/api/v1/batch', 'PATH_INFO' => '/api/v1/batch', 'REQUEST_URI' => '/index.php/api/v1/batch',
    ]],
    'the document root is the project, rewritten to public/index.php' => [[
        'SCRIPT_NAME' => '/public/index.php', 'SCRIPT_FILENAME' => '/var/www/public/index.php', 'PHP_SELF' => '/public/index.php', 'REQUEST_URI' => '/api/v1/batch',
    ]],
]);

it('runs an ordinary operation however the app is served', function (array $server) {
    $batch = batchRequestServedAs($server, $this->authorization);

    $result = batchOperationServedAs($batch, 'GET', '/customers?per_page=1');

    expect($result->status)->toBe(200)
        ->and(json_decode($result->content, true)['meta']['per_page'])->toBe(1);
})->with('how a web server serves the app');

it('never lets a path that names the front controller reach another URL', function (array $server) {
    $batch = batchRequestServedAs($server, $this->authorization);

    // Each of these, in one shape or another, makes Symfony end the base URL
    // at the script's name and route what follows it: the health check, the
    // OpenAPI document, the batch itself, a page of the web app.
    $paths = [
        '/x/index.php/up',
        '/x/public/index.php/up',
        '/x/ledger/index.php/up',
        '/x/public/index.php/api/v1/openapi.json',
        '/x/public/index.php/api/v1/batch',
        '/x/public/index.php/api/v1/customers',
        '/x/public/index.php/login',
        '/x/index.php/api/v1/customers',
    ];

    foreach ($paths as $path) {
        $operation = BatchOperationRequest::make($batch, new BatchOperation('GET', $path), '/api/v1');
        $result = batchOperationServedAs($batch, 'GET', $path);
        $detail = json_decode($result->content, true)['detail'] ?? null;

        if (BatchOperationRequest::staysWithin($batch, $operation, '/api/v1')) {
            // Read as an ordinary path under /api/v1, where there is no such route.
            expect($result->status)->toBe(404, "{$path} should be an unknown API path");
        } else {
            expect([$result->status, $detail])->toBe([422, 'This path leads outside /api/v1, so it can\'t be part of a batch.'], "{$path} left /api/v1 and was not refused");
        }
    }
})->with('how a web server serves the app');

it('refuses the two paths that got out where the document root is the project', function () {
    $batch = batchRequestServedAs([
        'SCRIPT_NAME' => '/public/index.php', 'SCRIPT_FILENAME' => '/var/www/public/index.php', 'PHP_SELF' => '/public/index.php', 'REQUEST_URI' => '/api/v1/batch',
    ], $this->authorization);

    // What Symfony makes of them: the script's name ends the base URL, and
    // the health check and the OpenAPI document are what is left to route.
    $health = BatchOperationRequest::make($batch, new BatchOperation('GET', '/x/public/index.php/up'), '/api/v1');
    $spec = BatchOperationRequest::make($batch, new BatchOperation('GET', '/x/public/index.php/api/v1/openapi.json'), '/api/v1');

    expect($batch->getBaseUrl())->toBe('')
        ->and([$health->getBaseUrl(), $health->getPathInfo()])->toBe(['/api/v1/x/public/index.php', '/up'])
        ->and([$spec->getBaseUrl(), $spec->getPathInfo()])->toBe(['/api/v1/x/public/index.php', '/api/v1/openapi.json']);

    foreach (['/x/public/index.php/up', '/x/public/index.php/api/v1/openapi.json'] as $path) {
        $result = batchOperationServedAs($batch, 'GET', $path);

        expect($result->status)->toBe(422)
            ->and(json_decode($result->content, true)['errors'])->toBe(['path' => ['This path leads outside /api/v1, so it can\'t be part of a batch.']])
            ->and($result->content)->not->toContain('"openapi"');
    }
});

it('tells a request that left the batch\'s base URL or the API\'s prefix from one that stayed', function () {
    $batch = Request::create('http://localhost/api/v1/batch', 'POST');
    $at = fn (string $uri, array $server = []) => Request::create('http://localhost'.$uri, 'GET', server: $server);

    expect(BatchOperationRequest::staysWithin($batch, $at('/api/v1/customers'), '/api/v1'))->toBeTrue()
        ->and(BatchOperationRequest::staysWithin($batch, $at('/api/v1'), '/api/v1'))->toBeTrue()
        // Outside the prefix, though served by the same front controller.
        ->and(BatchOperationRequest::staysWithin($batch, $at('/up'), '/api/v1'))->toBeFalse()
        ->and(BatchOperationRequest::staysWithin($batch, $at('/api/v10/customers'), '/api/v1'))->toBeFalse()
        ->and(BatchOperationRequest::staysWithin($batch, $at('/api/v2/customers'), '/api/v1'))->toBeFalse()
        ->and(BatchOperationRequest::staysWithin($batch, $at('/demo/invoices'), '/api/v1'))->toBeFalse()
        // Under the prefix, but as read by another base URL.
        ->and(BatchOperationRequest::staysWithin($batch, $at('/ledger/api/v1/customers', ['SCRIPT_NAME' => '/ledger/index.php', 'SCRIPT_FILENAME' => '/var/www/ledger/index.php']), '/api/v1'))->toBeFalse();
});

it('refuses a route under /api/v1 that takes no key, and runs one that does', function () {
    skipOpenApiValidation('throwaway routes that are not in the spec');

    // Neither path is spelt oddly: only the route says which takes the key.
    $called = [];
    Route::post('api/v1/keyless', function () use (&$called) {
        $called[] = 'keyless';

        return response()->json(['data' => ['secret' => 'never-in-a-batch']]);
    })->middleware('api');
    Route::post('api/v1/keyed', function () use (&$called) {
        $called[] = 'keyed';

        return response()->json(['data' => ['ok' => true]]);
    })->middleware(['api', 'auth.api_key']);
    // A keyed group with the key taken off one route again.
    Route::middleware(['api', 'auth.api_key'])->group(function () use (&$called) {
        Route::post('api/v1/key-removed', function () use (&$called) {
            $called[] = 'key-removed';

            return response()->json(['data' => ['secret' => 'never-in-a-batch']]);
        })->withoutMiddleware('auth.api_key');
    });

    $batch = batchRequestServedAs(['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/app/public/index.php', 'REQUEST_URI' => '/api/v1/batch'], $this->authorization);
    $refusal = 'This path isn\'t an endpoint that takes the API key, so it can\'t be part of a batch. Call it on its own.';

    $keyless = batchOperationServedAs($batch, 'POST', '/keyless');
    $removed = batchOperationServedAs($batch, 'POST', '/key-removed');
    $spec = batchOperationServedAs($batch, 'GET', '/openapi.json');
    $keyed = batchOperationServedAs($batch, 'POST', '/keyed');

    expect([$keyless->status, json_decode($keyless->content, true)['detail']])->toBe([422, $refusal])
        ->and([$removed->status, json_decode($removed->content, true)['detail']])->toBe([422, $refusal])
        ->and([$spec->status, json_decode($spec->content, true)['detail']])->toBe([422, $refusal])
        ->and($keyed->status)->toBe(200)
        ->and($called)->toBe(['keyed'])
        ->and($keyless->content.$removed->content)->not->toContain('never-in-a-batch');
});

it('leaves a path with no route, or the wrong method, to answer as it would alone', function () {
    $batch = batchRequestServedAs(['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/app/public/index.php', 'REQUEST_URI' => '/api/v1/batch'], $this->authorization);

    expect(batchOperationServedAs($batch, 'GET', '/nothing-here')->status)->toBe(404)
        ->and(batchOperationServedAs($batch, 'DELETE', '/deletions')->status)->toBe(405)
        // The OpenAPI document takes GET alone: another method is a 405 there, as it is alone.
        ->and(batchOperationServedAs($batch, 'DELETE', '/openapi.json')->status)->toBe(405);
});
