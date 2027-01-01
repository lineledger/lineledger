<?php

use App\Enums\AccountSubtype;
use App\Enums\PredefinedRole;
use App\Models\Company;
use App\Models\Contact;
use App\Support\Reporting\FiscalYear;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Reporting\ReportBooks;

/*
| The Dashboard opens on the current fiscal year and can be switched to an earlier
| one or to all years. Only what it shows changes.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 15:00:00'));
    $this->company = Company::factory()->create(['address_country' => 'CA', 'timezone' => 'America/Toronto', 'fiscal_year_start_month' => 1]);
    app()->instance('current_company', $this->company);
    $this->user = actAsCompanyOwner($this->company);
    $this->customer = Contact::create(['display_name' => 'Northwind LLC', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Office Lessor', 'is_vendor' => true]);
    $this->bank = ReportBooks::account(AccountSubtype::Bank);
    $this->income = ReportBooks::account(AccountSubtype::Income);
    $this->expense = ReportBooks::account(AccountSubtype::Expense);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function fiscalDashboard(array $query = []): Testable
{
    return Livewire::withQueryParams($query)->test('pages::dashboard.index', ['company' => test()->company]);
}

/** @return list<string> the document numbers in the recent transactions feed */
function fiscalDashboardFeed(Testable $page): array
{
    return array_map(fn (array $row): string => explode(' — ', $row['label'])[0], $page->instance()->recentTransactions);
}

it('starts a new fiscal year with a clean feed and cash flow chart', function () {
    ReportBooks::invoice($this->customer, '2026-12-31', '2027-01-30', 50_000, ['invoice_no' => 'OLD-1']);
    ReportBooks::journal('2026-12-15', $this->bank, $this->income, 12_300);

    $page = fiscalDashboard()
        ->assertSet('fiscalYear', '2027')
        ->assertSee('Nothing here for fiscal year 2027.')
        ->assertDontSee('OLD-1');

    expect($page->instance()->cashFlow)->toBe([['label' => 'Jan', 'inflow' => 0, 'outflow' => 0]])
        ->and($page->instance()->cashFlowChart)->toBe([])
        ->and($page->instance()->plSnapshotChart)->toBe([])
        // What is owed and what is in the bank carry over.
        ->and($page->instance()->accountsReceivable)->toBe(['cents' => 50_000, 'count' => 1])
        ->and($page->instance()->cashOnHand['cents'])->toBe(12_300);
});

it('switches over at midnight on the organization’s own clock', function () {
    ReportBooks::journal('2026-06-15', $this->bank, $this->income, 100);

    // Already January 1 in UTC, still December 31 in Toronto.
    $this->travelTo(CarbonImmutable::parse('2027-01-01 04:59:00', 'UTC'));
    fiscalDashboard()->assertSet('fiscalYear', '2026');

    $this->travelTo(CarbonImmutable::parse('2027-01-01 05:01:00', 'UTC'));
    fiscalDashboard()->assertSet('fiscalYear', '2027');
});

it('shows a past year as it stood on its last day', function () {
    $paidLater = ReportBooks::invoice($this->customer, '2026-11-10', '2026-12-10', 80_000, ['invoice_no' => 'OLD-1']);
    ReportBooks::invoice($this->customer, '2026-12-01', '2026-12-31', 20_000, ['invoice_no' => 'OLD-2']);
    ReportBooks::bill($this->vendor, '2026-12-20', '2027-01-04', 30_000, ['bill_no' => 'BILL-OLD']);
    ReportBooks::journal('2025-03-01', $this->bank, $this->income, 50_000);
    ReportBooks::journal('2026-01-01', $this->bank, $this->income, 4_000);
    ReportBooks::journal('2026-12-31', $this->bank, $this->income, 6_000);

    // This year: one of those invoices is paid, and there is new business.
    $this->travelTo(CarbonImmutable::parse('2027-02-10 15:00:00'));
    ReportBooks::receive($paidLater, '2027-01-20', 80_000, ['receipt_no' => 'RCPT-NEW']);
    ReportBooks::invoice($this->customer, '2027-02-01', '2027-03-01', 7_000, ['invoice_no' => 'NEW-1']);

    $page = fiscalDashboard()->set('fiscalYear', '2026');
    $dashboard = $page->instance();

    expect($dashboard->cashOnHand['cents'])->toBe(60_000)
        ->and($dashboard->accountsReceivable)->toBe(['cents' => 100_000, 'count' => 2])
        ->and($dashboard->accountsPayable)->toBe(['cents' => 30_000, 'dueThisWeek' => null])
        // 110,000 of income less 30,000 of expense, against 50,000 the year before.
        ->and($dashboard->netIncome)->toBe(['cents' => 80_000, 'changePct' => 60.0])
        ->and($dashboard->plSnapshotChart['pl']['datasets'][0]['data'])->toBe([1100.0, 300.0, 800.0])
        ->and($dashboard->cashFlow)->toHaveCount(12)
        ->and($dashboard->cashFlow[0])->toBe(['label' => 'Jan', 'inflow' => 4_000, 'outflow' => 0])
        ->and($dashboard->cashFlow[11])->toBe(['label' => 'Dec', 'inflow' => 6_000, 'outflow' => 0])
        ->and(fiscalDashboardFeed($page))->toBe(['Bill BILL-OLD', 'Invoice OLD-2', 'Invoice OLD-1']);

    $page->assertSeeText('Fiscal year 2026 · As of Dec 31, 2026')
        ->assertDontSee('due this week')
        ->assertDontSee('Net income (MTD)')
        ->assertSeeHtml('reports/open-invoices?as_of=2026-12-31')
        ->assertSeeHtml('reports/income-statement?start=2026-01-01&amp;end=2026-12-31');
});

it('shows every year, with the last six months of cash flow, on all years', function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-10 15:00:00'));
    ReportBooks::invoice($this->customer, '2025-05-01', '2025-05-31', 10_000, ['invoice_no' => 'OLD-1']);
    ReportBooks::invoice($this->customer, '2027-02-01', '2027-03-01', 7_000, ['invoice_no' => 'NEW-1']);

    $page = fiscalDashboard()->set('fiscalYear', 'all');

    expect(fiscalDashboardFeed($page))->toBe(['Invoice NEW-1', 'Invoice OLD-1'])
        ->and(array_column($page->instance()->cashFlow, 'label'))->toBe(['Sep', 'Oct', 'Nov', 'Dec', 'Jan', 'Feb'])
        ->and($page->instance()->plSnapshotChart['pl']['datasets'][0])->toMatchArray(['label' => 'All years', 'data' => [170.0, 0.0, 170.0]]);
});

it('follows a fiscal year that starts in April', function () {
    $this->company->update(['fiscal_year_start_month' => 4]);
    ReportBooks::invoice($this->customer, '2026-03-31', '2026-04-30', 10_000, ['invoice_no' => 'LAST-DAY']);
    ReportBooks::invoice($this->customer, '2026-04-01', '2026-05-01', 20_000, ['invoice_no' => 'FIRST-DAY']);

    $page = fiscalDashboard()
        ->assertSet('fiscalYear', '2026')
        ->assertSee('Fiscal year Apr 2026 – Mar 2027');

    expect(fiscalDashboardFeed($page))->toBe(['Invoice FIRST-DAY'])
        ->and(array_column($page->instance()->cashFlow, 'label'))->toBe(['Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec', 'Jan']);

    $page->set('fiscalYear', '2025')->assertSee('As of Mar 31, 2026');

    expect(fiscalDashboardFeed($page))->toBe(['Invoice LAST-DAY'])
        ->and($page->instance()->accountsReceivable)->toBe(['cents' => 10_000, 'count' => 1]);
});

it('offers the current year and each earlier year with a posted entry', function () {
    ReportBooks::journal('2024-07-01', $this->bank, $this->income, 100);
    ReportBooks::journal('2026-01-01', $this->bank, $this->income, 100);
    ReportBooks::journal('2026-12-31', $this->bank, $this->income, 100);
    // Dated ahead: that year isn't here yet.
    ReportBooks::journal('2028-01-15', $this->bank, $this->income, 100);

    $other = Company::factory()->create();
    app()->instance('current_company', $other);
    ReportBooks::journal('2022-05-05', ReportBooks::account(AccountSubtype::Bank), ReportBooks::account(AccountSubtype::Income), 100);
    app()->instance('current_company', $this->company);

    expect(array_map(fn (FiscalYear $year): string => $year->key(), FiscalYear::offered($this->company)))->toBe(['2027', '2026', '2024']);
});

it('ignores a year it doesn’t offer', function () {
    fiscalDashboard(['fy' => '1999'])->assertSet('fiscalYear', '2027');
    fiscalDashboard(['fy' => 'nonsense'])->assertSet('fiscalYear', '2027');
    fiscalDashboard()->set('fiscalYear', '1999')->assertSet('fiscalYear', 'all');
});

it('keeps hidden figures hidden in every year', function () {
    ReportBooks::invoice($this->customer, '2026-12-01', '2026-12-31', 123_400, ['invoice_no' => 'OLD-1']);
    ReportBooks::bill($this->vendor, '2026-12-20', '2027-01-04', 45_600, ['bill_no' => 'BILL-OLD']);

    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Sales));

    foreach (['2026', 'all'] as $year) {
        fiscalDashboard()->set('fiscalYear', $year)
            ->assertSee('OLD-1')
            ->assertDontSee('BILL-OLD')
            ->assertDontSee('Accounts payable')
            ->assertDontSee('Net income');
    }
});
