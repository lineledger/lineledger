<?php

use App\Actions\Connect\ExchangeConnectCode;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\SecurityEvent;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Membership;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Access\PermissionResolver;
use App\Services\Security\AccessRevoker;
use App\Support\Access\Grant;
use App\Support\Api\ProblemType;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\WatchApiWriteLocks;
use Tests\Support\Connect\ConnectLink;

/*
 * POST /api/v1/connect/token: an app swaps the one-time code from the connect
 * screen for an API key. No key on the call; the code and its PKCE verifier are
 * all the caller has. Every request and response here is also held to the
 * served OpenAPI spec (tests/Pest.php).
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['name' => 'Maple Street Books']);
    $this->owner = User::factory()->create();
    $this->company->members()->attach($this->owner, ['role' => 'owner']);
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** How many keys the organization has, revoked or not. */
function connectTokenKeyCount(Company $company): int
{
    return CompanyApiKey::query()->withoutGlobalScopes()->where('company_id', $company->id)->count();
}

it('works out the S256 challenge as RFC 7636 does', function () {
    // Appendix B of the RFC.
    expect(ExchangeConnectCode::challengeFor('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'))
        ->toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM')
        ->toBe(ConnectLink::challenge());
});

it('swaps a code for a key, once, with the organization it belongs to', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    expect(connectTokenKeyCount($this->company))->toBe(0);

    $response = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();

    $response->assertJsonPath('data.key.label', 'Maple Street Shop')
        ->assertJsonPath('data.key.scopes', ['sales:write', 'items:read'])
        ->assertJsonPath('data.key.expires_at', null)
        ->assertJsonPath('data.organization.name', 'Maple Street Books')
        ->assertJsonPath('data.organization.slug', $this->company->slug)
        ->assertJsonPath('data.organization.country', 'CA')
        ->assertJsonPath('data.organization.currency_code', 'CAD')
        ->assertJsonPath('data.organization.timezone', $this->company->timezone)
        ->assertJsonPath('data.api_base_url', 'http://localhost/api/v1');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $plaintext = $response->json('data.api_key');
    $key = CompanyApiKey::query()->withoutGlobalScopes()->sole();

    expect($plaintext)->toStartWith('ll_live_')
        ->and($response->json('data.key.last_four'))->toBe(substr($plaintext, -4))->toBe($key->last_four)
        // The names GET /me uses for the same facts, and no others.
        ->and(array_keys($response->json('data.organization')))->toBe(['name', 'slug', 'country', 'currency_code', 'timezone'])
        ->and(array_keys($response->json('data.key')))->toBe(['label', 'last_four', 'scopes', 'expires_at'])
        ->and($key->token_hash)->toBe(hash('sha256', $plaintext))
        ->and($key->company_id)->toBe($this->company->id)
        ->and($key->created_by_user_id)->toBe($this->owner->id)
        ->and($key->unattributed)->toBeFalse()
        ->and($key->abilities)->toBe(['sales:write', 'items:read'])
        ->and($key->connected_app_host)->toBe('shop.example')
        ->and($key->expires_at)->toBeNull();

    $log = SecurityLog::query()->where('event', SecurityEvent::ApiKeyCreated->value)->sole();

    expect($log->company_id)->toBe($this->company->id)
        ->and($log->user_id)->toBe($this->owner->id)
        ->and($log->metadata)->toMatchArray(['api_key_id' => $key->id, 'via' => 'connect', 'app_host' => 'shop.example']);

    // The key is real: it reads what its scopes cover.
    $this->withToken($plaintext)->getJson('/api/v1/customers')->assertOk();
});

it('keeps only the hash of a code', function () {
    // The expiry is compared with the clock below, so the clock has to stand still.
    $this->freezeSecond();

    $code = ConnectLink::approve($this->company, $this->owner);
    $row = ApiConnectCode::query()->withoutGlobalScopes()->sole();

    expect($row->code_hash)->toBe(hash('sha256', $code))
        ->and(json_encode($row->getAttributes()))->not->toContain($code)
        ->and($row->toArray())->not->toHaveKeys(['code_hash', 'code_challenge'])
        ->and($row->expires_at->equalTo(now()->addMinutes(10)->startOfSecond()))->toBeTrue();
});

it('limits the key to the approved scopes and to the approver\'s own role', function () {
    app()->instance('current_company', $this->company);
    // May create API keys, may look at customers, and nothing else.
    $clerk = grantedMember($this->company, [
        Activity::ApiKeys->value => Grant::full(),
        Activity::Customers->value => Grant::partial(PermissionAction::View),
    ]);
    app()->forgetInstance('current_company');

    $code = ConnectLink::approve($this->company, $clerk, ['scopes' => 'customers:write,accounts:read']);
    $plaintext = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated()->json('data.api_key');
    $h = ['Authorization' => "Bearer {$plaintext}"];

    // Scope and role both allow it.
    $this->getJson('/api/v1/customers', $h)->assertOk();

    // In scope, but the approver can't do it: the role caps the key.
    assertApiProblem(
        $this->postJson('/api/v1/customers', ['display_name' => 'Acme'], $h),
        ProblemType::InsufficientPermission, 403,
        'The person who created this API key may not do this in the organization: customers:create.',
    );
    $this->getJson('/api/v1/accounts', $h)->assertForbidden()
        ->assertJsonPath('title', ProblemType::InsufficientPermission->title());

    // The approver's role doesn't matter where the scopes don't reach.
    $this->getJson('/api/v1/invoices', $h)->assertForbidden()
        ->assertJsonPath('title', ProblemType::InsufficientScope->title());
});

it('refuses the wrong verifier, and the code is spent', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    // Someone who saw the code go by, but never had the verifier.
    $stolen = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code, ['code_verifier' => str_repeat('a', 43)]));

    assertApiProblem($stolen, ProblemType::ConnectCodeInvalid, 400, "This code can't be exchanged: it is unknown, expired or already used, or the redirect_uri or code_verifier doesn't match the connection that was approved.");

    // The right verifier afterwards gets the same answer: one attempt per code.
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400)
        ->assertJsonPath('detail', $stolen->json('detail'));

    expect(connectTokenKeyCount($this->company))->toBe(0)
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->sole()->used_at)->not->toBeNull();

    // The organization can see that someone had its code, and from where.
    // Once: the second attempt found the code spent, which says nothing new.
    $log = SecurityLog::query()->where('event', SecurityEvent::ApiConnectRefused->value)->sole();

    expect($log->company_id)->toBe($this->company->id)
        ->and($log->user_id)->toBeNull()
        ->and($log->ip_address)->toBe('127.0.0.1')
        ->and($log->metadata)->toMatchArray([
            'app_name' => 'Maple Street Shop',
            'app_host' => 'shop.example',
            'approved_by_user_id' => $this->owner->id,
            'actor' => 'connect',
            'reason' => 'code_verifier_mismatch',
        ])
        ->and(json_encode($log->metadata))->not->toContain($code);
});

it('refuses another redirect address than the approved one', function (string $redirectUri) {
    $code = ConnectLink::approve($this->company, $this->owner);

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code, ['redirect_uri' => $redirectUri]))
        ->assertStatus(400)
        ->assertJsonPath('title', ProblemType::ConnectCodeInvalid->title());

    expect(connectTokenKeyCount($this->company))->toBe(0)
        ->and(SecurityLog::query()->where('event', SecurityEvent::ApiConnectRefused->value)->sole()->metadata['reason'])->toBe('redirect_uri_mismatch');
})->with([
    'another host' => ['https://evil.example/lineledger/callback'],
    'another path' => ['https://shop.example/lineledger/callback/'],
    'another case' => ['https://SHOP.example/lineledger/callback'],
    'an added query' => ['https://shop.example/lineledger/callback?x=1'],
]);

it('refuses a code after its ten minutes', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    $this->travel(10)->minutes();
    $this->travel(1)->seconds();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400)
        ->assertJsonPath('title', ProblemType::ConnectCodeInvalid->title());

    // Past its time, even a wrong verifier isn't a presentation of a live code.
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code, ['code_verifier' => str_repeat('a', 43)]))->assertStatus(400);

    expect(connectTokenKeyCount($this->company))->toBe(0)
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->sole()->used_at)->toBeNull()
        ->and(SecurityLog::query()->where('event', SecurityEvent::ApiConnectRefused->value)->exists())->toBeFalse();
});

it('swaps a code in its last minute', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    $this->travel(9)->minutes();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();
});

it('refuses an unknown code with the same answer', function () {
    ConnectLink::approve($this->company, $this->owner);

    assertApiProblem(
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange(str_repeat('x', 64))),
        ProblemType::ConnectCodeInvalid, 400,
        "This code can't be exchanged: it is unknown, expired or already used, or the redirect_uri or code_verifier doesn't match the connection that was approved.",
    );
});

it('refuses the whole exchange made a second time and revokes the key made by the first', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    $plaintext = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated()->json('data.api_key');
    $this->withToken($plaintext)->getJson('/api/v1/customers')->assertOk();

    // The same code, address and verifier again: somebody else holds all three.
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400)
        ->assertJsonPath('title', ProblemType::ConnectCodeInvalid->title())
        ->assertJsonMissingPath('data');

    $key = CompanyApiKey::query()->withoutGlobalScopes()->sole();

    expect($key->revoked_at)->not->toBeNull();

    $this->withToken($plaintext)->getJson('/api/v1/customers')->assertUnauthorized();

    $log = SecurityLog::query()->where('event', SecurityEvent::ApiKeyRevoked->value)->sole();

    expect($log->company_id)->toBe($this->company->id)
        ->and($log->user_id)->toBeNull()
        ->and($log->metadata)->toMatchArray(['api_key_id' => $key->id, 'actor' => 'connect', 'reason' => 'connect_code_replayed']);
});

it('takes its turn among the API writes of the organization the code is for', function () {
    // Another organization, so that the right one isn't simply the only one.
    $other = Company::factory()->create();
    $other->members()->attach($this->owner, ['role' => 'owner']);
    ConnectLink::approve($other, $this->owner);
    $code = ConnectLink::approve($this->company, $this->owner);

    // What setting this up has saved took turns of its own.
    DB::table('api_write_locks')->delete();

    // The first makes the key, the second revokes it: one transaction each,
    // which begins by locking the organization's row.
    foreach ([201, 400] as $status) {
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus($status);

        expect(WatchApiWriteLocks::firstStatements())->toHaveCount(1)
            ->and(WatchApiWriteLocks::isTheLock(WatchApiWriteLocks::firstStatements()[0]['sql']))->toBeTrue()
            ->and((int) WatchApiWriteLocks::firstStatements()[0]['bindings'][0])->toBe($this->company->id);
    }

    expect(CompanyApiKey::query()->withoutGlobalScopes()->sole()->revoked_at)->not->toBeNull();

    // A code nobody was given has no organization to wait for.
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange(str_repeat('a', 64)))->assertStatus(400);
    expect(WatchApiWriteLocks::firstStatements())->toBe([])
        ->and(DB::table('api_write_locks')->pluck('company_id')->all())->toBe([$this->company->id]);
});

it('leaves the key alone when a used code comes back without everything the exchange needs', function (array $overrides, int $minutesLater) {
    $code = ConnectLink::approve($this->company, $this->owner);

    $plaintext = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated()->json('data.api_key');

    $this->travel($minutesLater)->minutes();

    // Whoever read the code in a log or a browser's history gets the same 400
    // as for any bad code, and can't switch the key off with it.
    assertApiProblem(
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code, $overrides)),
        ProblemType::ConnectCodeInvalid, 400,
        "This code can't be exchanged: it is unknown, expired or already used, or the redirect_uri or code_verifier doesn't match the connection that was approved.",
    );

    expect(CompanyApiKey::query()->withoutGlobalScopes()->sole()->revoked_at)->toBeNull()
        ->and(SecurityLog::query()->where('event', SecurityEvent::ApiKeyRevoked->value)->exists())->toBeFalse()
        // A spent code isn't a live one: nothing new to tell the organization.
        ->and(SecurityLog::query()->where('event', SecurityEvent::ApiConnectRefused->value)->exists())->toBeFalse();

    $this->withToken($plaintext)->getJson('/api/v1/customers')->assertOk();
})->with([
    'the wrong verifier' => [['code_verifier' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'], 0],
    'the wrong redirect address' => [['redirect_uri' => 'https://evil.example/lineledger/callback'], 0],
    'neither' => [['code_verifier' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'redirect_uri' => 'https://evil.example/collect'], 0],
    'everything right, after the code\'s ten minutes' => [[], 11],
]);

it('still revokes on a complete second exchange in the code\'s last minute', function () {
    $code = ConnectLink::approve($this->company, $this->owner);
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();

    $this->travel(9)->minutes();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400);

    expect(CompanyApiKey::query()->withoutGlobalScopes()->sole()->revoked_at)->not->toBeNull();
});

it('files a replay\'s revocation under the organization even after it was deleted', function () {
    $code = ConnectLink::approve($this->company, $this->owner);
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();

    $this->company->delete();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400);

    expect(CompanyApiKey::query()->withoutGlobalScopes()->sole()->revoked_at)->not->toBeNull()
        ->and(SecurityLog::query()->where('event', SecurityEvent::ApiKeyRevoked->value)->sole()->company_id)->toBe($this->company->id);
});

it('answers the same 400 when the code vanishes between being found and being claimed', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    // Pruned, or dropped with its approver's access, at exactly that moment:
    // the row goes as soon as the exchange has read it.
    ApiConnectCode::retrieved(fn (ApiConnectCode $row) => WatchApiWriteLocks::asSomeoneElse(fn () => DB::table('api_connect_codes')->where('id', $row->id)->delete()));

    assertApiProblem(
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code)),
        ProblemType::ConnectCodeInvalid, 400,
        "This code can't be exchanged: it is unknown, expired or already used, or the redirect_uri or code_verifier doesn't match the connection that was approved.",
    );

    expect(connectTokenKeyCount($this->company))->toBe(0);
});

it('makes no key when the approver was removed after approving', function () {
    $member = grantedMember($this->company, [Activity::ApiKeys->value => Grant::full()]);
    $code = ConnectLink::approve($this->company, $member);

    // Removed straight from the table: the exchange must notice by itself.
    Membership::query()->where('company_id', $this->company->id)->where('user_id', $member->id)->delete();

    assertApiProblem(
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code)),
        ProblemType::InsufficientPermission, 403,
        'The person who approved this connection may no longer create API keys in the organization.',
    );

    expect(connectTokenKeyCount($this->company))->toBe(0);

    // And the code is gone with the attempt.
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400);
});

it('drops a pending code the moment its approver is removed, narrowed or disabled', function (Closure $teardown) {
    $member = grantedMember($this->company, [Activity::ApiKeys->value => Grant::full()]);
    $other = Company::factory()->create();
    $other->members()->attach($member, ['role' => 'owner']);

    $code = ConnectLink::approve($this->company, $member);
    $elsewhere = ConnectLink::approve($other, $member);

    // One already swapped stays, so a replay of it can still be caught.
    $swapped = ConnectLink::approve($this->company, $member);
    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($swapped))->assertCreated();

    $everywhere = $teardown(app(AccessRevoker::class), $member, $this->company);

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400);

    expect(ApiConnectCode::query()->withoutGlobalScopes()->whereNull('used_at')->where('company_id', $this->company->id)->exists())->toBeFalse()
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->whereNotNull('company_api_key_id')->count())->toBe(1)
        // Another organization's pending code goes only when the account does.
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->where('code_hash', hash('sha256', $elsewhere))->exists())->toBe(! $everywhere);
})->with([
    'removed' => [fn (AccessRevoker $revoker, User $user, Company $company): bool => $revoker->revokeForRemoval($user, $company) ?? false],
    'role narrowed' => [fn (AccessRevoker $revoker, User $user, Company $company): bool => $revoker->revokeForDowngrade($user, $company) ?? false],
    'account disabled' => [fn (AccessRevoker $revoker, User $user, Company $company): bool => $revoker->revokeForAccountDisabled($user) ?? true],
]);

it('forgets a member\'s pending codes before it revokes their keys, on every teardown', function (Closure $teardown) {
    $member = grantedMember($this->company, [Activity::ApiKeys->value => Grant::full()]);
    ConnectLink::approve($this->company, $member);
    CompanyApiKey::mint($this->company, 'Made by hand', $member->id);

    // The other order lets an exchange in flight commit a key nobody revokes
    // (AccessRevoker::forgetConnectCodes), and no test on one connection can
    // show that race, so the order itself is pinned.
    $order = [];
    DB::listen(function (QueryExecuted $query) use (&$order) {
        if (preg_match('/^delete from ["`]api_connect_codes["`]/i', $query->sql) === 1) {
            $order[] = 'codes';
        } elseif (preg_match('/^update ["`]company_api_keys["`]/i', $query->sql) === 1) {
            $order[] = 'keys';
        }
    });

    $teardown(app(AccessRevoker::class), $member, $this->company);

    expect($order)->toBe(['codes', 'keys'])
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->exists())->toBeFalse()
        ->and(CompanyApiKey::query()->withoutGlobalScopes()->sole()->revoked_at)->not->toBeNull();
})->with([
    'removed' => [fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForRemoval($user, $company)],
    'role narrowed' => [fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForDowngrade($user, $company)],
    'account disabled' => [fn (AccessRevoker $revoker, User $user, Company $company) => $revoker->revokeForAccountDisabled($user)],
]);

it('makes no key when the approver may no longer create API keys', function () {
    $member = grantedMember($this->company, [Activity::ApiKeys->value => Grant::full()]);
    $code = ConnectLink::approve($this->company, $member);

    // The role keeps its other rights and loses API keys.
    RolePermission::query()->withoutGlobalScopes()->where('company_id', $this->company->id)->where('activity', Activity::ApiKeys->value)->delete();
    app()->forgetInstance(PermissionResolver::class);

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertForbidden()
        ->assertJsonPath('title', ProblemType::InsufficientPermission->title());

    expect(connectTokenKeyCount($this->company))->toBe(0);
});

it('makes no key for an approver whose account was disabled', function () {
    $code = ConnectLink::approve($this->company, $this->owner);
    $this->owner->forceFill(['disabled_at' => now()])->save();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertForbidden()
        ->assertJsonPath('title', ProblemType::InsufficientPermission->title());

    expect(connectTokenKeyCount($this->company))->toBe(0);
});

it('makes no key in a read-only organization', function () {
    $code = ConnectLink::approve($this->company, $this->owner);
    makeCompanyReadOnly($this->company);

    assertApiProblem(
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code)),
        ProblemType::OrganizationReadOnly, 403,
        'This organization is read-only: no API key can be created for it.',
    );

    expect(connectTokenKeyCount($this->company))->toBe(0);
});

it('makes no key for a deleted organization', function () {
    $code = ConnectLink::approve($this->company, $this->owner);
    $this->company->delete();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(400)
        ->assertJsonPath('title', ProblemType::ConnectCodeInvalid->title());

    expect(connectTokenKeyCount($this->company))->toBe(0);
});

it('holds the exchange to the installation\'s two-factor rule for API access', function () {
    $code = ConnectLink::approve($this->company, $this->owner);
    config(['security.two_factor_required_for' => ['api']]);

    $response = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertStatus(422);

    expect($response->json('title'))->toBe(ProblemType::TwoFactorRequired->title())
        ->and(connectTokenKeyCount($this->company))->toBe(0);
});

it('holds the exchange to the organization\'s own two-factor rule', function () {
    $code = ConnectLink::approve($this->company, $this->owner);

    // Turned on after the approval: the owner couldn't open the API keys
    // page now, so no key is made in their name either.
    $this->company->forceFill(['require_two_factor' => true])->save();

    assertApiProblem(
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code)),
        ProblemType::TwoFactorRequired, 422,
        "This organization requires two-factor authentication of the person who approved this connection, and they don't have it turned on.",
    );

    expect(connectTokenKeyCount($this->company))->toBe(0);

    // With two-factor on, a new approval goes through.
    $this->owner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange(ConnectLink::approve($this->company, $this->owner->fresh())))->assertCreated();
});

it('never makes a full-access key, even from a row with no scopes', function (array $abilities) {
    ConnectLink::approve($this->company, $this->owner);
    ApiConnectCode::query()->withoutGlobalScopes()->update(['abilities' => json_encode($abilities), 'code_hash' => hash('sha256', 'tampered-row')]);

    $this->postJson('/api/v1/connect/token', ConnectLink::exchange('tampered-row'))->assertStatus(400);

    expect(connectTokenKeyCount($this->company))->toBe(0);
})->with([
    'none' => [[]],
    'one the API doesn\'t have' => [['sales:write', 'everything:write']],
]);

it('says which field is missing or malformed', function (array $body, string $field) {
    $code = ConnectLink::approve($this->company, $this->owner);

    $response = $this->postJson('/api/v1/connect/token', array_filter($body + ConnectLink::exchange($code), fn ($v) => $v !== null));

    $response->assertStatus(422)->assertJsonPath('title', ProblemType::ValidationFailed->title());

    expect($response->json("errors.{$field}.0"))->toBeString()
        // A malformed request never reaches the code, so it isn't spent.
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->sole()->used_at)->toBeNull();
})->with([
    'no code' => [['code' => null], 'code'],
    'no verifier' => [['code_verifier' => null], 'code_verifier'],
    'a verifier too short' => [['code_verifier' => str_repeat('a', 42)], 'code_verifier'],
    'a verifier too long' => [['code_verifier' => str_repeat('a', 129)], 'code_verifier'],
    'a verifier with other characters' => [['code_verifier' => str_repeat('a', 42).'+'], 'code_verifier'],
    'no redirect address' => [['redirect_uri' => null], 'redirect_uri'],
]);

it('takes no API key, and gives none of an existing key\'s rights to the call', function () {
    ['plaintext' => $existing] = CompanyApiKey::mint($this->company, 'Existing', $this->owner->id);

    // A valid key on the call changes nothing: an unknown code is still refused.
    $this->withToken($existing)->postJson('/api/v1/connect/token', ConnectLink::exchange('nope'))->assertStatus(400);

    expect(app()->bound('current_api_key'))->toBeFalse();
});

it('limits exchanges to ten a minute from one address', function () {
    for ($i = 0; $i < AppServiceProvider::CONNECT_TOKEN_PER_MINUTE; $i++) {
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange("guess-{$i}"))->assertStatus(400)
            ->assertHeader('X-RateLimit-Limit', '10');
    }

    $code = ConnectLink::approve($this->company, $this->owner);

    // Even the right code waits its turn.
    $response = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code));

    $response->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('title', ProblemType::RateLimited->title());

    expect(connectTokenKeyCount($this->company))->toBe(0);

    // From another address the limit is its own.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();
});

it('prunes expired codes daily, used or not', function () {
    $fresh = ConnectLink::approve($this->company, $this->owner);
    $this->travel(5)->minutes();
    ConnectLink::approve($this->company, $this->owner);
    $this->travel(6)->minutes();

    $this->artisan('connect:prune')->expectsOutput('Pruned 1 connect code(s).')->assertSuccessful();

    expect(ApiConnectCode::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(ApiConnectCode::query()->withoutGlobalScopes()->where('code_hash', hash('sha256', $fresh))->exists())->toBeFalse();
});
