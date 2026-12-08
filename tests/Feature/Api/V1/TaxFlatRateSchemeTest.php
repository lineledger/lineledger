<?php

use App\Enums\Country;
use App\Enums\FlatRateTreatment;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\TaxAgency;
use App\Models\TaxCode;
use App\Models\TaxReturn;

/*
|--------------------------------------------------------------------------
| UK VAT Flat Rate Scheme over /api/v1 (issue #323)
|--------------------------------------------------------------------------
|
| The scheme is set on the tax agency and reported on the tax return. The
| requests only check the shape; SaveTaxAgency and SaveTaxReturn (shared with
| the screens) own the rules. The issue's example runs through the file:
|
|   £10,000.00 + £2,000.00 VAT = £12,000.00 gross; at 16.5% the VAT owed is
|   £1,980.00.
|
*/

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::UnitedKingdom)->create([
        'name' => 'Flat Rate API Ltd',
        'address_region' => 'ENG',
    ]);
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Customer Ltd', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Supplier Ltd', 'is_vendor' => true]);
    $this->income = Account::query()->where('code', '4000')->firstOrFail();
    $this->expense = Account::query()->where('code', '6040')->firstOrFail();
    $this->vat = TaxCode::where('code', 'VAT')->firstOrFail();
    $this->agency = $this->vat->agency;
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/**
 * The agency's own name and payable account (an update is a full update),
 * plus whatever the test is sending.
 */
function frsApiAgencyPayload(array $overrides = []): array
{
    return array_merge([
        'name' => test()->agency->name,
        'payable_account_id' => test()->agency->payable_account_id,
    ], $overrides);
}

/**
 * @param  list<array{from: string, basis_points: int}>  $rates
 */
function frsApiScheme(array $rates = [['from' => '2025-04-01', 'basis_points' => 1650]], ?string $leftOn = null): array
{
    return ['rates' => $rates, 'left_on' => $leftOn];
}

function frsApiJoinScheme(): void
{
    test()->patchJson('/api/v1/tax-agencies/'.test()->agency->id, frsApiAgencyPayload([
        'flat_rate_scheme' => frsApiScheme(),
    ]), test()->h)->assertOk();
}

/**
 * Post a standard-rated invoice through the API.
 */
function frsApiInvoice(int $netPence, string $date = '2026-02-10'): void
{
    test()->postJson('/api/v1/invoices', [
        'contact_id' => test()->customer->id,
        'invoice_date' => $date,
        'lines' => [[
            'quantity' => '1',
            'unit_price_cents' => $netPence,
            'account_id' => test()->income->id,
            'tax_code_id' => test()->vat->id,
        ]],
    ], test()->h)->assertStatus(201);
}

/**
 * Post a standard-rated bill through the API and return the id of the line it
 * put on the VAT payable account — the id a return ticks as outside the scheme.
 */
function frsApiBillVatLineId(int $netPence, string $date = '2026-02-12'): int
{
    $entryId = test()->postJson('/api/v1/bills', [
        'contact_id' => test()->vendor->id,
        'bill_date' => $date,
        'lines' => [[
            'quantity' => '1',
            'unit_price_cents' => $netPence,
            'account_id' => test()->expense->id,
            'tax_code_id' => test()->vat->id,
        ]],
    ], test()->h)->assertStatus(201)->json('data.journal_entry_id');

    $lines = test()->getJson("/api/v1/journal-entries/{$entryId}", test()->h)->assertOk()->json('data.lines');

    return (int) collect($lines)->firstWhere('account_id', test()->agency->payable_account_id)['id'];
}

function frsApiReturnPayload(array $overrides = []): array
{
    return array_merge([
        'tax_agency_id' => test()->agency->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
    ], $overrides);
}

/*
|--------------------------------------------------------------------------
| The round trip
|--------------------------------------------------------------------------
*/

it('turns the scheme on, files a return with a purchase outside it, and reads the boxes back', function () {
    $agency = $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload([
        'flat_rate_scheme' => frsApiScheme(),
    ]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.flat_rate_scheme.rates', [['from' => '2025-04-01', 'basis_points' => 1650]])
        ->assertJsonPath('data.flat_rate_scheme.left_on', null);

    // Both accounts were found or created, and are not the payable account.
    $incomeAccountId = $agency->json('data.flat_rate_income_account_id');
    $expenseAccountId = $agency->json('data.flat_rate_expense_account_id');

    expect($incomeAccountId)->toBeInt()
        ->and($expenseAccountId)->toBeInt()
        ->and($incomeAccountId)->not->toBe($expenseAccountId)
        ->and([$incomeAccountId, $expenseAccountId])->not->toContain($this->agency->payable_account_id);

    $this->getJson("/api/v1/tax-agencies/{$this->agency->id}", $this->h)
        ->assertOk()
        ->assertJsonPath('data.flat_rate_scheme.rates.0.basis_points', 1650)
        ->assertJsonPath('data.flat_rate_income_account_id', $incomeAccountId)
        ->assertJsonPath('data.flat_rate_expense_account_id', $expenseAccountId);

    frsApiInvoice(1000000);                          // £10,000 + £2,000 VAT
    $capitalLine = frsApiBillVatLineId(500000);      // £5,000 + £1,000 VAT of capital goods
    frsApiBillVatLineId(100000, '2026-02-20');       // £1,000 + £200 VAT, not reclaimed

    // A draft already nets the scheme in, but freezes nothing.
    $id = $this->postJson('/api/v1/tax-returns', frsApiReturnPayload([
        'outside_scheme_journal_line_ids' => [$capitalLine],
    ]), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.outside_scheme_journal_line_ids', [$capitalLine])
        ->assertJsonPath('data.collected_cents', 200000)
        ->assertJsonPath('data.paid_cents', 120000)
        ->assertJsonPath('data.net_cents', 98000)
        ->assertJsonPath('data.vat_boxes', null)
        ->assertJsonPath('data.flat_rate', null)
        ->json('data.id');

    $filed = $this->postJson("/api/v1/tax-returns/{$id}/file", [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.status', 'filed')
        // The ledger's VAT, as on any return…
        ->assertJsonPath('data.collected_cents', 200000)
        ->assertJsonPath('data.paid_cents', 120000)
        // …and the net under the scheme: £1,980 flat rate VAT less the £1,000
        // reclaimed on the capital goods.
        ->assertJsonPath('data.net_cents', 98000)
        ->assertJsonPath('data.outside_scheme_journal_line_ids', [$capitalLine])
        ->assertJsonPath('data.reconciliation.return_flat_rate_cents', 18000)
        ->assertJsonPath('data.reconciliation.difference_cents', 0)
        ->assertJsonPath('data.vat_boxes', [
            'box1' => 198000,
            'box2' => 0,
            'box3' => 198000,
            'box4' => 100000,
            'box5' => 98000,
            'box6' => 1200000,
            'box7' => 500000,
            'box8' => 0,
            'box9' => 0,
        ])
        ->assertJsonPath('data.flat_rate.turnover_cents', 1200000)
        ->assertJsonPath('data.flat_rate.flat_rate_vat_cents', 198000)
        ->assertJsonPath('data.flat_rate.vat_charged_cents', 200000)
        ->assertJsonPath('data.flat_rate.input_vat_not_reclaimed_cents', 20000)
        ->assertJsonPath('data.flat_rate.outside_input_vat_cents', 100000)
        ->assertJsonPath('data.flat_rate.outside_net_purchases_cents', 500000)
        ->assertJsonPath('data.flat_rate.income_effect_cents', -2000)
        ->assertJsonPath('data.flat_rate.expense_effect_cents', 20000)
        ->assertJsonPath('data.flat_rate.effect_on_net_cents', 18000)
        ->assertJsonPath('data.flat_rate.sales_value_cents', 1200000)
        ->assertJsonPath('data.flat_rate.purchases_value_cents', 500000)
        ->assertJsonCount(1, 'data.flat_rate.segments')
        ->assertJsonPath('data.flat_rate.segments.0.from', '2026-01-01')
        ->assertJsonPath('data.flat_rate.segments.0.to', '2026-03-31')
        ->assertJsonPath('data.flat_rate.segments.0.basis_points', 1650);

    // Each snapshotted line says how the scheme treated it: the invoice and
    // the small bill in the scheme, the capital goods outside it.
    expect(collect($filed->json('data.lines'))->pluck('flat_rate_treatment', 'journal_line_id')->all())
        ->toHaveCount(3)
        ->toMatchArray([$capitalLine => 'outside'])
        ->and(collect($filed->json('data.lines'))->pluck('flat_rate_treatment')->countBy()->all())
        ->toBe(['in_scheme' => 2, 'outside' => 1]);

    // Filing posted the scheme's two legs in the return's own entry.
    $entryId = $filed->json('data.adjustment_journal_entry_id');
    expect($entryId)->toBeInt();

    $legs = collect($this->getJson("/api/v1/journal-entries/{$entryId}", $this->h)->assertOk()->json('data.lines'));

    expect($legs->firstWhere('account_id', $incomeAccountId))->toMatchArray(['debit_cents' => 0, 'credit_cents' => 2000])
        ->and($legs->firstWhere('account_id', $expenseAccountId))->toMatchArray(['debit_cents' => 20000, 'credit_cents' => 0]);

    // The frozen record reads back the same from show and from the list.
    $shown = $this->getJson("/api/v1/tax-returns/{$id}", $this->h)->assertOk();

    expect($shown->json('data.vat_boxes'))->toBe($filed->json('data.vat_boxes'))
        ->and($shown->json('data.flat_rate'))->toBe($filed->json('data.flat_rate'))
        ->and($shown->json('data.outside_scheme_journal_line_ids'))->toBe([$capitalLine]);

    $this->getJson('/api/v1/tax-returns', $this->h)
        ->assertOk()
        ->assertJsonPath('data.0.vat_boxes.box5', 98000)
        ->assertJsonPath('data.0.flat_rate.effect_on_net_cents', 18000);
});

it('creates an agency that is already on the scheme', function () {
    $response = $this->postJson('/api/v1/tax-agencies', [
        'name' => 'Isle of Man Customs and Excise',
        'payable_account_id' => $this->agency->payable_account_id,
        'flat_rate_scheme' => frsApiScheme([
            ['from' => '2026-04-01', 'basis_points' => 1650],
            ['from' => '2025-04-01', 'basis_points' => 1550],
        ]),
    ], $this->h)->assertStatus(201);

    // Rates come back oldest first, whatever order they were sent in.
    $response->assertJsonPath('data.flat_rate_scheme.rates', [
        ['from' => '2025-04-01', 'basis_points' => 1550],
        ['from' => '2026-04-01', 'basis_points' => 1650],
    ]);

    expect($response->json('data.flat_rate_income_account_id'))->toBeInt()
        ->and($response->json('data.flat_rate_expense_account_id'))->toBeInt();
});

/*
|--------------------------------------------------------------------------
| Changing and leaving the scheme
|--------------------------------------------------------------------------
*/

it('keeps the scheme when an update leaves it out, and turns it off on null', function () {
    frsApiJoinScheme();

    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload(['registration_number' => 'GB123456789']), $this->h)
        ->assertOk()
        ->assertJsonPath('data.registration_number', 'GB123456789')
        ->assertJsonPath('data.flat_rate_scheme.rates.0.basis_points', 1650);

    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload([
        'flat_rate_scheme' => frsApiScheme(leftOn: '2026-07-01'),
    ]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.flat_rate_scheme.left_on', '2026-07-01');

    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload([
        'flat_rate_scheme' => null,
        'flat_rate_income_account_id' => null,
        'flat_rate_expense_account_id' => null,
    ]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.flat_rate_scheme', null)
        ->assertJsonPath('data.flat_rate_income_account_id', null)
        ->assertJsonPath('data.flat_rate_expense_account_id', null);
});

it('takes the accounts the caller names', function () {
    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload([
        'flat_rate_scheme' => frsApiScheme(),
        'flat_rate_income_account_id' => $this->income->id,
        'flat_rate_expense_account_id' => $this->expense->id,
    ]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.flat_rate_income_account_id', $this->income->id)
        ->assertJsonPath('data.flat_rate_expense_account_id', $this->expense->id);
});

/*
|--------------------------------------------------------------------------
| What is refused
|--------------------------------------------------------------------------
*/

it('refuses the scheme for an agency of a company outside the UK', function () {
    $canadian = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($canadian, 'Canada');
    $h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $canadian);
    $agency = TaxCode::where('code', 'GST')->firstOrFail()->agency;
    $income = Account::query()->where('code', '4000')->firstOrFail();
    app()->forgetInstance('current_company');

    $payload = ['name' => $agency->name, 'payable_account_id' => $agency->payable_account_id];

    $this->patchJson("/api/v1/tax-agencies/{$agency->id}", $payload + ['flat_rate_scheme' => frsApiScheme()], $h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('flat_rate_scheme');

    // An account alone is refused too…
    $this->patchJson("/api/v1/tax-agencies/{$agency->id}", $payload + ['flat_rate_income_account_id' => $income->id], $h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('flat_rate_scheme');

    // …and so is a new agency, which is not created.
    $this->postJson('/api/v1/tax-agencies', ['name' => 'Flat Rate Canada'] + $payload + ['flat_rate_scheme' => frsApiScheme()], $h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('flat_rate_scheme');

    $saved = TaxAgency::withoutGlobalScopes()->where('company_id', $canadian->id)->get();

    expect($saved->pluck('name')->all())->not->toContain('Flat Rate Canada')
        ->and($saved->firstWhere('id', $agency->id)->flat_rate_scheme)->toBeNull()
        ->and($saved->firstWhere('id', $agency->id)->flat_rate_income_account_id)->toBeNull();

    // Blank keys from a client that always sends them are harmless.
    $this->patchJson("/api/v1/tax-agencies/{$agency->id}", $payload + ['flat_rate_scheme' => null], $h)
        ->assertOk()
        ->assertJsonPath('data.flat_rate_scheme', null);
});

it('checks the shape of the scheme before the action sees it', function (array $scheme, string $errorKey) {
    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload(['flat_rate_scheme' => $scheme]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors($errorKey);

    expect(TaxAgency::withoutGlobalScopes()->findOrFail($this->agency->id)->flat_rate_scheme)->toBeNull();
})->with([
    'no rates key (a typo must not turn the scheme off)' => [['rate' => [['from' => '2026-04-01', 'basis_points' => 1650]]], 'flat_rate_scheme.rates'],
    'an empty rates list' => [['rates' => []], 'flat_rate_scheme.rates'],
    'rates that are not a list' => [['rates' => 'sixteen and a half'], 'flat_rate_scheme.rates'],
    'a date in another format' => [['rates' => [['from' => '01/04/2026', 'basis_points' => 1650]]], 'flat_rate_scheme.rates.0.from'],
    'a rate without a date' => [['rates' => [['basis_points' => 1650]]], 'flat_rate_scheme.rates.0.from'],
    'a rate that is not whole basis points' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 16.5]]], 'flat_rate_scheme.rates.0.basis_points'],
    'a leaving date in another format' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]], 'left_on' => 'next year'], 'flat_rate_scheme.left_on'],
]);

it('answers 422 with the action’s own rules', function (array $scheme, string $errorKey) {
    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload(['flat_rate_scheme' => $scheme]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors($errorKey);

    expect(TaxAgency::withoutGlobalScopes()->findOrFail($this->agency->id)->flat_rate_scheme)->toBeNull();
})->with([
    'a rate of 100%' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 10000]]], 'flat_rate_scheme.rates.0.basis_points'],
    'a rate of zero' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 0]]], 'flat_rate_scheme.rates.0.basis_points'],
    'two rates from one date' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 1550], ['from' => '2026-04-01', 'basis_points' => 1650]]], 'flat_rate_scheme.rates.1.from'],
    'leaving before the last rate starts' => [['rates' => [['from' => '2026-04-01', 'basis_points' => 1650]], 'left_on' => '2026-04-01'], 'flat_rate_scheme.left_on'],
]);

it('refuses an account that is another company’s, or the agency’s payable account', function () {
    $other = Company::factory()->forCountry(Country::UnitedKingdom)->create(['address_region' => 'ENG']);
    $foreignAccountId = Account::withoutGlobalScopes()->where('company_id', $other->id)->where('code', '4000')->value('id');

    // Another organization's account never reaches the action.
    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload([
        'flat_rate_scheme' => frsApiScheme(),
        'flat_rate_income_account_id' => $foreignAccountId,
    ]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('flat_rate_income_account_id');

    // The payable account is this organization's, so the action refuses it.
    $this->patchJson("/api/v1/tax-agencies/{$this->agency->id}", frsApiAgencyPayload([
        'flat_rate_scheme' => frsApiScheme(),
        'flat_rate_expense_account_id' => $this->agency->payable_account_id,
    ]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('flat_rate_expense_account_id');

    expect(TaxAgency::withoutGlobalScopes()->findOrFail($this->agency->id)->flat_rate_scheme)->toBeNull();
});

it('refuses to move the payable account onto a scheme account, with or without the scheme in the request', function () {
    frsApiJoinScheme();

    $agency = TaxAgency::withoutGlobalScopes()->findOrFail($this->agency->id);
    $incomeAccountId = (int) $agency->flat_rate_income_account_id;

    // No scheme key at all: filing would post a wash on the one account.
    $this->patchJson("/api/v1/tax-agencies/{$agency->id}", [
        'name' => $agency->name,
        'payable_account_id' => $incomeAccountId,
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('payable_account_id');

    $this->patchJson("/api/v1/tax-agencies/{$agency->id}", [
        'name' => $agency->name,
        'payable_account_id' => $incomeAccountId,
        'flat_rate_income_account_id' => $incomeAccountId,
    ], $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('flat_rate_income_account_id');

    expect(TaxAgency::withoutGlobalScopes()->findOrFail($agency->id)->payable_account_id)->toBe($this->agency->payable_account_id);
});

/*
|--------------------------------------------------------------------------
| The ticks on a return
|--------------------------------------------------------------------------
*/

it('keeps the lines outside the scheme when an update omits them, and clears them on an empty list', function () {
    frsApiJoinScheme();
    frsApiInvoice(1000000);
    $line = frsApiBillVatLineId(500000);

    $id = $this->postJson('/api/v1/tax-returns', frsApiReturnPayload([
        'outside_scheme_journal_line_ids' => [$line, $line],
    ]), $this->h)
        ->assertStatus(201)
        // De-duplicated by the action. £1,980 flat rate VAT less £1,000 reclaimed.
        ->assertJsonPath('data.outside_scheme_journal_line_ids', [$line])
        ->assertJsonPath('data.net_cents', 98000)
        ->json('data.id');

    $this->patchJson("/api/v1/tax-returns/{$id}", frsApiReturnPayload(['notes' => 'Reviewed']), $this->h)
        ->assertOk()
        ->assertJsonPath('data.notes', 'Reviewed')
        ->assertJsonPath('data.outside_scheme_journal_line_ids', [$line])
        ->assertJsonPath('data.net_cents', 98000);

    // Back in the scheme, the £1,000 is no longer reclaimed.
    $this->patchJson("/api/v1/tax-returns/{$id}", frsApiReturnPayload(['outside_scheme_journal_line_ids' => []]), $this->h)
        ->assertOk()
        ->assertJsonPath('data.outside_scheme_journal_line_ids', [])
        ->assertJsonPath('data.net_cents', 198000);

    $this->patchJson("/api/v1/tax-returns/{$id}", frsApiReturnPayload(['outside_scheme_journal_line_ids' => ['twelve']]), $this->h)
        ->assertStatus(422)
        ->assertJsonValidationErrors('outside_scheme_journal_line_ids.0');
});

/*
|--------------------------------------------------------------------------
| Not on the scheme: nothing changes
|--------------------------------------------------------------------------
*/

it('reports a UK return that is not under the scheme as it always has', function () {
    frsApiInvoice(1000000);
    $billLine = frsApiBillVatLineId(100000);

    $this->getJson("/api/v1/tax-agencies/{$this->agency->id}", $this->h)
        ->assertOk()
        ->assertJsonPath('data.flat_rate_scheme', null)
        ->assertJsonPath('data.flat_rate_income_account_id', null)
        ->assertJsonPath('data.flat_rate_expense_account_id', null);

    // A tick means nothing without the scheme: the input VAT is reclaimed anyway.
    $id = $this->postJson('/api/v1/tax-returns', frsApiReturnPayload([
        'outside_scheme_journal_line_ids' => [$billLine],
    ]), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.net_cents', 180000)
        ->json('data.id');

    $filed = $this->postJson("/api/v1/tax-returns/{$id}/file", [], $this->h)
        ->assertOk()
        ->assertJsonPath('data.collected_cents', 200000)
        ->assertJsonPath('data.paid_cents', 20000)
        ->assertJsonPath('data.net_cents', 180000)
        ->assertJsonPath('data.adjustment_journal_entry_id', null)
        ->assertJsonPath('data.flat_rate', null)
        ->assertJsonPath('data.vat_boxes.box1', 200000)
        ->assertJsonPath('data.vat_boxes.box4', 20000)
        ->assertJsonPath('data.vat_boxes.box5', 180000)
        ->assertJsonPath('data.vat_boxes.box6', 1000000)
        ->assertJsonPath('data.vat_boxes.box7', 100000);

    expect($filed->json('data.reconciliation'))->not->toHaveKey('return_flat_rate_cents');
});

it('leaves a Canadian return without boxes or a flat rate record', function () {
    $canadian = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($canadian, 'Canada');
    $h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $canadian);
    $agencyId = TaxCode::where('code', 'GST')->firstOrFail()->agency_id;
    app()->forgetInstance('current_company');

    $id = $this->postJson('/api/v1/tax-returns', [
        'tax_agency_id' => $agencyId,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
    ], $h)
        ->assertStatus(201)
        ->assertJsonPath('data.outside_scheme_journal_line_ids', [])
        ->json('data.id');

    $this->postJson("/api/v1/tax-returns/{$id}/file", [], $h)
        ->assertOk()
        ->assertJsonPath('data.status', 'filed')
        ->assertJsonPath('data.vat_boxes', null)
        ->assertJsonPath('data.flat_rate', null)
        ->assertJsonPath('data.outside_scheme_journal_line_ids', []);

    expect(TaxReturn::withoutGlobalScopes()->findOrFail($id)->flat_rate)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| The spec
|--------------------------------------------------------------------------
*/

it('documents the scheme in the OpenAPI spec', function () {
    $schemas = $this->getJson('/api/v1/openapi.json')->assertOk()->json('components.schemas');

    expect($schemas['TaxAgency']['properties'])->toHaveKeys(['flat_rate_scheme', 'flat_rate_income_account_id', 'flat_rate_expense_account_id'])
        ->and($schemas['TaxAgencyInput']['properties'])->toHaveKeys(['flat_rate_scheme', 'flat_rate_income_account_id', 'flat_rate_expense_account_id'])
        // Still optional: an agency that never uses the scheme sends none of it.
        ->and($schemas['TaxAgencyInput']['required'])->toBe(['name', 'payable_account_id'])
        ->and($schemas['FlatRateScheme']['properties'])->toHaveKeys(['rates', 'left_on'])
        ->and($schemas['FlatRateScheme']['properties']['rates']['items']['properties']['basis_points'])->toMatchArray(['minimum' => 1, 'maximum' => 9999])
        ->and($schemas['TaxReturn']['properties'])->toHaveKeys(['outside_scheme_journal_line_ids', 'vat_boxes', 'flat_rate'])
        ->and($schemas['TaxReturn']['properties']['lines']['items']['properties']['flat_rate_treatment']['enum'])
        ->toBe([...array_column(FlatRateTreatment::cases(), 'value'), null])
        ->and($schemas['TaxReturn']['properties']['reconciliation']['properties'])->toHaveKey('return_flat_rate_cents')
        ->and($schemas['TaxReturnInput']['properties'])->toHaveKey('outside_scheme_journal_line_ids')
        ->and(array_keys($schemas['VatReturnBoxes']['properties']))->toBe(['box1', 'box2', 'box3', 'box4', 'box5', 'box6', 'box7', 'box8', 'box9']);

    // The frozen record's documented keys are the ones the resource returns.
    frsApiJoinScheme();
    frsApiInvoice(1000000);
    $id = $this->postJson('/api/v1/tax-returns', frsApiReturnPayload(), $this->h)->json('data.id');
    $flatRate = $this->postJson("/api/v1/tax-returns/{$id}/file", [], $this->h)->assertOk()->json('data.flat_rate');

    expect(array_keys($schemas['FlatRateFigures']['properties']))->toEqualCanonicalizing(array_keys($flatRate))
        ->and(array_keys($schemas['FlatRateFigures']['properties']['segments']['items']['properties']))->toEqualCanonicalizing(array_keys($flatRate['segments'][0]));
});
