<?php

/*
 * A pay item's Tax treatment boxes: Federal and Provincial each count on their own
 * side, and WCB eligible decides the workers' compensation levy.
 *
 * CRA, "T4 slip – Information for employers", box 26: a benefit Revenu Québec taxes
 * and the CRA doesn't is left out of box 14 ("Since the benefit is not taxable
 * outside of Quebec, it is not income").
 */

use App\Actions\Payroll\SaveEmployeePayrollProfile;
use App\Actions\Payroll\SavePayRun;
use App\Actions\Payroll\SaveWorkersCompSettings;
use App\Enums\PayBasis;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\PayrollSchedule;
use App\Models\PayRunLine;
use App\Services\Payroll\CalculatePayRun;
use App\Services\Posting\PayRunPoster;
use App\Services\Reporting\Rl1SlipCalculator;
use App\Services\Reporting\T4SlipCalculator;
use App\Services\Reporting\WorkersCompRemittanceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true, 'cnesst_rate_bp' => 165]);
    app()->instance('current_company', $this->company);
    $this->schedule = PayrollSchedule::factory()->create();
    $this->bank = Account::query()->where('code', '1000')->value('id');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** @param  array<int, array<string, mixed>>  $items */
function payrollSlipsTreatedEmployee(string $province, array $items = []): Contact
{
    $employee = Contact::create(['display_name' => 'Treated '.fake()->unique()->uuid(), 'is_employee' => true]);

    app(SaveEmployeePayrollProfile::class)->handle([
        'contact_id' => $employee->id,
        'province_of_employment' => $province,
        'pay_basis' => PayBasis::Salary->value,
        'annual_salary_cents' => 7800000,
        'payroll_schedule_id' => test()->schedule->id,
        'td1_federal_claim_cents' => 1645200,
        'td1_provincial_claim_cents' => $province === 'QC' ? 1895200 : 1298900,
        'vacation_policy' => 'accrue',
        'vacation_rate_bp' => 400,
        'recurring_items' => $items,
    ]);

    return $employee;
}

function payrollSlipsTreatedLine(Contact $employee, string $payDate = '2026-03-20', bool $post = true): PayRunLine
{
    $run = app(SavePayRun::class)->handle([
        'payroll_schedule_id' => test()->schedule->id,
        'period_start_date' => $payDate,
        'period_end_date' => $payDate,
        'pay_date' => $payDate,
        'bank_account_id' => test()->bank,
        'lines' => [['contact_id' => $employee->id]],
    ]);
    app(CalculatePayRun::class)->calculate($run);

    if ($post) {
        app(PayRunPoster::class)->post($run->fresh());
    }

    return $run->fresh()->lines()->where('contact_id', $employee->id)->firstOrFail();
}

/** @return array<string, mixed> */
function payrollSlipsTreatedItem(string $kind, array $overrides = []): array
{
    return array_merge(['kind' => $kind, 'code' => 'item', 'name' => 'Item', 'calc_type' => 'fixed', 'amount_cents' => 20000], $overrides);
}

/** @return array{t4: array<string, mixed>, rl1: ?array<string, mixed>} */
function payrollSlipsTreatedSlips(Contact $employee): array
{
    return [
        't4' => collect(app(T4SlipCalculator::class)->slipsForYear(test()->company, 2026))->firstWhere('contact_id', $employee->id),
        'rl1' => collect(app(Rl1SlipCalculator::class)->slipsForYear(test()->company, 2026))->firstWhere('contact_id', $employee->id),
    ];
}

it('taxes a Quebec-only benefit in Quebec and leaves it out of federal tax and T4 box 14', function () {
    // An employer-paid private health plan premium.
    $base = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('QC'));
    $employee = payrollSlipsTreatedEmployee('QC', [payrollSlipsTreatedItem('contribution', [
        'type' => 'insurance', 't4_box' => '40', 'cpp_qpp' => true,
        'taxable_federal' => false, 'taxable_provincial' => true, 'ei_insurable_earnings' => false,
    ])]);
    $line = payrollSlipsTreatedLine($employee);
    ['t4' => $t4, 'rl1' => $rl1] = payrollSlipsTreatedSlips($employee);

    // The QPP on the benefit is the only thing that moves federal tax (its first
    // additional part is deductible and its base part is a credit).
    expect($line->federalTaxCents())->toBeLessThanOrEqual($base->federalTaxCents())
        ->and($line->quebecTaxCents())->toBeGreaterThan($base->quebecTaxCents())
        ->and($t4['box14'])->toBe((int) $line->gross_cents)
        ->and($t4['other'])->toBe([])
        // Pensionable, so box 26 is more than box 14, as the CRA expects.
        ->and($t4['box26'])->toBe((int) $line->gross_cents + 20000)
        ->and($rl1['boxA'])->toBe((int) $line->gross_cents + 20000)
        // The employer still pays for it.
        ->and((int) $line->contributions->first()->amount_cents)->toBe(20000);
});

it('taxes a federal-only item federally and leaves it out of RL-1 box A', function () {
    $base = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('QC'));
    $employee = payrollSlipsTreatedEmployee('QC', [payrollSlipsTreatedItem('contribution', [
        't4_box' => '40', 'taxable_federal' => true, 'taxable_provincial' => false, 'cpp_qpp' => false, 'ei_insurable_earnings' => false,
    ])]);
    $line = payrollSlipsTreatedLine($employee);
    ['t4' => $t4, 'rl1' => $rl1] = payrollSlipsTreatedSlips($employee);

    expect($line->federalTaxCents())->toBeGreaterThan($base->federalTaxCents())
        ->and($line->quebecTaxCents())->toBe($base->quebecTaxCents())
        ->and($t4['box14'])->toBe((int) $line->gross_cents + 20000)
        ->and($t4['other'])->toEqual(['40' => 20000])
        ->and($rl1['boxA'])->toBe((int) $line->gross_cents);
});

it('withholds each tax on its own base outside Quebec too', function () {
    $off = ['cpp_qpp' => false, 'ei_insurable_earnings' => false, 'qpip' => false];
    $base = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON'));
    $both = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', $off)]));
    $federal = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', ['taxable_provincial' => false] + $off)]));
    $provincial = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', ['taxable_federal' => false] + $off)]));

    expect($federal->federalTaxCents())->toBe($both->federalTaxCents())
        ->and($federal->provincialTaxCents())->toBe($base->provincialTaxCents())
        ->and($provincial->federalTaxCents())->toBe($base->federalTaxCents())
        ->and($provincial->provincialTaxCents())->toBe($both->provincialTaxCents())
        ->and($both->federalTaxCents())->toBeGreaterThan($base->federalTaxCents())
        ->and($both->provincialTaxCents())->toBeGreaterThan($base->provincialTaxCents());
});

it('leaves cash pay that isn’t taxable out of box 14 and box A', function () {
    $employee = payrollSlipsTreatedEmployee('QC', [payrollSlipsTreatedItem('earning', ['taxable_federal' => false, 'taxable_provincial' => false])]);
    $line = payrollSlipsTreatedLine($employee);
    ['t4' => $t4, 'rl1' => $rl1] = payrollSlipsTreatedSlips($employee);

    expect((int) $line->gross_cents)->toBe(320000)
        ->and($t4['box14'])->toBe(300000)
        ->and($rl1['boxA'])->toBe(300000)
        ->and($t4['box24'])->toBe(320000);
});

it('takes a pre-tax deduction off the tax its box names', function () {
    $line = fn (bool $federal, bool $provincial): PayRunLine => payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('QC', [
        payrollSlipsTreatedItem('deduction', ['pre_tax_federal' => $federal, 'pre_tax_provincial' => $provincial]),
    ]));
    [$none, $both, $federal, $provincial] = [$line(false, false), $line(true, true), $line(true, false), $line(false, true)];

    expect($both->federalTaxCents())->toBeLessThan($none->federalTaxCents())
        ->and($both->quebecTaxCents())->toBeLessThan($none->quebecTaxCents())
        ->and([$federal->federalTaxCents(), $federal->quebecTaxCents()])->toBe([$both->federalTaxCents(), $none->quebecTaxCents()])
        ->and([$provincial->federalTaxCents(), $provincial->quebecTaxCents()])->toBe([$none->federalTaxCents(), $both->quebecTaxCents()]);
});

it('keeps the boxes apart for an item taxed by the bonus method, year to date included', function () {
    $bonus = ['tax_as_bonus' => true, 'amount_cents' => 500000, 'cpp_qpp' => false, 'ei_insurable_earnings' => false, 'qpip' => false];
    $base = payrollSlipsTreatedEmployee('ON');
    $both = payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', $bonus)]);
    $provincial = payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', ['taxable_federal' => false] + $bonus)]);

    foreach (['2026-03-20', '2026-04-03'] as $payDate) {
        [$b, $f, $p] = [payrollSlipsTreatedLine($base, $payDate), payrollSlipsTreatedLine($both, $payDate), payrollSlipsTreatedLine($provincial, $payDate)];

        expect($p->federalTaxCents())->toBe($b->federalTaxCents())
            ->and($p->provincialTaxCents())->toBe($f->provincialTaxCents())
            ->and($f->federalTaxCents())->toBeGreaterThan($b->federalTaxCents());
    }
});

it('leaves pay that isn’t WCB eligible out of the levy and the workers’ compensation report', function () {
    app(SaveWorkersCompSettings::class)->handle($this->company, [['province' => 'ON', 'rate' => '2.00', 'annual_max' => '']]);

    $eligible = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning')]));
    $not = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', ['wcb_eligible' => false])]));
    $summary = app(WorkersCompRemittanceCalculator::class)->summary($this->company, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'));

    // $3,000 of salary, and the $200 item only when it is eligible, at $2 per $100.
    expect($eligible->wcEmployerCents())->toBe(6400)
        ->and($not->wcEmployerCents())->toBe(6000)
        ->and((int) $not->gross_cents)->toBe(320000)
        ->and($summary['wc_cents'])->toBe(12400)
        ->and($summary['gross_assessable_cents'])->toBe(320000 + 300000)
        ->and(app(WorkersCompRemittanceCalculator::class)->rows($this->company, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'))[1]['assessable_cents'])->toBe(300000);
});

it('charges the levy on a benefit whose WCB eligible box is ticked', function () {
    app(SaveWorkersCompSettings::class)->handle($this->company, [['province' => 'ON', 'rate' => '2.00', 'annual_max' => '']]);

    $ticked = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('contribution', ['wcb_eligible' => true])]));
    $default = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('contribution')]));

    expect($ticked->wcEmployerCents())->toBe(6400)
        ->and($default->wcEmployerCents())->toBe(6000)
        ->and((int) $ticked->net_cents)->toBe((int) $default->net_cents);
});

it('counts only eligible pay toward the annual maximum, and gross for runs calculated before it was recorded', function () {
    app(SaveWorkersCompSettings::class)->handle($this->company, [['province' => 'ON', 'rate' => '2.00', 'annual_max' => '5000']]);
    $employee = payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', ['wcb_eligible' => false])]);

    expect(payrollSlipsTreatedLine($employee, '2026-03-06')->wcEmployerCents())->toBe(6000)
        // $5,000 − $3,000 leaves $2,000.
        ->and(payrollSlipsTreatedLine($employee, '2026-03-20', post: false)->wcEmployerCents())->toBe(4000);

    DB::table('pay_run_lines')->where('contact_id', $employee->id)->update(['wc_assessable_cents' => null]);

    // The earlier run was charged on its $3,200 gross, which leaves $1,800.
    expect(payrollSlipsTreatedLine($employee, '2026-03-20', post: false)->wcEmployerCents())->toBe(3600);
});

it('follows the WCB eligible box for Quebec’s CNESST premium', function () {
    $eligible = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('QC', [payrollSlipsTreatedItem('earning')]));
    $not = payrollSlipsTreatedLine(payrollSlipsTreatedEmployee('QC', [payrollSlipsTreatedItem('earning', ['wcb_eligible' => false])]));

    expect($eligible->cnesstEmployerCents())->toBe(5280)   // $3,200 × 1.65%
        ->and($not->cnesstEmployerCents())->toBe(4950)     // $3,000 × 1.65%
        ->and($not->eiEmployeeCents())->toBe($eligible->eiEmployeeCents());
});

it('leaves slips and reports for runs calculated before the boxes were kept apart as they were', function () {
    $employee = payrollSlipsTreatedEmployee('QC', [payrollSlipsTreatedItem('contribution', [
        'taxable_federal' => false, 'taxable_provincial' => true, 'cpp_qpp' => false, 'ei_insurable_earnings' => false,
    ])]);
    $line = payrollSlipsTreatedLine($employee);
    DB::table('pay_run_line_earnings')->where('pay_run_line_id', $line->id)->update(['taxable_federal' => null, 'taxable_provincial' => null]);

    ['t4' => $t4, 'rl1' => $rl1] = payrollSlipsTreatedSlips($employee);

    // Federal tax was withheld on the benefit then, so it stays in box 14.
    expect($t4['box14'])->toBe((int) $line->gross_cents + 20000)
        ->and($rl1['boxA'])->toBe((int) $line->gross_cents + 20000);
});

it('offers only the boxes that do something, and keeps what older ones held', function () {
    $employee = payrollSlipsTreatedEmployee('ON', [payrollSlipsTreatedItem('earning', ['primary_earnings' => true])]);

    Livewire::actingAs(actAsCompanyOwner($this->company))
        ->test('pages::payroll.employees.form', ['company' => $this->company, 'contact' => $employee])
        ->assertSee(__('Taxable — Federal'))
        ->assertSee(__('WCB eligible'))
        ->assertDontSee('Primary earnings')
        ->assertDontSee('EI insurable — hours')
        ->assertDontSee('Stat holiday eligible')
        ->assertDontSee('Stat holiday payout')
        ->call('save')
        ->assertHasNoErrors();

    expect((bool) $employee->payrollProfile->fresh()->recurringItems->first()->primary_earnings)->toBeTrue();
});
