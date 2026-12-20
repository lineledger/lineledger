<?php

use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\AssetStatus;
use App\Enums\CcaClass;
use App\Enums\CompanyRole;
use App\Enums\OrganizationType;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CcaPool;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Locales;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-11-30 12:00:00');

    $this->company = Company::factory()->create([
        'fiscal_year_start_month' => 1,
        'organization_type' => OrganizationType::SoleProprietorship->value,
    ]);
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->first();

    // Livewire methods check the signed-in member's permissions.
    $this->user = actAsCompanyOwner($this->company, $this->user);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function t2125Entry(Account $debit, Account $credit, int $cents, string $date): void
{
    $entry = JournalEntry::create(['entry_no' => uniqid('JE-'), 'entry_date' => $date, 'is_posted' => true]);
    $entry->lines()->create(['account_id' => $debit->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $credit->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1]);
}

it('renders the T2125 parts and ties income to the ledger', function () {
    t2125Entry($this->bank, $this->income, 100000, '2026-03-15');
    t2125Entry($this->expense, $this->bank, 40000, '2026-03-20');

    $component = Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->assertOk()
        ->assertSee('Parts 3 & 4')
        ->assertSee('Part 7')
        ->assertSee('Part 5');

    expect($component->instance()->report()['is']['net_income'])->toBe(60000);
});

it('saves opening UCC from the CCA worksheet', function () {
    Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->set('openingDollars.8', '1000')
        ->call('saveOpeningUcc', '8');

    $pool = CcaPool::query()->where('company_id', $this->company->id)->where('cca_class', CcaClass::Class8->value)->first();

    expect($pool)->not->toBeNull()
        ->and($pool->opening_ucc_cents)->toBe(100000)
        ->and($pool->tax_year)->toBe(2026);
});

it('keeps the saved opening UCC when the amount typed is not valid', function (string $typed) {
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => 500000]);

    Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->set('openingDollars.8', $typed)
        ->call('saveOpeningUcc', '8')
        ->assertHasErrors('openingDollars.8');

    expect((int) CcaPool::query()->value('opening_ucc_cents'))->toBe(500000);
})->with(['abc', '-2000', '12.345', '1e6', '9999999999999999']);

it('reads a thousands separator in the opening UCC', function () {
    Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->set('openingDollars.8', '12,500.00')
        ->call('saveOpeningUcc', '8')
        ->assertHasNoErrors()
        ->assertSet('openingDollars.8', '12500.00');

    expect((int) CcaPool::query()->value('opening_ucc_cents'))->toBe(1250000);
});

it('saves the opening UCC of every class through the field the page binds', function (CcaClass $class) {
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class10->value, 'opening_ucc_cents' => 500000]);

    Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->assertSeeHtml('wire:model="openingDollars.'.$class->fieldKey().'"')
        ->set('openingDollars.'.$class->fieldKey(), '700.50')
        ->call('saveOpeningUcc', $class->value)
        ->assertHasNoErrors();

    $saved = CcaPool::query()->pluck('opening_ucc_cents', 'cca_class')->all();

    expect($saved[$class->value])->toBe(70050)
        ->and($saved[CcaClass::Class10->value])->toBe($class === CcaClass::Class10 ? 70050 : 500000);
})->with(CcaClass::cases());

it('shows the opening UCC of the year the chosen period ends in', function () {
    foreach ([2025 => 200000, 2026 => 100000] as $year => $cents) {
        CcaPool::create(['company_id' => $this->company->id, 'tax_year' => $year, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => $cents]);
    }

    Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->assertSet('openingDollars.8', '1000.00')
        ->set('preset', 'last_fiscal_year')
        ->assertSet('endDate', '2025-12-31')
        ->assertSet('openingDollars.8', '2000.00')
        ->set('openingDollars.8', '2500')
        ->call('saveOpeningUcc', '8');

    expect(CcaPool::query()->orderBy('tax_year')->pluck('opening_ucc_cents', 'tax_year')->all())
        ->toBe([2025 => 250000, 2026 => 100000]);
});

it('reads CCA additions from the fiscal period it shows', function () {
    $this->company->update(['fiscal_year_start_month' => 4]);

    $category = AssetCategory::factory()->for($this->company)->create(['cca_class' => CcaClass::Class8->value]);
    foreach (['2026-03-31' => 100000, '2026-04-01' => 300000, '2027-03-31' => 50000, '2027-06-01' => 700000] as $date => $cents) {
        Asset::factory()->for($this->company)->create([
            'asset_category_id' => $category->id,
            'cost_cents' => $cents,
            'acquired_date' => $date,
            'in_service_date' => $date,
            'status' => AssetStatus::InService->value,
        ]);
    }
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2027, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => 100000]);

    $page = Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->set('startDate', '2026-04-01')
        ->set('endDate', '2027-03-31')
        ->assertSee('put in service from 2026-04-01 to 2027-03-31');

    // 1,000 + 3,500 × 1.5 = 6,250 at 20%.
    expect($page->instance()->cca()['byClass']['8'])->toMatchArray([
        'opening_cents' => 100000, 'additions_cents' => 350000, 'base_cents' => 625000, 'cca_cents' => 125000,
    ]);
});

it('adds back book amortization so it is not deducted on top of the CCA', function () {
    $amortization = Account::create(['code' => '6990', 'name' => 'Depreciation expense', 'type' => AccountType::Expense->value, 'subtype' => AccountSubtype::Expense->value, 'normal_balance' => 'debit', 'gifi_code' => '8670']);
    $category = AssetCategory::factory()->for($this->company)->create(['default_depreciation_expense_account_id' => $amortization->id]);

    t2125Entry($this->bank, $this->income, 100000, '2026-03-15');
    t2125Entry($amortization, $this->bank, 15000, '2026-03-31');
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => 100000]);

    // 850 in the books + 150 amortization − 200 CCA.
    Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->assertSeeInOrder(['Net income after CCA', '800.00', 'Book amortization added back', '150.00'])
        ->assertDontSee('is added back.');

    // A new expense account starts on line 9270, where the amount can't be told apart.
    $amortization->update(['gifi_code' => '9270']);

    Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->assertSeeInOrder(['The depreciation account 6990 Depreciation expense is on line 9270', 'Net income after CCA', '650.00'])
        ->assertDontSee('Book amortization added back');
});

it('shows the notes and any prorated maximum on the page, the PDF and the CSV', function (string $start, string $mainNote, ?string $prorated, string $otherNote) {
    $category = AssetCategory::factory()->for($this->company)->create(['cca_class' => CcaClass::Class10->value]);
    Asset::factory()->for($this->company)->create([
        'asset_category_id' => $category->id,
        'cost_cents' => 2000000,
        'acquired_date' => '2026-06-01',
        'in_service_date' => '2026-06-01',
        'status' => AssetStatus::InService->value,
    ]);

    $page = Livewire::test('pages::reports.t2125', ['company' => $this->company])
        ->set('startDate', $start)
        ->set('endDate', '2026-12-31')
        ->assertSee(['9,000.00', $mainNote, 'recapture of CCA or a terminal loss'])
        ->assertDontSee($otherNote);
    $prorated === null ? $page->assertDontSee('5,276.71') : $page->assertSee("{$prorated} = 5,276.71");

    $page->call('exportPdf')->assertFileDownloaded('t2125-2026.pdf');

    $instance = $page->instance();
    $pdf = html_entity_decode(view('pdf.reports.t2125', [
        'company' => $this->company,
        'report' => $instance->report(),
        'cca' => $instance->cca(),
        'bookAmortization' => 15000,
        'netAfterCca' => -5000,
        'period' => "Tax year 2026 · {$start} to 2026-12-31",
    ])->render(), ENT_QUOTES);

    ob_start();
    $instance->exportCsv()->sendContent();
    $csv = (string) ob_get_clean();

    expect($pdf)->toContain($mainNote)
        ->toContain('recapture of CCA or a terminal loss')
        ->toContain('Base amount for CCA')
        ->toContain("{$start} to 2026-12-31")
        ->toContain('Book amortization added back')
        ->not->toContain($otherNote);
    expect($csv)->toContain($mainNote)
        ->toContain('recapture of CCA or a terminal loss')
        ->toContain('"Total CCA",9000.00')
        ->toContain('"Net income after CCA",-9000.00')
        ->not->toContain($otherNote);

    if ($prorated === null) {
        expect($pdf)->not->toContain('5,276.71')->and($csv)->not->toContain('5276.71');
    } else {
        expect($pdf)->toContain("{$prorated} = 5,276.71")->and($csv)->toContain("\"Total CCA {$prorated}\",5276.71");
    }
})->with([
    'the whole year, the default' => ['2026-01-01', 'multiply the claim by the number of days it was in business ÷ 365', null, 'claim no more than the amounts marked'],
    'from the first day of business' => ['2026-06-01', 'claim no more than the amounts marked × 214 ÷ 365', '× 214 ÷ 365', 'multiply the claim'],
]);

it('reduces net income by the CCA claimed', function () {
    t2125Entry($this->bank, $this->income, 100000, '2026-03-15');
    CcaPool::create(['company_id' => $this->company->id, 'tax_year' => 2026, 'cca_class' => CcaClass::Class8->value, 'opening_ucc_cents' => 100000]);

    $cca = Livewire::test('pages::reports.t2125', ['company' => $this->company])->instance()->cca();

    // CCA = 1000 * 20% = 200.
    expect($cca['total_cca_cents'])->toBe(20000);
});

it('is gated to Canadian sole proprietors', function () {
    $corp = Company::factory()->create(['organization_type' => OrganizationType::Corporation->value]);
    $corp->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);

    $this->actingAs($this->user)
        ->get(route('reports.t2125', ['company' => $corp->slug]))
        ->assertNotFound();
});

it('translates GIFI sections and codes in French locale', function () {
    t2125Entry($this->bank, $this->income, 100000, '2026-03-15');

    Locales::using('fr', function () {
        Livewire::test('pages::reports.t2125', ['company' => $this->company])
            ->assertOk()
            ->assertSee('Actif à court terme')
            ->assertSee('Encaisse et dépôts');
    });
});
