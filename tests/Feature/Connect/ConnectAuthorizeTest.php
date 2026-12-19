<?php

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Exceptions\Connect\InvalidConnectRequest;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\User;
use App\Support\Access\Grant;
use App\Support\Connect\ConnectRequestValidator;
use App\Support\Connect\PendingConnectRequests;
use Tests\Support\Connect\ConnectLink;
use Tests\Support\Sso\FakeOidcProvider;

/*
 * GET /connect/authorize: where an app sends a person to get an API key. It
 * validates what the app sent, then hands over to the consent screen of the
 * organization the person chooses. It never approves anything, and it never
 * sends the browser to an address from a link that failed.
 */

afterEach(function () {
    app()->forgetInstance('current_company');
});

/**
 * Every address in the page's href, action, formaction and meta-refresh
 * attributes that leaves this site, the footer's own links aside (the
 * project, its licence, the legal pages).
 *
 * @return list<string>
 */
function connectAuthorizeOffSiteTargets(string $html): array
{
    preg_match_all('/<(?:a|form|button|input|area|base)\b[^>]*?\s(?:href|action|formaction)="([^"]*)"/i', $html, $links);
    preg_match_all('/<meta\b[^>]*http-equiv="refresh"[^>]*>/i', $html, $refreshes);

    $offSite = array_filter(
        array_map(fn (string $url): string => html_entity_decode($url), $links[1]),
        fn (string $url): bool => preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $url) === 1
            && ! in_array(parse_url($url, PHP_URL_HOST), ['localhost', 'github.com', 'www.gnu.org', 'lineledger.com'], true),
    );

    return array_values([...$offSite, ...$refreshes[0]]);
}

/** The id /connect/authorize stored the request under, read from the session. */
function connectAuthorizePendingId(): ?string
{
    return array_key_last((array) session(PendingConnectRequests::SESSION_KEY, []));
}

it('refuses a link with a bad parameter with a page, and sends the browser nowhere', function (array $overrides, string $says) {
    $response = $this->actingAs(User::factory()->create())->get(ConnectLink::authorizeUrl($overrides));

    $response->assertStatus(400)
        ->assertSee('data-test="connect-invalid"', false)
        ->assertSee($says)
        ->assertHeaderMissing('Location')
        ->assertHeaderMissing('Refresh');

    // The page doesn't link, post or refresh to anywhere but this site.
    expect(connectAuthorizeOffSiteTargets($response->getContent()))->toBe([]);

    expect(session(PendingConnectRequests::SESSION_KEY))->toBeNull()
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
})->with([
    // app_name: short, visible text.
    'no app name' => [['app_name' => null], 'app_name is required'],
    'an empty app name' => [['app_name' => '   '], 'app_name is required'],
    'an app name of 81 characters' => [['app_name' => str_repeat('a', 81)], 'app_name is required'],
    'an app name with a line break' => [['app_name' => "Shop\nApproved by LineLedger"], 'app_name is required'],
    'an app name that reorders the text after it' => [['app_name' => "Shop\u{202E}detsurT"], 'app_name is required'],
    'an app name with a zero-width character' => [['app_name' => "Sh\u{200B}op"], 'app_name is required'],
    'an app name that isn\'t text' => [['app_name' => ['Shop']], 'app_name is required'],

    // scopes: required, and only real ones. No full-access key this way.
    'no scopes' => [['scopes' => null], 'scopes is required'],
    'empty scopes' => [['scopes' => ''], 'scopes is required'],
    'scopes of commas only' => [['scopes' => ' , ,'], 'scopes is required'],
    'a scope the API doesn\'t have' => [['scopes' => 'sales:write,payroll:write'], 'payroll:write'],
    'a write scope on the read-only reports' => [['scopes' => 'reports:write'], 'reports:write'],
    'a wildcard' => [['scopes' => '*'], 'scopes names something'],
    'a scope in capitals' => [['scopes' => 'SALES:WRITE'], 'scopes names something'],
    'scopes that aren\'t text' => [['scopes' => ['sales:write']], 'scopes is required'],

    // redirect_uri: https, or http for this machine; nothing a browser reads differently.
    'no redirect address' => [['redirect_uri' => null], 'redirect_uri must be'],
    'plain http to another machine' => [['redirect_uri' => 'http://evil.example/cb'], 'redirect_uri must be'],
    'plain http to a name that only starts like localhost' => [['redirect_uri' => 'http://localhost.evil.example/cb'], 'redirect_uri must be'],
    'plain http to 127.0.0.1 written as a number' => [['redirect_uri' => 'http://2130706433/cb'], 'redirect_uri must be'],
    'a script address' => [['redirect_uri' => 'javascript:alert(document.domain)'], 'redirect_uri must be'],
    'a data address' => [['redirect_uri' => 'data:text/html,<script>alert(1)</script>'], 'redirect_uri must be'],
    'an app scheme' => [['redirect_uri' => 'shopapp://callback'], 'redirect_uri must be'],
    'a relative address' => [['redirect_uri' => '/lineledger/callback'], 'redirect_uri must be'],
    'an address without a scheme' => [['redirect_uri' => '//evil.example/cb'], 'redirect_uri must be'],
    'an address with a fragment' => [['redirect_uri' => 'https://shop.example/cb#token'], 'redirect_uri must be'],
    'a user name that looks like the host' => [['redirect_uri' => 'https://shop.example@evil.example/cb'], 'redirect_uri must be'],
    'a user name and password' => [['redirect_uri' => 'https://user:pass@evil.example/cb'], 'redirect_uri must be'],
    'a backslash a browser reads as a slash' => [['redirect_uri' => 'https://shop.example\\@evil.example/cb'], 'redirect_uri must be'],
    'a host with an encoded character' => [['redirect_uri' => 'https://shop.example%2eevil.example/cb'], 'redirect_uri must be'],
    'a host that isn\'t ASCII' => [['redirect_uri' => 'https://shоp.example/cb'], 'redirect_uri must be'],
    'a space' => [['redirect_uri' => 'https://shop.example/cb x'], 'redirect_uri must be'],
    'a line break' => [['redirect_uri' => "https://shop.example/cb\r\nLocation: https://evil.example"], 'redirect_uri must be'],
    'no host' => [['redirect_uri' => 'https:///cb'], 'redirect_uri must be'],
    'a port out of range' => [['redirect_uri' => 'https://shop.example:99999/cb'], 'redirect_uri must be'],
    'another IPv6 address' => [['redirect_uri' => 'https://[2001:db8::1]/cb'], 'redirect_uri must be'],

    // A host must be a DNS name: a browser reads one that ends in a number as
    // an IPv4 address, so the name shown would not be the place reached.
    'https to 127.0.0.1 written as one number' => [['redirect_uri' => 'https://2130706433/cb'], 'redirect_uri must be'],
    'https to 127.0.0.1 in hexadecimal' => [['redirect_uri' => 'https://0x7f000001/cb'], 'redirect_uri must be'],
    'https to 127.0.0.1 written short' => [['redirect_uri' => 'https://127.1/cb'], 'redirect_uri must be'],
    'an IP address' => [['redirect_uri' => 'https://192.168.1.10/cb'], 'redirect_uri must be'],
    'a name whose last part is a number' => [['redirect_uri' => 'https://shop.example.123/cb'], 'redirect_uri must be'],
    'a name whose last part starts with a digit' => [['redirect_uri' => 'https://shop.0x7f/cb'], 'redirect_uri must be'],
    'a host of 307 characters' => [['redirect_uri' => 'https://'.implode('.', array_fill(0, 6, str_repeat('a', 49))).'.example/cb'], 'redirect_uri must be'],
    'a host one character over 253' => [['redirect_uri' => 'https://'.str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 54).'.example/cb'], 'redirect_uri must be'],
    'a label of 64 characters' => [['redirect_uri' => 'https://'.str_repeat('a', 64).'.example/cb'], 'redirect_uri must be'],
    'an empty label' => [['redirect_uri' => 'https://shop..example/cb'], 'redirect_uri must be'],
    'a label that starts with a hyphen' => [['redirect_uri' => 'https://-shop.example/cb'], 'redirect_uri must be'],
    'a name that ends in a dot' => [['redirect_uri' => 'https://shop.example./cb'], 'redirect_uri must be'],

    // The answer adds code, state and error; the address may not bring its own,
    // however the app's server would split or spell them.
    'its own code parameter' => [['redirect_uri' => 'https://shop.example/cb?code=planted'], 'redirect_uri must be'],
    'its own state parameter' => [['redirect_uri' => 'https://shop.example/cb?a=1&state=planted'], 'redirect_uri must be'],
    'its own error parameter' => [['redirect_uri' => 'https://shop.example/cb?error=access_denied'], 'redirect_uri must be'],
    'a code parameter after a semicolon' => [['redirect_uri' => 'https://shop.example/cb?x=1;code=planted'], 'redirect_uri must be'],
    'a state parameter after a semicolon' => [['redirect_uri' => 'https://shop.example/cb?x=1;y=2;state=planted'], 'redirect_uri must be'],
    'a code parameter in capitals' => [['redirect_uri' => 'https://shop.example/cb?Code=planted'], 'redirect_uri must be'],
    'an encoded code parameter' => [['redirect_uri' => 'https://shop.example/cb?%63ode=planted'], 'redirect_uri must be'],
    'a code parameter written as a list' => [['redirect_uri' => 'https://shop.example/cb?code[]=planted'], 'redirect_uri must be'],

    // A browser works out . and .. before it goes anywhere, so the path shown
    // would not be the path reached.
    'a path that climbs out with ..' => [['redirect_uri' => 'https://shared.example/shop/../somebody-else/cb'], 'no . or .. segment in its path'],
    'the same, encoded' => [['redirect_uri' => 'https://shared.example/shop/%2e%2e/somebody-else/cb'], 'redirect_uri must be'],
    'encoded in capitals' => [['redirect_uri' => 'https://shared.example/shop/%2E%2E/somebody-else/cb'], 'redirect_uri must be'],
    'half encoded' => [['redirect_uri' => 'https://shared.example/shop/.%2e/somebody-else/cb'], 'redirect_uri must be'],
    'half encoded the other way' => [['redirect_uri' => 'https://shared.example/shop/%2E./somebody-else/cb'], 'redirect_uri must be'],
    'encoded twice' => [['redirect_uri' => 'https://shared.example/shop/%252e%252e/somebody-else/cb'], 'redirect_uri must be'],
    'with an encoded slash' => [['redirect_uri' => 'https://shared.example/shop/..%2fsomebody-else/cb'], 'redirect_uri must be'],
    'with an encoded backslash' => [['redirect_uri' => 'https://shared.example/shop%5c%2e%2e%5csomebody-else/cb'], 'redirect_uri must be'],
    'with something after a semicolon' => [['redirect_uri' => 'https://shared.example/shop/..;a=1/somebody-else/cb'], 'redirect_uri must be'],
    'a single dot' => [['redirect_uri' => 'https://shared.example/./cb'], 'redirect_uri must be'],
    'a single encoded dot' => [['redirect_uri' => 'https://shared.example/cb/%2e'], 'redirect_uri must be'],
    'a path that ends in ..' => [['redirect_uri' => 'https://shared.example/shop/cb/..?tab=1'], 'redirect_uri must be'],
    'on this computer too' => [['redirect_uri' => 'http://localhost:8080/app/../cb'], 'redirect_uri must be'],

    // Not this installation itself (APP_URL is http://localhost under test).
    'this installation, on the loopback name and port it runs on' => [['redirect_uri' => 'http://localhost/callback'], 'redirect_uri must be'],
    'the same, with the port written out' => [['redirect_uri' => 'http://localhost:80/callback'], 'redirect_uri must be'],
    'an address of 2001 characters' => [['redirect_uri' => 'https://shop.example/'.str_repeat('a', 1981)], 'redirect_uri must be'],
    'an address in capitals' => [['redirect_uri' => 'HTTPS://shop.example/cb'], 'redirect_uri must be'],
    'an address that isn\'t text' => [['redirect_uri' => ['https://shop.example/cb']], 'redirect_uri must be'],

    // state: optional, bounded.
    'a state of 513 characters' => [['state' => str_repeat('s', 513)], 'state can be at most'],
    'a state with a line break' => [['state' => "a\r\nb"], 'state can be at most'],
    'a state that isn\'t text' => [['state' => ['a']], 'state can be at most'],

    // PKCE: S256 only.
    'no challenge' => [['code_challenge' => null], 'code_challenge must be'],
    'a challenge of 42 characters' => [['code_challenge' => str_repeat('a', 42)], 'code_challenge must be'],
    'a challenge with base64 padding' => [['code_challenge' => str_repeat('a', 43).'='], 'code_challenge must be'],
    'a challenge in plain base64' => [['code_challenge' => str_repeat('a', 42).'+'], 'code_challenge must be'],
    'a SHA-256 in hexadecimal' => [['code_challenge' => hash('sha256', 'verifier')], 'code_challenge must be'],
    'no challenge method' => [['code_challenge_method' => null], 'code_challenge_method must be S256'],
    'the plain method' => [['code_challenge_method' => 'plain'], 'code_challenge_method must be S256'],
    'the method in lower case' => [['code_challenge_method' => 's256'], 'code_challenge_method must be S256'],
]);

it('lists every problem at once', function () {
    $this->actingAs(User::factory()->create())
        ->get('/connect/authorize')
        ->assertStatus(400)
        ->assertSee('app_name is required')
        ->assertSee('scopes is required')
        ->assertSee('redirect_uri must be')
        ->assertSee('code_challenge must be')
        ->assertSee('code_challenge_method must be S256');
});

it('prints what the app sent as text, never as markup', function () {
    $this->actingAs(User::factory()->create())
        ->get(ConnectLink::authorizeUrl(['scopes' => '<script>alert(1)</script>']))
        ->assertStatus(400)
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('<script>alert(1)</script>');
});

it('accepts these redirect addresses', function (string $redirectUri) {
    $this->actingAs(User::factory()->create())
        ->get(ConnectLink::authorizeUrl(['redirect_uri' => $redirectUri]))
        ->assertRedirect();

    expect(session(PendingConnectRequests::SESSION_KEY.'.'.connectAuthorizePendingId().'.redirect_uri'))->toBe($redirectUri);
})->with([
    'https' => ['https://shop.example/lineledger/callback'],
    'https with a port and a query' => ['https://shop.example:8443/wp-admin/admin.php?page=lineledger&tab=connect'],
    'https with nothing after the host' => ['https://shop.example'],
    // Another port on the loopback name is another program on the developer's machine.
    'http on localhost' => ['http://localhost:8080/callback'],
    'http on 127.0.0.1' => ['http://127.0.0.1/callback'],
    'http on the IPv6 loopback' => ['http://[::1]:3000/callback'],
    'https on 127.0.0.1' => ['https://127.0.0.1:8443/callback'],
    'a host of exactly 253 characters' => ['https://'.str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 53).'.example/cb'],
    'an international name in its xn-- form' => ['https://xn--bcher-kva.example/rueckruf'],
    'a name in capitals' => ['https://Shop.Example/lineledger/callback'],
    'a single-label name' => ['https://intranet/lineledger/callback'],
    'semicolons that name nothing the answer adds' => ['https://shop.example/cb?a=1;b=2&encoded=x%3Bcode%3D1'],
    'dots that are part of a name' => ['https://shop.example/.well-known/v1.2/..cb/cb../...?next=/a/../b'],
    'an encoded character that is no dot' => ['https://shop.example/caf%C3%A9/100%25/cb'],
    'a parameter that only starts like one' => ['https://shop.example/cb?codes=1&stateful=2&errors=3'],
]);

it('refuses an address on this installation itself, whichever of its names is used', function (string $redirectUri) {
    config(['app.url' => 'https://ledger.example.test', 'app.trusted_hosts' => ['books.example.test', 'https://old.example.test:8443']]);

    // The consent screen would show the person a name they trust already, and
    // the code would arrive at one of LineLedger's own pages.
    $this->actingAs(User::factory()->create())
        ->get(ConnectLink::authorizeUrl(['redirect_uri' => $redirectUri]))
        ->assertStatus(400)
        ->assertSee('redirect_uri must be')
        ->assertHeaderMissing('Location');

    expect(session(PendingConnectRequests::SESSION_KEY))->toBeNull();
})->with([
    'APP_URL\'s host' => ['https://ledger.example.test/dashboard'],
    'on another port' => ['https://ledger.example.test:8443/x'],
    'in capitals' => ['https://LEDGER.Example.Test/x'],
    'a trusted host' => ['https://books.example.test/x'],
    'a trusted host given as an address' => ['https://old.example.test/x'],
]);

it('still takes other hosts when the installation has names of its own', function () {
    config(['app.url' => 'https://ledger.example.test', 'app.trusted_hosts' => ['books.example.test']]);

    // A subdomain or a look-alike is somebody else's, and is shown as what it is.
    foreach (['https://shop.ledger.example.test/cb', 'https://ledger.example.test.evil.example/cb', 'https://shop.example/cb'] as $redirectUri) {
        $this->actingAs(User::factory()->create())->get(ConnectLink::authorizeUrl(['redirect_uri' => $redirectUri]))->assertRedirect();
    }
});

it('holds each pattern to the end of the value, line break included', function (array $overrides) {
    // Over HTTP the framework trims input first; the validator must not rely on that.
    expect(fn () => ConnectRequestValidator::validate(ConnectLink::query($overrides)))
        ->toThrow(InvalidConnectRequest::class);
})->with([
    'the redirect address' => [['redirect_uri' => ConnectLink::REDIRECT_URI."\n"]],
    'the redirect address, nothing after the host' => [['redirect_uri' => "https://shop.example\n"]],
    'the state' => [['state' => "xyz-123\n"]],
    'the challenge' => [['code_challenge' => ConnectLink::challenge()."\n"]],
    'the challenge method' => [['code_challenge_method' => "S256\n"]],
]);

it('takes a link without a state', function () {
    $this->actingAs(User::factory()->create())->get(ConnectLink::authorizeUrl(['state' => null]))->assertRedirect();

    expect(session(PendingConnectRequests::SESSION_KEY.'.'.connectAuthorizePendingId().'.state'))->toBeNull();
});

it('sends a guest to sign in, and back to the link afterwards', function () {
    $user = User::factory()->create();
    $url = ConnectLink::authorizeUrl();

    $this->get($url)->assertRedirect(route('login'));

    // Nothing is looked at, stored or shown before they sign in.
    expect(session(PendingConnectRequests::SESSION_KEY))->toBeNull();

    $back = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->headers->get('Location');

    // The same address, whatever order its parameters come back in.
    parse_str((string) parse_url((string) $back, PHP_URL_QUERY), $query);

    expect(parse_url((string) $back, PHP_URL_PATH))->toBe('/connect/authorize')
        ->and($query)->toEqualCanonicalizing(ConnectLink::query());

    $this->assertAuthenticatedAs($user);

    // Back on the link, signed in: on to their one organization's consent screen.
    $this->get($url)->assertRedirect(route('settings.api-keys.connect', [
        'company' => $user->currentCompany->slug,
        'request' => connectAuthorizePendingId(),
    ]));
});

it('comes back to the link after single sign-on too, where that is the only way in', function () {
    $provider = FakeOidcProvider::install();
    config(['sso.only' => true]);
    $user = connectedSsoUser();
    $url = ConnectLink::authorizeUrl();

    $this->get($url)->assertRedirect(route('login'));

    $back = (string) $provider->signIn()->headers->get('Location');
    parse_str((string) parse_url($back, PHP_URL_QUERY), $query);

    expect(parse_url($back, PHP_URL_PATH))->toBe('/connect/authorize')
        ->and($query)->toEqualCanonicalizing(ConnectLink::query());

    $this->assertAuthenticatedAs($user);
});

it('goes straight to the consent screen when one organization qualifies', function () {
    $user = User::factory()->create();

    // A second organization, where their role can't create API keys.
    $other = Company::factory()->create();
    $membership = predefinedRoleMember($other, PredefinedRole::Sales);
    $other->memberships()->where('user_id', $membership->id)->update(['user_id' => $user->id]);

    $response = $this->actingAs($user)->get(ConnectLink::authorizeUrl());

    $id = connectAuthorizePendingId();

    $response->assertRedirect(route('settings.api-keys.connect', ['company' => $user->currentCompany->slug, 'request' => $id]));

    expect($id)->toBeString()->toHaveLength(40)
        ->and(session(PendingConnectRequests::SESSION_KEY.'.'.$id))->toMatchArray([
            'app_name' => 'Maple Street Shop',
            'scopes' => ['sales:write', 'items:read'],
            'redirect_uri' => ConnectLink::REDIRECT_URI,
            'state' => 'xyz-123',
            'code_challenge' => ConnectLink::challenge(),
        ]);
});

it('asks which organization when several qualify, offering only those', function () {
    $user = User::factory()->create();
    $own = $user->currentCompany;

    $second = Company::factory()->create(['name' => 'Second Street Books']);
    $second->members()->attach($user, ['role' => 'owner']);

    app()->instance('current_company', $third = Company::factory()->create(['name' => 'Granted Books']));
    $granted = grantedMember($third, [Activity::ApiKeys->value => Grant::partial(PermissionAction::Create)]);
    app()->forgetInstance('current_company');
    $third->memberships()->where('user_id', $granted->id)->update(['user_id' => $user->id]);

    $noKeys = Company::factory()->create(['name' => 'No Keys Here']);
    $sales = predefinedRoleMember($noKeys, PredefinedRole::Sales);
    $noKeys->memberships()->where('user_id', $sales->id)->update(['user_id' => $user->id]);

    $notMine = Company::factory()->create(['name' => 'Somebody Else']);

    $response = $this->actingAs($user)->get(ConnectLink::authorizeUrl())->assertOk();
    $id = connectAuthorizePendingId();

    $response->assertSee('data-test="connect-choose"', false)
        ->assertSee('Maple Street Shop')
        ->assertSee(route('settings.api-keys.connect', ['company' => $own->slug, 'request' => $id]), false)
        ->assertSee(route('settings.api-keys.connect', ['company' => $second->slug, 'request' => $id]), false)
        ->assertSee(route('settings.api-keys.connect', ['company' => $third->slug, 'request' => $id]), false)
        ->assertDontSee('No Keys Here')
        ->assertDontSee('Somebody Else')
        // Choosing isn't approving: nothing exists yet, and the app's address isn't linked.
        ->assertDontSee(ConnectLink::REDIRECT_URI);

    expect(substr_count($response->getContent(), 'data-test="connect-company"'))->toBe(3)
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse();
});

it('tells someone who can create API keys nowhere, and stores nothing', function () {
    $company = Company::factory()->create();
    $user = predefinedRoleMember($company, PredefinedRole::Sales);

    // Out of the personal organization the factory made them the owner of.
    $user->companies()->detach($user->currentCompany->id);
    $user->switchCompany($company);

    $this->actingAs($user)->get(ConnectLink::authorizeUrl())
        ->assertForbidden()
        ->assertSee('data-test="connect-none"', false)
        ->assertSee('You can\'t connect an app')
        ->assertHeaderMissing('Location');

    expect(session(PendingConnectRequests::SESSION_KEY))->toBeNull();
});

it('can\'t be framed by another site', function () {
    $user = User::factory()->create();
    $second = Company::factory()->create();
    $second->members()->attach($user, ['role' => 'owner']);
    config(['security.csp.mode' => 'enforce']);

    $response = $this->actingAs($user)->get(ConnectLink::authorizeUrl())->assertOk();

    $response->assertHeader('X-Frame-Options', 'DENY');

    expect($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
});

it('keeps the five newest requests in a session and forgets one after 30 minutes', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $ids = [];
    foreach (range(1, 6) as $n) {
        $this->get(ConnectLink::authorizeUrl(['state' => "request-{$n}"]))->assertRedirect();
        $ids[] = connectAuthorizePendingId();
    }

    $pending = session(PendingConnectRequests::SESSION_KEY);

    expect($pending)->toHaveCount(5)
        ->and(array_keys($pending))->toBe(array_slice($ids, 1))
        ->and(PendingConnectRequests::find(session()->driver(), $ids[0]))->toBeNull()
        ->and(PendingConnectRequests::find(session()->driver(), $ids[5])?->state)->toBe('request-6');

    $this->travel(30)->minutes();
    $this->travel(1)->seconds();

    expect(PendingConnectRequests::find(session()->driver(), $ids[5]))->toBeNull();
});
