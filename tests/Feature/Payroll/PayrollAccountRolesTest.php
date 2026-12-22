<?php

use App\Actions\Payroll\EnsurePayrollAccounts;
use App\Actions\Payroll\RecordPayrollRemittance;
use App\Enums\AccountRole;
use App\Enums\AccountSubtype;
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
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * People may rename and renumber any system account, and a chart may use one of
 * payroll's numbers for something else. Payroll finds its accounts by what they
 * are for, so neither stops a pay run or sends wages to the wrong account.
 */

afterEach(function () {
    app()->forgetInstance('current_company');
});

function payrollRolesBind(Company $company): Company
{
    app()->instance('current_company', $company);
    test()->actingAs(actAsCompanyOwner($company));

    return $company;
}

/** A posted pay run for one salaried employee in Alberta. */
function payrollRolesRun(string $start = '2025-06-01', string $end = '2025-06-14', string $pay = '2025-06-20'): PayRun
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

it('posts a pay run after payroll accounts are renumbered and renamed on the Accounts page', function () {
    $company = payrollRolesBind(Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]));
    $wages = Account::query()->where('code', '6200')->sole();
    $cpp = Account::query()->where('code', '2400')->sole();

    foreach ([[$wages, '5400', 'Salaries'], [$cpp, '2600', 'Owed to CRA: CPP']] as [$account, $code, $name]) {
        Livewire::test('pages::accounts.index', ['company' => $company])
            ->call('openEdit', $account->id)
            ->set('form_code', $code)
            ->set('form_name', $name)
            ->call('save')
            ->assertHasNoErrors();
    }

    $run = payrollRolesRun();

    expect($run->status)->toBe(PayRunStatus::Posted)
        ->and($wages->fresh()->balance_cents)->toBe($run->lines->sum('gross_cents'))
        ->and($cpp->fresh()->balance_cents)->toBeGreaterThan(0);
});

it('does not create a second account when one was renumbered', function () {
    $company = payrollRolesBind(Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]));
    Account::query()->where('code', '2400')->sole()->update(['code' => '2600']);

    expect(app(EnsurePayrollAccounts::class)->handle($company))->toBe(0)
        ->and(Account::query()->where('name', 'CPP Payable')->count())->toBe(1);
});

it('keeps payroll out of an industry chart\'s own accounts that have its numbers', function (Industry $industry) {
    $owner = actAsCompanyOwner(Company::factory()->create());
    Livewire::actingAs($owner)->test('pages::welcome.setup-wizard')
        ->set('companyName', 'Chart Co')->set('country', 'CA')->set('region', 'AB')
        ->set('industry', $industry->value)
        ->set('featuresEmployees', true)->set('featuresPayroll', true)
        ->set('payrollExperimentalAcknowledged', true)
        ->call('createCompany')->assertHasNoErrors();
    $company = payrollRolesBind(Company::query()->where('name', 'Chart Co')->sole());

    foreach (PayrollAccount::cases() as $account) {
        expect(app(PayrollAccountResolver::class)->resolve($company, $account)->name)->toBe($account->accountName());
    }

    expect(payrollRolesRun()->status)->toBe(PayRunStatus::Posted);
})->with(Industry::cases());

it('can post a reimbursement once Employees is turned on after setup', function () {
    $owner = actAsCompanyOwner(Company::factory()->create());
    Livewire::actingAs($owner)->test('pages::welcome.setup-wizard')
        ->set('companyName', 'Later Co')->set('country', 'CA')->set('region', 'AB')
        ->set('featuresEmployees', false)
        ->call('createCompany')->assertHasNoErrors();
    $company = payrollRolesBind(Company::query()->where('name', 'Later Co')->sole());
    expect(Account::query()->employeeReimbursementsPayable()->exists())->toBeFalse();

    Livewire::test('pages::companies.edit', ['company' => $company])
        ->set('featuresEmployees', true)
        ->call('updateCompany')
        ->assertHasNoErrors();

    expect(Account::query()->employeeReimbursementsPayable()->sole()->only('code', 'name'))
        ->toBe(['code' => '2300', 'name' => 'Employee Reimbursements Payable']);
});

/** What an organization with payroll looked like before its accounts had roles. */
function payrollRolesBefore(array $changes = []): Company
{
    $company = payrollRolesBind(Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]));
    DB::table('accounts')->where('company_id', $company->id)->where('system_role', 'like', 'payroll%')->update(['system_role' => null]);

    foreach ($changes as $code => $change) {
        DB::table('accounts')->where('company_id', $company->id)->where('code', $code)->update($change);
    }

    return $company;
}

function payrollRolesAccount(PayrollAccount $account): ?Account
{
    return Account::query()->where('system_role', AccountRole::forPayroll($account)->value)->first();
}

it('gives every payroll account of an older organization its role on upgrade, and changes nothing else', function () {
    payrollRolesBefore(['2400' => ['name' => 'CPP owed'], '2410' => ['code' => '2610']]);
    $before = Account::query()->orderBy('id')->get(['id', 'code', 'name', 'is_system'])->toArray();

    $this->artisan('accounts:mark-system-roles', ['--dry-run' => true])->expectsOutputToContain('would mark 25 account(s)')->assertSuccessful();
    expect(payrollRolesAccount(PayrollAccount::CppPayable))->toBeNull();

    $this->artisan('accounts:mark-system-roles')->expectsOutputToContain('marked 25 account(s)')->assertSuccessful();

    expect(payrollRolesAccount(PayrollAccount::CppPayable)->name)->toBe('CPP owed')
        ->and(payrollRolesAccount(PayrollAccount::EiPayable)->code)->toBe('2610')
        ->and(Account::query()->orderBy('id')->get(['id', 'code', 'name', 'is_system'])->toArray())->toBe($before)
        ->and(payrollRolesRun()->status)->toBe(PayRunStatus::Posted);

    $this->artisan('accounts:mark-system-roles')->expectsOutputToContain('marked 0 account(s)')->assertSuccessful();
});

it('keeps the account payroll has been using when a renumbered one was replaced', function () {
    $company = payrollRolesBefore(['2400' => ['code' => '2600']]);
    $current = Account::create(['code' => '2400', 'name' => 'CPP Payable', 'type' => 'liability', 'subtype' => AccountSubtype::CurrentLiability, 'normal_balance' => 'credit', 'is_system' => true]);
    DB::table('accounts')->where('company_id', $company->id)->update(['system_role' => null]);

    $this->artisan('accounts:mark-system-roles')->assertSuccessful();

    expect(payrollRolesAccount(PayrollAccount::CppPayable)->id)->toBe($current->id);
});

it('adds the accounts an industry chart kept payroll from getting, when nothing was posted yet', function () {
    payrollRolesBefore(['6200' => ['name' => 'Tools & Small Equipment', 'is_system' => false]]);

    $this->artisan('accounts:mark-system-roles', ['--dry-run' => true])->expectsOutputToContain('Would add the missing account "Wages & Salaries Expense"')->assertSuccessful();
    expect(Account::query()->where('name', 'Wages & Salaries Expense')->exists())->toBeFalse();

    $this->artisan('accounts:mark-system-roles')->expectsOutputToContain('Added the missing account "Wages & Salaries Expense"')->assertSuccessful();
    $run = payrollRolesRun();

    expect(payrollRolesAccount(PayrollAccount::WagesExpense)->only('code', 'is_system', 'balance_cents'))
        ->toBe(['code' => '6201', 'is_system' => true, 'balance_cents' => (int) $run->lines->sum('gross_cents')])
        ->and((int) Account::query()->where('code', '6200')->sole()->balance_cents)->toBe(0);
});

it('leaves payroll on another account it was already posted to, says so, and moves on once that is renumbered', function () {
    $company = payrollRolesBefore(['2400' => ['name' => 'Customer Deposits & Retainage Held', 'is_system' => false]]);
    $deposits = Account::query()->where('code', '2400')->sole();
    payrollRolesRun();
    $owed = (int) $deposits->fresh()->balance_cents;
    expect($owed)->toBeGreaterThan(0);

    $this->artisan('accounts:mark-system-roles')->expectsOutputToContain('Pay runs post CPP Payable to "2400 Customer Deposits & Retainage Held"')->assertSuccessful();
    expect(payrollRolesAccount(PayrollAccount::CppPayable))->toBeNull();

    // What is owed was credited there, so paying it still clears it there.
    app(RecordPayrollRemittance::class)->handle([
        'agency' => 'cra', 'period_start' => '2025-06-01', 'period_end' => '2025-06-30', 'due_date' => '2025-07-15',
        'bank_account_id' => Account::query()->where('code', '1000')->sole()->id, 'payment_date' => '2025-07-10', 'reference' => 'R-1',
    ]);
    expect((int) $deposits->fresh()->balance_cents)->toBe(0);

    $deposits->fresh()->update(['code' => '2480']);
    Livewire::test('pages::companies.edit', ['company' => $company])->call('updateCompany')->assertHasNoErrors();
    payrollRolesRun('2025-07-01', '2025-07-14', '2025-07-18');

    expect(payrollRolesAccount(PayrollAccount::CppPayable)->only('code', 'name'))->toBe(['code' => '2400', 'name' => 'CPP Payable'])
        ->and((int) payrollRolesAccount(PayrollAccount::CppPayable)->balance_cents)->toBe($owed)
        ->and((int) $deposits->fresh()->balance_cents)->toBe(0);
});

it('says how to add a payroll account that is missing', function () {
    $company = payrollRolesBind(Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]));
    Account::query()->where('code', '6200')->forceDelete();

    expect(fn () => payrollRolesRun())->toThrow(RuntimeException::class, 'This organization has no “Wages & Salaries Expense” account');

    Livewire::test('pages::companies.edit', ['company' => $company])->call('updateCompany')->assertHasNoErrors();
    expect(payrollRolesAccount(PayrollAccount::WagesExpense)->code)->toBe('6200');
});

it('leaves payroll accounts out of an organization that has no payroll', function () {
    $company = payrollRolesBind(Company::factory()->create(['address_country' => 'US']));

    $this->artisan('accounts:mark-system-roles')->assertSuccessful();

    expect(Account::query()->where('system_role', 'like', 'payroll%')->count())->toBe(0)
        ->and(app(EnsurePayrollAccounts::class)->handle($company))->toBe(0);
});
