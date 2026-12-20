<?php

use App\Enums\AccountSubtype;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Insights\Detectors\OverdueReceivablesDetector;
use App\Services\Insights\Detectors\RecordRevenueMonthDetector;
use App\Services\Reporting\CustomerStatementBuilder;
use App\Services\Reporting\ReportCalculator;
use App\Support\Reporting\ReportDatePresets;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\Support\Reporting\ReportBooks;

/**
 * The fiscal year, the fiscal quarter and "overdue" go by the day it is where
 * the organization is, not the day it is in UTC.
 */
afterEach(fn () => app()->forgetInstance('current_company'));

it('changes fiscal year at midnight where the organization is', function (string $timezone, int $month, string $now, string $expected) {
    $company = Company::factory()->create(['fiscal_year_start_month' => $month, 'timezone' => $timezone]);

    expect(app(ReportCalculator::class)->fiscalYearStart($company, CarbonImmutable::parse($now, $timezone))->toDateString())->toBe($expected);
})->with([
    'Vancouver, evening of the last day' => ['America/Vancouver', 7, '2026-06-30 20:00:00', '2025-07-01'],
    'Vancouver, first minute of the first day' => ['America/Vancouver', 7, '2026-07-01 00:00:00', '2026-07-01'],
    'London, first day in summer time' => ['Europe/London', 4, '2026-04-01 00:00:00', '2026-04-01'],
    'London, last day' => ['Europe/London', 4, '2026-03-31 23:59:00', '2025-04-01'],
    'Tokyo, first morning' => ['Asia/Tokyo', 1, '2026-01-01 06:00:00', '2026-01-01'],
]);

it('changes fiscal quarter at midnight where the organization is', function (string $now, string $timezone, string $expected) {
    expect(ReportDatePresets::fiscalQuarterStart(CarbonImmutable::parse($now, $timezone), 4)->toDateString())->toBe($expected);
})->with([
    'Vancouver, evening of the last day' => ['2026-06-30 20:00:00', 'America/Vancouver', '2026-04-01'],
    'Vancouver, first day' => ['2026-07-01 00:00:00', 'America/Vancouver', '2026-07-01'],
    'London, first day in summer time' => ['2026-07-01 00:00:00', 'Europe/London', '2026-07-01'],
    'London, last quarter' => ['2026-03-31 23:00:00', 'Europe/London', '2026-01-01'],
]);

it('keeps the year on the chart of accounts until it ends locally', function () {
    $company = Company::factory()->create(['fiscal_year_start_month' => 7, 'timezone' => 'America/Vancouver']);
    app()->instance('current_company', $company);
    $user = actAsCompanyOwner($company);
    $income = ReportBooks::account(AccountSubtype::Income);
    ReportBooks::journal('2026-03-15', ReportBooks::account(AccountSubtype::Bank), $income, 500000);

    // 5:30 pm Pacific on the last day of the fiscal year.
    $this->travelTo(CarbonImmutable::parse('2026-07-01 00:30:00', 'UTC'));

    $balances = Livewire::actingAs($user)->test('pages::accounts.index', ['company' => $company])->instance()->balances;

    expect($balances[$income->id])->toBe(500000);
});

it('leaves an invoice due today out of overdue money', function () {
    $company = Company::factory()->create(['timezone' => 'America/Vancouver']);
    app()->instance('current_company', $company);
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    ReportBooks::invoice($customer, '2026-09-01', '2026-10-01', 50000);
    ReportBooks::invoice($customer, '2026-09-01', '2026-10-29', 1000000);

    // The nightly run, 05:00 UTC: still 10 pm on the 29th in Vancouver.
    $now = CarbonImmutable::parse('2026-10-29 22:00:00', 'America/Vancouver');

    $statement = app(CustomerStatementBuilder::class)->openInvoices($company, $customer, $now);
    expect(array_column($statement['rows'], 'days_past_due'))->toBe([28, 0])
        ->and($statement['aging'])->toMatchArray(['current' => 1000000, 'b1_30' => 50000]);

    app()->forgetInstance('current_company');
    $candidates = app(OverdueReceivablesDetector::class)->detect($company, $now);

    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->facts)->toMatchArray(['invoice_count' => 1, 'overdue_cents' => 50000]);
});

it('counts the days the oldest invoice is overdue on the calendar', function (string $timezone) {
    $company = Company::factory()->create(['timezone' => $timezone]);
    app()->instance('current_company', $company);
    ReportBooks::invoice(Contact::create(['display_name' => 'Customer', 'is_customer' => true]), '2026-09-01', '2026-10-01', 50000);

    foreach (['2026-10-29 00:30:00', '2026-10-29 23:30:00'] as $now) {
        [$insight] = app(OverdueReceivablesDetector::class)->detect($company, CarbonImmutable::parse($now, $timezone));

        expect($insight->facts['oldest_days_overdue'])->toBe(28);
    }
})->with(['Asia/Tokyo', 'Europe/London', 'UTC', 'America/Vancouver']);

it('keeps every month of history apart when it looks for a record month', function (string $timezone) {
    $company = Company::factory()->create(['timezone' => $timezone]);
    app()->instance('current_company', $company);
    $bank = ReportBooks::account(AccountSubtype::Bank);
    $income = ReportBooks::account(AccountSubtype::Income);

    // 1,000.00 a month from January, then 1,500.00 in September.
    foreach (range(1, 9) as $month) {
        ReportBooks::journal(sprintf('2026-%02d-10', $month), $bank, $income, $month === 9 ? 150000 : 100000);
    }

    expect(app(RecordRevenueMonthDetector::class)->detect($company, CarbonImmutable::parse('2026-10-02 08:00:00', $timezone)))->toHaveCount(1);
})->with(['Asia/Tokyo', 'UTC', 'America/Vancouver']);
