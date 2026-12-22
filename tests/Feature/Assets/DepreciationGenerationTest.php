<?php

use App\Enums\AccountSubtype;
use App\Enums\AssetStatus;
use App\Exceptions\Deletion\DeletionBlockedException;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetDepreciationEntry;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Assets\DepreciationGenerator;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\JournalPoster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Livewire;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-05-24 12:00:00');

    $this->company = Company::factory()->create(['timezone' => 'UTC']);
    app()->instance('current_company', $this->company);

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

function makeDepreciableAsset(array $overrides = []): Asset
{
    // 360000¢ over 36 months → an even 10000¢ per month.
    return Asset::factory()->create(array_merge([
        'in_service_date' => '2026-04-10',
        'cost_cents' => 360000,
        'salvage_value_cents' => 0,
        'useful_life_months' => 36,
        'auto_depreciate' => true,
        'accumulated_depreciation_account_id' => test()->accumDep->id,
        'depreciation_expense_account_id' => test()->depExpense->id,
    ], $overrides));
}

/**
 * @return Collection<int, JournalEntry>
 */
function runDepreciation(): Collection
{
    return app(DepreciationGenerator::class)
        ->generateDue(test()->company, test()->company->currentDateTime()->startOfDay());
}

it('generates one balanced draft journal entry per completed month, never posting', function () {
    $asset = makeDepreciableAsset(); // in service April → only April has ended by May 24.

    $created = runDepreciation();

    expect($created)->toHaveCount(1);

    $entry = $created->first()->load('lines');

    expect($entry->is_posted)->toBeFalse()
        ->and($entry->source_type)->toBeNull()
        ->and($entry->entry_date->toDateString())->toBe('2026-04-30')
        ->and($entry->memo)->toBe('Monthly depreciation — April 2026')
        ->and($entry->isBalanced())->toBeTrue()
        ->and($entry->lines)->toHaveCount(2);

    $debit = $entry->lines->firstWhere('debit_cents', '>', 0);
    $credit = $entry->lines->firstWhere('credit_cents', '>', 0);

    expect($debit->account_id)->toBe($this->depExpense->id)
        ->and((int) $debit->debit_cents)->toBe(10000)
        ->and($debit->memo)->toBe($asset->asset_no.' — '.$asset->name)
        ->and($credit->account_id)->toBe($this->accumDep->id)
        ->and((int) $credit->credit_cents)->toBe(10000)
        ->and($credit->memo)->toBe($asset->asset_no.' — '.$asset->name);

    $pivots = AssetDepreciationEntry::query()->where('asset_id', $asset->id)->get();

    expect($pivots)->toHaveCount(1)
        ->and($pivots->first()->period->toDateString())->toBe('2026-04-01')
        ->and($pivots->first()->amount_cents)->toBe(10000)
        ->and($pivots->first()->journal_entry_id)->toBe($entry->id);
});

it('catches up every completed month since the in-service date', function () {
    makeDepreciableAsset(['in_service_date' => '2026-02-01']);

    $created = runDepreciation();

    expect($created)->toHaveCount(3)
        ->and($created->map(fn (JournalEntry $e) => $e->entry_date->toDateString())->all())
        ->toBe(['2026-02-28', '2026-03-31', '2026-04-30']);
});

it('excludes the current, incomplete month', function () {
    makeDepreciableAsset(['in_service_date' => '2026-05-01']);

    expect(runDepreciation())->toHaveCount(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(AssetDepreciationEntry::query()->count())->toBe(0);
});

it('is idempotent — a second run generates nothing new', function () {
    makeDepreciableAsset(['in_service_date' => '2026-02-01']);

    expect(runDepreciation())->toHaveCount(3);
    expect(runDepreciation())->toHaveCount(0);

    expect(JournalEntry::query()->count())->toBe(3)
        ->and(AssetDepreciationEntry::query()->count())->toBe(3);
});

it('permanently skips months ending on or before the lock date', function () {
    $this->company->update(['lock_date' => '2026-02-28']);
    makeDepreciableAsset(['in_service_date' => '2026-01-15']);

    $created = runDepreciation();

    expect($created)->toHaveCount(2)
        ->and($created->map(fn (JournalEntry $e) => $e->entry_date->toDateString())->all())
        ->toBe(['2026-03-31', '2026-04-30']);

    // Locked months get no pivot rows and never come back.
    expect(AssetDepreciationEntry::query()->orderBy('period')->get()
        ->map(fn (AssetDepreciationEntry $row) => $row->period->toDateString())->all())
        ->toBe(['2026-03-01', '2026-04-01']);
    expect(runDepreciation())->toHaveCount(0);
});

it('stops generating from the disposal month onward', function () {
    makeDepreciableAsset([
        'in_service_date' => '2026-01-15',
        'status' => AssetStatus::Disposed->value,
        'disposed_at' => '2026-03-10',
    ]);

    $created = runDepreciation();

    expect($created)->toHaveCount(2)
        ->and($created->map(fn (JournalEntry $e) => $e->entry_date->toDateString())->all())
        ->toBe(['2026-01-31', '2026-02-28']);
});

it('regenerates a month after its draft entry is deleted', function () {
    makeDepreciableAsset();
    $entry = runDepreciation()->first();

    $entry->lines()->delete();
    $entry->delete();

    // The pivot rows cascade away with the entry, re-opening the month.
    expect(AssetDepreciationEntry::query()->count())->toBe(0);

    $regenerated = runDepreciation();

    expect($regenerated)->toHaveCount(1)
        ->and($regenerated->first()->entry_date->toDateString())->toBe('2026-04-30');
    expect(AssetDepreciationEntry::query()->count())->toBe(1);
});

it('does not regenerate a voided month', function () {
    makeDepreciableAsset();
    $entry = runDepreciation()->first();

    $poster = app(JournalPoster::class);
    $entry = $poster->post($entry);
    $poster->void($entry);

    expect($entry->fresh()->isVoided())->toBeTrue()
        ->and(AssetDepreciationEntry::query()->count())->toBe(1);

    $countBefore = JournalEntry::query()->count(); // original + reversal

    expect(runDepreciation())->toHaveCount(0)
        ->and(JournalEntry::query()->count())->toBe($countBefore);
});

it('generates nothing when auto_depreciate is off', function () {
    makeDepreciableAsset(['auto_depreciate' => false]);

    expect(runDepreciation())->toHaveCount(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('bundles multiple assets due in the same month into one entry', function () {
    makeDepreciableAsset();
    makeDepreciableAsset(['in_service_date' => '2026-04-20', 'cost_cents' => 180000]); // 5000¢/month

    $created = runDepreciation();

    expect($created)->toHaveCount(1);

    $entry = $created->first()->load('lines');

    expect($entry->lines)->toHaveCount(4)
        ->and($entry->totalDebitsCents())->toBe(15000)
        ->and($entry->isBalanced())->toBeTrue();

    expect(AssetDepreciationEntry::query()->where('journal_entry_id', $entry->id)->count())->toBe(2);
});

it('generates via the artisan command with --sync', function () {
    makeDepreciableAsset();

    $this->artisan('depreciation:generate', ['company' => $this->company->id, '--sync' => true])
        ->assertExitCode(0);

    expect(JournalEntry::query()->where('memo', 'Monthly depreciation — April 2026')->count())->toBe(1);
});

/** Drafts (and optionally posts) January to June of a 1,200.00 asset in service January 2026. */
function halfDepreciatedAsset(bool $post = true, array $overrides = []): Asset
{
    CarbonImmutable::setTestNow('2026-07-05 12:00:00');
    $asset = makeDepreciableAsset(['in_service_date' => '2026-01-10', 'cost_cents' => 120000, 'useful_life_months' => 12, ...$overrides]);

    foreach (runDepreciation() as $entry) {
        if ($post) {
            app(JournalPoster::class)->post($entry);
        }
    }

    return $asset;
}

/** @return array<string, int> cents by 'Y-m', for the months that are not voided */
function bookedDepreciation(Asset $asset): array
{
    return $asset->depreciationEntries()->with('journalEntry')->orderBy('period')->get()
        ->reject(fn (AssetDepreciationEntry $row): bool => $row->journalEntry->isVoided())
        ->mapWithKeys(fn (AssetDepreciationEntry $row): array => [$row->period->format('Y-m') => (int) $row->amount_cents])->all();
}

it('depreciates a corrected asset to exactly its depreciable amount, leaving posted entries alone', function (array $correction, int $total) {
    $asset = halfDepreciatedAsset();
    $posted = JournalEntry::query()->with('lines')->orderBy('id')->get()->toArray();

    $asset->update($correction);

    // Month by month, as the nightly run does it.
    foreach (range(8, 20) as $month) {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 1, 5, 12)->addMonths($month - 1));
        runDepreciation()->each(fn (JournalEntry $entry) => app(JournalPoster::class)->post($entry));
    }

    expect(array_sum(bookedDepreciation($asset)))->toBe($total)
        ->and($this->accumDep->fresh()->balance_cents)->toBe(-$total)
        ->and(JournalEntry::query()->with('lines')->orderBy('id')->limit(6)->get()->toArray())->toEqual($posted)
        ->and(runDepreciation())->toHaveCount(0);
})->with([
    'a higher cost' => [['cost_cents' => 240000], 240000],
    'a lower cost' => [['cost_cents' => 100001], 100001],
    'a salvage value' => [['salvage_value_cents' => 20000], 100000],
    'a longer life' => [['useful_life_months' => 18], 120000],
    'a shorter life' => [['useful_life_months' => 9], 120000],
]);

it('gives the same amounts whether the remaining months are drafted one by one or all at once', function () {
    $nightly = halfDepreciatedAsset(overrides: ['name' => 'Nightly']);
    $nightly->update(['cost_cents' => 250003]);

    foreach (range(8, 13) as $month) {
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 1, 5, 12)->addMonths($month - 1));
        runDepreciation();
    }

    CarbonImmutable::setTestNow('2026-07-05 12:00:00');
    $atOnce = halfDepreciatedAsset(overrides: ['name' => 'At once']);
    $atOnce->update(['cost_cents' => 250003]);
    CarbonImmutable::setTestNow('2027-01-05 12:00:00');
    runDepreciation();

    expect(bookedDepreciation($atOnce))->toBe(bookedDepreciation($nightly))
        ->and(array_sum(bookedDepreciation($atOnce)))->toBe(250003);
});

it('keeps depreciation recorded before the asset was added out of what it spreads', function () {
    // 600.00 recorded elsewhere covers January to June; July is the first month drafted.
    $asset = halfDepreciatedAsset(overrides: ['prior_depreciation_cents' => 60000]);
    expect(bookedDepreciation($asset))->toBe([]);

    CarbonImmutable::setTestNow('2026-08-05 12:00:00');
    runDepreciation();
    $asset->update(['cost_cents' => 170000]);
    CarbonImmutable::setTestNow('2027-01-05 12:00:00');
    runDepreciation();

    expect(bookedDepreciation($asset))->toBe([
        '2026-07' => 10000, '2026-08' => 20000, '2026-09' => 20000, '2026-10' => 20000, '2026-11' => 20000, '2026-12' => 20000,
    ])->and(array_sum(bookedDepreciation($asset)) + 60000)->toBe(170000);
});

it('spreads a correction over the whole remaining life of a disposed asset, and still stops at its disposal', function () {
    $asset = halfDepreciatedAsset();
    $asset->update(['cost_cents' => 240000, 'status' => AssetStatus::Disposed->value, 'disposed_at' => '2026-09-10']);
    CarbonImmutable::setTestNow('2027-01-05 12:00:00');
    runDepreciation();

    expect(array_slice(bookedDepreciation($asset), 6))->toBe(['2026-07' => 30000, '2026-08' => 30000]);
});

it('drafts nothing more once a corrected asset is depreciated in full', function () {
    $asset = halfDepreciatedAsset();
    $asset->update(['cost_cents' => 50000]);
    CarbonImmutable::setTestNow('2027-01-05 12:00:00');

    expect(runDepreciation())->toHaveCount(0)
        ->and(array_sum(bookedDepreciation($asset)))->toBe(60000);
});

it('leaves room for the closed months it told people to record by hand when an asset with prior depreciation is corrected', function () {
    CarbonImmutable::setTestNow('2026-07-05 12:00:00');
    $this->company->update(['lock_date' => '2026-04-30']);
    $asset = makeDepreciableAsset(['in_service_date' => '2026-01-10', 'cost_cents' => 120000, 'useful_life_months' => 12, 'prior_depreciation_cents' => 20000]);
    runDepreciation();
    expect(bookedDepreciation($asset))->toBe(['2026-05' => 10000, '2026-06' => 10000]);

    $asset->update(['cost_cents' => 120012]);
    CarbonImmutable::setTestNow('2027-01-05 12:00:00');
    runDepreciation();

    // 200.00 recorded elsewhere, and March and April by hand at 100.00 each.
    expect(array_slice(bookedDepreciation($asset), 2))->toBe(array_fill_keys(['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'], 10002))
        ->and(20000 + 20000 + array_sum(bookedDepreciation($asset)))->toBe(120012);
});

it('drafts nothing for a deleted asset', function () {
    $deleted = makeDepreciableAsset(['name' => 'Sold van']);
    $kept = makeDepreciableAsset(['name' => 'Kept van']);
    $deleted->delete();

    $entries = runDepreciation();

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->lines->pluck('memo')->unique()->values()->all())->toBe([$kept->asset_no.' — Kept van'])
        ->and($deleted->depreciationEntries()->count())->toBe(0);
});

it('drafts a month only once it has ended on the organization\'s own calendar', function (string $timezone) {
    $this->company->update(['timezone' => $timezone]);
    makeDepreciableAsset(['in_service_date' => '2026-05-10']);

    foreach (['2026-05-31 00:30' => 0, '2026-05-31 23:30' => 0, '2026-06-01 00:30' => 1] as $localTime => $drafts) {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($localTime, $timezone));
        expect(runDepreciation())->toHaveCount($drafts, "{$localTime} in {$timezone}");
    }
})->with(['America/Vancouver', 'America/St_Johns', 'UTC', 'Europe/London', 'Pacific/Auckland']);

it('deletes a depreciation draft from the journal page, and drafts the month again', function () {
    $owner = actAsCompanyOwner($this->company);
    $asset = makeDepreciableAsset();
    $entry = runDepreciation()->sole();

    $page = Livewire::actingAs($owner)
        ->test('pages::journal.show', ['company' => $this->company, 'entry' => $entry->fresh()])
        ->call('prepareDelete')
        ->assertSet('deletionPreview.blockers', []);

    expect($page->get('deletionPreview.warnings'))->toHaveCount(1)
        ->and($page->get('deletionPreview.warnings')[0])->toContain('nightly run');

    $page->call('confirmDelete')->assertRedirect();

    expect(JournalEntry::query()->whereKey($entry->id)->exists())->toBeFalse()
        ->and(AssetDepreciationEntry::query()->count())->toBe(0)
        ->and(runDepreciation())->toHaveCount(1);

    // Nothing drafts it again once the asset stops depreciating by itself.
    $asset->update(['auto_depreciate' => false]);
    $second = AssetDepreciationEntry::query()->sole()->journalEntry;

    expect(app(TransactionDeleter::class)->preview($second)->toArray()['warnings'])->toBe([]);
});

it('refuses to delete posted or voided depreciation, and says to void a posted one', function () {
    actAsCompanyOwner($this->company);
    makeDepreciableAsset();
    $entry = app(JournalPoster::class)->post(runDepreciation()->sole());
    $deleter = app(TransactionDeleter::class);

    expect(fn () => $deleter->delete($entry->fresh()))->toThrow(DeletionBlockedException::class)
        ->and($deleter->preview($entry->fresh())->toArray()['blockers'][0]['message'])->toContain('Void it instead');

    app(JournalPoster::class)->void($entry->fresh());

    expect(fn () => $deleter->delete($entry->fresh()))->toThrow(DeletionBlockedException::class)
        ->and(AssetDepreciationEntry::query()->count())->toBe(1);
});
