<?php

use App\Enums\AccountSubtype;
use App\Enums\AssetStatus;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Company;
use App\Models\User;
use App\Services\Assets\DepreciationGenerator;
use App\Services\Posting\JournalPoster;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-05-24 12:00:00');

    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->fixedAssetAccount = Account::query()
        ->where('subtype', AccountSubtype::FixedAsset->value)
        ->where('name', 'Office Equipment')
        ->firstOrFail();
    $this->accumDep = Account::query()
        ->where('subtype', AccountSubtype::FixedAsset->value)
        ->where('name', 'Accumulated Depreciation')
        ->firstOrFail();
    $this->depExpense = Account::query()
        ->where('subtype', AccountSubtype::Expense->value)
        ->orderBy('code')
        ->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    CarbonImmutable::setTestNow();
});

it('persists the auto-depreciate toggle from the form', function () {
    Livewire::test('pages::assets.form', ['company' => $this->company])
        ->set('name', 'Delivery van')
        ->set('asset_account_id', $this->fixedAssetAccount->id)
        ->set('acquired_date', '2026-01-15')
        ->set('in_service_date', '2026-01-15')
        ->set('cost', '3600.00')
        ->set('useful_life_months', 36)
        ->set('accumulated_depreciation_account_id', $this->accumDep->id)
        ->set('depreciation_expense_account_id', $this->depExpense->id)
        ->set('auto_depreciate', true)
        ->call('save')
        ->assertHasNoErrors();

    $asset = Asset::query()->where('name', 'Delivery van')->firstOrFail();

    expect($asset->auto_depreciate)->toBeTrue();

    // ...and the edit form can switch it back off.
    Livewire::test('pages::assets.form', ['company' => $this->company, 'asset' => $asset])
        ->set('auto_depreciate', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($asset->fresh()->auto_depreciate)->toBeFalse();
});

it('rejects enabling auto-depreciation without its prerequisites', function () {
    Livewire::test('pages::assets.form', ['company' => $this->company])
        ->set('name', 'No prerequisites')
        ->set('asset_account_id', $this->fixedAssetAccount->id)
        ->set('acquired_date', '2026-01-15')
        ->set('cost', '100.00')
        ->set('auto_depreciate', true)
        ->call('save')
        ->assertHasErrors([
            'in_service_date',
            'useful_life_months',
            'accumulated_depreciation_account_id',
            'depreciation_expense_account_id',
        ]);

    expect(Asset::query()->count())->toBe(0);
});

it('renders the depreciation card with statuses and net book value', function () {
    $this->company->update(['lock_date' => '2026-01-31']);

    $asset = Asset::factory()->create([
        'asset_account_id' => $this->fixedAssetAccount->id,
        'accumulated_depreciation_account_id' => $this->accumDep->id,
        'depreciation_expense_account_id' => $this->depExpense->id,
        'in_service_date' => '2026-01-15',
        'cost_cents' => 360000,
        'salvage_value_cents' => 0,
        'useful_life_months' => 36,
        'auto_depreciate' => true,
    ]);

    // January is locked; February–April generate. Post February's draft so the
    // card shows Posted + Draft + Pending + Locked all at once.
    $created = app(DepreciationGenerator::class)
        ->generateDue($this->company, CarbonImmutable::parse('2026-05-24'));

    expect($created)->toHaveCount(3);

    app(JournalPoster::class)->post($created->first());

    Livewire::test('pages::assets.show', ['company' => $this->company, 'asset' => $asset->fresh()])
        ->assertSeeHtml('data-test="asset-depreciation-schedule"')
        ->assertSee('Auto-depreciation on')
        ->assertSee('Accumulated depreciation')
        ->assertSee('Net book value')
        ->assertSee('3,500.00') // 360000¢ cost − 10000¢ posted
        ->assertSee('Locked — record manually')
        ->assertSee('Posted')
        ->assertSee('Draft')
        ->assertSee('Pending');
});

/**
 * A historical asset: in service 2023-11-15, so with "today" at 2026-05-24 the
 * months November 2023 through April 2026 (30 of them) have already ended.
 */
function historicalAssetForm(object $test): Testable
{
    return Livewire::test('pages::assets.form', ['company' => $test->company])
        ->set('name', 'Carried-over truck')
        ->set('asset_account_id', $test->fixedAssetAccount->id)
        ->set('acquired_date', '2023-11-01')
        ->set('in_service_date', '2023-11-15')
        ->set('cost', '6000.00')
        ->set('useful_life_months', 60)
        ->set('accumulated_depreciation_account_id', $test->accumDep->id)
        ->set('depreciation_expense_account_id', $test->depExpense->id);
}

it('saves an asset placed in service years ago', function () {
    historicalAssetForm($this)
        ->call('save')
        ->assertHasNoErrors();

    $asset = Asset::query()->where('name', 'Carried-over truck')->firstOrFail();

    expect($asset->in_service_date->toDateString())->toBe('2023-11-15')
        ->and($asset->acquired_date->toDateString())->toBe('2023-11-01');
});

it('warns before drafting depreciation for months that have already ended', function () {
    historicalAssetForm($this)
        ->assertDontSeeHtml('data-test="asset-catch-up-warning"')
        ->set('auto_depreciate', true)
        ->assertSeeHtml('data-test="asset-catch-up-warning"')
        ->assertSee('draft 30 monthly depreciation entries')
        ->assertSee('November 2023');
});

it('leaves locked months out of the catch-up warning', function () {
    $this->company->forceFill(['lock_date' => '2025-12-31'])->save();

    historicalAssetForm($this)
        ->set('auto_depreciate', true)
        ->assertSee('draft 4 monthly depreciation entries')
        ->assertSee('January 2026');

    $this->company->forceFill(['lock_date' => '2026-04-30'])->save();

    historicalAssetForm($this)
        ->set('auto_depreciate', true)
        ->assertDontSeeHtml('data-test="asset-catch-up-warning"');
});

it('does not warn for an asset placed in service this month', function () {
    historicalAssetForm($this)
        ->set('in_service_date', '2026-05-10')
        ->set('auto_depreciate', true)
        ->assertDontSeeHtml('data-test="asset-catch-up-warning"');
});

it('predicts exactly the months the generator drafts', function () {
    historicalAssetForm($this)
        ->set('auto_depreciate', true)
        ->call('save')
        ->assertHasNoErrors();

    $asset = Asset::query()->where('name', 'Carried-over truck')->firstOrFail();
    $generator = app(DepreciationGenerator::class);
    $today = CarbonImmutable::parse('2026-05-24');

    $pending = $generator->pendingMonths($asset, $this->company, $today);
    $created = $generator->generateDue($this->company, $today);

    expect($pending)->toHaveCount(30)
        ->and($created)->toHaveCount(30)
        ->and($created->map(fn ($entry) => $entry->entry_date->toDateString())->all())
        ->toBe(array_map(fn (array $month) => $month['period']->endOfMonth()->toDateString(), $pending))
        ->and($generator->pendingMonths($asset->fresh(), $this->company, $today))->toBe([]);

    // Once drafted, the edit form no longer warns about those months.
    Livewire::test('pages::assets.form', ['company' => $this->company, 'asset' => $asset->fresh()])
        ->assertDontSeeHtml('data-test="asset-catch-up-warning"');
});

it('saves depreciation already recorded and never drafts it again', function () {
    historicalAssetForm($this)
        ->set('prior_depreciation', '2500.00')
        ->set('auto_depreciate', true)
        ->call('save')
        ->assertHasNoErrors();

    $asset = Asset::query()->where('name', 'Carried-over truck')->firstOrFail();

    expect($asset->prior_depreciation_cents)->toBe(250000);

    // 100.00 a month from November 2023: 2,500.00 covers the first 25 months,
    // so only December 2025 through April 2026 are drafted.
    $created = app(DepreciationGenerator::class)->generateDue($this->company, CarbonImmutable::parse('2026-05-24'));

    expect($created)->toHaveCount(5)
        ->and($created->first()->entry_date->toDateString())->toBe('2025-12-31');
});

it('refuses more depreciation already recorded than the cost less salvage', function () {
    historicalAssetForm($this)
        ->set('salvage_value', '1000.00')
        ->set('prior_depreciation', '5000.01')
        ->call('save')
        ->assertHasErrors(['prior_depreciation']);
});

it('shows a fully expensed asset as recorded before, with nothing left to book', function () {
    $asset = Asset::factory()->create([
        'asset_account_id' => $this->fixedAssetAccount->id,
        'in_service_date' => '2023-11-15',
        'cost_cents' => 35000,
        'salvage_value_cents' => 0,
        'prior_depreciation_cents' => 35000,
        'useful_life_months' => 60,
        'auto_depreciate' => false,
    ]);

    Livewire::test('pages::assets.show', ['company' => $this->company, 'asset' => $asset->fresh()])
        ->assertSeeHtml('data-test="asset-prior-depreciation"')
        ->assertSeeInOrder(['Accumulated depreciation', '350.00', 'Net book value', '0.00'])
        ->assertSee('Recorded before')
        ->assertDontSee('Pending')
        ->assertDontSee('Projected');
});

it('labels the schedule a projection when automatic depreciation is off', function () {
    $asset = Asset::factory()->create([
        'asset_account_id' => $this->fixedAssetAccount->id,
        'in_service_date' => '2023-11-15',
        'cost_cents' => 35000,
        'salvage_value_cents' => 0,
        'useful_life_months' => 60,
        'auto_depreciate' => false,
    ]);

    Livewire::test('pages::assets.show', ['company' => $this->company, 'asset' => $asset->fresh()])
        ->assertSee('this schedule is a projection')
        ->assertSee('Projected')
        ->assertDontSee('Pending');
});

it('shows the corrected schedule, and says what is left when no month can take it', function () {
    CarbonImmutable::setTestNow('2026-07-05 12:00:00');
    $asset = Asset::factory()->create([
        'in_service_date' => '2026-01-10', 'cost_cents' => 120000, 'salvage_value_cents' => 0, 'useful_life_months' => 12, 'auto_depreciate' => true,
        'accumulated_depreciation_account_id' => $this->accumDep->id, 'depreciation_expense_account_id' => $this->depExpense->id,
    ]);
    app(DepreciationGenerator::class)->generateDue($this->company, $this->company->currentDateTime()->startOfDay())
        ->each(fn ($entry) => app(JournalPoster::class)->post($entry));
    $page = fn () => Livewire::test('pages::assets.show', ['company' => $this->company, 'asset' => $asset->fresh()]);

    $page()->assertDontSeeHtml('data-test="asset-depreciation-gap"');

    $asset->update(['cost_cents' => 240000]);
    $data = $page()->assertDontSeeHtml('data-test="asset-depreciation-gap"')->instance()->depreciationData();
    expect(array_column($data['rows'], 'amount_cents'))->toBe([...array_fill(0, 6, 10000), ...array_fill(0, 6, 30000)])
        ->and(end($data['rows'])['cumulative_cents'])->toBe(240000)
        ->and($data['accumulated_cents'])->toBe(60000);

    // The life is over with the six months already posted.
    $asset->update(['useful_life_months' => 6]);
    $page()->assertSeeHtml('data-test="asset-depreciation-gap"')->assertSee('come to 1,800.00 less than');

    $asset->update(['useful_life_months' => 12, 'cost_cents' => 50000]);
    $page()->assertSee('is 100.00 more than');

    // A retired asset is written off by its disposal entry instead.
    $asset->update(['status' => AssetStatus::Disposed->value, 'disposed_at' => '2026-07-01']);
    $page()->assertDontSeeHtml('data-test="asset-depreciation-gap"');
});

it('says what is left when no month can take it, also when some months are in a closed period', function () {
    CarbonImmutable::setTestNow('2026-07-05 12:00:00');
    $this->company->update(['lock_date' => '2026-02-28']);
    $asset = Asset::factory()->create([
        'in_service_date' => '2026-01-10', 'cost_cents' => 120000, 'salvage_value_cents' => 0, 'useful_life_months' => 12, 'auto_depreciate' => true,
        'accumulated_depreciation_account_id' => $this->accumDep->id, 'depreciation_expense_account_id' => $this->depExpense->id,
    ]);
    app(DepreciationGenerator::class)->generateDue($this->company->fresh(), $this->company->currentDateTime()->startOfDay());
    $page = fn () => Livewire::test('pages::assets.show', ['company' => $this->company->fresh(), 'asset' => $asset->fresh()]);

    $page()->assertSee('Locked')->assertDontSeeHtml('data-test="asset-depreciation-gap"');

    // Two months to record by hand and four drafted, at 100.00 each: the life is over.
    $asset->update(['useful_life_months' => 6]);
    $page()->assertSeeHtml('data-test="asset-depreciation-gap"')->assertSee('come to 600.00 less than');
});
