<?php

use App\Actions\Accounting\SaveAccount;
use App\Enums\AccountSubtype;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\TaxCode;
use Livewire\Livewire;

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function accountTaxCode(Company $company, string $code, TaxAppliesTo $appliesTo = TaxAppliesTo::Both): TaxCode
{
    return TaxCode::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'code' => $code,
        'name' => $code.' Tax',
        'rate_basis_points' => 500,
        'applies_to' => $appliesTo,
        'is_active' => true,
    ]);
}

it('persists, keeps, and clears a default tax code via SaveAccount', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $taxCode = accountTaxCode($company, 'TST1');
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->firstOrFail();

    $base = [
        'code' => $expense->code,
        'name' => $expense->name,
        'subtype' => $expense->subtype->value,
    ];

    app(SaveAccount::class)->handle($base + ['default_tax_code_id' => $taxCode->id], $expense);
    expect($expense->fresh()->default_tax_code_id)->toBe($taxCode->id);

    // Key absent: the existing value is untouched.
    app(SaveAccount::class)->handle($base, $expense);
    expect($expense->fresh()->default_tax_code_id)->toBe($taxCode->id);

    // Explicit null clears it.
    app(SaveAccount::class)->handle($base + ['default_tax_code_id' => null], $expense);
    expect($expense->fresh()->default_tax_code_id)->toBeNull();
});

it('round-trips a default tax code through the COA modal for an expense account', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $taxCode = accountTaxCode($company, 'PTAX', TaxAppliesTo::PurchaseOnly);

    Livewire::actingAs(actAsCompanyOwner($company))->test('pages::accounts.index', ['company' => $company])
        ->call('openCreate')
        ->set('form_code', '69001')
        ->set('form_name', 'Office Supplies')
        ->set('form_subtype', AccountSubtype::Expense->value)
        ->assertSeeHtml('data-test="account-default-tax-code-select"')
        ->set('form_default_tax_code_ids', [$taxCode->id])
        ->call('save')
        ->assertHasNoErrors();

    expect(Account::query()->where('code', '69001')->firstOrFail()->default_tax_code_id)
        ->toBe($taxCode->id);
});

it('drops the default tax code when the subtype is not an income or expense type', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $taxCode = accountTaxCode($company, 'PTAX2', TaxAppliesTo::PurchaseOnly);

    $component = Livewire::actingAs(actAsCompanyOwner($company))->test('pages::accounts.index', ['company' => $company])
        ->call('openCreate')
        ->set('form_subtype', AccountSubtype::Expense->value)
        ->set('form_default_tax_code_ids', [$taxCode->id])
        // Switching to a Bank subtype clears the now-inapplicable value...
        ->set('form_subtype', AccountSubtype::Bank->value)
        ->assertSet('form_default_tax_code_ids', [])
        // ...and even a value sneaked in afterwards is not persisted by save().
        ->set('form_default_tax_code_ids', [$taxCode->id])
        ->set('form_code', '10901')
        ->set('form_name', 'Petty Cash Bank')
        ->call('save')
        ->assertHasNoErrors();

    $bank = Account::query()->where('code', '10901')->firstOrFail();
    expect($bank->default_tax_code_id)->toBeNull()
        ->and($bank->default_secondary_tax_code_id)->toBeNull();
});

it('filters tax code options by applies_to for the chosen account type', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $sale = accountTaxCode($company, 'SALE1', TaxAppliesTo::SaleOnly);
    $purchase = accountTaxCode($company, 'PURCH1', TaxAppliesTo::PurchaseOnly);
    $both = accountTaxCode($company, 'BOTH1', TaxAppliesTo::Both);

    // Income accounts: sales-applicable codes only.
    $incomeIds = Livewire::actingAs(actAsCompanyOwner($company))->test('pages::accounts.index', ['company' => $company])
        ->set('form_subtype', AccountSubtype::Income->value)
        ->instance()->taxCodeOptions->pluck('id');

    expect($incomeIds)->toContain($sale->id)
        ->toContain($both->id)
        ->not->toContain($purchase->id);

    // Expense accounts: purchase-applicable codes only.
    $expenseIds = Livewire::actingAs(actAsCompanyOwner($company))->test('pages::accounts.index', ['company' => $company])
        ->set('form_subtype', AccountSubtype::Expense->value)
        ->instance()->taxCodeOptions->pluck('id');

    expect($expenseIds)->toContain($purchase->id)
        ->toContain($both->id)
        ->not->toContain($sale->id);
});

it('rejects another company\'s tax code in the COA modal', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();

    // Created BEFORE current_company is bound — BelongsToCompany::creating()
    // would otherwise force the tax code onto the bound company.
    $foreign = accountTaxCode($other, 'FRGN1');

    app()->instance('current_company', $company);

    Livewire::actingAs(actAsCompanyOwner($company))->test('pages::accounts.index', ['company' => $company])
        ->call('openCreate')
        ->set('form_code', '69002')
        ->set('form_name', 'Supplies')
        ->set('form_subtype', AccountSubtype::Expense->value)
        ->set('form_default_tax_code_ids', [$foreign->id])
        ->call('save')
        ->assertHasErrors('form_default_tax_code_ids.0');
});

it('accepts a default tax code on API store and exposes it in the resource', function () {
    $company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Test');
    $h = ['Authorization' => "Bearer {$plain}"];

    $taxCode = accountTaxCode($company, 'API1');

    $id = $this->postJson('/api/v1/accounts', [
        'code' => '7811',
        'name' => 'Consulting Income',
        'subtype' => AccountSubtype::Income->value,
        'default_tax_code_id' => $taxCode->id,
    ], $h)
        ->assertStatus(201)
        ->assertJsonPath('data.default_tax_code_id', $taxCode->id)
        ->json('data.id');

    $this->getJson("/api/v1/accounts/{$id}", $h)
        ->assertStatus(200)
        ->assertJsonPath('data.default_tax_code_id', $taxCode->id);
});

it('accepts and clears a default tax code on API update', function () {
    $company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Test');
    $h = ['Authorization' => "Bearer {$plain}"];

    $taxCode = accountTaxCode($company, 'API2');

    $payload = [
        'code' => '7812',
        'name' => 'Service Income',
        'subtype' => AccountSubtype::Income->value,
    ];

    $id = $this->postJson('/api/v1/accounts', $payload, $h)
        ->assertStatus(201)
        ->assertJsonPath('data.default_tax_code_id', null)
        ->json('data.id');

    $this->patchJson("/api/v1/accounts/{$id}", $payload + ['default_tax_code_id' => $taxCode->id], $h)
        ->assertStatus(200)
        ->assertJsonPath('data.default_tax_code_id', $taxCode->id);

    $this->patchJson("/api/v1/accounts/{$id}", $payload + ['default_tax_code_id' => null], $h)
        ->assertStatus(200)
        ->assertJsonPath('data.default_tax_code_id', null);
});

it('rejects another company\'s tax code over the API with 422', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Test');
    $h = ['Authorization' => "Bearer {$plain}"];

    $foreign = accountTaxCode($other, 'FRGN2');

    $this->postJson('/api/v1/accounts', [
        'code' => '7813',
        'name' => 'Consulting Income',
        'subtype' => AccountSubtype::Income->value,
        'default_tax_code_id' => $foreign->id,
    ], $h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('default_tax_code_id');
});

it('stores, compacts, and clears two default tax codes via SaveAccount', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $gst = accountTaxCode($company, 'TPS1');
    $qst = accountTaxCode($company, 'TVQ1');
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->firstOrFail();

    $base = [
        'code' => $expense->code,
        'name' => $expense->name,
        'subtype' => $expense->subtype->value,
    ];

    app(SaveAccount::class)->handle($base + ['default_tax_code_id' => $gst->id, 'default_secondary_tax_code_id' => $qst->id], $expense);
    $expense->refresh();
    expect($expense->default_tax_code_id)->toBe($gst->id)
        ->and($expense->default_secondary_tax_code_id)->toBe($qst->id);

    // Keys absent: both are untouched.
    app(SaveAccount::class)->handle($base, $expense);
    $expense->refresh();
    expect($expense->default_tax_code_id)->toBe($gst->id)
        ->and($expense->default_secondary_tax_code_id)->toBe($qst->id);

    // Clearing the first moves the second up: never a second without a first.
    app(SaveAccount::class)->handle($base + ['default_tax_code_id' => null], $expense);
    $expense->refresh();
    expect($expense->default_tax_code_id)->toBe($qst->id)
        ->and($expense->default_secondary_tax_code_id)->toBeNull();

    // The same code twice is stored once.
    app(SaveAccount::class)->handle($base + ['default_tax_code_id' => $gst->id, 'default_secondary_tax_code_id' => $gst->id], $expense);
    $expense->refresh();
    expect($expense->default_tax_code_id)->toBe($gst->id)
        ->and($expense->default_secondary_tax_code_id)->toBeNull();

    app(SaveAccount::class)->handle($base + ['default_tax_code_id' => null, 'default_secondary_tax_code_id' => null], $expense);
    $expense->refresh();
    expect($expense->default_tax_code_id)->toBeNull()
        ->and($expense->default_secondary_tax_code_id)->toBeNull();
});

it('round-trips two default tax codes through the COA modal and reloads them on edit', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $gst = accountTaxCode($company, 'TPS2', TaxAppliesTo::PurchaseOnly);
    $qst = accountTaxCode($company, 'TVQ2', TaxAppliesTo::PurchaseOnly);

    $component = Livewire::actingAs(actAsCompanyOwner($company))->test('pages::accounts.index', ['company' => $company])
        ->call('openCreate')
        ->set('form_code', '69003')
        ->set('form_name', 'Employee Expenses')
        ->set('form_subtype', AccountSubtype::Expense->value)
        ->set('form_default_tax_code_ids', [$gst->id, $qst->id])
        ->call('save')
        ->assertHasNoErrors();

    $account = Account::query()->where('code', '69003')->firstOrFail();
    expect($account->default_tax_code_id)->toBe($gst->id)
        ->and($account->default_secondary_tax_code_id)->toBe($qst->id);

    $component->call('openEdit', $account->id)
        ->assertSet('form_default_tax_code_ids', [$gst->id, $qst->id]);
});

it('rejects a third or a repeated default tax code in the COA modal', function () {
    $company = Company::factory()->create();
    app()->instance('current_company', $company);

    $a = accountTaxCode($company, 'PTA', TaxAppliesTo::PurchaseOnly);
    $b = accountTaxCode($company, 'PTB', TaxAppliesTo::PurchaseOnly);
    $c = accountTaxCode($company, 'PTC', TaxAppliesTo::PurchaseOnly);

    $form = fn () => Livewire::actingAs(actAsCompanyOwner($company))->test('pages::accounts.index', ['company' => $company])
        ->call('openCreate')
        ->set('form_code', '69004')
        ->set('form_name', 'Travel')
        ->set('form_subtype', AccountSubtype::Expense->value);

    $form()->set('form_default_tax_code_ids', [$a->id, $b->id, $c->id])
        ->call('save')
        ->assertHasErrors('form_default_tax_code_ids');

    $form()->set('form_default_tax_code_ids', [$a->id, $a->id])
        ->call('save')
        ->assertHasErrors('form_default_tax_code_ids.0');

    expect(Account::query()->where('code', '69004')->exists())->toBeFalse();
});

it('accepts a second default tax code over the API and exposes it', function () {
    $company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Test');
    $h = ['Authorization' => "Bearer {$plain}"];

    $gst = accountTaxCode($company, 'API3');
    $qst = accountTaxCode($company, 'API4');

    $payload = [
        'code' => '7814',
        'name' => 'Meals',
        'subtype' => AccountSubtype::Expense->value,
    ];

    $id = $this->postJson('/api/v1/accounts', $payload + [
        'default_tax_code_id' => $gst->id,
        'default_secondary_tax_code_id' => $qst->id,
    ], $h)
        ->assertStatus(201)
        ->assertJsonPath('data.default_tax_code_id', $gst->id)
        ->assertJsonPath('data.default_secondary_tax_code_id', $qst->id)
        ->json('data.id');

    $this->getJson("/api/v1/accounts/{$id}", $h)
        ->assertStatus(200)
        ->assertJsonPath('data.default_secondary_tax_code_id', $qst->id);

    $this->patchJson("/api/v1/accounts/{$id}", $payload + ['default_secondary_tax_code_id' => null], $h)
        ->assertStatus(200)
        ->assertJsonPath('data.default_tax_code_id', $gst->id)
        ->assertJsonPath('data.default_secondary_tax_code_id', null);

    // The second code must differ from the first.
    $this->patchJson("/api/v1/accounts/{$id}", $payload + [
        'default_tax_code_id' => $gst->id,
        'default_secondary_tax_code_id' => $gst->id,
    ], $h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('default_secondary_tax_code_id');
});

it('rejects another company\'s second default tax code over the API with 422', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($company, 'Test');
    $h = ['Authorization' => "Bearer {$plain}"];

    $foreign = accountTaxCode($other, 'FRGN3');

    $this->postJson('/api/v1/accounts', [
        'code' => '7815',
        'name' => 'Meals',
        'subtype' => AccountSubtype::Expense->value,
        'default_secondary_tax_code_id' => $foreign->id,
    ], $h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('default_secondary_tax_code_id');
});
