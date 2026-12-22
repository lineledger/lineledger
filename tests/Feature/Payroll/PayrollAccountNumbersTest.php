<?php

use App\Actions\Payroll\EnsurePayrollAccounts;
use App\Actions\Payroll\RecordPayrollRemittance;
use App\Enums\Industry;
use App\Enums\PayBasis;
use App\Enums\PayrollAccount;
use App\Enums\PayRunStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\PayrollSchedule;
use App\Models\PayRun;
use App\Services\Posting\PayrollAccountResolver;
use App\Services\Posting\PayRunPoster;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A chart may use one of payroll's numbers for something else: most of the
 * setup wizard's industry charts do. Payroll must never post to such an account
 * just because it has the number.
 */

afterEach(function () {
    app()->forgetInstance('current_company');
});

function payrollNumbersBind(Company $company): Company
{
    app()->instance('current_company', $company);
    test()->actingAs(actAsCompanyOwner($company));

    return $company;
}

/** @param array<string, array<string, mixed>> $changes account code => columns */
function payrollNumbersCompany(array $changes = []): Company
{
    $company = payrollNumbersBind(Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]));

    foreach ($changes as $code => $change) {
        DB::table('accounts')->where('company_id', $company->id)->where('code', $code)->update($change);
    }

    return $company;
}

/** A posted pay run for one salaried employee in Alberta. */
function payrollNumbersRun(string $start = '2025-06-01', string $end = '2025-06-14', string $pay = '2025-06-20'): PayRun
{
    $schedule = PayrollSchedule::query()->first() ?? PayrollSchedule::factory()->create();
    $employee = Contact::query()->where('display_name', 'Casey Cash')->first();

    if ($employee === null) {
        $employee = Contact::create(['display_name' => 'Casey Cash', 'is_employee' => true]);
        EmployeePayrollProfile::factory()->create([
            'contact_id' => $employee->id, 'province_of_employment' => 'AB', 'pay_basis' => PayBasis::Salary->value,
            'annual_salary_cents' => 6_000_000, 'payroll_schedule_id' => $schedule->id,
            'td1_federal_claim_cents' => 1_612_900, 'td1_provincial_claim_cents' => 2_232_300,
        ]);
    }

    return payrollFilingPostRun($schedule, $employee, $start, $end, $pay);
}

function payrollNumbersAccount(string $code): Account
{
    return Account::query()->where('code', $code)->sole();
}

it('keeps payroll out of an industry chart\'s own accounts that have its numbers', function (Industry $industry) {
    $owner = actAsCompanyOwner(Company::factory()->create());
    Livewire::actingAs($owner)->test('pages::welcome.setup-wizard')
        ->set('companyName', 'Chart Co')->set('country', 'CA')->set('region', 'AB')
        ->set('industry', $industry->value)
        ->set('featuresEmployees', true)->set('featuresPayroll', true)
        ->set('payrollExperimentalAcknowledged', true)
        ->call('createCompany')->assertHasNoErrors();
    $company = payrollNumbersBind(Company::query()->where('name', 'Chart Co')->sole());

    foreach (PayrollAccount::cases() as $account) {
        expect(app(PayrollAccountResolver::class)->resolve($company, $account)->name)->toBe($account->accountName());
    }

    expect(payrollNumbersRun()->status)->toBe(PayRunStatus::Posted)
        ->and(app(EnsurePayrollAccounts::class)->handle($company))->toBe(0);
})->with(Industry::cases());

it('finds a payroll account that was renamed, or renumbered', function () {
    $company = payrollNumbersCompany(['2400' => ['name' => 'CPP owed'], '6200' => ['code' => '5400']]);

    expect(app(EnsurePayrollAccounts::class)->handle($company))->toBe(0);
    $run = payrollNumbersRun();

    expect((int) payrollNumbersAccount('5400')->balance_cents)->toBe((int) $run->lines->sum('gross_cents'))
        ->and((int) payrollNumbersAccount('2400')->balance_cents)->toBeGreaterThan(0);
});

it('stops with the way out, instead of posting to an unrelated account', function () {
    $company = payrollNumbersCompany(['6200' => ['name' => 'Tools & Small Equipment', 'is_system' => false]]);

    expect(fn () => payrollNumbersRun())->toThrow(RuntimeException::class, 'This organization has no “Wages & Salaries Expense” account');
    expect((int) payrollNumbersAccount('6200')->balance_cents)->toBe(0);

    Livewire::test('pages::companies.edit', ['company' => $company])->call('updateCompany')->assertHasNoErrors();
    $run = PayRun::query()->sole();
    app(PayRunPoster::class)->post($run);

    expect(payrollNumbersAccount('6201')->only('name', 'is_system', 'balance_cents'))
        ->toBe(['name' => 'Wages & Salaries Expense', 'is_system' => true, 'balance_cents' => (int) $run->lines->sum('gross_cents')])
        ->and((int) payrollNumbersAccount('6200')->balance_cents)->toBe(0);
});

it('adds the missing accounts on upgrade, only where payroll is on', function () {
    $company = payrollNumbersCompany(['6200' => ['name' => 'Tools & Small Equipment', 'is_system' => false]]);
    $off = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => false]);
    DB::table('accounts')->where('company_id', $off->id)->where('code', '6200')->delete();
    app()->forgetInstance('current_company');
    $count = fn (Company $of): int => DB::table('accounts')->where('company_id', $of->id)->where('name', 'Wages & Salaries Expense')->count();

    $this->artisan('app:upgrade', ['--dry-run' => true])->expectsOutputToContain("Company {$company->slug} — would create 1 payroll account(s).")->assertSuccessful();
    expect($count($company))->toBe(0);

    $this->artisan('app:upgrade')->expectsOutputToContain("Company {$company->slug} — created 1 payroll account(s).")->assertSuccessful();
    expect($count($company))->toBe(1)->and($count($off))->toBe(0);

    $this->artisan('app:upgrade')->expectsOutputToContain("Company {$company->slug} — created 0 payroll account(s).")->assertSuccessful();
});

it('leaves payroll on another account it was already posted to, says so, and moves on once that is renumbered', function () {
    $company = payrollNumbersCompany();
    payrollNumbersRun();
    DB::table('accounts')->where('company_id', $company->id)->where('code', '2400')->update(['name' => 'Customer Deposits & Retainage Held', 'is_system' => false]);
    $deposits = payrollNumbersAccount('2400');
    $owed = (int) $deposits->balance_cents;

    $this->artisan('payroll:backfill-accounts')
        ->expectsOutputToContain('created 0 payroll account(s)')
        ->expectsOutputToContain('Pay runs post CPP Payable to "2400 Customer Deposits & Retainage Held"')
        ->assertSuccessful();

    // What is owed was credited there, so paying it still clears it there.
    app(RecordPayrollRemittance::class)->handle([
        'agency' => 'cra', 'period_start' => '2025-06-01', 'period_end' => '2025-06-30', 'due_date' => '2025-07-15',
        'bank_account_id' => payrollNumbersAccount('1000')->id, 'payment_date' => '2025-07-10', 'reference' => 'R-1',
    ]);
    expect($owed)->toBeGreaterThan(0)->and((int) $deposits->fresh()->balance_cents)->toBe(0);

    $deposits->fresh()->update(['code' => '2480']);
    Livewire::test('pages::companies.edit', ['company' => $company])->call('updateCompany')->assertHasNoErrors();
    payrollNumbersRun('2025-07-01', '2025-07-14', '2025-07-18');

    expect(payrollNumbersAccount('2400')->only('name', 'balance_cents'))->toBe(['name' => 'CPP Payable', 'balance_cents' => $owed])
        ->and((int) $deposits->fresh()->balance_cents)->toBe(0);
});
