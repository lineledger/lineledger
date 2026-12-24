<?php

use App\Actions\Accounting\MergeAccounts;
use App\Enums\AccountRole;
use App\Enums\AccountSubtype;
use App\Enums\BillPaymentStatus;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Services\Migration\SystemAccountMapper;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Support\Defaults\ChartTemplateBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Backup\BackupRoundTrip;

/*
 * People may rename and renumber any system account. The one employees are owed
 * on shares its type with the payroll liabilities, and used to be found by its
 * name: renamed, no reimbursement could be posted or paid any more.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    $this->actingAs($this->owner);
    app()->instance('current_company', $this->company);

    $this->payable = Account::query()->where('code', '2300')->sole();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

/** A posted reimbursement of $50 in the bound organization. */
function renamedPayableClaim(): Bill
{
    $employee = Contact::create(['display_name' => 'Dana Employee', 'is_employee' => true]);
    $claim = Bill::create([
        'contact_id' => $employee->id, 'bill_type' => BillType::Reimbursement, 'bill_no' => 'R-'.uniqid(),
        'bill_date' => '2026-03-01', 'due_date' => '2026-03-01',
    ]);
    $claim->lines()->create([
        'account_id' => Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->value('id'),
        'description' => 'Mileage', 'quantity' => '1', 'unit_price_cents' => 5_000, 'line_subtotal_cents' => 5_000,
        'line_tax_cents' => 0, 'line_total_cents' => 5_000, 'line_order' => 0,
    ]);
    app(BillPoster::class)->post($claim);

    return $claim->fresh();
}

function renamedPayablePayment(Bill $claim): BillPayment
{
    $payment = BillPayment::create([
        'contact_id' => $claim->contact_id, 'payment_type' => BillType::Reimbursement, 'payment_no' => 'PAY-'.uniqid(), 'payment_date' => '2026-03-02',
        'paid_from_account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->value('id'),
        'amount_cents' => $claim->total_cents,
    ]);
    $payment->applications()->create(['bill_id' => $claim->id, 'amount_cents' => $claim->total_cents]);
    app(BillPaymentPoster::class)->post($payment->fresh('applications'));

    return $payment->fresh();
}

/** What an organization looks like that changed the account before it had a role. */
function renamedBeforeRoles(Account $account, array $changes): void
{
    DB::table('accounts')->where('id', $account->id)->update(['system_role' => null, ...$changes]);
}

function reimbursementAccountId(Company $company): ?int
{
    return Account::query()->withoutGlobalScopes()->where('company_id', $company->id)->employeeReimbursementsPayable()->value('id');
}

it('posts, shows and pays reimbursements after the account is renamed on the Accounts page', function () {
    Livewire::test('pages::accounts.index', ['company' => $this->company])
        ->call('openEdit', $this->payable->id)
        ->set('form_name', 'Due to staff')
        ->set('form_code', '2950')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->payable->fresh()->only('name', 'code'))->toBe(['name' => 'Due to staff', 'code' => '2950']);

    $claim = renamedPayableClaim();
    $owed = fn (): int => Livewire::test('pages::employees.index', ['company' => $this->company])->instance()->owedCents[$claim->contact_id];

    expect($claim->status)->toBe(BillStatus::Posted)
        ->and($owed())->toBe(5_000)
        ->and((int) $this->payable->fresh()->balance_cents)->toBe(5_000)
        ->and(renamedPayablePayment($claim)->status)->toBe(BillPaymentStatus::Posted)
        ->and($owed())->toBe(0);
});

it('posts a reimbursement after the account is renamed over the API', function () {
    ['plaintext' => $key] = CompanyApiKey::mint($this->company, 'Test');

    $this->patchJson("/api/v1/accounts/{$this->payable->id}", ['code' => '2300', 'name' => 'Due to staff', 'subtype' => 'current_liability'], ['Authorization' => "Bearer {$key}"])
        ->assertOk()
        ->assertJsonPath('data.name', 'Due to staff');
    app()->instance('current_company', $this->company);

    expect(renamedPayableClaim()->status)->toBe(BillStatus::Posted);
});

it('still finds the account after another is merged into it', function () {
    $this->payable->update(['name' => 'Due to staff']);
    $claim = renamedPayableClaim();
    $duplicate = Account::create([
        'code' => '2301', 'name' => 'Expense claims', 'type' => 'liability', 'subtype' => AccountSubtype::CurrentLiability, 'normal_balance' => 'credit',
    ]);

    app(MergeAccounts::class)->handle($duplicate, $this->payable->fresh());

    expect(reimbursementAccountId($this->company))->toBe($this->payable->id)
        ->and(renamedPayablePayment($claim)->status)->toBe(BillPaymentStatus::Posted);
});

it('seeds the account with its role in every country', function (string $country) {
    app()->forgetInstance('current_company');
    $company = Company::factory()->create(['address_country' => $country]);

    expect(Account::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('system_role', AccountRole::EmployeeReimbursements->value)->get()->map->only('code', 'system_role')->all())
        ->toBe([['code' => '2300', 'system_role' => AccountRole::EmployeeReimbursements]]);
})->with(['CA', 'US', 'GB']);

it('copies a renamed account to a new organization with what it is for', function () {
    $this->payable->update(['name' => 'Due to staff', 'code' => '2950']);
    $preview = ChartTemplateBuilder::fromCompanyAccounts(Account::query()->get());

    $copy = Company::factory()->make();
    $copy->pendingChartAccounts = ChartTemplateBuilder::toSeedRows($preview, array_column($preview, 'code'));
    $copy->save();
    app()->instance('current_company', $copy);

    expect(Account::query()->employeeReimbursementsPayable()->sole()->name)->toBe('Due to staff')
        ->and(renamedPayableClaim()->status)->toBe(BillStatus::Posted);
});

it('moves the role with the account a migration is pointed at', function () {
    $this->payable->update(['name' => 'Due to staff']);
    $chosen = Account::create([
        'code' => '2310', 'name' => 'Expense claims (QB)', 'type' => 'liability', 'subtype' => AccountSubtype::CurrentLiability, 'normal_balance' => 'credit',
    ]);
    $mapper = app(SystemAccountMapper::class);

    expect($mapper->currentMapping($this->company)['employee_reimbursements']?->id)->toBe($this->payable->id);

    $mapper->commit($this->company, ['employee_reimbursements' => $chosen->id]);

    expect($this->payable->fresh()->only('name', 'is_system', 'system_role'))->toBe(['name' => 'Due to staff', 'is_system' => false, 'system_role' => null])
        ->and(Account::query()->employeeReimbursementsPayable()->pluck('id')->all())->toBe([$chosen->id])
        ->and($mapper->currentMapping($this->company)['employee_reimbursements']?->id)->toBe($chosen->id);
});

it('finds an account renamed before the upgrade by the reimbursements posted to it, and keeps its name', function () {
    renamedPayableClaim();
    renamedBeforeRoles($this->payable, ['name' => 'Due to staff', 'code' => '2950']);
    expect(fn () => renamedPayableClaim())->toThrow(RuntimeException::class, 'Missing system control account for bill type [reimbursement]');

    $this->artisan('accounts:mark-system-roles', ['--dry-run' => true])->expectsOutputToContain('would mark 1 account(s)')->assertSuccessful();
    expect(reimbursementAccountId($this->company))->toBeNull();

    $this->artisan('accounts:mark-system-roles')->expectsOutputToContain('marked 1 account(s)')->assertSuccessful();
    expect(reimbursementAccountId($this->company))->toBe($this->payable->id)
        ->and($this->payable->fresh()->name)->toBe('Due to staff')
        ->and(renamedPayableClaim()->status)->toBe(BillStatus::Posted);

    $this->artisan('accounts:mark-system-roles')->expectsOutputToContain('marked 0 account(s)')->assertSuccessful();
});

it('finds a renamed account with nothing posted by the code it was seeded with', function () {
    renamedBeforeRoles($this->payable, ['name' => 'Due to staff']);

    $this->artisan('accounts:mark-system-roles')->assertSuccessful();

    expect(reimbursementAccountId($this->company))->toBe($this->payable->id);
});

it('marks nothing it can\'t be sure of, and takes the owner\'s word for it afterwards', function (Closure $arrange) {
    $arrange($this->payable);

    $this->artisan('accounts:mark-system-roles')
        ->expectsOutputToContain('marked 0 account(s)')
        ->expectsOutputToContain('rename that account to "Employee Reimbursements Payable"')
        ->assertSuccessful();
    expect(reimbursementAccountId($this->company))->toBeNull();

    // Named again by its owner, it has its role, and keeps it under the next name.
    $this->payable->fresh()->update(['name' => 'Employee Reimbursements Payable']);
    $this->payable->fresh()->update(['name' => 'Due to staff']);

    expect(reimbursementAccountId($this->company))->toBe($this->payable->id);
})->with([
    'renamed and renumbered, with nothing posted' => [fn (Account $payable) => renamedBeforeRoles($payable, ['name' => 'Due to staff', 'code' => '2950'])],
    'beside a payroll account that was renumbered' => [function (Account $payable): void {
        renamedBeforeRoles($payable, ['name' => 'Due to staff', 'code' => '2950']);
        DB::table('accounts')->where('company_id', $payable->company_id)->where('code', '2400')->update(['code' => '2300', 'name' => 'Pension owed']);
    }],
    'with reimbursements on two accounts' => [function (Account $payable): void {
        renamedPayableClaim();
        $claim = renamedPayableClaim();
        DB::table('journal_lines')->where('journal_entry_id', $claim->journal_entry_id)->where('account_id', $payable->id)
            ->update(['account_id' => Account::query()->where('code', '2400')->value('id')]);
        renamedBeforeRoles($payable, ['name' => 'Due to staff']);
    }],
]);

it('adds the account where there is none, and does not take a renumbered payroll account for it', function () {
    DB::table('accounts')->where('id', $this->payable->id)->delete();
    DB::table('accounts')->where('company_id', $this->company->id)->where('code', '2400')->update(['code' => '2300', 'name' => 'Pension owed']);

    $this->artisan('accounts:mark-system-roles')->expectsOutputToContain('Added the missing account "Employee Reimbursements Payable"')->assertSuccessful();

    expect(Account::query()->employeeReimbursementsPayable()->sole()->only('code', 'name'))->toBe(['code' => '2301', 'name' => 'Employee Reimbursements Payable'])
        ->and(Account::query()->where('code', '2300')->sole()->name)->toBe('Pension owed');
});

it('leaves an organization that has Employees off without the account', function () {
    DB::table('accounts')->where('id', $this->payable->id)->delete();
    $this->company->update(['features_employees' => false]);

    $this->artisan('accounts:mark-system-roles')->assertSuccessful();

    expect(reimbursementAccountId($this->company))->toBeNull();
});

it('gives the role to one account only', function () {
    $other = Account::query()->where('code', '2400')->sole();
    $this->payable->update(['name' => 'Due to staff']);
    $other->update(['name' => 'Employee Reimbursements Payable']);

    expect(Account::query()->employeeReimbursementsPayable()->pluck('id')->all())->toBe([$this->payable->id]);
});

it('works in an organization restored from a backup made before the role', function (array $changes) {
    Storage::fake('local');
    Storage::fake('public');
    renamedPayableClaim();
    $this->payable->update($changes);

    $zip = BackupRoundTrip::asVersion(BackupRoundTrip::bundle($this->company), '1.6.0-rc.1', fn (string $dir) => BackupRoundTrip::editRows(
        $dir, 'accounts', function (array $row): array {
            unset($row['system_role']);

            return $row;
        },
    ));
    $copy = Company::query()->findOrFail(BackupRoundTrip::restore($zip, $this->owner)->companyId);
    app()->instance('current_company', $copy);

    expect(Account::query()->employeeReimbursementsPayable()->sole()->name)->toBe($changes['name'] ?? 'Employee Reimbursements Payable')
        ->and(renamedPayableClaim()->status)->toBe(BillStatus::Posted);
})->with(['its own name' => [[]], 'renamed' => [['name' => 'Due to staff', 'code' => '2950']]]);

it('marks an account that still has its name in the migration itself', function () {
    renamedBeforeRoles($this->payable, []);

    (require database_path('migrations/2026_12_22_100000_add_system_role_to_accounts_table.php'))->up();

    expect(reimbursementAccountId($this->company))->toBe($this->payable->id);
});
