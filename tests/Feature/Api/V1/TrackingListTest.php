<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\FundType;
use App\Enums\PermissionAction;
use App\Enums\PredefinedRole;
use App\Models\Account;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Fund;
use App\Models\Location;
use Illuminate\Support\Carbon;

/*
 * GET /classes, /locations and /funds: the ids a line's class_id, location_id
 * and fund_id take. Every response is also checked against the spec.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    $this->in = function (Company $company, Closure $make): mixed {
        app()->instance('current_company', $company);
        $made = $make();
        app()->forgetInstance('current_company');

        return $made;
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('lists the organization\'s own records by name, and no one else\'s', function (string $uri, string $model) {
    ($this->in)(Company::factory()->create(), fn () => $model::create(['name' => 'Not ours', 'is_active' => true]));
    [$b, $a] = ($this->in)($this->company, fn () => [
        $model::create(['name' => 'Project B', 'is_active' => true]),
        $model::create(['name' => 'Project A', 'is_active' => false]),
    ]);

    $names = fn (string $query = ''): array => array_values(array_intersect(
        $this->getJson("/api/v1/{$uri}{$query}", $this->h)->assertOk()->json('data.*.name'),
        ['Project A', 'Project B', 'Not ours'],
    ));

    expect($names())->toBe(['Project A', 'Project B'])
        ->and($names('?is_active=true'))->toBe(['Project B'])
        ->and($names('?is_active=false'))->toBe(['Project A'])
        ->and($names('?search=ject+b'))->toBe(['Project B'])
        ->and($names('?sort=name&direction=desc'))->toBe(['Project B', 'Project A']);

    $row = collect($this->getJson("/api/v1/{$uri}", $this->h)->json('data'))->firstWhere('name', 'Project B');
    expect($row['id'])->toBe($b->id)
        ->and($row['is_active'])->toBeTrue();

    $this->getJson("/api/v1/{$uri}?is_active=maybe", $this->h)->assertStatus(422)->assertJsonValidationErrors('is_active');
})->with([
    'classes' => ['classes', Classification::class],
    'locations' => ['locations', Location::class],
    'funds' => ['funds', Fund::class],
]);

it('says which fund is the default, and what each is', function () {
    ($this->in)($this->company, function () {
        Fund::query()->delete();
        Fund::create(['name' => 'General Fund', 'fund_type' => FundType::General, 'is_default' => true, 'is_active' => true]);
        Fund::create(['name' => 'Roof appeal', 'fund_type' => FundType::Restricted, 'is_active' => true]);
    });

    $this->getJson('/api/v1/funds', $this->h)->assertOk()
        ->assertJsonPath('data.0.fund_type', 'general')
        ->assertJsonPath('data.0.is_default', true)
        ->assertJsonPath('data.1.fund_type', 'restricted')
        ->assertJsonPath('data.1.is_default', false);
});

it('gives ids a line takes', function () {
    [$class, $location, $fund, $bank, $income] = ($this->in)($this->company, fn () => [
        Classification::create(['name' => 'Project A', 'is_active' => true]),
        Location::create(['name' => 'Vancouver', 'is_active' => true]),
        Fund::create(['name' => 'Roof appeal', 'is_active' => true]),
        Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail()->id,
        Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail()->id,
    ]);

    $id = fn (string $uri, string $name): int => collect($this->getJson("/api/v1/{$uri}", $this->h)->json('data'))->firstWhere('name', $name)['id'];
    $tags = ['class_id' => $id('classes', 'Project A'), 'location_id' => $id('locations', 'Vancouver'), 'fund_id' => $id('funds', 'Roof appeal')];

    expect($tags)->toBe(['class_id' => $class->id, 'location_id' => $location->id, 'fund_id' => $fund->id]);

    $this->postJson('/api/v1/journal-entries', ['entry_date' => '2026-05-20', 'post' => false, 'lines' => [
        ['account_id' => $bank, 'debit_cents' => 5000, 'credit_cents' => 0, ...$tags],
        ['account_id' => $income, 'debit_cents' => 0, 'credit_cents' => 5000, ...$tags],
    ]], $this->h)->assertCreated()->assertJsonPath('data.lines.0.class_id', $class->id)->assertJsonPath('data.lines.1.fund_id', $fund->id);
});

it('syncs by updated_since', function () {
    Carbon::setTestNow('2026-05-01 09:00:00');
    ($this->in)($this->company, fn () => Classification::create(['name' => 'Old', 'is_active' => true]));
    Carbon::setTestNow('2026-05-10 09:00:00');
    ($this->in)($this->company, fn () => Classification::create(['name' => 'New', 'is_active' => true]));

    expect($this->getJson('/api/v1/classes?updated_since=2026-05-05T00:00:00Z', $this->h)->assertOk()->json('data.*.name'))->toBe(['New']);
});

it('only reads', function (string $uri) {
    $this->postJson("/api/v1/{$uri}", ['name' => 'X'], $this->h)->assertStatus(405);
    $this->getJson("/api/v1/{$uri}/1", $this->h)->assertStatus(404);

    expect($this->getJson('/api/v1/me', $this->h)->json("data.access.{$uri}"))
        ->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false]);
})->with(['classes', 'locations', 'funds']);

it('needs its own scope or settings:read', function () {
    $status = function (array $scopes, string $uri): int {
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Scoped', null, $scopes);

        return $this->getJson("/api/v1/{$uri}", ['Authorization' => "Bearer {$plain}"])->status();
    };

    expect($status(['settings:read'], 'classes'))->toBe(200)
        ->and($status(['classes:read'], 'classes'))->toBe(200)
        ->and($status(['classes:read'], 'funds'))->toBe(403)
        ->and($status(['invoices:write'], 'classes'))->toBe(403);
});

it('is capped at what the key\'s creator may see', function () {
    $status = function (PredefinedRole $role): int {
        $member = predefinedRoleMember($this->company, $role);
        ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Theirs', $member->id);

        return $this->getJson('/api/v1/classes', ['Authorization' => "Bearer {$plain}"])->status();
    };

    $expected = fn (PredefinedRole $role): int => predefinedRoleMember($this->company, $role)
        ->permissions($this->company)->allows(Activity::TrackingLists, PermissionAction::View) ? 200 : 403;

    $seen = [];
    foreach (PredefinedRole::cases() as $role) {
        $seen[] = $status($role);
        expect(end($seen))->toBe($expected($role), $role->value);
    }

    expect($seen)->toContain(200)->toContain(403);
});
