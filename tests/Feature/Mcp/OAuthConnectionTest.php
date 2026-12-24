<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use App\Services\Security\AccessRevoker;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

/*
 * Connecting an AI app over OAuth, end to end: registration, the consent
 * screen, the code and the token, and what happens to them when access ends.
 */

const OAUTH_CONNECTION_VERIFIER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $private);
    config([
        'passport.private_key' => $private,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
        'mcp.redirect_domains' => ['https://claude.ai'],
    ]);

    $this->company = Company::factory()->create(['name' => 'Birch Books']);
    $this->user = User::factory()->create(['email_verified_at' => now()]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
});

function oauthRegister(): TestResponse
{
    return test()->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/cb']]);
}

function oauthConsent(User $user, string $client): TestResponse
{
    return test()->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client, 'redirect_uri' => 'https://claude.ai/cb', 'response_type' => 'code', 'scope' => 'mcp:use', 'state' => 's',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', OAUTH_CONNECTION_VERIFIER, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]));
}

/** Approve the consent screen and return the code the app would receive. */
function oauthCode(User $user, string $client): string
{
    preg_match('/name="auth_token" value="([^"]+)"/', (string) oauthConsent($user, $client)->assertOk()->getContent(), $match);
    $location = test()->post('/oauth/authorize', ['auth_token' => $match[1], 'client_id' => $client, 'state' => ''])->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

    return $query['code'];
}

function oauthExchange(string $client, string $code): TestResponse
{
    return test()->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => 'https://claude.ai/cb',
        'code' => $code, 'code_verifier' => OAUTH_CONNECTION_VERIFIER,
    ]);
}

it('exchanges an approved code for a token', function () {
    $client = oauthRegister()->assertCreated()->json('client_id');

    expect(oauthExchange($client, oauthCode($this->user, $client))->assertOk()->json('access_token'))->toBeString();
});

it('does not exchange a code once the access behind it has ended', function (Closure $end) {
    $client = oauthRegister()->assertCreated()->json('client_id');
    $code = oauthCode($this->user, $client);

    $end(app(AccessRevoker::class), $this->user, $this->company, $client);

    expect(oauthExchange($client, $code)->assertStatus(400)->json('access_token'))->toBeNull();
})->with([
    'account disabled' => [fn (AccessRevoker $revoker, User $user) => $revoker->revokeForAccountDisabled($user)],
    'member removed' => [fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForRemoval($user, $company)],
    'app revoked' => [fn (AccessRevoker $revoker, User $user, Company $company, string $client) => $revoker->revokePassportTokensForClient($user, $client)],
]);

it('refuses a disabled account on both MCP servers', function (string $path) {
    Passport::actingAs($this->user, ['mcp:use']);
    $call = fn (): TestResponse => $this->postJson("/mcp/{$path}/{$this->company->slug}", ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Accept' => 'application/json, text/event-stream']);

    $call()->assertOk();

    $this->user->forceFill(['disabled_at' => now()])->save();
    $call()->assertForbidden();
})->with(['business', 'business-actions']);

it('shows where the person will be sent and what the app will reach', function () {
    $other = Company::factory()->create(['name' => 'Not Theirs']);
    $client = oauthRegister()->json('client_id');

    oauthConsent($this->user, $client)
        ->assertOk()
        ->assertSeeInOrder(['You will be sent to:', 'claude.ai', 'Access you are giving:', 'every organization you belong to', 'Birch Books'])
        ->assertDontSee($other->name)
        ->assertDontSee('it can also create invoices');

    config(['mcp.write_enabled' => true]);
    oauthConsent($this->user, $client)->assertSee('it can also create invoices');
});

it('limits how many apps one address can register', function () {
    foreach (range(1, 20) as $attempt) {
        oauthRegister()->assertCreated();
    }

    oauthRegister()->assertTooManyRequests();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    oauthRegister()->assertCreated();
});
