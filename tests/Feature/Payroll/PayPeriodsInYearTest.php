<?php

use App\Actions\Payroll\SavePayRun;
use App\Enums\CompanyRole;
use App\Enums\PayBasis;
use App\Enums\PayFrequency;
use App\Enums\PayRunStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\PayrollSchedule;
use App\Models\PayRun;
use App\Models\User;
use App\Services\Payroll\CalculatePayRun;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * T4127 factor P is the number of pay periods in the year: 52 "or 53 where
 * applicable" weekly, 26 "or 27 where applicable" biweekly. 2027 starts and ends
 * on a Friday, so it has 53 Fridays.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function payPeriodSchedule(PayFrequency $frequency, int $offset = 0): PayrollSchedule
{
    $schedule = PayrollSchedule::factory()->create([
        'frequency' => $frequency,
        'periods_per_year' => $frequency->periodsPerYear(),
        'default_pay_offset_days' => $offset,
    ]);
    $employee = Contact::create(['display_name' => 'Riley Runner', 'is_employee' => true]);
    EmployeePayrollProfile::factory()->create([
        'contact_id' => $employee->id,
        'province_of_employment' => 'ON',
        'pay_basis' => PayBasis::Salary->value,
        'annual_salary_cents' => 5200000,
        'payroll_schedule_id' => $schedule->id,
        'td1_federal_claim_cents' => 1687900,
        'td1_provincial_claim_cents' => 1326100,
    ]);

    return $schedule;
}

/** A calculated run whose period ended $offset days before $scheduled, paid on $paid. */
function payPeriodRun(PayrollSchedule $schedule, string $scheduled, ?string $paid = null, ?int $override = null): PayRun
{
    $end = CarbonImmutable::parse($scheduled)->subDays($schedule->default_pay_offset_days);

    $run = app(SavePayRun::class)->handle([
        'payroll_schedule_id' => $schedule->id,
        'period_start_date' => $schedule->frequency->periodStartFor($end)->toDateString(),
        'period_end_date' => $end->toDateString(),
        'pay_date' => $paid ?? $scheduled,
        'pay_periods_override' => $override,
        'lines' => [['contact_id' => EmployeePayrollProfile::query()->firstOrFail()->contact_id]],
    ]);

    return app(CalculatePayRun::class)->calculate($run);
}

it('counts the paydays in the calendar year', function (PayFrequency $frequency, string $payDate, int $expected) {
    expect(payPeriodRun(payPeriodSchedule($frequency, 5), $payDate)->pay_periods_per_year)->toBe($expected);
})->with([
    'weekly, Fridays: 53 in 2027' => [PayFrequency::Weekly, '2027-06-11', 53],
    'weekly, Thursdays: 52 in 2027' => [PayFrequency::Weekly, '2027-06-10', 52],
    'biweekly from January 1: 27' => [PayFrequency::Biweekly, '2027-01-15', 27],
    'biweekly from January 8: 26' => [PayFrequency::Biweekly, '2027-01-08', 26],
    'last payday of the year' => [PayFrequency::Biweekly, '2027-12-31', 27],
    'semi-monthly' => [PayFrequency::SemiMonthly, '2027-01-15', 24],
    'monthly' => [PayFrequency::Monthly, '2027-01-31', 12],
    'before 2027 the usual count stays (53 Thursdays in 2026)' => [PayFrequency::Weekly, '2026-12-17', 52],
]);

it('withholds on 27 periods without changing the salary paid', function () {
    $schedule = payPeriodSchedule(PayFrequency::Biweekly);
    $line = payPeriodRun($schedule, '2027-01-15')->lines->first();
    $usual = payPeriodRun($schedule, '2027-01-15', override: 26)->lines->first();

    // $52,000 / 26 = $2,000 either way; CPP: (2,000.00 − 3,500/27 = 129.62) × 5.75% = $107.55.
    expect($line->gross_cents)->toBe(200000)
        ->and($usual->gross_cents)->toBe(200000)
        ->and($line->cppEmployeeCents())->toBe(10755)
        ->and($usual->cppEmployeeCents())->toBe(10726)
        // 27 pays of $2,000 in Ontario: $6,916.59 of tax in the year, not $6,816.42.
        ->and($line->federalTaxCents() + $line->provincialTaxCents())->toBe(25617)
        ->and($usual->federalTaxCents() + $usual->provincialTaxCents())->toBe(25246);
});

it('does not count a January 1 payday that was paid on December 31', function () {
    $schedule = payPeriodSchedule(PayFrequency::Weekly, 5);
    $moved = payPeriodRun($schedule, '2027-01-01', paid: '2026-12-31');

    expect($moved->pay_periods_per_year)->toBe(52)
        ->and(payPeriodRun($schedule, '2027-01-08')->pay_periods_per_year)->toBe(52);
});

it('counts a payday moved into the year on top of the year\'s own', function () {
    // Thursday December 31, 2026 paid on Monday January 4: 52 Thursdays and that one.
    expect(payPeriodRun(payPeriodSchedule(PayFrequency::Weekly), '2026-12-31', paid: '2027-01-04')->pay_periods_per_year)->toBe(53);
});

it('keeps following the schedule when one payday moves for a holiday', function () {
    // Good Friday, March 26, 2027, paid the Thursday before.
    expect(payPeriodRun(payPeriodSchedule(PayFrequency::Weekly), '2027-03-26', paid: '2027-03-25')->pay_periods_per_year)->toBe(53);
});

it('keeps the count for the rest of the year, and starts over the next year', function () {
    $schedule = payPeriodSchedule(PayFrequency::Weekly);

    payPeriodRun($schedule, '2027-01-08', override: 52);
    expect(payPeriodRun($schedule, '2027-01-15')->pay_periods_per_year)->toBe(52);

    $voided = payPeriodRun($schedule, '2027-01-22', override: 53);
    $voided->forceFill(['status' => PayRunStatus::Void])->save();
    expect(payPeriodRun($schedule, '2027-01-29')->pay_periods_per_year)->toBe(52);

    $other = payPeriodSchedule(PayFrequency::Weekly);
    expect(payPeriodRun($other, '2027-01-29')->pay_periods_per_year)->toBe(53);
});

it('refuses a count the schedule cannot have', function () {
    payPeriodRun(payPeriodSchedule(PayFrequency::Biweekly), '2027-01-15', override: 53);
})->throws(ValidationException::class);

it('offers the choice on the form for weekly and biweekly schedules only, and saves it', function () {
    $biweekly = payPeriodSchedule(PayFrequency::Biweekly);
    $monthly = PayrollSchedule::factory()->create(['frequency' => PayFrequency::Monthly, 'periods_per_year' => 12]);
    $employee = EmployeePayrollProfile::query()->firstOrFail()->contact_id;

    $form = Livewire::test('pages::payroll.pay-runs.form', ['company' => $this->company])
        ->set('payroll_schedule_id', $monthly->id)
        ->assertDontSee('Pay periods in the year')
        ->set('payroll_schedule_id', $biweekly->id)
        ->assertSee('Pay periods in the year')
        ->set('period_start_date', '2027-01-02')
        ->set('period_end_date', '2027-01-15')
        ->set('pay_date', '2027-01-15')
        ->set("rows.{$employee}.selected", true);

    $form->set('pay_periods_override', '53')->call('calculate')->assertHasErrors('pay_periods_override');
    $form->set('pay_periods_override', '26')->call('calculate')->assertHasNoErrors();

    $run = PayRun::query()->firstOrFail();
    expect($run->pay_periods_override)->toBe(26)->and($run->pay_periods_per_year)->toBe(26);

    $this->get(route('pay-runs.show', ['company' => $this->company, 'payRun' => $run]))->assertDontSee('data-test="pay-periods-note"', false);

    Livewire::test('pages::payroll.pay-runs.form', ['company' => $this->company, 'payRun' => $run])
        ->assertSet('pay_periods_override', '26')
        ->set('pay_periods_override', '')
        ->call('calculate')
        ->assertHasNoErrors();

    expect($run->refresh()->pay_periods_override)->toBeNull()->and($run->pay_periods_per_year)->toBe(27);
    $this->get(route('pay-runs.show', ['company' => $this->company, 'payRun' => $run]))->assertSee('Tax and CPP are based on 27 pay periods in 2027.');
});
