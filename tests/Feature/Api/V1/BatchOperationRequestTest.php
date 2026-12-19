<?php

use App\Support\Api\Batch\BatchOperation;
use App\Support\Api\Batch\BatchOperationRequest;
use Illuminate\Http\Request;

/*
 * The request an operation of POST /api/v1/batch runs as: the batch's own
 * request with the operation's method, path, query, body and conditions in
 * place of its own. BatchProductionPathTest runs such requests through the
 * app as a deployment does.
 */

function batchRequestFromAClient(): Request
{
    return Request::create('https://books.example.com:8443/api/v1/batch?trace=1', 'POST', cookies: ['theme' => 'dark'], server: [
        'HTTP_AUTHORIZATION' => 'Bearer ll_live_the_callers_key',
        'HTTP_ACCEPT' => 'application/problem+json',
        'HTTP_USER_AGENT' => 'storefront-sync/2.1',
        'HTTP_IDEMPOTENCY_KEY' => 'whole-batch',
        'HTTP_IF_MATCH' => '"1"',
        'HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE',
        'HTTP_CONTENT_TYPE' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => '17',
        'REMOTE_ADDR' => '203.0.113.9',
    ], content: '{"operations":[]}');
}

it('takes the host, the key, the client and Accept from the batch, and everything else from the operation', function () {
    $request = BatchOperationRequest::make(
        batchRequestFromAClient(),
        new BatchOperation('PATCH', '/invoices/7?expand=lines&tags%5B%5D=a%20b', '{"memo":"From the batch"}', 'op-key', '"3"'),
        '/api/v1',
    );

    expect($request->getMethod())->toBe('PATCH')
        ->and($request->getPathInfo())->toBe('/api/v1/invoices/7')
        ->and($request->getSchemeAndHttpHost())->toBe('https://books.example.com:8443')
        ->and($request->url())->toBe('https://books.example.com:8443/api/v1/invoices/7')
        // The operation's query string, not the batch's.
        ->and($request->query())->toBe(['expand' => 'lines', 'tags' => ['a b']])
        ->and($request->isJson())->toBeTrue()
        ->and($request->getContent())->toBe('{"memo":"From the batch"}')
        ->and($request->json()->all())->toBe(['memo' => 'From the batch'])
        ->and($request->input('trace'))->toBeNull()
        ->and($request->headers->get('Content-Length'))->toBe('25')
        // Its own conditions, never the batch's.
        ->and($request->headers->get('Idempotency-Key'))->toBe('op-key')
        ->and($request->headers->get('If-Match'))->toBe('"3"')
        ->and($request->headers->has('X-Http-Method-Override'))->toBeFalse()
        // Who is calling, from where, and how they want errors.
        ->and($request->bearerToken())->toBe('ll_live_the_callers_key')
        ->and($request->ip())->toBe('203.0.113.9')
        ->and($request->headers->get('Accept'))->toBe('application/problem+json')
        ->and($request->userAgent())->toBe('storefront-sync/2.1')
        ->and($request->cookies->all())->toBe(['theme' => 'dark']);
});

it('sends no body, no content type and no conditions for an operation that has none', function () {
    $request = BatchOperationRequest::make(batchRequestFromAClient(), new BatchOperation('POST', '/invoices/7/void'), '/api/v1');

    // An empty string, not null: Symfony reads a null body from php://input,
    // which on a server is the body of the batch itself.
    expect($request->getContent())->toBe('')
        ->and((new ReflectionProperty($request, 'content'))->getValue($request))->toBe('')
        ->and($request->isJson())->toBeFalse()
        ->and($request->headers->has('Content-Type'))->toBeFalse()
        ->and($request->headers->has('Content-Length'))->toBeFalse()
        ->and($request->headers->has('Idempotency-Key'))->toBeFalse()
        ->and($request->headers->has('If-Match'))->toBeFalse()
        ->and($request->all())->toBe([])
        ->and($request->getMethod())->toBe('POST');
});

it('stays in the subdirectory an install is served from', function () {
    $batch = Request::create('http://host.example/ledger/api/v1/batch', 'POST', server: [
        'SCRIPT_NAME' => '/ledger/index.php',
        'SCRIPT_FILENAME' => '/var/www/ledger/public/index.php',
    ]);

    expect($batch->getBaseUrl())->toBe('/ledger');

    $request = BatchOperationRequest::make($batch, new BatchOperation('GET', '/customers?per_page=5'), '/api/v1');

    expect($request->getBaseUrl())->toBe('/ledger')
        ->and($request->getPathInfo())->toBe('/api/v1/customers')
        ->and($request->fullUrl())->toBe('http://host.example/ledger/api/v1/customers?per_page=5');
});

it('marks only the requests it builds as operations', function () {
    $operation = BatchOperationRequest::make(batchRequestFromAClient(), new BatchOperation('GET', '/customers'), '/api/v1');

    // Whatever a client puts in a header, the query or the body is a string or
    // an array. The marker is an object in the request's attributes, which
    // nothing a client sends is ever copied into.
    $forged = Request::create('/api/v1/customers?'.http_build_query([BatchOperationRequest::ATTRIBUTE => ['method' => 'GET', 'path' => '/customers']]), 'POST', [
        BatchOperationRequest::ATTRIBUTE => '1',
    ], server: ['HTTP_API_BATCH_OPERATION' => '1']);

    expect(BatchOperationRequest::isOperation($operation))->toBeTrue()
        ->and(BatchOperationRequest::isOperation(batchRequestFromAClient()))->toBeFalse()
        ->and(BatchOperationRequest::isOperation($forged))->toBeFalse()
        ->and($forged->attributes->all())->toBe([]);

    // Even a scalar planted in the attributes would not pass for one.
    $forged->attributes->set(BatchOperationRequest::ATTRIBUTE, ['method' => 'GET', 'path' => '/customers']);

    expect(BatchOperationRequest::isOperation($forged))->toBeFalse();
});
