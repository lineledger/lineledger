<?php

use App\Models\Company;
use App\Models\CompanyApiKey;
use Illuminate\Cache\RateLimiter;
use Illuminate\Routing\Route;

it('rate limits every MCP endpoint', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'mcp/business') && in_array('POST', $route->methods(), true));

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('throttle:mcp');
    }
});

it('answers 429 once a key is over its limit', function () {
    $company = Company::factory()->create();
    ['plaintext' => $token] = CompanyApiKey::mint($company, 'MCP');

    foreach (range(1, 120) as $i) {
        app(RateLimiter::class)->hit(md5('mcpmcp-token:'.hash('sha256', $token)), 60);
    }

    $this->withToken($token)->postJson('/mcp/business', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertStatus(429);
});
