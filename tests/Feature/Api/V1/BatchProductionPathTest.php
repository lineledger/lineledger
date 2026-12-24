<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\User;
use App\Support\Api\Batch\BatchOperation;
use App\Support\Api\Batch\BatchOperationRequest;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/*
|--------------------------------------------------------------------------
| A batch's operations take production's request path
|--------------------------------------------------------------------------
| Under test Laravel's TrustHosts stands down, the app is served on localhost
| and routes aren't cached, so a request the app builds for itself on a bare
| path works here and is a 400 on every deployment (#180: a cached route
| collection reads the Host of each request it matches, and `localhost` isn't
| a trusted host there). These tests run the app as a deployment does:
| production, compiled routes, a real host name.
*/

beforeEach(function () {
    $this->app['env'] = 'production';

    // Plain HTTP on a custom port, as issue #180's install is reached.
    config(['app.url' => 'http://books.example.com:8180']);
    URL::forceRootUrl('http://books.example.com:8180');

    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $this->company = Company::factory()->create();
    $owner = User::factory()->create();
    $this->company->members()->attach($owner, ['role' => CompanyRole::Owner->value]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Storefront sync', $owner->id);
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    // The allowed hosts live in Symfony statics that outlive this test's app.
    Request::setTrustedHosts([]);

    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('runs every operation on the host the batch arrived on, with routes cached', function () {
    $posted = $this->postJson('http://books.example.com:8180/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'lines' => [['quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], $this->h)->assertCreated()->json('data.id');

    $response = $this->postJson('http://books.example.com:8180/api/v1/batch', ['operations' => [
        ['method' => 'POST', 'path' => '/customers', 'body' => ['display_name' => 'Northwind Traders'], 'idempotency_key' => 'order-1042-customer'],
        ['method' => 'GET', 'path' => '/customers?per_page=1'],
        ['method' => 'GET', 'path' => "/invoices/{$posted}"],
        ['method' => 'DELETE', 'path' => "/invoices/{$posted}"],
        ['method' => 'GET', 'path' => '/invoices/999999'],
    ]], $this->h)->assertOk();

    // Not one 400: each operation was matched on books.example.com, not localhost.
    expect($response->json('data.*.status'))->toBe([201, 200, 200, 200, 404])
        // What an operation builds from its request names the same host and port.
        ->and($response->json('data.1.body.links.next'))->toBe('http://books.example.com:8180/api/v1/customers?per_page=1&page=2')
        ->and($response->json('data.1.body.meta.path'))->toBe('http://books.example.com:8180/api/v1/customers')
        ->and($response->json('data.3.headers.Link'))->toBe("<http://books.example.com:8180/api/v1/invoices/{$posted}/void>; rel=\"successor-version\"")
        // Problem types are built on APP_URL, as they are for a request sent alone.
        ->and($response->json('data.4.body.type'))->toBe('http://books.example.com:8180/docs/api/problems/not-found');
});

it('would be refused if an operation were built on a bare path', function () {
    // The control for the test above: this is the request #180 was about, and
    // here, unlike in an ordinary test, it fails. If this ever answers 200 the
    // test above has stopped proving anything.
    $bare = Request::create('/api/v1/customers', 'GET', server: ['HTTP_AUTHORIZATION' => $this->h['Authorization']]);

    expect(app(Kernel::class)->handle($bare)->getStatusCode())->toBe(400);

    // The same operation, built the way BatchRunner builds it.
    $batch = Request::create('http://books.example.com:8180/api/v1/batch', 'POST', server: ['HTTP_AUTHORIZATION' => $this->h['Authorization']]);
    $operation = BatchOperationRequest::make($batch, new BatchOperation('GET', '/customers'), '/api/v1');

    expect($operation->getHost())->toBe('books.example.com')
        ->and($operation->getPort())->toBe(8180)
        ->and(app(Kernel::class)->handle($operation)->getStatusCode())->toBe(200);
});

it('keeps the scheme and the client\'s address a trusted proxy reports', function () {
    config(['app.url' => 'https://books.example.com', 'trustedproxy.proxies' => ['10.0.0.7']]);
    URL::forceRootUrl('https://books.example.com');

    // Behind a TLS-terminating balancer: plain HTTP from 10.0.0.7, which
    // reports the scheme, the port and the client it is forwarding for.
    $response = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.7'])->postJson('http://books.example.com/api/v1/batch', ['operations' => [
        ['method' => 'GET', 'path' => '/customers?per_page=1'],
    ]], $this->h + ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443', 'X-Forwarded-For' => '203.0.113.9'])->assertOk();

    expect($response->json('data.0.status'))->toBe(200)
        ->and($response->json('data.0.body.meta.path'))->toBe('https://books.example.com/api/v1/customers');
});
