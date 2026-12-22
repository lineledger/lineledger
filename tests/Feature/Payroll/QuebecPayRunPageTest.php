<?php

use App\Actions\Payroll\AdjustPayRunLine;
use App\Actions\Payroll\IssuePayrollCheques;
use App\Actions\Payroll\SavePayRun;
use App\Enums\PayBasis;
use App\Http\Controllers\Payroll\PrintPayStubController;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\JournalLine;
use App\Models\PayrollSchedule;
use App\Models\PayRun;
use App\Models\PayRunLine;
use App\Services\Payroll\CalculatePayRun;
use App\Services\Posting\PayRunPoster;
use App\Services\Printing\ChequePdfRenderer;
use App\Services\Reporting\PayStatementYtdCalculator;
use App\Services\Reporting\PdfExporter;
use App\Services\Reporting\QuebecRemittanceCalculator;
use App\Services\Reporting\Rl1SlipCalculator;
use App\Support\Locales;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true, 'locale' => 'en']);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->schedule = PayrollSchedule::factory()->create();
    $this->bank = Account::query()->where('code', '1000')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    Locales::apply('en');
});

function quebecPageEmployee(string $name, string $province): Contact
{
    $contact = Contact::create(['display_name' => $name, 'is_employee' => true]);
    EmployeePayrollProfile::factory()->create([
        'contact_id' => $contact->id,
        'province_of_employment' => $province,
        'pay_basis' => PayBasis::Salary->value,
        // Enough for QPP2/CPP2 to matter over a year, though not on a first pay.
        'annual_salary_cents' => 7800000,
        'payroll_schedule_id' => test()->schedule->id,
    ]);

    return $contact;
}

function quebecPageRun(Contact ...$employees): PayRun
{
    $run = app(SavePayRun::class)->handle([
        'payroll_schedule_id' => test()->schedule->id,
        'period_start_date' => '2025-06-01',
        'period_end_date' => '2025-06-14',
        'pay_date' => '2025-06-20',
        'bank_account_id' => test()->bank->id,
        'lines' => array_map(fn (Contact $c): array => ['contact_id' => $c->id], $employees),
    ]);
    app(CalculatePayRun::class)->calculate($run);

    return $run->fresh()->load('lines');
}

function quebecPage(PayRun $run)
{
    return Livewire::test('pages::payroll.pay-runs.show', ['company' => test()->company, 'payRun' => $run]);
}

/** @return list<string> */
function quebecPageColumns(PayRun $run): array
{
    return array_column(quebecPage($run)->instance()->deductionColumns, 'label');
}

it('keeps the usual columns and Adjust fields on a run with nobody in Quebec', function () {
    $run = quebecPageRun(quebecPageEmployee('Al Berta', 'AB'));

    expect(quebecPageColumns($run))->toBe(['CPP', 'EI', 'Fed tax', 'Prov tax']);

    quebecPage($run)
        ->assertDontSeeHtml('data-test="pay-run-totals"')
        ->call('openAdjust', $run->lines->first()->id)
        ->assertSeeHtml(['wire:model="adj_cpp"', 'wire:model="adj_cpp2"', 'wire:model="adj_provincial"'])
        ->assertDontSeeHtml(['wire:model="adj_qpp"', 'wire:model="adj_quebec"']);
});

it('shows the Quebec withholdings so each row and the totals add up to net', function () {
    $quebec = quebecPageEmployee('Quincy Québec', 'QC');
    $quebec->payrollProfile->recurringItems()->create([
        'company_id' => $this->company->id, 'kind' => 'deduction', 'code' => 'rrsp', 'name' => 'RRSP', 'calc_type' => 'fixed', 'amount_cents' => 5000, 'is_active' => true,
    ]);
    $run = quebecPageRun($quebec, quebecPageEmployee('Al Berta', 'AB'));

    expect(quebecPageColumns($run))->toBe(['CPP', 'QPP', 'EI', 'QPIP', 'Fed tax', 'Prov tax', 'Quebec tax', 'Other ded.']);

    $page = quebecPage($run)->assertSeeHtml('data-test="pay-run-totals"');
    $columns = $page->instance()->deductionColumns;

    foreach ($run->lines as $line) {
        $withheld = array_sum(array_map(fn (array $column): int => $column['amounts'][$line->id], $columns));
        expect($line->gross_cents - $withheld)->toBe($line->net_cents);
    }

    $line = $run->lines->firstWhere('contact_id', $quebec->id);
    expect($line->qppEmployeeCents())->toBeGreaterThan(0)
        ->and($line->qpipEmployeeCents())->toBeGreaterThan(0)
        ->and($line->quebecTaxCents())->toBeGreaterThan(0);

    $page->assertSee([
        Money::fromCents($line->qppEmployeeCents())->format(),
        Money::fromCents($line->qpipEmployeeCents())->format(),
        Money::fromCents($line->quebecTaxCents())->format(),
    ]);
});

it('leaves CPP and provincial tax out when everyone is in Quebec', function () {
    $run = quebecPageRun(quebecPageEmployee('Quincy Québec', 'QC'));

    expect(quebecPageColumns($run))->toBe(['QPP', 'EI', 'QPIP', 'Fed tax', 'Quebec tax']);

    quebecPage($run)
        ->call('openAdjust', $run->lines->first()->id)
        ->assertSeeHtml(['wire:model="adj_qpp"', 'wire:model="adj_qpp2"', 'wire:model="adj_qpip"', 'wire:model="adj_quebec"'])
        ->assertDontSeeHtml(['wire:model="adj_cpp"', 'wire:model="adj_cpp2"', 'wire:model="adj_provincial"']);
});

it('still shows and can undo a CPP amount an older release let someone type on a Quebec line', function () {
    $run = quebecPageRun(quebecPageEmployee('Quincy Québec', 'QC'));
    $line = $run->lines->first();
    $line->update(['cpp_employee_override_cents' => 1000]);

    expect(quebecPageColumns($run->fresh()))->toContain('CPP');

    quebecPage($run->fresh())
        ->call('openAdjust', $line->id)
        ->set('adj_cpp', '0.00')
        ->call('saveAdjust')
        ->assertHasNoErrors();

    expect($line->fresh()->cpp_employee_override_cents)->toBeNull();
});

it('carries adjusted Quebec amounts to the ledger, pay statement, cheque, remittance and RL-1', function () {
    $run = quebecPageRun(quebecPageEmployee('Quincy Québec', 'QC'));
    $line = $run->lines->first();
    $employer = [$line->qppEmployerCents(), $line->qpp2EmployerCents(), $line->qpipEmployerCents()];

    quebecPage($run)
        ->call('openAdjust', $line->id)
        ->assertSet('adj_quebec', Money::fromCents($line->quebecTaxCents())->toDecimalString())
        ->set('adj_qpp', '100.01')
        ->set('adj_qpp2', '2.02')
        ->set('adj_qpip', '10.03')
        ->set('adj_quebec', '300.04')
        ->call('saveAdjust')
        ->assertHasNoErrors();

    // Recalculating keeps what was typed.
    app(CalculatePayRun::class)->calculate($run->fresh());
    $line = $line->fresh();

    expect($line->qpp_employee_override_cents)->toBe(10001)
        ->and($line->qpp2_employee_override_cents)->toBe(202)
        ->and($line->qpip_employee_override_cents)->toBe(1003)
        ->and($line->quebec_tax_override_cents)->toBe(30004)
        ->and($line->ei_employee_override_cents)->toBeNull()
        ->and([$line->qppEmployerCents(), $line->qpp2EmployerCents(), $line->qpipEmployerCents()])->toBe($employer)
        ->and($line->net_cents)->toBe($line->gross_cents - 10001 - 202 - 1003 - 30004 - $line->eiEmployeeCents() - $line->federalTaxCents());

    $entry = app(PayRunPoster::class)->post($run->fresh());
    $credit = fn (string $memo): int => (int) JournalLine::query()->where('journal_entry_id', $entry->id)->where('memo', $memo)->sum('credit_cents');

    expect($credit('QPP payable'))->toBe(10001 + 202 + $employer[0] + $employer[1])
        ->and($credit('QPIP payable'))->toBe(1003 + $employer[2])
        ->and($credit('Quebec income tax payable'))->toBe(30004)
        ->and($credit('Net pay'))->toBe($line->net_cents);

    $statement = app(PrintPayStubController::class)->viewData($this->company, $line->fresh(), app(PayStatementYtdCalculator::class));
    $rows = array_column($statement['statutory'], 'current', 'label');
    expect($rows['QPP'])->toBe(10203)
        ->and($rows['QPIP'])->toBe(1003)
        ->and($rows['Income tax'])->toBe($line->federalTaxCents() + 30004);

    $cheque = app(IssuePayrollCheques::class)->handle($run->fresh(), 5001)->first();
    $stub = array_column(app(ChequePdfRenderer::class)->dataFor($cheque)['lines'], 'amount', 'account');
    expect($stub)->toMatchArray(['QPP' => '-102.03', 'QPIP' => '-10.03', 'Quebec tax' => '-300.04'])
        ->and($stub)->not->toHaveKey('CPP')
        ->and((int) round(array_sum(array_map(fn (string $a): float => (float) str_replace(',', '', $a), $stub)) * 100))->toBe($line->net_cents);

    $remittance = app(QuebecRemittanceCalculator::class)->summary($this->company, CarbonImmutable::create(2025, 6, 1), CarbonImmutable::create(2025, 6, 30));
    expect($remittance['qpp_ee_cents'])->toBe(10203)
        ->and($remittance['qpip_ee_cents'])->toBe(1003)
        ->and($remittance['quebec_tax_cents'])->toBe(30004);

    $slip = app(Rl1SlipCalculator::class)->slipsForYear($this->company, 2025)[0];
    expect([$slip['boxBA'], $slip['boxBB'], $slip['boxH'], $slip['boxE']])->toBe([10001, 202, 1003, 30004]);
});

it('validates and resets the Quebec amounts like the others', function () {
    $run = quebecPageRun(quebecPageEmployee('Quincy Québec', 'QC'));
    $line = $run->lines->first();
    $net = $line->net_cents;

    quebecPage($run)
        ->call('openAdjust', $line->id)
        ->set('adj_qpp', 'abc')
        ->set('adj_quebec', '')
        ->call('saveAdjust')
        ->assertHasErrors(['adj_qpp', 'adj_quebec'])
        ->set('adj_qpp', '1.00')
        ->set('adj_quebec', '1.00')
        ->call('saveAdjust')
        ->assertHasNoErrors()
        ->call('openAdjust', $line->id)
        ->call('resetAdjust');

    expect($line->fresh()->qpp_employee_override_cents)->toBeNull()
        ->and($line->fresh()->quebec_tax_override_cents)->toBeNull()
        ->and($line->fresh()->net_cents)->toBe($net)
        ->and($run->fresh()->net_cents)->toBe($net);
});

it('refuses to adjust a posted run', function () {
    $run = quebecPageRun(quebecPageEmployee('Quincy Québec', 'QC'));
    app(PayRunPoster::class)->post($run);

    expect(fn () => app(AdjustPayRunLine::class)->handle(PayRunLine::query()->firstOrFail(), ['quebec_tax' => 1]))
        ->toThrow(RuntimeException::class);
});

it('prints the pay statement staff open in the document language, not theirs', function (?string $employeeLanguage, string $companyLanguage, string $staffLanguage, string $wages, string $plan) {
    $employee = quebecPageEmployee('Quincy Québec', 'QC');
    $employee->update(['locale' => $employeeLanguage]);
    $this->company->update(['locale' => $companyLanguage]);
    auth()->user()->update(['locale' => $staffLanguage]);

    Locales::apply($staffLanguage);
    $line = quebecPageRun($employee)->lines->first();

    $html = null;
    $this->mock(PdfExporter::class)->shouldReceive('inline')->once()
        ->andReturnUsing(function (string $view, array $data) use (&$html): Response {
            $html = view($view, $data)->render();

            return new Response('pdf');
        });

    $this->get(route('payroll.pay-stub.preview', ['company' => $this->company, 'payRunLine' => $line]))->assertOk();

    expect($html)->toContain("<td>{$wages}</td>")->toContain("<td>{$plan}</td>")
        ->and(app()->getLocale())->toBe($staffLanguage);
})->with([
    'the organization’s, for English staff' => [null, 'fr', 'en', 'Salaire régulier', 'RRQ'],
    'the organization’s, for French staff' => [null, 'en', 'fr', 'Regular pay', 'QPP'],
    'the employee’s own first' => ['fr', 'en', 'en', 'Salaire régulier', 'RRQ'],
]);

it('points to where time-off policies are set up', function () {
    $employee = quebecPageEmployee('Quincy Québec', 'QC');

    Livewire::test('pages::payroll.employees.form', ['company' => $this->company, 'contact' => $employee])
        ->assertSee('Create one under Settings → Payroll → Time-off policies.');
});
