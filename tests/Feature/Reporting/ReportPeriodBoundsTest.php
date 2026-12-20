<?php

use App\Actions\Budgeting\BuildBudgetFromActuals;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Charity\T3010Calculator;
use App\Services\Reporting\CashBasisCalculator;
use App\Services\Reporting\ContactStatementBuilder;
use App\Services\Reporting\GifiStatementBuilder;
use App\Services\Reporting\ReportCalculator;
use App\Support\Reporting\DateBounds;
use App\Support\Reporting\ReportCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Reporting\ReportBooks;
use Tests\Support\Reporting\TimedDateBounds;

/**
 * A period includes its first and its last day, on both databases: SQLite
 * compares a date column with a Carbon value as text, and used to drop the
 * first day.
 */
beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'charity_registration_number' => '123456789RR0001',
        'fiscal_year_start_month' => 3,
    ]);
    app()->instance('current_company', $this->company);
    $this->user = actAsCompanyOwner($this->company);
    $this->actingAs($this->user);

    $this->bank = ReportBooks::account(AccountSubtype::Bank);
    $this->income = ReportBooks::account(AccountSubtype::Income);

    // $1 the day before March, $10 on its first day, $100 on its last, $1,000 the day after.
    foreach (['2026-02-28' => 100, '2026-03-01' => 1000, '2026-03-31' => 10000, '2026-04-01' => 100000] as $date => $cents) {
        ReportBooks::journal($date, $this->bank, $this->income, $cents);
    }

    $this->start = CarbonImmutable::parse('2026-03-01');
    $this->end = CarbonImmutable::parse('2026-03-31');
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('counts the first and last day in period totals', function () {
    $calc = app(ReportCalculator::class);

    expect($calc->totalForType($this->company, AccountType::Income, $this->start, $this->end))->toBe(11000)
        ->and($calc->periodChange($this->income, $this->start, $this->end))->toBe(11000)
        ->and($calc->netIncomeYtd($this->company, $this->end))->toBe(11000)
        ->and(app(CashBasisCalculator::class)->periodChangesByAccount($this->company, $this->start, $this->end)[$this->income->id])->toBe(11000);
});

it('reconciles the cash flow statement', function () {
    expect(app(ReportCalculator::class)->cashFlow($this->company, $this->start, $this->end))->toMatchArray([
        'net_income' => 11000, 'cash_beginning' => 100, 'cash_ending' => 11100, 'reconciles' => true,
    ]);
});

it('balances the trial balance on the first day of the fiscal year', function () {
    $rows = app(ReportCalculator::class)->trialBalance($this->company, $this->start)
        ->mapWithKeys(fn (array $row): array => [$row['account']->id => $row['balance']]);

    expect($rows[$this->income->id])->toBe(1000)
        ->and($rows[$this->bank->id])->toBe(1100);
});

it('lists the first and last day in every form of the general ledger', function () {
    $calc = app(ReportCalculator::class);
    $dates = ['2026-03-01', '2026-03-31'];

    $ledger = $calc->generalLedger($this->bank, $this->start, $this->end);
    expect($ledger['opening'])->toBe(100)
        ->and($ledger['lines']->pluck('date')->all())->toBe($dates)
        ->and($ledger['closing'])->toBe(11100);

    $page = $calc->generalLedgerPaginated($this->bank, $this->start, $this->end, 50);
    expect($page['lines']->pluck('date')->all())->toBe($dates)
        ->and($page['closing'])->toBe(11100);

    $stream = $calc->generalLedgerStreamReport($this->bank, $this->start, $this->end);
    expect(array_column(iterator_to_array($stream['lines'], false), 'date'))->toBe($dates)
        ->and($stream['closing'])->toBe(11100);

    expect($calc->generalLedgerAllAccounts($this->start, $this->end)['entries']->pluck('date')->all())->toBe($dates)
        ->and($calc->generalLedgerAllAccountsPaginated($this->start, $this->end, 50)['total_debit'])->toBe(11000)
        ->and($calc->generalLedgerAllAccountsStreamReport($this->start, $this->end)['entry_count'])->toBe(2);
});

it('puts the first day in a statement\'s activity, not its opening balance', function () {
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    ReportBooks::invoice($customer, '2026-03-01', '2026-03-31', 5000);

    $statement = app(ContactStatementBuilder::class)->build($this->company, $customer, AccountSubtype::AccountsReceivable, $this->start, $this->end);

    expect($statement)->toMatchArray(['opening' => 0, 'period_debit' => 5000, 'closing' => 5000]);
});

it('counts the first and last day in budgets and year-end returns', function () {
    $months = app(BuildBudgetFromActuals::class)->handle($this->company, 2027)[$this->income->id];
    $yearEnd = CarbonImmutable::parse('2027-02-28');

    expect($months[1])->toBe(11000)
        ->and($months[2])->toBe(100000)
        ->and(app(T3010Calculator::class)->summary($this->company, $this->start, $yearEnd)['total_revenue_cents'])->toBe(111000)
        ->and(app(GifiStatementBuilder::class)->build($this->company, $this->start, $yearEnd)['is']['net_income'])->toBe(111000);
});

it('gives bounds that hold however a date was stored', function () {
    DB::table('journal_entries')->where('entry_date', '2026-03-31')->update(['entry_date' => '2026-03-31 00:00:00']);

    expect(DB::table('journal_entries')->whereBetween('entry_date', DateBounds::between($this->start, $this->end))->count())->toBe(2)
        ->and(DB::table('journal_entries')->where('entry_date', '<', DateBounds::from($this->start))->count())->toBe(1)
        ->and(DB::table('journal_entries')->where('entry_date', '>', DateBounds::through($this->end))->count())->toBe(1);
});

it('never compares a date with a time of day in any report', function (array $attributes) {
    $company = Company::factory()->create($attributes + [
        'features_inventory' => true, 'features_purchase_orders' => true, 'features_membership' => true,
        'features_fundraising' => true, 'features_funds' => true, 'features_payroll' => true, 'features_budgets' => true,
    ]);
    app()->instance('current_company', $company);
    $user = actAsCompanyOwner($company);
    $this->actingAs($user);

    // Something for the reports to read: a sale, a purchase, a credit.
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    $vendor = Contact::create(['display_name' => 'Vendor', 'is_vendor' => true]);
    ReportBooks::receive(ReportBooks::invoice($customer, '2026-03-01', '2026-03-31', 5000), '2026-03-31', 2000);
    ReportBooks::pay(ReportBooks::bill($vendor, '2026-03-01', '2026-03-31', 5000), '2026-03-31', 2000);
    ReportBooks::creditMemo($customer, '2026-03-31', 1000);

    $reports = array_filter(
        array_keys(ReportCatalog::flatten($company->fresh(), $user)),
        fn (string $key): bool => str_contains($key, 'reports.'),
    );
    $watch = TimedDateBounds::watch();

    foreach ($reports as $key) {
        $page = Livewire::test('pages::'.$key, ['company' => $company->fresh()])->assertOk();

        foreach (['startDate' => '2026-03-01', 'endDate' => '2026-03-31', 'asOf' => '2026-03-31', 'reportBasis' => 'cash'] as $property => $value) {
            if (property_exists($page->instance(), $property)) {
                $page->set($property, $value);
            }
        }
    }

    expect(count($reports))->toBeGreaterThan(30)
        ->and(array_values(array_unique($watch->found)))->toBe([]);
})->with([
    'a charity' => [['address_country' => 'CA', 'organization_type' => 'charity', 'charity_registration_number' => '123456789RR0001']],
    'a Canadian corporation' => [['address_country' => 'CA', 'organization_type' => 'corporation']],
    'a Canadian sole proprietor' => [['address_country' => 'CA', 'organization_type' => 'sole_proprietorship']],
    'a Canadian partnership' => [['address_country' => 'CA', 'organization_type' => 'partnership']],
    'a UK company' => [['address_country' => 'GB', 'organization_type' => 'corporation']],
    'a US company' => [['address_country' => 'US', 'organization_type' => 'corporation']],
]);

it('notices a date compared with a time of day', function () {
    $watch = TimedDateBounds::watch();

    DB::table('journal_entries')->whereBetween('entry_date', [$this->start, $this->end])->count();
    DB::table('journal_entries')->where('entry_date', '<', $this->start->toDateTimeString())->count();
    expect($watch->found)->toHaveCount(2);

    // Not a lower bound, not a date column, or a date written by an update.
    DB::table('journal_entries')->where('entry_date', '<=', $this->end)->where('posted_at', '>=', $this->start)->count();
    DB::table('journal_entries')->where('id', 0)->update(['entry_date' => $this->start]);
    expect($watch->found)->toHaveCount(2);
});
