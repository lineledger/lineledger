<?php

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\JournalLine;
use App\Models\TaxAgency;
use App\Models\TaxCode;

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->payable = Account::query()->where('subtype', AccountSubtype::TaxPayable->value)->first()
        ?? Account::create(['code' => '2199', 'name' => 'Tax Payable', 'subtype' => AccountSubtype::TaxPayable, 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit]);
    $this->agency = TaxAgency::create(['name' => 'Agency for codes', 'payable_account_id' => $this->payable->id]);
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function agencyPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'CRA',
        'payable_account_id' => test()->payable->id,
    ], $overrides);
}

function taxCodePayload(array $overrides = []): array
{
    return array_merge([
        'code' => 'HST',
        'name' => 'Harmonized Sales Tax',
        'rate_basis_points' => 1300,
        'applies_to' => 'both',
        'agency_id' => test()->agency->id,
    ], $overrides);
}

it('lists tax codes with pagination meta', function () {
    $id = $this->postJson('/api/v1/tax-codes', taxCodePayload(), $this->h)->assertStatus(201)->json('data.id');

    $this->getJson('/api/v1/tax-codes', $this->h)
        ->assertStatus(200)
        ->assertJsonStructure(['data', 'links', 'meta'])
        ->assertJsonFragment(['id' => $id, 'code' => 'HST']);
});

it('creates, shows, updates and deletes a tax code', function () {
    $id = $this->postJson('/api/v1/tax-codes', taxCodePayload(), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.rate_basis_points', 1300)
        ->json('data.id');

    $this->getJson("/api/v1/tax-codes/{$id}", $this->h)->assertStatus(200)->assertJsonPath('data.code', 'HST');

    $this->patchJson("/api/v1/tax-codes/{$id}", taxCodePayload(['name' => 'HST 13%']), $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.name', 'HST 13%');

    $this->deleteJson("/api/v1/tax-codes/{$id}", [], $this->h)->assertStatus(204);
    $this->getJson("/api/v1/tax-codes/{$id}", $this->h)->assertStatus(404);
});

it('accepts and round-trips a fractional basis-point rate (QST 9.975%)', function () {
    $this->postJson('/api/v1/tax-codes', taxCodePayload([
        'code' => 'QST',
        'name' => 'QST 9.975%',
        'rate_basis_points' => 997.5,
    ]), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.rate_basis_points', 997.5);
});

it('refuses a tax code that charges tax and has no agency to post it to', function () {
    $payload = fn (array $overrides = []): array => collect(taxCodePayload($overrides))->except(array_key_exists('agency_id', $overrides) ? [] : ['agency_id'])->all();

    foreach ([[], ['agency_id' => null], ['applies_to' => 'sale_only']] as $overrides) {
        $this->postJson('/api/v1/tax-codes', $payload($overrides), $this->h)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['agency_id' => 'This code charges tax on sales, so it needs a tax agency']);
    }

    // is_recoverable is true unless it is sent.
    $this->postJson('/api/v1/tax-codes', $payload(['applies_to' => 'purchase_only']), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['agency_id' => 'Tax on this code is recoverable, so it needs a tax agency']);

    $this->getJson('/api/v1/tax-codes?code=HST&search=HST', $this->h)->assertJsonMissing(['name' => 'Harmonized Sales Tax']);

    // What has no tax to post to an agency needs none.
    foreach ([['code' => 'ZERO', 'rate_basis_points' => 0], ['code' => 'COST', 'applies_to' => 'purchase_only', 'is_recoverable' => false], ['code' => 'OLD', 'is_active' => false]] as $overrides) {
        $this->postJson('/api/v1/tax-codes', $payload($overrides), $this->h)->assertStatus(201)->assertJsonPath('data.agency_id', null);
    }
});

it('keeps a tax code\'s agency when an update leaves it out, and refuses to take it away', function () {
    $id = $this->postJson('/api/v1/tax-codes', taxCodePayload(), $this->h)->assertStatus(201)->json('data.id');
    $rename = collect(taxCodePayload(['name' => 'Renamed']))->except('agency_id')->all();

    $this->patchJson("/api/v1/tax-codes/{$id}", $rename, $this->h)
        ->assertOk()
        ->assertJsonPath('data.name', 'Renamed')
        ->assertJsonPath('data.agency_id', $this->agency->id);

    $this->patchJson("/api/v1/tax-codes/{$id}", [...$rename, 'agency_id' => null], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('agency_id');

    // One saved without an agency by an older release is fixed by giving it one.
    TaxCode::withoutGlobalScopes()->whereKey($id)->update(['agency_id' => null]);

    $this->patchJson("/api/v1/tax-codes/{$id}", $rename, $this->h)->assertStatus(422)->assertJsonValidationErrors('agency_id');
    $this->patchJson("/api/v1/tax-codes/{$id}", [...$rename, 'agency_id' => $this->agency->id], $this->h)
        ->assertOk()
        ->assertJsonPath('data.agency_id', $this->agency->id);
});

it('refuses to post tax on a tax code that has no agency, and posts it once the code has one', function (string $path, array $header, string $reason) {
    app()->instance('current_company', $this->company);
    // As an older release let one be saved.
    $levy = TaxCode::create(['code' => 'LEVY', 'name' => 'Local levy', 'rate_basis_points' => 300, 'agency_id' => null]);
    $contact = Contact::create(['display_name' => 'Acme', 'is_customer' => true, 'is_vendor' => true]);
    $account = Account::query()->where('subtype', $path === 'bills' ? AccountSubtype::Expense->value : AccountSubtype::Income->value)->firstOrFail();
    app()->forgetInstance('current_company');

    $body = [...$header, 'contact_id' => $contact->id, 'lines' => [['description' => 'Mug', 'quantity' => '1', 'unit_price_cents' => 10000, 'account_id' => $account->id, 'tax_code_id' => $levy->id]]];

    $message = $this->postJson("/api/v1/{$path}", $body, $this->h)->assertStatus(422)->json('message');
    expect($message)->toContain('Tax code LEVY '.$reason)->toContain('Settings → Lists → Tax codes');
    expect($this->getJson("/api/v1/{$path}", $this->h)->assertOk()->json('data'))->toBe([]);

    // A draft posts nothing, so it can wait for the agency.
    $id = $this->postJson("/api/v1/{$path}", [...$body, 'post' => false], $this->h)->assertCreated()->json('data.id');
    $this->postJson("/api/v1/{$path}/{$id}/post", [], $this->h)->assertStatus(422)->assertJsonPath('message', $message);

    $this->patchJson("/api/v1/tax-codes/{$levy->id}", taxCodePayload(['code' => 'LEVY', 'name' => 'Local levy', 'rate_basis_points' => 300]), $this->h)->assertOk();
    $this->postJson("/api/v1/{$path}/{$id}/post", [], $this->h)->assertOk();

    expect((int) JournalLine::query()->where('account_id', $this->payable->id)->sum('debit_cents') + (int) JournalLine::query()->where('account_id', $this->payable->id)->sum('credit_cents'))->toBe(300);
})->with([
    'invoices' => ['invoices', ['invoice_date' => '2026-05-20'], 'has no tax agency'],
    'credit memos' => ['credit-memos', ['credit_memo_date' => '2026-05-20'], 'has no tax agency'],
    'bills' => ['bills', ['bill_date' => '2026-05-20'], 'is recoverable but has no tax agency'],
]);

it('rejects a duplicate tax code', function () {
    $this->postJson('/api/v1/tax-codes', taxCodePayload(), $this->h)->assertStatus(201);
    $this->postJson('/api/v1/tax-codes', taxCodePayload(), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['code']);
});

it('returns 404 for another company\'s tax code', function () {
    $other = Company::factory()->create();
    ['plaintext' => $otherPlain] = CompanyApiKey::mint($other, 'Other');

    $id = $this->postJson('/api/v1/tax-codes', taxCodePayload(), $this->h)->json('data.id');

    $this->getJson("/api/v1/tax-codes/{$id}", ['Authorization' => "Bearer {$otherPlain}"])->assertStatus(404);
});

it('forbids tax-code writes with a tax:read key', function () {
    ['plaintext' => $ro] = CompanyApiKey::mint($this->company, 'RO', null, ['tax:read']);

    $this->getJson('/api/v1/tax-codes', ['Authorization' => "Bearer {$ro}"])->assertStatus(200);
    $this->postJson('/api/v1/tax-codes', taxCodePayload(), ['Authorization' => "Bearer {$ro}"])->assertStatus(403);
});

it('creates, lists, shows, updates and deletes a tax agency', function () {
    $id = $this->postJson('/api/v1/tax-agencies', agencyPayload(), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.name', 'CRA')
        ->json('data.id');

    $this->getJson('/api/v1/tax-agencies', $this->h)->assertStatus(200)->assertJsonFragment(['id' => $id, 'name' => 'CRA']);
    $this->getJson("/api/v1/tax-agencies/{$id}", $this->h)->assertStatus(200)->assertJsonPath('data.id', $id);

    $this->patchJson("/api/v1/tax-agencies/{$id}", agencyPayload(['name' => 'Canada Revenue Agency']), $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.name', 'Canada Revenue Agency');

    $this->deleteJson("/api/v1/tax-agencies/{$id}", [], $this->h)->assertStatus(204);
    $this->getJson("/api/v1/tax-agencies/{$id}", $this->h)->assertStatus(404);
});

it('refuses to delete a tax agency that has codes (conflict)', function () {
    $agencyId = $this->postJson('/api/v1/tax-agencies', agencyPayload(), $this->h)->json('data.id');
    $this->postJson('/api/v1/tax-codes', taxCodePayload(['agency_id' => $agencyId]), $this->h)->assertStatus(201);

    $this->deleteJson("/api/v1/tax-agencies/{$agencyId}", [], $this->h)->assertStatus(409);

    // An inactive code counts too: deleting its agency would leave it without one.
    TaxCode::withoutGlobalScopes()->where('agency_id', $agencyId)->update(['is_active' => false]);
    $this->deleteJson("/api/v1/tax-agencies/{$agencyId}", [], $this->h)->assertStatus(409);

    expect(TaxCode::withoutGlobalScopes()->where('agency_id', $agencyId)->count())->toBe(1);
});

it('forbids tax-agency writes with a tax:read key', function () {
    ['plaintext' => $ro] = CompanyApiKey::mint($this->company, 'RO', null, ['tax:read']);

    $this->getJson('/api/v1/tax-agencies', ['Authorization' => "Bearer {$ro}"])->assertStatus(200);
    $this->postJson('/api/v1/tax-agencies', agencyPayload(), ['Authorization' => "Bearer {$ro}"])->assertStatus(403);
});
