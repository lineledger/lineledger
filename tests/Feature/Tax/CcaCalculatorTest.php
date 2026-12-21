<?php

use App\Enums\AssetStatus;
use App\Enums\CcaClass;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CcaPool;
use App\Models\Company;
use App\Services\Tax\CcaCalculator;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function ccaRow(array $schedule, string $class): ?array
{
    return collect($schedule['rows'])->firstWhere('class', $class);
}

function addAsset(Company $company, CcaClass $class, int $costCents, string $inService, ?string $acquired = null): void
{
    $category = AssetCategory::factory()->for($company)->create(['cca_class' => $class->value]);
    Asset::factory()->for($company)->create([
        'asset_category_id' => $category->id,
        'cost_cents' => $costCents,
        'acquired_date' => $acquired ?? $inService,
        'in_service_date' => $inService,
        'status' => AssetStatus::InService->value,
    ]);
}

it('applies the half-year rule to additions from before the incentive', function () {
    addAsset($this->company, CcaClass::Class8, 1_000_00, '2018-11-20'); // $1,000 Class 8 (20%)

    $row = ccaRow(app(CcaCalculator::class)->schedule($this->company, 2018), '8');

    // base 1000, half-year base 500, CCA = 500 * 20% = 100; closing = 1000 - 100 = 900.
    expect($row['cca_cents'])->toBe(100_00)
        ->and($row['base_cents'])->toBe(500_00)
        ->and($row['closing_cents'])->toBe(900_00);
});

it('claims the full rate on opening UCC with no half-year reduction', function () {
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => 1_000_00]);

    $row = ccaRow(app(CcaCalculator::class)->schedule($this->company, 2026), '8');

    // No additions → CCA = 1000 * 20% = 200; closing = 800.
    expect($row['cca_cents'])->toBe(200_00)
        ->and($row['closing_cents'])->toBe(800_00);
});

it('combines opening UCC and additions with the half-year rule', function () {
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2017, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => 500_00]);
    addAsset($this->company, CcaClass::Class8, 1_000_00, '2017-06-01');

    $row = ccaRow(app(CcaCalculator::class)->schedule($this->company, 2017), '8');

    // base 1500, half-year base 1500-500 = 1000, CCA = 1000 * 20% = 200; closing 1300.
    expect($row['opening_cents'])->toBe(500_00)
        ->and($row['additions_cents'])->toBe(1_000_00)
        ->and($row['cca_cents'])->toBe(200_00)
        ->and($row['closing_cents'])->toBe(1_300_00);
});

it('combines opening UCC and additions under the reaccelerated incentive', function () {
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => 500_00]);
    addAsset($this->company, CcaClass::Class8, 1_000_00, '2026-06-01');

    $row = ccaRow(app(CcaCalculator::class)->schedule($this->company, 2026), '8');

    // 500 + 1000 + half of 1000 = 2000; CCA = 2000 * 20% = 400; closing 1500 - 400 = 1100.
    expect($row['base_cents'])->toBe(2_000_00)
        ->and($row['cca_cents'])->toBe(400_00)
        ->and($row['closing_cents'])->toBe(1_100_00);
});

it('uses each class rate and ignores assets placed in service in other years', function () {
    addAsset($this->company, CcaClass::Class50, 1_000_00, '2027-03-01'); // 55%
    addAsset($this->company, CcaClass::Class50, 9_999_00, '2025-03-01'); // another year, excluded

    $schedule = app(CcaCalculator::class)->schedule($this->company, 2027);
    $row = ccaRow($schedule, '50');

    expect($row['additions_cents'])->toBe(1_000_00)
        ->and($row['cca_cents'])->toBe(550_00)
        ->and($schedule['total_cca_cents'])->toBe(550_00);
});

// First-year CCA on a $1,000 addition: the class's rate × the amount Regulation 1100(2)
// allows for the day the property was acquired and the day it became available for use.
it('claims the first-year amount the regulation sets for the class and dates', function (CcaClass $class, string $acquired, string $inService, int $ccaCents) {
    addAsset($this->company, $class, 1_000_00, $inService, $acquired);

    $schedule = app(CcaCalculator::class)->schedule($this->company, (int) substr($inService, 0, 4));

    expect($schedule['total_cca_cents'])->toBe($ccaCents)
        ->and($schedule['rows'])->toHaveCount(1)
        ->and($schedule['rows'][0]['closing_cents'])->toBe(1_000_00 - $ccaCents);
})->with([
    // Before the incentive: half the rate.
    'Class 10 the day before it began' => [CcaClass::Class10, '2018-11-20', '2018-12-01', 150_00],
    'Class 12 before it began' => [CcaClass::Class12, '2018-06-01', '2018-06-01', 500_00],

    // Accelerated investment incentive: acquired November 21, 2018 to 2024, ready before 2028.
    'Class 10 in 2021 (CRA example 3)' => [CcaClass::Class10, '2021-05-01', '2021-05-01', 450_00],
    'Class 10 in 2024 (CRA example 6)' => [CcaClass::Class10, '2024-05-01', '2024-05-01', 300_00],
    'Class 50 in 2023' => [CcaClass::Class50, '2023-05-01', '2023-05-01', 825_00],
    'Class 50 acquired April 15, 2024' => [CcaClass::Class50, '2024-04-15', '2024-06-01', 550_00],
    'Class 50 acquired April 16, 2024' => [CcaClass::Class50, '2024-04-16', '2024-06-01', 1_000_00],
    'Class 50 acquired in 2024, ready in 2027' => [CcaClass::Class50, '2024-12-01', '2027-01-01', 550_00],
    'Class 53 in 2023' => [CcaClass::Class53, '2023-05-01', '2023-05-01', 1_000_00],
    'Class 53 in 2024' => [CcaClass::Class53, '2024-05-01', '2024-05-01', 750_00],
    'Class 53 acquired in 2024, ready in 2026' => [CcaClass::Class53, '2024-05-01', '2026-05-01', 550_00],
    'Class 8 acquired in 2024, ready in 2026' => [CcaClass::Class8, '2024-12-31', '2026-01-15', 200_00],
    'Class 8 acquired in 2024, ready in 2028' => [CcaClass::Class8, '2024-12-31', '2028-01-15', 100_00],

    // Reaccelerated investment incentive: acquired after 2024, ready before 2034.
    'Class 1 in 2026' => [CcaClass::Class1, '2026-05-01', '2026-05-01', 60_00],
    'Class 8 in 2025' => [CcaClass::Class8, '2025-01-01', '2025-01-01', 300_00],
    'Class 8 in 2026' => [CcaClass::Class8, '2026-05-01', '2026-05-01', 300_00],
    'Class 10 in 2026' => [CcaClass::Class10, '2026-05-01', '2026-05-01', 450_00],
    'Class 10.1 in 2026' => [CcaClass::Class10_1, '2026-05-01', '2026-05-01', 450_00],
    'Class 12 in 2026' => [CcaClass::Class12, '2026-05-01', '2026-05-01', 1_000_00],
    'Class 14.1 in 2026' => [CcaClass::Class14_1, '2026-05-01', '2026-05-01', 75_00],
    'Class 43 in 2026' => [CcaClass::Class43, '2026-05-01', '2026-05-01', 450_00],
    'Class 50 in 2026' => [CcaClass::Class50, '2026-12-31', '2026-12-31', 1_000_00],
    'Class 50 in 2027' => [CcaClass::Class50, '2027-01-01', '2027-01-01', 550_00],
    'Class 53 acquired in 2025' => [CcaClass::Class53, '2025-12-31', '2026-02-01', 1_000_00],
    'manufacturing equipment in 2026' => [CcaClass::Class53, '2026-01-01', '2026-05-01', 1_000_00],
    'manufacturing equipment in 2030' => [CcaClass::Class53, '2030-01-01', '2030-01-01', 750_00],
    'manufacturing equipment in 2032' => [CcaClass::Class53, '2032-01-01', '2032-01-01', 550_00],
    'Class 8 on the last day of 2029' => [CcaClass::Class8, '2029-12-31', '2029-12-31', 300_00],
    'Class 8 in 2030' => [CcaClass::Class8, '2030-01-01', '2030-01-01', 200_00],
    'Class 8 in 2033' => [CcaClass::Class8, '2033-12-31', '2033-12-31', 200_00],

    // After it: half the rate again.
    'Class 8 in 2034' => [CcaClass::Class8, '2034-01-01', '2034-01-01', 100_00],
]);

it('never claims more than the cost of property written off in full', function () {
    addAsset($this->company, CcaClass::Class50, 333_33, '2026-05-01');
    addAsset($this->company, CcaClass::Class53, 1_01, '2026-05-01');

    $schedule = app(CcaCalculator::class)->schedule($this->company, 2026);

    expect(ccaRow($schedule, '50')['cca_cents'])->toBe(333_33)
        ->and(ccaRow($schedule, '50')['closing_cents'])->toBe(0)
        ->and(ccaRow($schedule, '43')['cca_cents'])->toBe(1_01);
});

it('applies each addition’s own rule in a period that spans two', function () {
    addAsset($this->company, CcaClass::Class50, 1_000_00, '2026-06-01');
    addAsset($this->company, CcaClass::Class50, 1_000_00, '2027-02-01');

    $row = ccaRow(app(CcaCalculator::class)->schedule(
        $this->company,
        2027,
        CarbonImmutable::parse('2026-04-01'),
        CarbonImmutable::parse('2027-03-31'),
    ), '50');

    // 100% of the 2026 computer, 55% of the 2027 one.
    expect($row['additions_cents'])->toBe(2_000_00)
        ->and($row['cca_cents'])->toBe(1_550_00);
});

it('shows manufacturing equipment acquired after 2025 in Class 43', function () {
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class53->value, 'opening_ucc_cents' => 1_000_00]);
    addAsset($this->company, CcaClass::Class53, 2_000_00, '2026-05-01');

    $schedule = app(CcaCalculator::class)->schedule($this->company, 2026);

    expect(ccaRow($schedule, '53'))->toMatchArray(['additions_cents' => 0, 'cca_cents' => 500_00])
        ->and(ccaRow($schedule, '43'))->toMatchArray(['additions_cents' => 2_000_00, 'cca_cents' => 2_000_00, 'closing_cents' => 0])
        ->and(implode(' ', $schedule['notes']))->toContain('Class 53 is closed to property acquired after 2025');
});

it('says what it cannot know', function () {
    $notes = fn (int $year): string => implode(' ', app(CcaCalculator::class)->schedule($this->company, $year)['notes']);

    expect($notes(2026))->toBe('');

    addAsset($this->company, CcaClass::Class43, 1_000_00, '2026-03-01');
    addAsset($this->company, CcaClass::Class10_1, 1_000_00, '2026-03-01');
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class14_1->value, 'opening_ucc_cents' => 1_000_00]);

    expect($notes(2026))
        ->toContain('bought from a relative')
        ->toContain('personal use')
        ->toContain('Class 43: manufacturing')
        ->toContain('Class 10.1:')
        ->toContain('Class 14.1:')
        ->not->toContain('Bill C-43')
        ->not->toContain('shorter than 12 months');
});

it('points to the bill that may change property acquired from September 15, 2026', function (CcaClass $class, string $acquired, bool $mentioned) {
    addAsset($this->company, $class, 1_000_00, '2026-12-01', $acquired);

    $notes = implode(' ', app(CcaCalculator::class)->schedule($this->company, 2026)['notes']);

    expect(str_contains($notes, 'Bill C-43'))->toBe($mentioned);
})->with([
    'the day it starts' => [CcaClass::Class8, '2026-09-15', true],
    'the day before' => [CcaClass::Class8, '2026-09-14', false],
    'a building, which it leaves out' => [CcaClass::Class1, '2026-10-01', false],
    'goodwill, which it leaves out' => [CcaClass::Class14_1, '2026-10-01', false],
    'a computer already written off in full' => [CcaClass::Class50, '2026-10-01', false],
]);

it('says how to prorate the claim when it cannot know the day the business started', function () {
    addAsset($this->company, CcaClass::Class10, 20_000_00, '2026-06-01');

    $schedule = app(CcaCalculator::class)->schedule($this->company, 2026);

    expect($schedule['total_cca_cents'])->toBe(9_000_00)
        ->and($schedule['prorated_days'])->toBeNull()
        ->and($schedule['total_prorated_cents'])->toBeNull()
        ->and($schedule['rows'][0]['prorated_cents'])->toBeNull()
        ->and($schedule['notes'][0])->toContain('started or ended during this period, multiply the claim by the number of days it was in business ÷ 365')
        ->and($schedule['notes'][1])->toContain('recapture of CCA or a terminal loss');
});

it('shows the most a fiscal period shorter than 12 months can claim', function () {
    addAsset($this->company, CcaClass::Class10, 20_000_00, '2026-06-01');
    addAsset($this->company, CcaClass::Class8, 1_000_00, '2026-06-01');

    $schedule = app(CcaCalculator::class)->schedule(
        $this->company, 2026, CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-12-31'),
    );

    // CRA guide T4002 (2025), page 70: June 1 to December 31 is 214 days of 365.
    expect($schedule['prorated_days'])->toBe(214)
        ->and(ccaRow($schedule, '10'))->toMatchArray(['cca_cents' => 9_000_00, 'prorated_cents' => 5_276_71])
        ->and(ccaRow($schedule, '8'))->toMatchArray(['cca_cents' => 300_00, 'prorated_cents' => 175_89])
        ->and($schedule['total_prorated_cents'])->toBe(5_452_60)
        ->and($schedule['notes'][0])->toContain('× 214 ÷ 365')
        ->not->toContain('started or ended during this period');
});

it('prorates only a period shorter than 12 months', function (string $start, string $end, ?int $days, bool $tooLong = false) {
    addAsset($this->company, CcaClass::Class8, 1_000_00, $start);

    $schedule = app(CcaCalculator::class)->schedule(
        $this->company, (int) substr($end, 0, 4), CarbonImmutable::parse($start), CarbonImmutable::parse($end),
    );

    expect($schedule['prorated_days'])->toBe($days)
        ->and(str_contains(implode(' ', $schedule['notes']), 'longer than 12 months'))->toBe($tooLong);
})->with([
    'a calendar year' => ['2026-01-01', '2026-12-31', null],
    'a leap year' => ['2028-01-01', '2028-12-31', null],
    'April to March' => ['2026-04-01', '2027-03-31', null],
    'all but one day' => ['2026-01-02', '2026-12-31', 364],
    'all but one day of a leap year' => ['2028-01-02', '2028-12-31', 365],
    'one day' => ['2026-12-31', '2026-12-31', 1],
    'two years' => ['2026-01-01', '2027-12-31', null, true],
]);

it('flags an opening UCC below zero', function () {
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => -2_000_00]);

    $schedule = app(CcaCalculator::class)->schedule($this->company, 2026);

    expect($schedule['total_cca_cents'])->toBe(0)
        ->and(implode(' ', $schedule['notes']))->toContain('Class 8: the opening UCC saved for this year is below zero');
});
