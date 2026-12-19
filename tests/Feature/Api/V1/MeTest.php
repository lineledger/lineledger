<?php

use App\Enums\ApiResource;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\PredefinedRole;
use App\Http\Middleware\EnsureApiAbility;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\User;
use App\Support\Access\ApiRoutePermissionMap;
use App\Support\Api\ProblemType;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\Support\OpenApi\SpecValidator;

/*
 * GET /api/v1/me: an integration's "test connection" call. Which organization
 * the key is for, the key's own facts, and what it can do with each resource
 * once its scopes AND its creator's role are applied.
 *
 * Resources are never listed here: every "all of them" expectation walks the
 * ApiResource enum or the registered routes, so a resource added later is
 * covered the day it exists. The one hand-typed list, the spec's full example,
 * is held to the same enum at the end of this file. The response shape is
 * checked against the spec on every request (tests/Pest.php).
 */

beforeEach(function () {
    $this->company = Company::factory()->create([
        'name' => 'Maple Leaf Consulting Inc.',
        'address_region' => 'BC',
        'timezone' => 'America/Vancouver',
        'fiscal_year_start_month' => 4,
        'lock_date' => '2025-12-31',
    ]);

    $this->owner = User::factory()->create(['name' => 'Olivia Owner', 'email' => 'olivia.owner@example.com']);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * Mint a key for the test's organization and return its bearer header.
 *
 * @param  list<string>  $abilities
 * @return array<string, string>
 */
function meKeyHeaders(Company $company, ?User $creator = null, array $abilities = [], ?DateTimeInterface $expiresAt = null): array
{
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Storefront sync', $creator?->id, $abilities, $expiresAt);

    return ['Authorization' => "Bearer {$plain}"];
}

/**
 * The operations GET /me reports for a resource → the route that does each.
 *
 * @return array<string, string>
 */
function meOperations(): array
{
    return ['read' => 'index', 'create' => 'store', 'update' => 'update', 'delete' => 'destroy'];
}

/**
 * Every report the API serves, by the last segment of its path.
 *
 * @return list<string>
 */
function meReportNames(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->map(fn (RoutingRoute $route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => str_starts_with($name, 'api.v1.reports.'))
        ->map(fn (string $name): string => substr($name, strlen('api.v1.reports.')))
        ->values()
        ->all();
}

// ---- a full-access key -------------------------------------------------------

it('tells a full-access key which organization it is for, and that it can do everything', function () {
    Carbon::setTestNow('2026-05-01 16:20:00');
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Storefront sync', $this->owner->id);
    Carbon::setTestNow('2026-06-15 09:00:00');

    $response = $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$plain}"])->assertOk();

    expect($response->json('data.organization'))->toBe([
        'name' => 'Maple Leaf Consulting Inc.',
        'slug' => $this->company->slug,
        'country' => 'CA',
        'region' => 'BC',
        'currency_code' => 'CAD',
        'timezone' => 'America/Vancouver',
        'fiscal_year_start_month' => 4,
        'lock_date' => '2025-12-31',
    ]);

    expect($response->json('data.key'))->toBe([
        'label' => 'Storefront sync',
        'last_four' => substr($plain, -4),
        'scopes' => [],
        'full_access' => true,
        'expires_at' => null,
        'created_at' => '2026-05-01T16:20:00+00:00',
    ]);

    expect($response->json('data.application'))->toBe([
        'version' => config('version.app'),
        'openapi_url' => 'http://localhost/api/v1/openapi.json',
    ]);

    // One entry per API resource, in the enum's order, and nothing else.
    $access = $response->json('data.access');
    expect(array_keys($access))->toBe(array_map(fn (ApiResource $resource): string => $resource->value, ApiResource::cases()));

    // Nothing the API offers is withheld: every operation a resource has is
    // true, and one it doesn't have (writing a report) is false.
    foreach (ApiResource::cases() as $resource) {
        expect(array_keys($access[$resource->value]))->toBe(array_keys(meOperations()), $resource->value);

        foreach (meOperations() as $operation => $verb) {
            $offered = Route::has("api.v1.{$resource->value}.{$verb}") || ($operation === 'read' && $resource === ApiResource::Reports);

            expect($access[$resource->value][$operation])->toBe($offered, "{$operation} {$resource->value}");
        }

        if ($resource->isReadOnly()) {
            expect($access[$resource->value])->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false], $resource->value);
        }
    }

    expect($access['invoices'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true]);

    // One entry per report, each readable.
    expect($response->json('data.report_access'))->toBe(array_fill_keys(meReportNames(), true))
        ->and(meReportNames())->not->toBeEmpty();
});

it('says nothing about the person who made the key', function () {
    $body = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $this->owner))->assertOk()->getContent();

    expect($body)->not->toContain('Olivia')
        ->not->toContain('olivia.owner@example.com')
        ->not->toContain('created_by')
        ->not->toContain('token_hash');
});

it('reports no region and no lock date as null, and the organization\'s own country and currency', function () {
    $company = Company::factory()->forCountry(Country::UnitedKingdom)->create(['timezone' => 'Europe/London']);

    $organization = $this->getJson('/api/v1/me', meKeyHeaders($company))->assertOk()->json('data.organization');

    expect($organization['country'])->toBe('GB')
        ->and($organization['region'])->toBeNull()
        ->and($organization['currency_code'])->toBe('GBP')
        ->and($organization['timezone'])->toBe('Europe/London')
        ->and($organization['lock_date'])->toBeNull();
});

it('shows the closing date only to a key that can write', function () {
    $everythingElse = [
        'name' => 'Maple Leaf Consulting Inc.',
        'slug' => $this->company->slug,
        'country' => 'CA',
        'region' => 'BC',
        'currency_code' => 'CAD',
        'timezone' => 'America/Vancouver',
        'fiscal_year_start_month' => 4,
    ];

    // One write, in one resource, is enough.
    $writer = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $this->owner, ['invoices:write']))->assertOk();
    expect($writer->json('data.organization'))->toBe($everythingElse + ['lock_date' => '2025-12-31']);

    ['plaintext' => $orphaned, 'key' => $key] = CompanyApiKey::mint($this->company, 'Orphaned', $this->owner->id);
    $key->forceFill(['created_by_user_id' => null])->save();

    $cannotWrite = [
        'its scopes only read' => meKeyHeaders($this->company, $this->owner, ['invoices:read', 'reports:read']),
        'its creator\'s role only reads' => meKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::ViewOnly)),
        'it can do nothing' => ['Authorization' => "Bearer {$orphaned}"],
    ];

    foreach ($cannotWrite as $why => $headers) {
        $response = $this->getJson('/api/v1/me', $headers)->assertOk();

        foreach ($response->json('data.access') as $resource => $operations) {
            expect(array_filter($operations, fn (bool $allowed, string $operation): bool => $allowed && $operation !== 'read', ARRAY_FILTER_USE_BOTH))->toBe([], "{$why}: {$resource}");
        }

        // The rest of the organization is still there; the date is nowhere.
        expect($response->json('data.organization'))->toBe($everythingElse + ['lock_date' => null], $why)
            ->and($response->getContent())->not->toContain('2025-12-31');
    }

    // The two that read something really do read, so "can't write" is the reason.
    expect($this->getJson('/api/v1/me', $cannotWrite['its scopes only read'])->json('data.access.invoices.read'))->toBeTrue()
        ->and($this->getJson('/api/v1/me', $cannotWrite['its creator\'s role only reads'])->json('data.access.invoices.read'))->toBeTrue();
});

it('answers for the key\'s own organization, never another', function () {
    $other = Company::factory()->create(['name' => 'Someone Else Ltd.']);
    CompanyApiKey::mint($other, 'Their key');

    $this->getJson('/api/v1/me', meKeyHeaders($this->company, $this->owner))
        ->assertOk()
        ->assertJsonPath('data.organization.name', 'Maple Leaf Consulting Inc.')
        ->assertJsonPath('data.key.label', 'Storefront sync');
});

// ---- a scoped key ------------------------------------------------------------

it('limits a scoped key to its scopes, and shows them', function () {
    Carbon::setTestNow('2026-05-01 16:20:00');
    $headers = meKeyHeaders($this->company, $this->owner, ['invoices:read'], now()->addDays(30));

    $data = $this->getJson('/api/v1/me', $headers)->assertOk()->json('data');

    expect($data['key']['scopes'])->toBe(['invoices:read'])
        ->and($data['key']['full_access'])->toBeFalse()
        ->and($data['key']['expires_at'])->toBe('2026-05-31T16:20:00+00:00');

    $nothing = ['read' => false, 'create' => false, 'update' => false, 'delete' => false];

    foreach (ApiResource::cases() as $resource) {
        expect($data['access'][$resource->value])->toBe(
            $resource === ApiResource::Invoices ? ['read' => true] + $nothing : $nothing,
            $resource->value,
        );
    }

    // invoices:read is not a report scope (reports:read, or the report's own domain).
    expect($data['report_access'])->toBe(array_fill_keys(meReportNames(), false));
});

it('lets a write scope read too, and a domain scope cover its resources', function () {
    $access = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $this->owner, ['customers:write', 'purchases:read']))->assertOk()->json('data.access');

    expect($access['customers'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true])
        ->and($access['bills'])->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false])
        ->and($access['vendors']['read'])->toBeTrue()
        ->and($access['invoices']['read'])->toBeFalse();
});

it('reports each report on its own, since each takes its own scope', function () {
    $data = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $this->owner, ['sales:read']))->assertOk()->json('data');

    // sales:read opens the A/R aging and no other report.
    expect(array_keys(array_filter($data['report_access'])))->toBe(['ar-aging'])
        ->and($data['access']['reports'])->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false]);

    $all = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $this->owner, ['reports:read']))->assertOk()->json('data');

    expect($all['report_access'])->toBe(array_fill_keys(meReportNames(), true))
        ->and($all['access']['reports']['read'])->toBeTrue()
        ->and($all['access']['invoices']['read'])->toBeFalse();
});

// ---- a key whose creator has a narrow role -----------------------------------

it('caps a key at its creator\'s role, whatever its scopes say', function () {
    // Sales: customers and invoices without deleting, payments received to look at only.
    $seller = predefinedRoleMember($this->company, PredefinedRole::Sales);

    $data = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $seller))->assertOk()->json('data');

    // The key has no scopes, so the scopes limit nothing…
    expect($data['key']['full_access'])->toBeTrue()
        ->and($data['key']['scopes'])->toBe([]);

    // …and the role is what `access` shows.
    expect($data['access']['invoices'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => false])
        ->and($data['access']['customers'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => false])
        ->and($data['access']['receipts'])->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false])
        ->and($data['access']['bills'])->toBe(['read' => false, 'create' => false, 'update' => false, 'delete' => false])
        ->and($data['access']['journal-entries'])->toBe(['read' => false, 'create' => false, 'update' => false, 'delete' => false])
        ->and($data['report_access']['ar-aging'])->toBeTrue()
        ->and($data['report_access']['trial-balance'])->toBeFalse()
        ->and($data['access']['reports']['read'])->toBeTrue();
});

it('needs the scope and the role together', function () {
    $seller = predefinedRoleMember($this->company, PredefinedRole::Sales);

    // The role could create invoices; the scope only reads them. The scope
    // could delete receipts; the role only looks at them.
    $access = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $seller, ['invoices:read', 'receipts:write', 'bills:write']))->assertOk()->json('data.access');

    expect($access['invoices'])->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false])
        ->and($access['receipts'])->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false])
        ->and($access['bills'])->toBe(['read' => false, 'create' => false, 'update' => false, 'delete' => false])
        ->and($access['customers']['read'])->toBeFalse();
});

it('follows the creator\'s role as it stands now', function () {
    $member = predefinedRoleMember($this->company, PredefinedRole::Sales);
    $headers = meKeyHeaders($this->company, $member);

    expect($this->getJson('/api/v1/me', $headers)->assertOk()->json('data.access.invoices.read'))->toBeTrue();

    // They leave the organization. (Removing a member in the app also revokes
    // their keys; this is the cap that holds even if one survived.)
    $this->company->memberships()->where('user_id', $member->id)->delete();

    $data = $this->getJson('/api/v1/me', $headers)->assertOk()->json('data');

    foreach (ApiResource::cases() as $resource) {
        expect(array_filter($data['access'][$resource->value]))->toBe([], $resource->value);
    }
    expect(array_filter($data['report_access']))->toBe([]);
});

it('shows a key whose creator deleted their account that it can do nothing', function () {
    ['plaintext' => $plain, 'key' => $key] = CompanyApiKey::mint($this->company, 'Orphaned', $this->owner->id);
    $key->forceFill(['created_by_user_id' => null])->save();

    $data = $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$plain}"])->assertOk()->json('data');

    expect($data['key']['full_access'])->toBeTrue();

    foreach (ApiResource::cases() as $resource) {
        expect(array_filter($data['access'][$resource->value]))->toBe([], $resource->value);
    }
});

it('leaves every key read-only in a read-only organization', function () {
    $keys = [meKeyHeaders($this->company, $this->owner), meKeyHeaders($this->company)];
    $before = array_map(fn (array $headers): array => $this->getJson('/api/v1/me', $headers)->assertOk()->json('data'), $keys);

    makeCompanyReadOnly($this->company);

    foreach ($keys as $index => $headers) {
        $data = $this->getJson('/api/v1/me', $headers)->assertOk()->json('data');

        // Everything it could read it still can; nothing can be written.
        foreach (ApiResource::cases() as $resource) {
            expect($data['access'][$resource->value])->toBe(
                ['read' => $before[$index]['access'][$resource->value]['read'], 'create' => false, 'update' => false, 'delete' => false],
                $resource->value,
            );
        }

        expect($data['access']['invoices']['read'])->toBeTrue()
            ->and($before[$index]['access']['invoices']['create'])->toBeTrue()
            ->and($data['report_access'])->toBe($before[$index]['report_access']);

        // With nothing left to write, the closing date goes too.
        expect($before[$index]['organization']['lock_date'])->toBe('2025-12-31')
            ->and($data['organization']['lock_date'])->toBeNull();
    }
});

// ---- a key with no recorded creator ------------------------------------------

it('limits a key with no recorded creator by its scopes alone', function () {
    $full = $this->getJson('/api/v1/me', meKeyHeaders($this->company))->assertOk()->json('data');
    $owners = $this->getJson('/api/v1/me', meKeyHeaders($this->company, $this->owner))->assertOk()->json('data');

    // With no scopes either, it can do all an owner's full-access key can.
    expect($full['key']['full_access'])->toBeTrue()
        ->and($full['access'])->toBe($owners['access'])
        ->and($full['report_access'])->toBe($owners['report_access'])
        ->and($full['access']['invoices'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true]);

    $scoped = $this->getJson('/api/v1/me', meKeyHeaders($this->company, abilities: ['purchases:write']))->assertOk()->json('data');

    expect($scoped['key']['full_access'])->toBeFalse()
        ->and($scoped['access']['bills'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true])
        ->and($scoped['access']['invoices'])->toBe(['read' => false, 'create' => false, 'update' => false, 'delete' => false])
        ->and(array_keys(array_filter($scoped['report_access'])))->toBe(['ap-aging']);
});

// ---- a key that doesn't work -------------------------------------------------

it('answers 401 to a missing, unknown, revoked or expired key', function () {
    assertApiProblem($this->getJson('/api/v1/me'), ProblemType::Unauthenticated, 401, 'Missing API key');

    assertApiProblem($this->getJson('/api/v1/me', ['Authorization' => 'Bearer ll_live_doesnotexist']), ProblemType::Unauthenticated, 401, 'Invalid API key');

    ['plaintext' => $revoked, 'key' => $key] = CompanyApiKey::mint($this->company, 'Revoked', $this->owner->id);
    $key->revoke();
    assertApiProblem($this->getJson('/api/v1/me', ['Authorization' => "Bearer {$revoked}"]), ProblemType::Unauthenticated, 401, 'Invalid API key');

    $expired = meKeyHeaders($this->company, $this->owner, expiresAt: now()->subMinute());
    assertApiProblem($this->getJson('/api/v1/me', $expired), ProblemType::Unauthenticated, 401, 'Invalid API key');
});

it('stops answering the moment a working key is revoked', function () {
    ['plaintext' => $plain, 'key' => $key] = CompanyApiKey::mint($this->company, 'Storefront sync', $this->owner->id);
    $headers = ['Authorization' => "Bearer {$plain}"];

    $this->getJson('/api/v1/me', $headers)->assertOk();

    $key->revoke();

    $this->getJson('/api/v1/me', $headers)->assertUnauthorized();
});

// ---- how the route is gated --------------------------------------------------

it('is open to any valid key and rate limited like every other call', function () {
    $route = Route::getRoutes()->getByName('api.v1.me');
    $abilityGates = array_filter(Route::gatherRouteMiddleware($route), fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, EnsureApiAbility::class));

    expect($abilityGates)->toBe([])
        ->and(ApiRoutePermissionMap::for('api.v1.me'))->toBe([]);

    // The narrowest key there is can still ask.
    $response = $this->getJson('/api/v1/me', meKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::TimeTracking), ['payment-terms:read']))->assertOk();

    expect($response->headers->get('X-RateLimit-Limit'))->toBe('60')
        ->and($response->headers->get('RateLimit-Policy'))->toContain('"key";q=60;w=60');
});

it('answers the same when routes are cached, as every deployment runs', function () {
    // The answer is read off the registered routes, and a cached route
    // collection is a different class with its own lookups.
    $headers = meKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::Sales), ['sales:write', 'reports:read']);
    $live = $this->getJson('/api/v1/me', $headers)->assertOk()->json('data');

    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $cached = $this->getJson('/api/v1/me', $headers)->assertOk()->json('data');

    expect($cached)->toBe($live)
        ->and($cached['access']['invoices'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => false])
        ->and(array_keys(array_filter($cached['report_access'])))->toBe(['ar-aging']);
});

it('counts as using the key', function () {
    ['plaintext' => $plain, 'key' => $key] = CompanyApiKey::mint($this->company, 'Storefront sync', $this->owner->id);
    expect($key->fresh()->last_used_at)->toBeNull();

    $this->getJson('/api/v1/me', ['Authorization' => "Bearer {$plain}"])->assertOk();

    expect($key->fresh()->last_used_at)->not->toBeNull();
});

// ---- what /me says is what the API then does ---------------------------------

/*
 * For several kinds of key, make every call GET /me speaks for and compare.
 * A 403 is one of the two gates refusing; anything else (200, 404 for a
 * made-up id, 422 for an empty body) means the gates let the call through.
 */
dataset('me key kinds', [
    'a full-access key made by the owner' => [fn () => meKeyHeaders($this->company, $this->owner)],
    'an invoices:read key made by the owner' => [fn () => meKeyHeaders($this->company, $this->owner, ['invoices:read'])],
    'a full-access key made by someone in the Sales role' => [fn () => meKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::Sales))],
    'a sales:write and reports:read key made by someone in the Accounts Receivable role' => [fn () => meKeyHeaders($this->company, predefinedRoleMember($this->company, PredefinedRole::AccountsReceivable), ['sales:write', 'reports:read'])],
    'a purchases:write key with no recorded creator' => [fn () => meKeyHeaders($this->company, abilities: ['purchases:write'])],
]);

it('says what the API then does with each resource', function (string $operation, array $headers) {
    $access = $this->getJson('/api/v1/me', $headers)->assertOk()->json('data.access');

    foreach (ApiResource::cases() as $resource) {
        $uri = "/api/v1/{$resource->value}";
        $said = $access[$resource->value][$operation];

        if (Route::getRoutes()->getByName("api.v1.{$resource->value}.".meOperations()[$operation]) === null) {
            // The resource has no such operation (a report can't be written).
            if ($operation !== 'read') {
                expect($said)->toBeFalse("{$operation} {$resource->value}");
            }

            continue;
        }

        $response = match ($operation) {
            'read' => $this->getJson($uri, $headers),
            'create' => $this->postJson($uri, [], $headers),
            'update' => $this->patchJson("{$uri}/0", [], $headers),
            'delete' => $this->deleteJson("{$uri}/0", [], $headers),
        };

        expect($response->status())->not->toBe(401)->not->toBe(429)
            ->and($response->status() !== 403)->toBe($said, "{$operation} {$resource->value}: /me said ".var_export($said, true).", the API answered {$response->status()}");
    }
})->with(['read', 'create', 'update', 'delete'])->with('me key kinds');

it('says what the API then does with each report', function (array $headers) {
    $data = $this->getJson('/api/v1/me', $headers)->assertOk()->json('data');

    expect(array_keys($data['report_access']))->toBe(meReportNames());

    foreach ($data['report_access'] as $report => $said) {
        $status = $this->getJson("/api/v1/reports/{$report}", $headers)->status();

        expect($status)->not->toBe(401)->not->toBe(429)
            ->and($status !== 403)->toBe($said, "{$report}: /me said ".var_export($said, true).", the API answered {$status}");
    }

    expect($data['access']['reports']['read'])->toBe(in_array(true, $data['report_access'], true));
})->with('me key kinds');

// ---- the spec ----------------------------------------------------------------

it('documents the organization\'s country as the countries LineLedger supports', function () {
    $spec = SpecValidator::servedSpec();

    expect($spec['components']['schemas']['MeOrganization']['properties']['country']['enum'])
        ->toBe(array_map(fn (Country $country): string => $country->value, Country::cases()));
});

it('keeps the spec\'s full example in step with the resources and reports the API has', function () {
    // The example is typed by hand. A resource or report added to the API must
    // be added to it too, or readers of the spec see a list that is short.
    $example = SpecValidator::servedSpec()['components']['examples']['MeResponse']['value']['data'];
    $hint = 'Bring the MeResponse example in resources/api/openapi.yaml in step';

    expect(array_keys($example['access']))->toEqualCanonicalizing(
        array_map(fn (ApiResource $resource): string => $resource->value, ApiResource::cases()),
        "{$hint}: its access entries must be exactly the ApiResource cases.",
    );

    expect(array_keys($example['report_access']))->toEqualCanonicalizing(
        meReportNames(),
        "{$hint}: its report_access entries must be exactly the /reports routes.",
    );
});

it('leaves the spec open to resources and reports added later', function () {
    $me = SpecValidator::servedSpec()['components']['schemas']['Me']['properties'];

    // Keyed by name, with no list of names to fall behind.
    expect($me['access'])->not->toHaveKey('properties')
        ->and($me['access']['additionalProperties'])->toBe(['$ref' => '#/components/schemas/ResourceAccess'])
        ->and($me['report_access'])->not->toHaveKey('properties')
        ->and($me['report_access']['additionalProperties'])->toBe(['type' => 'boolean']);
});
