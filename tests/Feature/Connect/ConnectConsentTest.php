<?php

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Enums\SecurityEvent;
use App\Http\Middleware\RequireTwoFactorConfirmation;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Membership;
use App\Models\SecurityLog;
use App\Models\User;
use App\Support\Access\Grant;
use App\Support\Connect\PendingConnectRequests;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Connect\ConnectLink;
use Tests\Support\Sso\FakeOidcProvider;

/*
 * The consent screen of the connect link, /{company}/settings/api-keys/connect:
 * what the person is shown, the gates an approval passes, and that nothing the
 * browser sends can change where the code goes or what the key may do.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['name' => 'Maple Street Books']);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => 'owner']);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** The consent screen as $user sees it for the stored request $id. */
function connectConsentScreen(User $user, Company $company, string $id): Testable
{
    return Livewire::actingAs($user)
        ->withQueryParams(['request' => $id])
        ->test('pages::settings.api-key-connect', ['company' => $company]);
}

function connectConsentUrl(Company $company, string $id): string
{
    return route('settings.api-keys.connect', ['company' => $company->slug, 'request' => $id]);
}

/** The redirect address as the consent screen prints it: its text, markup removed. */
function connectConsentAddressShown(string $html): ?string
{
    return preg_match('/data-test="connect-redirect-uri">(.*?)<\/dd>/s', $html, $shown) === 1
        ? html_entity_decode(strip_tags($shown[1]), ENT_QUOTES | ENT_HTML5)
        : null;
}

it('shows who is asking, where the key goes, what it could do and for which organization', function () {
    $id = ConnectLink::pending(['app_name' => 'Maple Street Shop', 'redirect_uri' => 'https://shop.example:8443/lineledger/callback?tab=connect']);

    $screen = connectConsentScreen($this->owner, $this->company, $id)
        ->assertOk()
        ->assertSeeHtml('data-test="connect-app-name">Maple Street Shop<')
        ->assertSee('Not verified')
        ->assertSee('LineLedger can\'t check who is behind it.')
        // The whole address, with the host and port standing out in it.
        ->assertSeeHtml('<strong class="font-semibold text-foreground" data-test="connect-host">shop.example:8443</strong>')
        ->assertSee('Whoever controls this address gets the key.')
        ->assertSeeHtml('data-test="connect-organization">Maple Street Books<')
        ->assertSee('Sales: read and write')
        ->assertSee('Customers, Sales orders, Invoices, Receipts, Sales receipts, Credit memos')
        ->assertSee('sales:write')
        ->assertSee('Items: read')
        ->assertSee('items:read')
        ->assertSee('The key acts with your own permissions in Maple Street Books.')
        // An owner can do everything the app asks for.
        ->assertDontSeeHtml('data-test="connect-role-limits"');

    expect(connectConsentAddressShown($screen->html()))->toBe('https://shop.example:8443/lineledger/callback?tab=connect');
});

it('prints the whole redirect address, because on a shared host the name alone says nothing', function (string $redirectUri, string $host) {
    $id = ConnectLink::pending(['redirect_uri' => $redirectUri]);

    $html = connectConsentScreen($this->owner, $this->company, $id)->html();

    // Every character of it, in order, escaped, and allowed to wrap.
    expect(connectConsentAddressShown($html))->toBe(preg_replace('#^(https?://)[^/?]*#', '$1'.$host, $redirectUri))
        ->and($html)->toContain('class="font-mono break-all" data-test="connect-redirect-uri"')
        ->and($html)->toContain('data-test="connect-host">'.$host.'</strong>')
        ->and($html)->not->toContain('a=1&b=2');
})->with([
    'a script on a shared service' => ['https://script.google.com/macros/s/AKfycbx1Yq0u7Wm3kTg5Ln9Pd2Rs4Vz6Xc8Bf0Hj2Km4Np6Qr8St0Uv2Wx4Yz6Ab8Cd0Ef/exec', 'script.google.com'],
    'a storage bucket' => ['https://storage.example-cloud.com/somebody-elses-bucket/collect.html?a=1&b=2', 'storage.example-cloud.com'],
    'a request catcher, and a long one' => ['https://catch.example/'.str_repeat('r', 600).'?a=1&b=2', 'catch.example'],
    'a host typed in capitals' => ['https://SHOP.Example/Callback?a=1&b=2', 'shop.example'],
    'nothing after the host' => ['https://shop.example', 'shop.example'],
]);

it('warns that an address on this computer is for developers, and never to hand on the page that opens', function (string $redirectUri) {
    $id = ConnectLink::pending(['redirect_uri' => $redirectUri]);

    connectConsentScreen($this->owner, $this->company, $id)
        ->assertSeeHtml('data-test="connect-this-computer"')
        ->assertSee('This would send the key to a program on this computer')
        ->assertSee('That is for developers testing an app they are building. If that isn\'t you, select Cancel.')
        ->assertSee('Never copy the address of the page that opens afterwards, and never send it to anyone, even if the page shows an error.')
        // A warning, not a refusal: developers need it to work.
        ->set('password', 'password')
        ->call('approve')
        ->assertHasNoErrors()
        ->assertRedirect();
})->with([
    'localhost' => ['http://localhost:8080/cb'],
    'localhost in capitals' => ['http://LOCALHOST:8080/cb'],
    '127.0.0.1' => ['http://127.0.0.1:8080/cb'],
    'the IPv6 loopback' => ['http://[::1]:3000/cb'],
    'over https' => ['https://localhost:8443/cb'],
    'a name under localhost, which browsers take there too' => ['https://shop.localhost:8443/cb'],
]);

it('gives that warning in French to someone who reads French', function () {
    $this->owner->forceFill(['locale' => 'fr'])->save();
    $this->actingAs($this->owner);
    $id = ConnectLink::pending(['redirect_uri' => 'http://localhost:8080/cb']);

    $this->get(connectConsentUrl($this->company, $id))->assertOk()
        ->assertSee('La clé serait envoyée à un programme sur cet ordinateur')
        ->assertSee('Ne copiez jamais l’adresse de la page qui s’ouvrira ensuite')
        ->assertDontSee('Never copy the address');
});

it('doesn\'t give that warning for an address anywhere else', function (string $redirectUri) {
    $id = ConnectLink::pending(['redirect_uri' => $redirectUri]);

    connectConsentScreen($this->owner, $this->company, $id)->assertDontSeeHtml('data-test="connect-this-computer"');
})->with([
    'a shop' => [ConnectLink::REDIRECT_URI],
    'a name that only starts like it' => ['https://localhost.shop.example/cb'],
    'a name that only ends like it' => ['https://notlocalhost/cb'],
    'a path that names it' => ['https://shop.example/localhost'],
]);

it('prints the app\'s name as text, never as markup', function () {
    $id = ConnectLink::pending(['app_name' => '<img src=x onerror=alert(1)> Shop']);

    connectConsentScreen($this->owner, $this->company, $id)
        ->assertDontSeeHtml('<img src=x onerror=alert(1)>')
        ->assertSee('<img src=x onerror=alert(1)> Shop');
});

it('says where the approver\'s own role allows less than the app asks for', function () {
    app()->instance('current_company', $this->company);
    $clerk = grantedMember($this->company, [
        Activity::ApiKeys->value => Grant::full(),
        Activity::Customers->value => Grant::partial(PermissionAction::View),
        Activity::Invoices->value => Grant::full(),
    ]);
    app()->forgetInstance('current_company');

    $id = ConnectLink::pending(['scopes' => 'sales:write,accounts:read,reports:read']);

    $screen = connectConsentScreen($clerk, $this->company, $id)
        ->assertSeeHtml('data-test="connect-role-limits"')
        ->assertSee('Your role allows less than the app asks for')
        ->assertSee('Customers: changes (it could still read them)')
        ->assertSee('Sales orders: everything')
        ->assertSee('Sales receipts: everything')
        ->assertSee('Accounts: everything')
        ->assertSee('Reports: everything')
        ->assertDontSee('Invoices: everything')
        ->assertDontSee('Invoices: changes');

    // Seven rows: customers, sales orders, receipts, sales receipts and credit
    // memos under sales; accounts; reports. Invoices, which the role covers,
    // isn't one.
    expect(substr_count($screen->html(), 'data-test="connect-role-limit"'))->toBe(7);
});

it('describes sales receipts and webhook endpoints when a link asks for them', function () {
    // Both joined the API in the same release as the connect link. The screen
    // words every scope from the ApiResource enum, so each is described the day
    // it exists: by name when asked for alone, and among what its domain covers.
    // Webhook endpoints are under no domain, so "settings" must not promise them.
    $id = ConnectLink::pending(['scopes' => 'sales-receipts:write,webhook-endpoints:write,sales:read,settings:read']);

    connectConsentScreen($this->owner, $this->company, $id)
        ->assertOk()
        ->assertSee('Sales receipts: read and write')
        ->assertSee('sales-receipts:write')
        ->assertSee('Webhook endpoints: read and write')
        ->assertSee('webhook-endpoints:write')
        ->assertSee('Sales: read')
        ->assertSee('Customers, Sales orders, Invoices, Receipts, Sales receipts, Credit memos')
        ->assertSee('Settings: read')
        ->assertSee('Payment terms, Payment methods')
        ->assertDontSee('Payment methods, Webhook endpoints')
        ->assertDontSeeHtml('data-test="connect-role-limits"');
});

it('asks for the password, and refuses the wrong one', function () {
    $id = ConnectLink::pending();

    connectConsentScreen($this->owner, $this->company, $id)
        ->call('approve')
        ->assertHasErrors('password')
        ->assertNoRedirect()
        ->set('password', 'not-the-password')
        ->call('approve')
        ->assertHasErrors(['password' => 'The password is incorrect.'])
        ->assertNoRedirect();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse()
        ->and(PendingConnectRequests::find(session()->driver(), $id))->not->toBeNull();
});

it('approves with a one-time code and the state, and no key exists yet', function () {
    $id = ConnectLink::pending();

    $screen = connectConsentScreen($this->owner, $this->company, $id)
        ->set('password', 'password')
        ->call('approve')
        ->assertHasNoErrors();

    $to = (string) $screen->effects['redirect'];
    parse_str((string) parse_url($to, PHP_URL_QUERY), $query);

    expect($to)->toStartWith(ConnectLink::REDIRECT_URI.'?code=')
        ->and(array_keys($query))->toBe(['code', 'state'])
        ->and($query['state'])->toBe('xyz-123')
        ->and($query['code'])->toMatch('/^[A-Za-z0-9]{64}$/');

    $row = ApiConnectCode::query()->withoutGlobalScopes()->sole();

    expect($row->code_hash)->toBe(hash('sha256', $query['code']))
        ->and($row->company_id)->toBe($this->company->id)
        ->and($row->user_id)->toBe($this->owner->id)
        ->and($row->app_name)->toBe('Maple Street Shop')
        ->and($row->redirect_uri)->toBe(ConnectLink::REDIRECT_URI)
        ->and($row->abilities)->toBe(['sales:write', 'items:read'])
        ->and($row->code_challenge)->toBe(ConnectLink::challenge())
        ->and($row->used_at)->toBeNull()
        ->and($row->company_api_key_id)->toBeNull()
        ->and(CompanyApiKey::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->exists())->toBeFalse();

    $log = SecurityLog::query()->where('event', SecurityEvent::ApiConnectApproved->value)->sole();

    expect($log->company_id)->toBe($this->company->id)
        ->and($log->user_id)->toBe($this->owner->id)
        ->and($log->metadata)->toMatchArray(['app_name' => 'Maple Street Shop', 'app_host' => 'shop.example', 'abilities' => ['sales:write', 'items:read']])
        // The code is in nobody's log.
        ->and(json_encode($log->metadata))->not->toContain($query['code']);

    // Answered: the request is gone, so it can't be approved again.
    expect(PendingConnectRequests::find(session()->driver(), $id))->toBeNull();

    connectConsentScreen($this->owner, $this->company, $id)
        ->assertSeeHtml('data-test="connect-expired"')
        ->set('password', 'password')
        ->call('approve')
        ->assertNoRedirect();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('adds the answer to an address that has a query of its own, and leaves out a state it wasn\'t sent', function () {
    $id = ConnectLink::pending(['redirect_uri' => 'https://shop.example/wp-admin/admin.php?page=lineledger', 'state' => null]);

    $screen = connectConsentScreen($this->owner, $this->company, $id)->set('password', 'password')->call('approve');

    expect((string) $screen->effects['redirect'])
        ->toMatch('#^https://shop\.example/wp-admin/admin\.php\?page=lineledger&code=[A-Za-z0-9]{64}$#');
});

it('sends a state back exactly, whatever is in it', function () {
    $state = 'a b&c=d#e?f/%2F+~';
    $id = ConnectLink::pending(['state' => $state]);

    $screen = connectConsentScreen($this->owner, $this->company, $id)->call('cancel');

    parse_str((string) parse_url((string) $screen->effects['redirect'], PHP_URL_QUERY), $query);

    expect($query)->toBe(['error' => 'access_denied', 'state' => $state])
        ->and((string) $screen->effects['redirect'])->not->toContain('#');
});

it('cancels with access_denied and the state, and creates nothing', function () {
    $id = ConnectLink::pending();

    connectConsentScreen($this->owner, $this->company, $id)
        ->call('cancel')
        ->assertRedirect(ConnectLink::REDIRECT_URI.'?error=access_denied&state=xyz-123');

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse()
        ->and(CompanyApiKey::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event', SecurityEvent::ApiConnectApproved->value)->exists())->toBeFalse()
        ->and(PendingConnectRequests::find(session()->driver(), $id))->toBeNull();
});

it('refuses a member whose role can\'t create API keys', function () {
    $sales = predefinedRoleMember($this->company, PredefinedRole::Sales);
    $viewer = grantedMember($this->company, [Activity::ApiKeys->value => Grant::partial(PermissionAction::View)]);
    $id = ConnectLink::pending();

    foreach ([$sales, $viewer] as $member) {
        // The page: 403, and no word of where the app wanted the key sent.
        $this->actingAs($member)->get(connectConsentUrl($this->company, $id))
            ->assertForbidden()
            ->assertHeaderMissing('Location')
            ->assertDontSee('shop.example');

        // The method, called without the page.
        connectConsentScreen($member, $this->company, $id)->set('password', 'password')->call('approve')->assertForbidden();
    }

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
});

it('refuses someone who isn\'t a member of the organization', function () {
    $stranger = User::factory()->create();
    $id = ConnectLink::pending();

    $this->actingAs($stranger)->get(connectConsentUrl($this->company, $id))->assertForbidden();
});

it('refuses a read-only organization', function () {
    makeCompanyReadOnly($this->company);
    $id = ConnectLink::pending();

    $this->actingAs($this->owner)->get(connectConsentUrl($this->company, $id))->assertForbidden();
});

it('stops a page left open once its member is removed', function () {
    app()->instance('current_company', $this->company);
    $member = grantedMember($this->company, [Activity::ApiKeys->value => Grant::full()]);
    app()->forgetInstance('current_company');

    $this->actingAs($member);
    $id = ConnectLink::pending();
    $snapshot = livewireReplayCapture($member, connectConsentUrl($this->company, $id), 'pages::settings.api-key-connect');

    Membership::query()->where('company_id', $this->company->id)->where('user_id', $member->id)->delete();

    livewireReplay($snapshot, [['approve']], ['password' => 'password'])->assertForbidden();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
});

it('holds an approval to the installation\'s two-factor rule for API access', function () {
    config(['security.two_factor_required_for' => ['api']]);
    $id = ConnectLink::pending();

    connectConsentScreen($this->owner, $this->company, $id)
        ->assertSeeHtml('data-test="two-factor-required-api"')
        // No password field to type into while it's locked.
        ->assertDontSeeHtml('data-test="connect-password"')
        ->set('password', 'password')
        ->call('approve')
        ->assertNoRedirect();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();

    // With two-factor on, and freshly confirmed, the same request goes through.
    $this->owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
    session([RequireTwoFactorConfirmation::CONFIRMED_AT => now()->timestamp]);

    connectConsentScreen($this->owner->fresh(), $this->company, $id)
        ->assertDontSeeHtml('data-test="two-factor-required-api"')
        ->set('password', 'password')
        ->call('approve')
        ->assertRedirect();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('asks someone who uses two-factor for a fresh code first, then brings them back', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->company->members()->attach($user, ['role' => 'owner']);
    $this->actingAs($user);
    $id = ConnectLink::pending();
    $url = connectConsentUrl($this->company, $id);

    $this->get($url)->assertRedirect(route('two-factor.reconfirm'));

    expect(session('url.intended'))->toBe($url);

    $this->post(route('two-factor.reconfirm.store'), ['recovery_code' => 'recovery-code-1'])->assertRedirect($url);

    $this->get($url)->assertOk()->assertSee('data-test="connect-approve"', false);
});

it('asks for the two-factor code again when it has lapsed on an open page', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->company->members()->attach($user, ['role' => 'owner']);
    session([RequireTwoFactorConfirmation::CONFIRMED_AT => now()->timestamp]);
    $id = ConnectLink::pending();

    $screen = connectConsentScreen($user, $this->company, $id)->assertOk();

    $this->travel(16)->minutes();

    $screen->set('password', 'password')->call('approve')->assertRedirect(route('two-factor.reconfirm'));

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse()
        // Still waiting for them when they come back.
        ->and(PendingConnectRequests::find(session()->driver(), $id))->not->toBeNull();
});

it('lets someone without a password approve by confirming with the identity provider', function () {
    FakeOidcProvider::install();
    $user = connectedSsoUser(['password' => null]);
    $this->company->members()->attach($user, ['role' => 'owner']);
    $id = ConnectLink::pending();

    connectConsentScreen($user, $this->company, $id)
        ->assertSeeHtml('data-test="identity-confirmation-link"')
        ->call('approve')
        ->assertHasErrors('password')
        ->assertNoRedirect();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();

    // Confirmed with the provider a moment ago (SsoController::confirmed).
    session(['auth.password_confirmed_at' => now()->timestamp]);

    connectConsentScreen($user, $this->company, $id)->call('approve')->assertHasNoErrors()->assertRedirect();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->sole()->user_id)->toBe($user->id);
});

it('says so when the request is unknown, answered or older than 30 minutes', function () {
    $id = ConnectLink::pending();

    // Somebody else's id, or one made up.
    connectConsentScreen($this->owner, $this->company, 'not-a-request')
        ->assertSeeHtml('data-test="connect-expired"')
        ->assertDontSeeHtml('data-test="connect-approve"')
        ->set('password', 'password')
        ->call('approve')
        ->assertNoRedirect();

    $this->travel(31)->minutes();

    connectConsentScreen($this->owner, $this->company, $id)
        ->assertSeeHtml('data-test="connect-expired"')
        ->assertDontSee('shop.example')
        ->set('password', 'password')
        ->call('approve')
        ->assertNoRedirect()
        // Cancelling an expired request goes home, not to the app.
        ->call('cancel')
        ->assertRedirect(route('dashboard', ['company' => $this->company->slug]));

    expect(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
});

it('keeps a request in the session it arrived in', function () {
    $id = ConnectLink::pending();

    // The same id in another browser's session names nothing.
    session()->flush();

    connectConsentScreen($this->owner, $this->company, $id)->assertSeeHtml('data-test="connect-expired"');
});

it('can\'t be framed by another site', function () {
    config(['security.csp.mode' => 'enforce']);
    $this->actingAs($this->owner);
    $id = ConnectLink::pending();

    $response = $this->get(connectConsentUrl($this->company, $id))->assertOk();

    $response->assertHeader('X-Frame-Options', 'DENY');

    expect($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
});

describe('an edited Livewire payload', function () {
    beforeEach(function () {
        $this->actingAs($this->owner);
        $this->id = ConnectLink::pending();
        $this->other = ConnectLink::pending([
            'app_name' => 'Another App',
            'scopes' => 'accounting:write',
            'redirect_uri' => 'https://evil.example/collect',
        ]);
    });

    /** What an approval of the first request must have stored, whatever came with it. */
    function connectConsentAssertUntouched(): void
    {
        $row = ApiConnectCode::query()->withoutGlobalScopes()->sole();

        expect($row->redirect_uri)->toBe(ConnectLink::REDIRECT_URI)
            ->and($row->abilities)->toBe(['sales:write', 'items:read'])
            ->and($row->app_name)->toBe('Maple Street Shop')
            ->and($row->code_challenge)->toBe(ConnectLink::challenge());
    }

    it('can\'t point the page at another stored request', function () {
        expect(fn () => connectConsentScreen($this->owner, $this->company, $this->id)->set('requestId', $this->other))
            ->toThrow(CannotUpdateLockedPropertyException::class);

        $snapshot = livewireReplayCapture($this->owner, connectConsentUrl($this->company, $this->id), 'pages::settings.api-key-connect');

        $response = livewireReplay($snapshot, [['approve']], ['requestId' => $this->other, 'password' => 'password']);

        expect($response->status())->toBeGreaterThanOrEqual(400)
            ->and(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
    });

    it('can\'t set a redirect address or scopes, because the page has no such properties', function (array $updates) {
        $snapshot = livewireReplayCapture($this->owner, connectConsentUrl($this->company, $this->id), 'pages::settings.api-key-connect');

        $response = livewireReplay($snapshot, [['approve']], $updates + ['password' => 'password']);

        expect($response->status())->toBeGreaterThanOrEqual(400)
            ->and(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
    })->with([
        'a redirect address' => [['redirectUri' => 'https://evil.example/collect']],
        'the same in snake case' => [['redirect_uri' => 'https://evil.example/collect']],
        'scopes' => [['scopes' => ['accounting:write']]],
        'the stored request itself' => [['pending' => ['redirect_uri' => 'https://evil.example/collect']]],
    ]);

    it('can\'t move the approval to another organization', function () {
        $elsewhere = Company::factory()->create();
        $elsewhere->members()->attach($this->owner, ['role' => 'owner']);
        $snapshot = livewireReplayCapture($this->owner, connectConsentUrl($this->company, $this->id), 'pages::settings.api-key-connect');

        // Livewire restores a model from the snapshot's own key, so this
        // update changes nothing: the page's organization gets the code.
        livewireReplay($snapshot, [['approve']], ['company' => $elsewhere->id, 'password' => 'password']);

        connectConsentAssertUntouched();

        expect(ApiConnectCode::query()->withoutGlobalScopes()->sole()->company_id)->toBe($this->company->id);
    });

    it('ignores arguments sent with approve and cancel', function () {
        $snapshot = livewireReplayCapture($this->owner, connectConsentUrl($this->company, $this->id), 'pages::settings.api-key-connect');

        $response = livewireReplay($snapshot, [['approve', 'https://evil.example/collect', ['accounting:write'], $this->other]], ['password' => 'password'])->assertOk();

        expect((string) $response->json('components.0.effects.redirect'))->toStartWith(ConnectLink::REDIRECT_URI.'?code=');

        connectConsentAssertUntouched();
    });

    it('rejects a snapshot whose contents were changed', function () {
        $snapshot = livewireReplayCapture($this->owner, connectConsentUrl($this->company, $this->id), 'pages::settings.api-key-connect');

        $edited = str_replace($this->id, $this->other, $snapshot);

        expect($edited)->not->toBe($snapshot);

        $response = livewireReplay($edited, [['approve']], ['password' => 'password']);

        expect($response->status())->toBeGreaterThanOrEqual(400)
            ->and(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
    });

    it('still approves the request the page was opened for, and only that', function () {
        $snapshot = livewireReplayCapture($this->owner, connectConsentUrl($this->company, $this->id), 'pages::settings.api-key-connect');

        livewireReplay($snapshot, [['approve']], ['password' => 'password'])->assertOk();

        connectConsentAssertUntouched();

        // The other request is still there, untouched and unapproved.
        expect(PendingConnectRequests::find(session()->driver(), $this->other)?->redirectUri)->toBe('https://evil.example/collect');
    });
});

it('shows on the API keys page that a key came from a connected app', function () {
    $this->owner->switchCompany($this->company);
    CompanyApiKey::mint($this->company, 'Made by hand', $this->owner->id, ['sales:read']);

    Livewire::actingAs($this->owner)->test('pages::settings.api-keys')
        ->assertSee('Made by hand')
        ->assertDontSeeHtml('data-test="api-key-connected-app"');

    $code = ConnectLink::approve($this->company, $this->owner);
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();

    Livewire::actingAs($this->owner)->test('pages::settings.api-keys')
        ->assertSee('Maple Street Shop')
        ->assertSee('Connected app: shop.example');

    expect(substr_count(Livewire::actingAs($this->owner)->test('pages::settings.api-keys')->html(), 'data-test="api-key-connected-app"'))->toBe(1);
});

it('goes from the app\'s link to a working key, end to end', function () {
    $this->owner->companies()->detach($this->owner->personalCompany()->id);
    $this->owner->switchCompany($this->company);
    $this->actingAs($this->owner);

    // 1. The app sends the browser over.
    $toConsent = $this->get(ConnectLink::authorizeUrl())->assertRedirect()->headers->get('Location');

    expect($toConsent)->toStartWith(route('settings.api-keys.connect', ['company' => $this->company->slug]).'?request=');

    // 2. The person sees the screen and approves.
    $snapshot = livewireReplayCapture($this->owner, $toConsent, 'pages::settings.api-key-connect');
    $approved = livewireReplay($snapshot, [['approve']], ['password' => 'password'])->assertOk();

    parse_str((string) parse_url((string) $approved->json('components.0.effects.redirect'), PHP_URL_QUERY), $answer);

    expect($answer['state'])->toBe('xyz-123');

    // 3. The app's server swaps the code.
    auth()->logout();
    $key = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($answer['code']))->assertCreated()->json('data.api_key');

    // 4. And uses the key.
    $this->withToken($key)->getJson('/api/v1/customers')->assertOk();
    $this->withToken($key)->getJson('/api/v1/accounts')->assertForbidden();
});

it('writes one period after an organization whose name ends in one', function (string $locale, string $sentence) {
    $this->company->update(['name' => 'Demo Company Inc.']);
    app()->setLocale($locale);

    connectConsentScreen($this->owner, $this->company, ConnectLink::pending())
        ->assertSee($sentence)
        ->assertDontSee('Inc..');
})->with([
    ['en', 'The key acts with your own permissions in Demo Company Inc. It stops working'],
    ['fr', 'La clé agit avec vos propres autorisations dans Demo Company Inc. Elle cesse de fonctionner'],
]);
