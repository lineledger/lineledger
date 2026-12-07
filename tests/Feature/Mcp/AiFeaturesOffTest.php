<?php

use App\Enums\CompanyRole;
use App\Http\Middleware\EnsureAiFeaturesEnabled;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;

/*
 * An assistant connected over MCP is AI reading or writing the books, so an
 * organization that turns AI features off (organization settings → AI
 * features) is refused on both servers and by both ways of connecting. Its API
 * keys and OAuth connections are left alone: turning the switch back on
 * restores them. The REST API is not an AI feature and keeps working.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);

    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'AI switch test');

    $this->keyHeaders = [
        'Authorization' => "Bearer {$plain}",
        'Accept' => 'application/json, text/event-stream',
    ];

    $this->probe = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('refuses an API-key connection while AI features are off, and serves it again once they are on', function (string $path) {
    $this->postJson($path, $this->probe, $this->keyHeaders)->assertOk();

    $this->company->setAiState(['enabled' => false]);

    $this->postJson($path, $this->probe, $this->keyHeaders)
        ->assertForbidden()
        ->assertSee('AI features are turned off for this organization');

    $this->company->fresh()->setAiState(['enabled' => true]);

    $this->postJson($path, $this->probe, $this->keyHeaders)->assertOk();
})->with([
    'Business Q&A' => ['/mcp/business'],
    'Business Actions' => ['/mcp/business-actions'],
]);

it('refuses an OAuth connection while AI features are off, and serves it again once they are on', function (string $server) {
    $path = "/{$server}/{$this->company->slug}";
    $headers = ['Accept' => 'application/json, text/event-stream'];

    Passport::actingAs($this->owner, ['mcp:use']);
    $this->postJson($path, $this->probe, $headers)->assertOk();

    $this->company->setAiState(['enabled' => false]);

    Passport::actingAs($this->owner, ['mcp:use']);
    $this->postJson($path, $this->probe, $headers)
        ->assertForbidden()
        ->assertSee('AI features are turned off for this organization');

    $this->company->fresh()->setAiState(['enabled' => true]);

    Passport::actingAs($this->owner, ['mcp:use']);
    $this->postJson($path, $this->probe, $headers)->assertOk();
})->with([
    'Business Q&A' => ['mcp/business'],
    'Business Actions' => ['mcp/business-actions'],
]);

it('still answers an unauthenticated request with 401, not the AI message', function () {
    $this->company->setAiState(['enabled' => false]);

    $this->postJson('/mcp/business', $this->probe, ['Accept' => 'application/json, text/event-stream'])
        ->assertUnauthorized();

    $this->postJson("/mcp/business/{$this->company->slug}", $this->probe, ['Accept' => 'application/json, text/event-stream'])
        ->assertUnauthorized();
});

it('does not tell someone outside the organization that its AI features are off', function () {
    $this->company->setAiState(['enabled' => false]);

    Passport::actingAs(User::factory()->create(), ['mcp:use']);

    $this->postJson("/mcp/business/{$this->company->slug}", $this->probe, ['Accept' => 'application/json, text/event-stream'])
        ->assertForbidden()
        ->assertDontSee('AI features are turned off');
});

it('leaves the REST API working with the same key while AI features are off', function () {
    $this->company->setAiState(['enabled' => false]);

    $this->getJson('/api/v1/accounts', $this->keyHeaders)->assertOk();
});

it('keeps the switch on every MCP route, after the middleware that binds the organization', function () {
    // The POST route is the server. laravel/mcp also registers GET and DELETE
    // on the same path, which only ever answer 405.
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'mcp/') && in_array('POST', $route->methods(), true));

    // Two servers, each by API key and by OAuth; a new one joins the loop below.
    expect($routes->count())->toBeGreaterThanOrEqual(4);

    foreach ($routes as $route) {
        $middleware = array_values($route->gatherMiddleware());
        $label = implode('|', $route->methods()).' '.$route->uri();

        $switch = array_search('ai.enabled', $middleware, true);
        if ($switch === false) {
            $switch = array_search(EnsureAiFeaturesEnabled::class, $middleware, true);
        }

        expect($switch)->not->toBeFalse("{$label} has no ai.enabled middleware: a new MCP route must refuse an organization with AI features off");

        $binder = array_search('auth.api_key', $middleware, true);
        if ($binder === false) {
            $binder = array_search('mcp.company', $middleware, true);
        }

        expect($binder)->not->toBeFalse("{$label} binds no organization")
            ->and($switch)->toBeGreaterThan($binder, "{$label} runs ai.enabled before the organization is bound");
    }
});
