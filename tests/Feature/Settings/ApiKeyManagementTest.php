<?php

use App\Actions\ApiKeys\UpdateApiKey;
use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\SecurityLog;
use App\Models\User;
use App\Support\Access\Grant;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Connect\ConnectLink;

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('lets an owner create an API key via Livewire', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->set('label', 'Storefront sync')
        ->call('create')
        ->assertSet('plaintext', fn (?string $value) => is_string($value) && str_starts_with($value, 'll_live_'));

    $key = CompanyApiKey::query()->withoutGlobalScopes()->firstOrFail();
    expect($key->label)->toBe('Storefront sync')
        ->and($key->company_id)->toBe($user->currentCompany->id)
        ->and($key->expires_at)->toBeNull();

    expect(SecurityLog::query()->where('event', SecurityEvent::ApiKeyCreated->value)->exists())->toBeTrue();
});

it('keeps managing the company the panel was opened for after another tab switches company', function () {
    $user = User::factory()->create();
    $opened = $user->currentCompany;
    $other = Company::factory()->create();
    $other->members()->attach($user, ['role' => CompanyRole::Owner->value]);

    $panel = Livewire::actingAs($user)->test('pages::settings.api-keys');

    // A new tab opens the other company, moving the user's current company.
    $user->switchCompany($other);

    $panel->set('label', 'Older tab key')->call('create');

    $key = CompanyApiKey::query()->withoutGlobalScopes()->firstOrFail();
    expect($key->company_id)->toBe($opened->id);
});

it('creates an API key with a chosen expiry', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->set('label', 'Expiring key')
        ->set('expiresIn', '30')
        ->call('create')
        ->assertHasNoErrors();

    $key = CompanyApiKey::query()->withoutGlobalScopes()->where('label', 'Expiring key')->firstOrFail();

    expect($key->expires_at)->not->toBeNull()
        ->and($key->expires_at->isFuture())->toBeTrue()
        ->and($key->expires_at->diffInDays(now()))->toBeLessThanOrEqual(30)
        ->and($key->isActive())->toBeTrue();
});

it('creates a scoped API key with selected abilities', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->set('label', 'Read-only sync')
        ->set('abilities', ['sales:read', 'accounting:read'])
        ->call('create')
        ->assertSet('plaintext', fn (?string $value) => is_string($value) && str_starts_with($value, 'll_live_'));

    $key = CompanyApiKey::query()->withoutGlobalScopes()->firstOrFail();
    expect($key->abilities)->toBe(['sales:read', 'accounting:read'])
        ->and($key->hasAbility('sales:read'))->toBeTrue()
        ->and($key->hasAbility('sales:write'))->toBeFalse();
});

it('creates a key scoped to a single resource', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->set('label', 'Invoices only')
        ->set('abilities', ['invoices:write'])
        ->call('create')
        ->assertSet('plaintext', fn (?string $value) => is_string($value));

    $key = CompanyApiKey::query()->withoutGlobalScopes()->firstOrFail();
    expect($key->abilities)->toBe(['invoices:write'])
        ->and($key->hasAbility('invoices:write'))->toBeTrue()
        ->and($key->hasAbility('invoices:read'))->toBeTrue()
        ->and($key->hasAbility('receipts:write'))->toBeFalse()
        ->and($key->hasAbility('sales:write'))->toBeFalse();
});

it('rejects an unknown scope', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->set('label', 'Bad scope')
        ->set('abilities', ['not-a-resource:write'])
        ->call('create')
        ->assertHasErrors('abilities.0');

    expect(CompanyApiKey::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('offers webhook endpoints as a scope of its own, not as part of settings', function () {
    $user = User::factory()->create();

    $page = Livewire::actingAs($user)->test('pages::settings.api-keys')->call('openCreateModal');
    $html = $page->html();

    expect(substr_count($html, 'value="webhook-endpoints:write"'))->toBe(1)
        ->and($html)->toContain('data-test="api-key-scope-webhook-endpoints"')
        ->and(strpos($html, 'value="webhook-endpoints:write"'))->toBeGreaterThan(strpos($html, 'data-test="api-key-scope-webhook-endpoints"'))
        ->and(collect($page->instance()->resourceGroups)->flatten()->map->value->all())->not->toContain('webhook-endpoints')->toContain('payment-terms');

    $page->set('label', 'Shop')->set('abilities', ['settings:write', 'webhook-endpoints:write'])->call('create')->assertHasNoErrors();

    $key = CompanyApiKey::query()->withoutGlobalScopes()->where('label', 'Shop')->firstOrFail();
    expect($key->hasAbility('webhook-endpoints:write'))->toBeTrue()
        ->and($key->hasAbility('webhook-endpoints:read'))->toBeTrue()
        ->and((clone $key)->forceFill(['abilities' => ['settings:write']])->hasAbility('webhook-endpoints:read'))->toBeFalse();
});

it('offers reports as a read-only scope of its own, not as part of accounting', function () {
    $page = Livewire::actingAs(User::factory()->create())->test('pages::settings.api-keys')->call('openCreateModal');

    expect(substr_count($page->html(), 'value="reports:read"'))->toBe(1)
        ->and($page->html())->toContain('data-test="api-key-scope-reports"')->not->toContain('value="reports:write"')
        ->and(collect($page->instance()->resourceGroups)->flatten()->map->value->all())->not->toContain('reports');
});

it('persists no abilities as full access', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->set('label', 'Full access')
        ->call('create');

    $key = CompanyApiKey::query()->withoutGlobalScopes()->firstOrFail();
    expect($key->abilities)->toBeNull()
        ->and($key->hasAbility('sales:write'))->toBeTrue();
});

it('edits an existing key\'s label and scopes without changing the token', function () {
    $user = User::factory()->create();
    $company = $user->currentCompany;

    ['key' => $key, 'plaintext' => $plain] = CompanyApiKey::mint($company, 'Storefront', $user->id, ['sales:read']);

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->call('openEditModal', $key->id)
        ->assertSet('editingKeyId', $key->id)
        ->assertSet('label', 'Storefront')
        ->assertSet('abilities', ['sales:read'])
        ->set('label', 'Storefront sync')
        ->set('abilities', ['sales:write', 'accounting:read'])
        ->call('update')
        ->assertSet('showKeyModal', false)
        ->assertSet('editingKeyId', null);

    $key->refresh();

    expect($key->label)->toBe('Storefront sync')
        ->and($key->abilities)->toBe(['sales:write', 'accounting:read'])
        ->and($key->token_hash)->toBe(hash('sha256', $plain))
        ->and($key->revoked_at)->toBeNull();

    expect(SecurityLog::query()->where('event', SecurityEvent::ApiKeyUpdated->value)->exists())->toBeTrue();

    // The same secret still authenticates, now with the widened scope.
    $this->postJson('/api/v1/customers', ['display_name' => 'Edited scope'], [
        'Authorization' => "Bearer {$plain}",
    ])->assertSuccessful();
});

it('clears all scopes back to full access when editing', function () {
    $user = User::factory()->create();
    ['key' => $key] = CompanyApiKey::mint($user->currentCompany, 'Storefront', $user->id, ['sales:read']);

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->call('openEditModal', $key->id)
        ->set('abilities', [])
        ->call('update');

    expect($key->fresh()->abilities)->toBeNull();
});

it('rejects an invalid scope when editing', function () {
    $user = User::factory()->create();
    ['key' => $key] = CompanyApiKey::mint($user->currentCompany, 'Storefront', $user->id, ['sales:read']);

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->call('openEditModal', $key->id)
        ->set('abilities', ['not-a-resource:write'])
        ->call('update')
        ->assertHasErrors('abilities.0');

    expect($key->fresh()->abilities)->toBe(['sales:read']);
});

it('will not edit a revoked key', function () {
    $user = User::factory()->create();
    ['key' => $key] = CompanyApiKey::mint($user->currentCompany, 'Storefront', $user->id, ['sales:read']);
    $key->revoke();

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->call('openEditModal', $key->id)
        ->assertSet('editingKeyId', null)
        ->assertSet('showKeyModal', false);

    expect($key->fresh()->abilities)->toBe(['sales:read']);
});

it('will not let another company\'s member edit a key', function () {
    $owner = User::factory()->create();
    ['key' => $key] = CompanyApiKey::mint($owner->currentCompany, 'Storefront', $owner->id, ['sales:read']);

    $outsider = User::factory()->create();

    Livewire::actingAs($outsider)
        ->test('pages::settings.api-keys')
        ->call('openEditModal', $key->id)
        ->assertSet('editingKeyId', null);

    expect($key->fresh()->label)->toBe('Storefront');
});

it('does not let a non-admin member edit a key', function () {
    $owner = User::factory()->create();
    $company = $owner->currentCompany;
    ['key' => $key] = CompanyApiKey::mint($company, 'Storefront', $owner->id, ['sales:read']);

    $member = User::factory()->create();
    $company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);
    $member->switchCompany($company);

    Livewire::actingAs($member)
        ->test('pages::settings.api-keys')
        ->call('openEditModal', $key->id)
        ->assertSet('editingKeyId', null);

    expect($key->fresh()->abilities)->toBe(['sales:read']);
});

it('rotates an existing API key and revokes the old one', function () {
    $user = User::factory()->create();
    $company = $user->currentCompany;

    ['key' => $original] = CompanyApiKey::mint($company, 'Storefront');

    $component = Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->call('rotate', $original->id);

    $component->assertSet('plaintext', fn (?string $v) => is_string($v) && str_starts_with($v, 'll_live_'));

    expect($original->fresh()->revoked_at)->not->toBeNull();
    expect(CompanyApiKey::query()->withoutGlobalScopes()->whereNull('revoked_at')->count())->toBe(1);
    expect(SecurityLog::query()->where('event', SecurityEvent::ApiKeyRotated->value)->exists())->toBeTrue();
});

it('revokes an API key and stops it from authenticating', function () {
    $user = User::factory()->create();
    $company = $user->currentCompany;
    ['key' => $key, 'plaintext' => $plain] = CompanyApiKey::mint($company, 'Storefront');

    Livewire::actingAs($user)
        ->test('pages::settings.api-keys')
        ->call('revoke', $key->id);

    expect($key->fresh()->revoked_at)->not->toBeNull();
    expect(SecurityLog::query()->where('event', SecurityEvent::ApiKeyRevoked->value)->exists())->toBeTrue();

    $this->postJson('/api/v1/customers', ['display_name' => 'X'], [
        'Authorization' => "Bearer {$plain}",
    ])->assertStatus(401);
});

it('hides management actions from non-admin members', function () {
    // Owner creates the company; a Member is invited.
    $owner = User::factory()->create();
    $company = $owner->currentCompany;

    $member = User::factory()->create();
    $company->members()->attach($member, ['role' => CompanyRole::Accountant->value]);
    $member->switchCompany($company);

    Livewire::actingAs($member)
        ->test('pages::settings.api-keys')
        ->assertSet('canManage', false)
        ->set('label', 'attempt')
        ->call('create')
        ->assertSet('plaintext', null);

    expect(CompanyApiKey::query()->withoutGlobalScopes()->count())->toBe(0);
});

describe('who may widen a key', function () {
    beforeEach(function () {
        $this->owner = User::factory()->create();
        $this->company = $this->owner->currentCompany;

        // Someone whose role is API keys and nothing else: they may manage
        // every key, and can't open a journal entry themselves.
        $this->member = apiKeyManager($this->company);
    });

    /** A member who may manage API keys, with whatever else $grants adds. */
    function apiKeyManager(Company $company, array $grants = []): User
    {
        app()->instance('current_company', $company);
        $member = grantedMember($company, [Activity::ApiKeys->value => Grant::full()] + $grants);
        app()->forgetInstance('current_company');
        $member->switchCompany($company);

        return $member;
    }

    /** The edit dialog for $key as $user has it open, with $abilities ticked. */
    function apiKeyEdit(User $user, CompanyApiKey $key, array $abilities): Testable
    {
        return Livewire::actingAs($user)
            ->test('pages::settings.api-keys')
            ->call('openEditModal', $key->id)
            ->assertSet('editingKeyId', $key->id)
            ->set('abilities', $abilities)
            ->call('update');
    }

    it('refuses to widen a key that acts for someone else', function (array $now, array $asked) {
        ['key' => $key, 'plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Storefront', $this->owner->id, $now);

        Livewire::actingAs($this->member)->test('pages::settings.api-keys')
            ->call('openEditModal', $key->id)
            ->assertSeeHtml('data-test="api-key-narrow-only"')
            ->assertSee('Only the person who created it, or an owner of the organization, can let it do more.')
            ->set('label', 'Renamed on the way')
            ->set('abilities', $asked)
            ->call('update')
            ->assertHasErrors('abilities')
            ->assertSeeHtml('data-test="api-key-scopes-refused"')
            ->assertSet('showKeyModal', true);

        // Nothing is saved, the label included, and nothing is logged.
        expect($key->fresh()->abilities)->toBe($now)
            ->and($key->fresh()->label)->toBe('Storefront')
            ->and(SecurityLog::query()->where('event', SecurityEvent::ApiKeyUpdated->value)->exists())->toBeFalse();

        $this->withToken($plain)->getJson('/api/v1/journal-entries')->assertForbidden();
    })->with([
        'cleared to full access' => [['items:read'], []],
        'one more scope' => [['items:read'], ['items:read', 'journal-entries:read']],
        'another scope instead' => [['items:read'], ['journal-entries:read']],
        'reading turned into writing' => [['items:read'], ['items:write']],
        'a resource turned into its domain' => [['items:read'], ['inventory:read']],
        'every resource of a domain turned into the domain' => [['items:write', 'stock-adjustments:write'], ['inventory:write']],
    ]);

    it('lets anyone who may manage keys narrow, rename and revoke one that acts for someone else', function () {
        ['key' => $key] = CompanyApiKey::mint($this->company, 'Storefront', $this->owner->id);

        // From full access to a domain, to one resource in it, to reading it.
        foreach ([['sales:write', 'items:read'], ['sales:write'], ['invoices:write', 'customers:read'], ['invoices:read']] as $narrower) {
            apiKeyEdit($this->member, $key, $narrower)->assertHasNoErrors()->assertSet('showKeyModal', false);

            expect($key->fresh()->abilities)->toBe($narrower);
        }

        Livewire::actingAs($this->member)->test('pages::settings.api-keys')
            ->call('openEditModal', $key->id)
            ->set('label', 'Shop sync')
            ->call('update')
            ->assertHasNoErrors();

        expect($key->fresh()->label)->toBe('Shop sync')
            ->and($key->fresh()->abilities)->toBe(['invoices:read'])
            ->and($key->fresh()->created_by_user_id)->toBe($this->owner->id);

        // Taken away is taken away: the member can't put it back.
        apiKeyEdit($this->member, $key, ['invoices:write'])->assertHasErrors('abilities');

        Livewire::actingAs($this->member)->test('pages::settings.api-keys')->call('revoke', $key->id);

        expect($key->fresh()->revoked_at)->not->toBeNull();
    });

    it('lets anyone who may manage keys rename a full-access key without touching its scopes', function () {
        ['key' => $key] = CompanyApiKey::mint($this->company, 'Storefront', $this->owner->id);

        Livewire::actingAs($this->member)->test('pages::settings.api-keys')
            ->call('openEditModal', $key->id)
            ->set('label', 'Shop sync')
            ->call('update')
            ->assertHasNoErrors();

        expect($key->fresh()->label)->toBe('Shop sync')->and($key->fresh()->abilities)->toBeNull();
    });

    it('lets the person who created a key widen it', function () {
        ['key' => $key] = CompanyApiKey::mint($this->company, 'Mine', $this->member->id, ['items:read']);

        Livewire::actingAs($this->member)->test('pages::settings.api-keys')
            ->call('openEditModal', $key->id)
            ->assertDontSeeHtml('data-test="api-key-narrow-only"');

        apiKeyEdit($this->member, $key, ['items:write', 'sales:read'])->assertHasNoErrors();
        expect($key->fresh()->abilities)->toBe(['items:write', 'sales:read']);

        apiKeyEdit($this->member, $key, [])->assertHasNoErrors();
        expect($key->fresh()->abilities)->toBeNull();
    });

    it('lets an owner widen a key someone else created', function () {
        ['key' => $key] = CompanyApiKey::mint($this->company, 'Theirs', $this->member->id, ['items:read']);
        $secondOwner = User::factory()->create();
        $this->company->members()->attach($secondOwner, ['role' => CompanyRole::Owner->value]);
        $secondOwner->switchCompany($this->company);

        foreach ([$this->owner, $secondOwner] as $i => $owner) {
            apiKeyEdit($owner, $key, $i === 0 ? ['items:write'] : [])->assertHasNoErrors();
        }

        // Wider, but still no more than its creator may do.
        expect($key->fresh()->abilities)->toBeNull()->and($key->fresh()->created_by_user_id)->toBe($this->member->id);
    });

    it('leaves widening a key with no creator to an owner', function (bool $unattributed) {
        // Made from the console, its scopes are its only limit; with its
        // creator's account gone, it can do nothing whatever they say.
        ['key' => $key] = CompanyApiKey::mint($this->company, 'Nobody\'s', null, ['items:read']);
        $key->forceFill(['unattributed' => $unattributed])->save();

        apiKeyEdit($this->member, $key, ['items:read', 'journal-entries:read'])->assertHasErrors('abilities');
        expect($key->fresh()->abilities)->toBe(['items:read']);

        apiKeyEdit($this->owner, $key, ['items:read', 'journal-entries:read'])->assertHasNoErrors();
        expect($key->fresh()->abilities)->toBe(['items:read', 'journal-entries:read']);
    })->with(['made from the console' => true, 'whose creator deleted their account' => false]);

    it('widens a key an app got through the connect link for nobody, its approver and an owner included', function () {
        $approver = apiKeyManager($this->company, [Activity::Items->value => Grant::full()]);

        $code = ConnectLink::approve($this->company, $approver, ['scopes' => 'items:read,customers:read']);
        $plain = $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated()->json('data.api_key');
        $key = CompanyApiKey::query()->withoutGlobalScopes()->sole();
        app()->forgetInstance('current_company');

        foreach ([$this->member, $approver, $this->owner] as $person) {
            foreach ([[], ['items:read', 'customers:read', 'journal-entries:read'], ['items:write']] as $asked) {
                apiKeyEdit($person, $key, $asked)
                    ->assertHasErrors('abilities')
                    ->assertSee('If the app needs more, connect it again from the app and approve what it asks for.');
            }
        }

        expect($key->fresh()->abilities)->toBe(['items:read', 'customers:read']);

        // Narrowing it works, and stays.
        apiKeyEdit($this->member, $key, ['items:read'])->assertHasNoErrors();
        apiKeyEdit($this->owner, $key, ['items:read', 'customers:read'])->assertHasErrors('abilities');

        expect($key->fresh()->abilities)->toBe(['items:read']);

        app()->forgetInstance('current_company');
        $this->withToken($plain)->getJson('/api/v1/items')->assertOk();
        $this->withToken($plain)->getJson('/api/v1/journal-entries')->assertForbidden();
    });

    it('makes a rotated key act for whoever rotated it, with the same scopes', function (?array $scopes) {
        $code = ConnectLink::approve($this->company, $this->owner, ['scopes' => 'journal-entries:read']);
        $this->postJson('/api/v1/connect/token', ConnectLink::exchange($code))->assertCreated();
        app()->forgetInstance('current_company');

        $old = $scopes === null
            ? CompanyApiKey::query()->withoutGlobalScopes()->sole()
            : CompanyApiKey::mint($this->company, 'Full', $this->owner->id, $scopes)['key'];

        $plain = Livewire::actingAs($this->member)->test('pages::settings.api-keys')
            ->call('rotate', $old->id)
            ->get('plaintext');

        $new = CompanyApiKey::query()->withoutGlobalScopes()->latest('id')->first();

        expect($old->fresh()->revoked_at)->not->toBeNull()
            ->and($new->created_by_user_id)->toBe($this->member->id)
            ->and($new->abilities)->toBe($old->abilities)
            // The app never sees this one: it is a key made by hand.
            ->and($new->connected_app_host)->toBeNull();

        // The owner could read these; the person who holds the new key can't.
        $this->withToken($plain)->getJson('/api/v1/journal-entries')->assertForbidden();
        app()->forgetInstance('current_company');

        // It is theirs, so they may widen it, and it still acts as them.
        apiKeyEdit($this->member, $new, [])->assertHasNoErrors();
        $this->withToken($plain)->getJson('/api/v1/journal-entries')->assertForbidden();
    })->with(['a connected app\'s key' => [null], 'a full-access key' => [[]]]);

    it('compares with the scopes the key has now, not with the ones the dialog was opened on', function () {
        ['key' => $key] = CompanyApiKey::mint($this->company, 'Storefront', $this->owner->id, ['items:read', 'sales:write']);

        $open = Livewire::actingAs($this->member)->test('pages::settings.api-keys')->call('openEditModal', $key->id);

        // The owner takes sales away while the member's dialog is open.
        apiKeyEdit($this->owner, $key, ['items:read'])->assertHasNoErrors();

        $this->actingAs($this->member);
        $open->set('label', 'Shop sync')->call('update')->assertHasErrors('abilities');

        expect($key->fresh()->abilities)->toBe(['items:read']);
    });

    it('holds any other caller of the action to the same rule', function () {
        ['key' => $key] = CompanyApiKey::mint($this->company, 'Storefront', $this->owner->id, ['items:read']);
        $update = app(UpdateApiKey::class);

        expect(fn () => $update->handle($this->company, $key->id, $this->member, 'Storefront', []))->toThrow(ValidationException::class)
            ->and($update->handle(Company::factory()->create(), $key->id, $this->owner, 'Elsewhere', []))->toBeNull()
            ->and($key->fresh()->label)->toBe('Storefront')
            ->and($key->fresh()->abilities)->toBe(['items:read']);
    });
});

it('says plainly what a key is for when there are none', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('pages::settings.api-keys')
        ->assertSee('Create a key to let another system use this organization’s data through the API.');
});

it('lets a connected app\'s badge wrap, so the buttons of its key stay in view', function () {
    $user = User::factory()->create();
    ['key' => $key] = CompanyApiKey::mint($user->currentCompany, 'Storefront order and inventory sync', $user->id);
    $key->forceFill(['connected_app_host' => 'integrations.storefront-example.com'])->save();

    $html = Livewire::actingAs($user)->test('pages::settings.api-keys')
        ->assertSee('Connected app: integrations.storefront-example.com')
        ->html();

    expect($html)->toMatch('/class="[^"]*whitespace-normal![^"]*"[^>]*data-test="api-key-connected-app"/')
        ->toMatch('/class="flex min-w-0 /')
        ->toMatch('/class="flex shrink-0 [^"]*">\s*(<!--.*?-->\s*)*<button[^>]*data-test="api-key-edit"/s')
        // An icon alone, so it needs a name.
        ->toMatch('/<button[^>]*aria-label="Revoke"[^>]*data-test="api-key-revoke"|<button[^>]*data-test="api-key-revoke"[^>]*aria-label="Revoke"/');
});

it('writes one period after an organization whose name ends in one', function (string $locale, string $sentence) {
    $user = User::factory()->create();
    $user->currentCompany->update(['name' => 'Demo Company Inc.']);
    app()->setLocale($locale);

    Livewire::actingAs($user)->test('pages::settings.api-keys')
        ->assertSee($sentence)
        ->assertDontSee('Inc..');
})->with([
    ['en', 'Manage API keys for Demo Company Inc. Keys authenticate'],
    ['fr', 'Gérez les clés API de Demo Company Inc. Les clés authentifient'],
]);
