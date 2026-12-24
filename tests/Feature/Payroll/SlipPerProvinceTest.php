<?php

/*
 * One T4 per province of employment, and box 26 on small pays.
 *
 * CRA, "T4 slip – Information for employers", box 10: "Fill out separate T4 slips
 * for each province or territory if your employee worked in more than one province
 * or territory in the year." Boxes 16 and 17: report CPP and QPP contributions of
 * the same year "using 2 separate T4 slips". The T4 XML is checked against the
 * CRA's schema package 1-27-1 (tests/fixtures/cra-xml/1-27-1).
 */

use App\Actions\Payroll\FinalizeSlipFiling;
use App\Actions\Payroll\SavePayRun;
use App\Actions\Payroll\UnlockSlipFiling;
use App\Enums\CompanyRole;
use App\Enums\DentalBenefitsCode;
use App\Enums\PayBasis;
use App\Enums\SlipType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\PayrollSchedule;
use App\Models\PayrollSlipFiling;
use App\Models\PayRun;
use App\Models\User;
use App\Services\Payroll\CalculatePayRun;
use App\Services\Pdf\PdfMerger;
use App\Services\Posting\PayRunPoster;
use App\Services\Reporting\Rl1SlipCalculator;
use App\Services\Reporting\T4SlipCalculator;
use App\Services\Reporting\T4XmlGenerator;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create([
        'name' => 'Maple Leaf Bakery', 'slug' => 'maple-leaf-bakery', 'address_country' => 'CA', 'features_payroll' => true,
        'payroll_business_number' => '123456789', 'payroll_rp_account' => 'RP0001',
        'payroll_contact_name' => 'Pat Payroll', 'payroll_contact_email' => 'pat@example.com', 'payroll_contact_phone' => '613-555-0101',
        'payroll_dental_benefits_code' => DentalBenefitsCode::NotEligible,
        'address_line1' => '1 Main St', 'address_city' => 'Ottawa', 'address_region' => 'ON', 'address_postal_code' => 'K1A 0B1',
    ]);
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
    $this->schedule = PayrollSchedule::factory()->create();
    $this->bank = Account::query()->where('code', '1000')->value('id');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

/** @param  array<string, mixed>  $profile */
function payrollSlipsEmployee(string $name, string $province, array $profile = []): Contact
{
    $contact = Contact::create(['display_name' => $name, 'first_name' => 'Robin', 'last_name' => $name, 'is_employee' => true, 'is_active' => true]);
    $model = EmployeePayrollProfile::factory()->create(array_merge([
        'contact_id' => $contact->id,
        'province_of_employment' => $province,
        'pay_basis' => PayBasis::Salary->value,
        'annual_salary_cents' => 5200000,
        'payroll_schedule_id' => test()->schedule->id,
        'td1_federal_claim_cents' => 1645200,
        'td1_provincial_claim_cents' => 1298900,
    ], $profile));
    $model->setSin('046454286');
    $model->save();

    return $contact->refresh();
}

function payrollSlipsMove(Contact $employee, string $province): void
{
    EmployeePayrollProfile::query()->where('contact_id', $employee->id)->firstOrFail()
        ->forceFill(['province_of_employment' => $province])->save();
}

function payrollSlipsPost(Contact $employee, string $payDate, ?float $hours = null, ?Contact $coworker = null): PayRun
{
    $run = app(SavePayRun::class)->handle([
        'payroll_schedule_id' => test()->schedule->id,
        'period_start_date' => $payDate,
        'period_end_date' => $payDate,
        'pay_date' => $payDate,
        'bank_account_id' => test()->bank,
        'lines' => [
            ['contact_id' => $employee->id, 'hours_worked' => $hours],
            ...($coworker !== null ? [['contact_id' => $coworker->id]] : []),
        ],
    ]);
    app(CalculatePayRun::class)->calculate($run);
    app(PayRunPoster::class)->post($run->fresh());

    return $run->fresh();
}

/** @return array<int, array<string, mixed>> */
function payrollSlipsT4(Contact $employee): array
{
    return collect(app(T4SlipCalculator::class)->slipsForYear(test()->company, 2026))->where('contact_id', $employee->id)->values()->all();
}

/** An employee paid twice in Ontario, then once in Quebec. */
function payrollSlipsMover(): Contact
{
    $employee = payrollSlipsEmployee('Mover', 'ON');
    payrollSlipsPost($employee, '2026-03-06');
    payrollSlipsPost($employee, '2026-03-20');
    payrollSlipsMove($employee, 'QC');
    payrollSlipsPost($employee, '2026-04-03');

    return $employee;
}

/** A one-slip-per-employee filing, as finalized before T4s were split by province. */
function payrollSlipsOldFiling(Contact $employee): PayrollSlipFiling
{
    $slips = payrollSlipsT4($employee);
    $old = $slips[0];
    foreach (['box14', 'box16', 'box16a', 'box17', 'box17a', 'box18', 'box22', 'box24', 'box26', 'box55', 'box56'] as $box) {
        $old[$box] = array_sum(array_column($slips, $box));
    }
    $old['province'] = 'QC';

    $filing = PayrollSlipFiling::create([
        'company_id' => test()->company->id, 'slip_type' => SlipType::T4->value, 'year' => 2026, 'finalized_at' => now(),
        'finalized_by_user_id' => test()->user->id,
        'summary' => ['slip_count' => 1] + app(T4SlipCalculator::class)->summary(test()->company, 2026),
    ]);
    $filing->lines()->create(['company_id' => test()->company->id, 'contact_id' => $employee->id, 'data' => $old]);

    return $filing;
}

it('makes a separate T4 for each province of employment', function () {
    $employee = payrollSlipsEmployee('Mover', 'AB');
    $first = payrollSlipsPost($employee, '2026-03-20')->lines->first();
    payrollSlipsMove($employee, 'BC');
    $second = payrollSlipsPost($employee, '2026-04-03')->lines->first();

    [$alberta, $bc] = payrollSlipsT4($employee);

    expect(payrollSlipsT4($employee))->toHaveCount(2)
        ->and($alberta['province'])->toBe('AB')
        ->and($alberta['box14'])->toBe((int) $first->gross_cents)
        ->and($alberta['box16'])->toBe($first->cppEmployeeCents())
        ->and($alberta['box22'])->toBe($first->incomeTaxCents())
        ->and($bc['province'])->toBe('BC')
        ->and($bc['box14'])->toBe((int) $second->gross_cents)
        ->and($bc['box18'])->toBe($second->eiEmployeeCents())
        ->and($bc['box22'])->toBe($second->incomeTaxCents());

    $summary = app(T4SlipCalculator::class)->summary($this->company, 2026);

    expect($summary['slip_count'])->toBe(2)
        ->and($summary['box14'])->toBe((int) $first->gross_cents + (int) $second->gross_cents)
        ->and($summary['box27'])->toBe($summary['box16']);
});

it('splits other information and taxable benefits by province too', function () {
    $employee = payrollSlipsEmployee('Mover', 'AB');
    $employee->payrollProfile->recurringItems()->createMany([
        ['kind' => 'deduction', 'code' => 'union', 'name' => 'Union dues', 'calc_type' => 'fixed', 'amount_cents' => 1000, 't4_box' => '44', 'is_active' => true, 'line_order' => 0],
        ['kind' => 'contribution', 'code' => 'life', 'name' => 'Group life', 'calc_type' => 'fixed', 'amount_cents' => 2000, 't4_box' => '40', 'is_active' => true, 'line_order' => 1,
            'taxable_federal' => true, 'taxable_provincial' => true, 'cpp_qpp' => true, 'ei_insurable_earnings' => false, 'wcb_eligible' => false],
    ]);
    payrollSlipsPost($employee, '2026-03-06');
    payrollSlipsPost($employee, '2026-03-20');
    payrollSlipsMove($employee, 'BC');
    payrollSlipsPost($employee, '2026-04-03');

    [$alberta, $bc] = payrollSlipsT4($employee);

    expect($alberta['other'])->toEqual(['44' => 2000, '40' => 4000])
        ->and($alberta['box14'])->toBe(404000)
        ->and($bc['other'])->toEqual(['44' => 1000, '40' => 2000])
        ->and($bc['box14'])->toBe(202000);
});

it('puts CPP and QPP on separate T4s after an Ontario to Quebec move, with an RL-1 for the Quebec part only', function () {
    $employee = payrollSlipsMover();

    [$ontario, $quebec] = payrollSlipsT4($employee);
    $rl1 = app(Rl1SlipCalculator::class)->slipsForYear($this->company, 2026);

    expect($ontario['province'])->toBe('ON')
        ->and($ontario['box16'])->toBeGreaterThan(0)
        ->and($ontario['box17'])->toBe(0)
        ->and($ontario['box55'])->toBe(0)
        ->and($quebec['province'])->toBe('QC')
        ->and($quebec['box16'])->toBe(0)
        ->and($quebec['box17'])->toBeGreaterThan(0)
        ->and($quebec['box55'])->toBeGreaterThan(0)
        ->and($rl1)->toHaveCount(1)
        ->and($rl1[0]['boxA'])->toBe(200000)
        ->and($rl1[0]['boxA'])->toBe($quebec['box14'])
        ->and($rl1[0]['boxBA'])->toBe($quebec['box17'])
        ->and($rl1[0]['boxC'])->toBe($quebec['box18'])
        ->and($rl1[0]['boxG'])->toBe($quebec['box26']);
});

it('files both T4s in the CRA XML, valid against the CRA schema', function () {
    payrollSlipsMover();
    $calc = app(T4SlipCalculator::class);
    $generator = app(T4XmlGenerator::class);
    $slips = $calc->slipsForYear($this->company, 2026);
    $xml = $generator->generate($this->company, 2026, $slips, $calc->summary($this->company, 2026));

    $doc = new DOMDocument;
    $doc->loadXML($xml);
    $x = new DOMXPath($doc);
    $t4 = '/Submission/Return/T4';
    $amount = fn (int $cents): string => number_format($cents / 100, 2, '.', '');

    expect($generator->readiness($this->company, 2026, $slips)->errors)->toBe([])
        ->and($doc->schemaValidate(base_path('tests/fixtures/cra-xml/1-27-1/T619_T4.xsd')))->toBeTrue()
        ->and($x->query("$t4/T4Slip"))->toHaveCount(2)
        ->and($x->evaluate("string($t4/T4Slip[1]/empt_prov_cd)"))->toBe('ON')
        ->and($x->evaluate("string($t4/T4Slip[1]/T4_AMT/cpp_cntrb_amt)"))->toBe($amount($slips[0]['box16']))
        ->and($x->query("$t4/T4Slip[1]/T4_AMT/qpp_cntrb_amt")->length)->toBe(0)
        ->and($x->query("$t4/T4Slip[1]/prov_pip_xmpt_cd")->length)->toBe(0)
        ->and($x->evaluate("string($t4/T4Slip[2]/empt_prov_cd)"))->toBe('QC')
        ->and($x->evaluate("string($t4/T4Slip[2]/T4_AMT/qpp_cntrb_amt)"))->toBe($amount($slips[1]['box17']))
        ->and($x->query("$t4/T4Slip[2]/T4_AMT/cpp_cntrb_amt")->length)->toBe(0)
        ->and($x->evaluate("string($t4/T4Slip[1]/sin)"))->toBe($x->evaluate("string($t4/T4Slip[2]/sin)"))
        ->and($x->evaluate("string($t4/T4Summary/slp_cnt)"))->toBe('2')
        ->and($x->evaluate("string($t4/T4Summary/T4_TAMT/tot_empt_incamt)"))->toBe('6000.00');
});

it('reports an exemption in the CRA XML only on a slip with no contributions or earnings under that plan', function () {
    // CRA, "T4 slip – Information for employers", box 28: exempt for the full
    // reporting period, and never with an amount in boxes 16 to 17A or 26 (CPP/QPP),
    // 18 or 24 (EI), 55 or 56 (PPIP).
    $codes = function (string $province): array {
        $calc = app(T4SlipCalculator::class);
        $slips = $calc->slipsForYear($this->company, 2026);
        $doc = new DOMDocument;
        $doc->loadXML(app(T4XmlGenerator::class)->generate($this->company, 2026, $slips, $calc->summary($this->company, 2026)));
        $x = new DOMXPath($doc);
        $slip = "/Submission/Return/T4/T4Slip[empt_prov_cd='{$province}']";

        return array_map(fn (string $code): string => $x->evaluate("string({$slip}/{$code})"), ['cpp_qpp_xmpt_cd', 'ei_xmpt_cd', 'prov_pip_xmpt_cd']);
    };

    // Paid in Quebec, then exempted partway through the year.
    $employee = payrollSlipsEmployee('Stopper', 'QC');
    payrollSlipsPost($employee, '2026-03-06');
    $employee->payrollProfile->forceFill(['cpp_exempt' => true, 'ei_exempt' => true, 'qpip_exempt' => true])->save();
    payrollSlipsPost($employee, '2026-03-20');

    expect($codes('QC'))->toBe(['0', '0', '0']);

    // The Ontario pay after that has no CPP or EI at all, so that slip is exempt.
    payrollSlipsMove($employee, 'ON');
    payrollSlipsPost($employee, '2026-04-03');

    expect($codes('QC'))->toBe(['0', '0', '0'])
        ->and($codes('ON'))->toBe(['1', '1', '']);
});

it('keeps a QPIP exemption for the Quebec slip when the employee moves away', function () {
    $employee = payrollSlipsEmployee('Exempt Mover', 'QC', ['qpip_exempt' => true]);
    payrollSlipsPost($employee, '2026-03-06');

    Livewire::test('pages::payroll.employees.form', ['company' => $this->company, 'contact' => $employee])
        ->set('province_of_employment', 'ON')
        ->call('save')
        ->assertHasNoErrors();

    $calc = app(T4SlipCalculator::class);
    $xml = app(T4XmlGenerator::class)->generate($this->company, 2026, $calc->slipsForYear($this->company, 2026), $calc->summary($this->company, 2026));

    expect($employee->payrollProfile->fresh()->province_of_employment)->toBe('ON')
        ->and($xml)->toContain('<prov_pip_xmpt_cd>1</prov_pip_xmpt_cd>');
});

it('makes no slip for a province with no pay when the employee has another', function () {
    $employee = payrollSlipsEmployee('On Leave', 'ON', ['pay_basis' => PayBasis::Hourly->value, 'hourly_rate_cents' => 2000, 'annual_salary_cents' => null]);
    payrollSlipsPost($employee, '2026-03-20', 80);
    payrollSlipsMove($employee, 'QC');
    payrollSlipsPost($employee, '2026-04-03', 0, payrollSlipsEmployee('Coworker', 'ON'));

    expect(array_column(payrollSlipsT4($employee), 'province'))->toBe(['ON'])
        ->and(app(T4SlipCalculator::class)->summary($this->company, 2026)['slip_count'])->toBe(2)
        ->and(app(Rl1SlipCalculator::class)->slipsForYear($this->company, 2026))->toBe([])
        ->and(app(FinalizeSlipFiling::class)->handle($this->company, SlipType::T4, 2026)->lines)->toHaveCount(2);
});

it('keeps the only slip of an employee with no pay, and one with nothing but other information', function () {
    $employee = payrollSlipsEmployee('No Pay', 'QC', ['pay_basis' => PayBasis::Hourly->value, 'hourly_rate_cents' => 2000, 'annual_salary_cents' => null]);
    $coworker = payrollSlipsEmployee('Coworker', 'ON');
    payrollSlipsPost($employee, '2026-03-20', 0, $coworker);

    expect(payrollSlipsT4($employee))->toHaveCount(1)
        ->and(app(Rl1SlipCalculator::class)->slipsForYear($this->company, 2026))->toHaveCount(1);

    $member = payrollSlipsEmployee('Pension Member', 'AB', ['pay_basis' => PayBasis::Hourly->value, 'hourly_rate_cents' => 2000, 'annual_salary_cents' => null]);
    payrollSlipsPost($member, '2026-03-20', 80);
    payrollSlipsMove($member, 'BC');
    // The employer still pays into the pension plan (box 52) while there is no pay.
    $member->payrollProfile->recurringItems()->create(['kind' => 'contribution', 'code' => 'pa', 'name' => 'Pension adjustment', 'calc_type' => 'fixed', 'amount_cents' => 5000, 't4_box' => '52', 'is_active' => true,
        'line_order' => 0, 'taxable_federal' => false, 'taxable_provincial' => false, 'cpp_qpp' => false, 'ei_insurable_earnings' => false, 'wcb_eligible' => false]);
    payrollSlipsPost($member, '2026-04-03', 0, $coworker);

    expect(array_column(payrollSlipsT4($member), 'province'))->toBe(['AB', 'BC']);
});

it('finalizes both slips and gives the employee both in the portal', function () {
    $employee = payrollSlipsMover();
    $filing = app(FinalizeSlipFiling::class)->handle($this->company, SlipType::T4, 2026);

    expect($filing->lines()->orderBy('province')->pluck('province')->all())->toBe(['ON', 'QC'])
        ->and($filing->summary['slip_count'])->toBe(2);

    actingAsPortalContact($employee);

    Livewire::test('pages::employee-portal.dashboard', ['company' => $this->company])
        ->assertSee(__(':year (:count slips)', ['year' => 2026, 'count' => 2]));

    $response = $this->get(route('employee-portal.t4.pdf', ['company' => $this->company->slug, 'year' => 2026]))->assertOk();

    expect(app(PdfMerger::class)->pageCount((string) file_get_contents($response->baseResponse->getFile()->getPathname())))->toBe(2);
});

it('finalizes one RL-1 for an employee who moved to Quebec', function () {
    $employee = payrollSlipsMover();
    $filing = app(FinalizeSlipFiling::class)->handle($this->company, SlipType::Rl1, 2026);

    expect($filing->lines)->toHaveCount(1);

    actingAsPortalContact($employee);

    Livewire::test('pages::employee-portal.dashboard', ['company' => $this->company])
        ->assertSeeHtml('data-test="rl1-link"')
        ->assertDontSee(__(':year (:count slips)', ['year' => 2026, 'count' => 2]));
});

it('shows, prints and exports each province’s slip on the T4 page', function () {
    $employee = payrollSlipsMover();

    $page = Livewire::test('pages::payroll.reports.t4', ['company' => $this->company, 'year' => 2026])
        ->assertSeeHtml('data-test="t4-province-ON"')
        ->assertSeeHtml('data-test="t4-province-QC"');

    $page->call('printSlip', $employee->id, 'ON')->assertFileDownloaded('t4-'.$employee->id.'-ON-2026.pdf');
    $page->call('printSlip', $employee->id, 'QC')->assertFileDownloaded('t4-'.$employee->id.'-QC-2026.pdf');

    $page->call('exportCsv');
    $csv = base64_decode($page->effects['download']['content']);

    expect($csv)->toContain('Box 10')
        ->and(substr_count($csv, 'Mover'))->toBe(2);
});

it('keeps a filing finalized with one slip per employee as issued, and says how to correct it', function () {
    $employee = payrollSlipsMover();
    $filing = payrollSlipsOldFiling($employee);

    Livewire::test('pages::payroll.reports.t4', ['company' => $this->company, 'year' => 2026])
        ->assertSet('summary.slip_count', 1)
        ->assertSeeHtml('data-test="t4-outdated-filing-note"')
        ->assertSee(__(':name has both CPP and QPP contributions on one T4 slip for :year. The CRA needs a separate T4 slip for each province of employment. Unlock the slips and finalize them again.', ['name' => 'Mover', 'year' => 2026]));

    actingAsPortalContact($employee);
    $this->get(route('employee-portal.t4.pdf', ['company' => $this->company->slug, 'year' => 2026]))->assertOk();
    actingAs($this->user, 'web');

    // Unlocking and finalizing again gives one slip per province.
    app(UnlockSlipFiling::class)->handle($filing);
    $filing = app(FinalizeSlipFiling::class)->handle($this->company, SlipType::T4, 2026);

    expect($filing->lines)->toHaveCount(2);

    Livewire::test('pages::payroll.reports.t4', ['company' => $this->company, 'year' => 2026])
        ->assertDontSeeHtml('data-test="t4-outdated-filing-note"');
});

it('points out an older filing only when its province or box 26 is wrong', function () {
    $employee = payrollSlipsEmployee('Stayer', 'ON');
    payrollSlipsPost($employee, '2026-03-20');
    $filing = payrollSlipsOldFiling($employee);
    $page = fn () => Livewire::test('pages::payroll.reports.t4', ['company' => $this->company, 'year' => 2026]);

    // Finalized after a later move, so box 10 was the new province.
    $page()->assertSeeHtml('data-test="t4-outdated-filing-note"');

    $line = $filing->lines()->first();
    $line->forceFill(['data' => ['province' => 'ON'] + $line->data])->save();

    $page()->assertDontSeeHtml('data-test="t4-outdated-filing-note"');

    $line->forceFill(['data' => ['box26' => 0] + $line->data])->save();

    $page()->assertSeeHtml('data-test="t4-outdated-filing-note"');
});

it('counts a pay under the per-period CPP exemption in box 26', function () {
    $employee = payrollSlipsEmployee('Part Timer', 'ON', ['pay_basis' => PayBasis::Hourly->value, 'hourly_rate_cents' => 2000, 'annual_salary_cents' => null]);

    // 5 h × $20 = $100, under $3,500 / 26 = $134.61: no CPP, but pensionable.
    payrollSlipsPost($employee, '2026-03-20', 5);
    [$slip] = payrollSlipsT4($employee);

    expect($slip['box14'])->toBe(10000)
        ->and($slip['box16'])->toBe(0)
        ->and($slip['box26'])->toBe(10000);
});

describe('pay runs calculated before 1.6.0, which stored no pensionable earnings for a pay under the exemption', function () {
    /** Put a posted run back the way an older release stored it. */
    function payrollSlipsAsOldRun(PayRun $run): void
    {
        DB::table('pay_runs')->where('id', $run->id)->update(['pay_periods_per_year' => null]);
        DB::table('pay_run_lines')->where('pay_run_id', $run->id)->update(['cpp_pensionable_cents' => 0]);
    }

    function payrollSlipsPartTimer(string $province, array $profile = []): Contact
    {
        return payrollSlipsEmployee('Part Timer '.$province, $province, array_merge([
            'pay_basis' => PayBasis::Hourly->value, 'hourly_rate_cents' => 2000, 'annual_salary_cents' => null,
        ], $profile));
    }

    it('still counts those pays in T4 box 26 and RL-1 box G, without changing the posted run', function () {
        $ontario = payrollSlipsPartTimer('ON');
        $quebec = payrollSlipsPartTimer('QC');
        foreach ([$ontario, $quebec] as $employee) {
            payrollSlipsAsOldRun(payrollSlipsPost($employee, '2026-03-06', 5));
            payrollSlipsPost($employee, '2026-03-20', 5);
        }

        expect(payrollSlipsT4($ontario)[0]['box26'])->toBe(20000)
            ->and(payrollSlipsT4($quebec)[0]['box26'])->toBe(20000)
            ->and(app(Rl1SlipCalculator::class)->slipsForYear($this->company, 2026)[0]['boxG'])->toBe(20000)
            ->and((int) DB::table('pay_run_lines')->where('contact_id', $ontario->id)->min('cpp_pensionable_cents'))->toBe(0);
    });

    it('leaves out an employee who is CPP exempt, or outside the plan’s ages', function () {
        $exempt = payrollSlipsPartTimer('ON', ['cpp_exempt' => true]);
        $over70 = payrollSlipsPartTimer('AB', ['date_of_birth' => '1950-05-01']);
        $under18 = payrollSlipsPartTimer('BC', ['date_of_birth' => '2010-05-01']);
        $over72 = payrollSlipsPartTimer('QC', ['date_of_birth' => '1951-05-01']);

        foreach ([$exempt, $over70, $under18, $over72] as $employee) {
            payrollSlipsAsOldRun(payrollSlipsPost($employee, '2026-03-06', 5));

            expect(payrollSlipsT4($employee)[0]['box26'])->toBe(0);
        }
    });

    it('still counts a small pay after the employee becomes exempt, or moves to Quebec with a CPT30 on file', function () {
        // QPP exempt is turned on when the employee files an RR-50-V, after these pays.
        $elected = payrollSlipsPartTimer('QC');
        payrollSlipsAsOldRun(payrollSlipsPost($elected, '2026-03-06', 5));
        payrollSlipsPost($elected, '2026-03-20', 50);
        $elected->payrollProfile->forceFill(['cpp_exempt' => true])->save();

        expect(payrollSlipsT4($elected)[0]['box26'])->toBe(10000 + 100000)
            ->and(app(Rl1SlipCalculator::class)->slipsForYear($this->company, 2026)[0]['boxG'])->toBe(10000 + 100000);

        // A CPT30 stopped CPP on February 1, so this Ontario pay isn't pensionable.
        $stopped = payrollSlipsPartTimer('ON', ['date_of_birth' => '1959-05-01', 'cpt30_election_date' => '2026-01-10', 'qpip_exempt' => false]);
        payrollSlipsAsOldRun(payrollSlipsPost($stopped, '2026-03-06', 5));

        Livewire::test('pages::payroll.employees.form', ['company' => $this->company, 'contact' => $stopped->fresh()])
            ->set('province_of_employment', 'QC')
            ->call('save')
            ->assertHasNoErrors();

        expect($stopped->payrollProfile->fresh())
            ->province_of_employment->toBe('QC')
            ->cpt30_election_date->toDateString()->toBe('2026-01-10')
            ->and(payrollSlipsT4($stopped)[0]['box26'])->toBe(0);
    });

    it('leaves out a larger pay with no pensionable earnings, and stops at the year’s maximum', function () {
        $employee = payrollSlipsPartTimer('ON');
        // 50 h × $20 = $1,000 is over the exemption: its stored 0 has another reason.
        payrollSlipsAsOldRun(payrollSlipsPost($employee, '2026-03-06', 50));
        expect(payrollSlipsT4($employee)[0]['box26'])->toBe(0);

        // $50 short of the 2026 additional maximum ($85,000), a $100 pay adds $50.
        $high = payrollSlipsEmployee('High Earner', 'ON', ['annual_salary_cents' => 8495000 * 26]);
        payrollSlipsPost($high, '2026-03-06');
        $high->payrollProfile->forceFill(['pay_basis' => PayBasis::Hourly->value, 'hourly_rate_cents' => 2000, 'annual_salary_cents' => null])->save();
        payrollSlipsAsOldRun(payrollSlipsPost($high, '2026-03-20', 5));

        expect(payrollSlipsT4($high)[0]['box26'])->toBe(8500000);
    });
});
