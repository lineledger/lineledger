<?php

use App\Models\Company;
use App\Models\CompanyApiKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Support\OpenApi\SpecValidator;
use Tests\Support\OpenApi\ValidateAgainstOpenApi;

it('runs on every /api/v1 request made by these tests', function () {
    $company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Test');

    $this->withToken($plain)->getJson('/api/v1/invoices')->assertOk();

    $route = Route::getRoutes()->getByName('api.v1.invoices.index');
    expect(Route::gatherRouteMiddleware($route))->toContain(ValidateAgainstOpenApi::class);
});

it('reports an undocumented response field with its JSON pointer', function () {
    $request = Request::create('/api/v1/invoices/1', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer ll_live_test']);
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName('api.v1.invoices.show'));

    $violations = SpecValidator::instance()->validate($request, new JsonResponse(['data' => ['id' => 1, 'surprise' => true]]));

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('GET /api/v1/invoices/{invoice} → 200 response')
        ->and($violations[0])->toContain('surprise');
});

it('reports a field of the wrong type with its JSON pointer', function () {
    $request = Request::create('/api/v1/invoices/1', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer ll_live_test']);
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName('api.v1.invoices.show'));

    $violations = SpecValidator::instance()->validate($request, new JsonResponse(['data' => ['id' => 1, 'lines' => [['id' => 'one']]]]));

    expect($violations[0] ?? '')->toContain('at /data/lines/0/id');
});

it('reports a status the operation does not document', function () {
    $request = Request::create('/api/v1/invoices/1', 'GET', server: ['HTTP_AUTHORIZATION' => 'Bearer ll_live_test']);
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName('api.v1.invoices.show'));

    expect(SpecValidator::instance()->validate($request, new JsonResponse(['message' => 'x'], 418)))->not->toBe([]);
});
