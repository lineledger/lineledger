<?php

use App\Enums\CompanyRole;
use App\Http\Middleware\EnsureConnectLinkEnabled;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Support\Api\ProblemType;
use App\Support\Connect\PendingConnectRequests;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\Connect\ConnectLink;

/*
 * CONNECT_LINK_ENABLED=false: whoever runs the installation turns the connect
 * link off, for the whole installation and at whatever step people are.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['name' => 'Maple Street Books']);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function connectSwitchConsentUrl(Company $company, string $id): string
{
    return route('settings.api-keys.connect', ['company' => $company->slug, 'request' => $id]);
}

/** The page that says the link is off: a 404 that goes nowhere and repeats nothing from the link. */
function connectSwitchAssertOffPage(TestResponse $response): void
{
    $response->assertNotFound()
        ->assertHeaderMissing('Location')
        ->assertHeaderMissing('Refresh')
        ->assertSee('data-test="connect-off"', false)
        ->assertSee('Connecting an app by link is turned off')
        ->assertSee('open Settings → Security → API keys, and paste the key into the app');

    // The language links lead back to this same page, so they carry its query.
    $rest = preg_replace('#href="http[^"]*/connect/authorize\?[^"]*lang=(?:en|fr)"#', '', $response->getContent());

    expect($rest)->not->toContain('shop.example')->not->toContain('Maple Street Shop')->not->toContain('Maple%20Street');
}

it('is on unless it is turned off', function () {
    expect(config('api.connect.enabled'))->toBeTrue();
});

it('reads the setting as a switch', function (?string $value, bool $on) {
    $env = Env::getRepository();
    $before = $env->get('CONNECT_LINK_ENABLED');

    try {
        $value === null ? $env->clear('CONNECT_LINK_ENABLED') : $env->set('CONNECT_LINK_ENABLED', $value);

        expect((require config_path('api.php'))['connect']['enabled'])->toBe($on);
    } finally {
        $before === null ? $env->clear('CONNECT_LINK_ENABLED') : $env->set('CONNECT_LINK_ENABLED', $before);
    }
})->with([
    'left out' => [null, true],
    'true' => ['true', true],
    '1' => ['1', true],
    'false' => ['false', false],
    '0' => ['0', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'left empty' => ['', false],
]);

it('tells a guest so without asking them to log in', function () {
    config(['api.connect.enabled' => false]);

    $response = $this->get(ConnectLink::authorizeUrl());

    connectSwitchAssertOffPage($response);
    $response->assertHeader('X-Frame-Options', 'DENY');

    // Nothing to come back to after a later login, either.
    expect(session('url.intended'))->toBeNull()
        ->and(session(PendingConnectRequests::SESSION_KEY))->toBeNull();

    // A link that is wrong as well gets the same answer.
    connectSwitchAssertOffPage($this->get('/connect/authorize'));
});

it('tells someone who is logged in the same, and keeps nothing', function () {
    config(['api.connect.enabled' => false]);

    connectSwitchAssertOffPage($this->actingAs($this->owner)->get(ConnectLink::authorizeUrl()));

    expect(session(PendingConnectRequests::SESSION_KEY))->toBeNull();
});

it('says it in French', function () {
    config(['api.connect.enabled' => false]);

    // A guest who chose French, and someone whose account is in French.
    $guest = $this->get(ConnectLink::authorizeUrl().'&lang=fr');
    $this->owner->forceFill(['locale' => 'fr'])->save();

    foreach ([$guest, $this->actingAs($this->owner)->get(ConnectLink::authorizeUrl())] as $response) {
        $response->assertNotFound()
            ->assertSee('La connexion d’une application par un lien est désactivée')
            ->assertSee('ouvrez Paramètres → Sécurité → Clés API')
            ->assertDontSee('is turned off');
    }
});

it('takes the consent page away, also from someone who has it open', function () {
    $this->actingAs($this->owner);
    $id = ConnectLink::pending();
    $url = connectSwitchConsentUrl($this->company, $id);
    $open = livewireReplayCapture($this->owner, $url, 'pages::settings.api-key-connect');

    config(['api.connect.enabled' => false]);

    connectSwitchAssertOffPage($this->get($url));
    connectSwitchAssertOffPage(livewireReplay($open, [['approve']], ['password' => 'password']));
    connectSwitchAssertOffPage(livewireReplay($open, [['cancel']]));

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();

    // The same update goes through while the link is on, so it was the switch.
    config(['api.connect.enabled' => true]);
    livewireReplay($open, [['approve']], ['password' => 'password'])->assertOk();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('takes the consent page away from a guest without asking them to log in', function () {
    config(['api.connect.enabled' => false]);

    connectSwitchAssertOffPage($this->get(connectSwitchConsentUrl($this->company, 'anything')));
});

it('checks the switch on every update of the consent page', function () {
    expect(Livewire::getPersistentMiddleware())->toContain(EnsureConnectLinkEnabled::class);
});

it('swaps no code for a key, one handed out before included', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    config(['api.connect.enabled' => false]);

    $detail = 'Connecting an app by link is turned off on this LineLedger installation, so no code can be exchanged for a key. Ask the person for an API key they create under Settings → Security → API keys.';

    assertApiProblem($this->postJson('/api/v1/connect/token', ConnectLink::exchange($code)), ProblemType::ConnectLinkDisabled, 404, $detail);
    // Whatever is sent: the caller learns nothing about it.
    skipOpenApiValidation('an empty body is not a valid request, and gets the same answer');
    assertApiProblem($this->postJson('/api/v1/connect/token'), ProblemType::ConnectLinkDisabled, 404, $detail);

    expect(CompanyApiKey::query()->withoutGlobalScopes()->exists())->toBeFalse()
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->sole()->used_at)->toBeNull();

    // connect:prune clears it away as usual once it has expired.
    $this->travel(11)->minutes();
    $this->artisan('connect:prune')->expectsOutput('Pruned 1 connect code(s).')->assertSuccessful();
});

it('leaves the keys apps already have working, and revocable', function () {
    $this->owner->switchCompany($this->company);
    $key = $this->postJson('/api/v1/connect/token', ConnectLink::exchange(ConnectLink::approve($this->company, $this->owner)))
        ->assertCreated()->json('data.api_key');

    config(['api.connect.enabled' => false]);

    $this->withToken($key)->getJson('/api/v1/customers')->assertOk();
    app()->forgetInstance('current_company');

    Livewire::actingAs($this->owner)->test('pages::settings.api-keys')
        ->assertSee('Connected app: shop.example')
        ->call('revoke', CompanyApiKey::query()->withoutGlobalScopes()->sole()->id);

    $this->withToken($key)->getJson('/api/v1/customers')->assertUnauthorized();
});

it('works with cached routes, as every deployment runs', function () {
    config(['app.url' => 'https://books.example.com']);
    URL::forceRootUrl('https://books.example.com');

    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());
    $this->withoutMiddleware(PreventRequestForgery::class);

    $this->actingAs($this->owner);
    $url = connectSwitchConsentUrl($this->company, ConnectLink::pending());
    $open = livewireReplayCapture($this->owner, $url, 'pages::settings.api-key-connect');
    $code = ConnectLink::approve($this->company, $this->owner);

    // Turned off after the routes were cached.
    config(['api.connect.enabled' => false]);

    connectSwitchAssertOffPage($this->get($url));
    connectSwitchAssertOffPage(livewireReplay($open, [['approve']], ['password' => 'password']));
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertNotFound()
        ->assertJsonPath('title', ProblemType::ConnectLinkDisabled->title());

    auth()->logout();
    connectSwitchAssertOffPage($this->get('https://books.example.com'.ConnectLink::authorizeUrl()));

    expect(ApiConnectCode::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(CompanyApiKey::query()->withoutGlobalScopes()->exists())->toBeFalse();
});
