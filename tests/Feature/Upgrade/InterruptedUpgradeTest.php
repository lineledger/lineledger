<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\EmployeePayrollProfile;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Reconciliation\BankReconciliationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Upgrade\UpgradeDatabase;

/*
 * app:upgrade runs each time the Docker container starts, so one that was
 * killed half way is simply run again. Whatever it had done by then, the second
 * run has to leave the same database as one that was never disturbed.
 * RestartableMigrationsTest does the same for each migration by itself.
 */

beforeEach(function () {
    $this->travelTo('2026-12-20 12:00:00');
    UpgradeDatabase::openRelease();
});

afterEach(function () {
    app()->forgetInstance('current_company');
    UpgradeDatabase::close();
});

test('an upgrade killed during the migrations goes on when it is run again', function () {
    $stops = UpgradeDatabase::stops(fn () => Artisan::call('migrate', ['--force' => true]));
    $finished = UpgradeDatabase::contents();

    expect(count($stops))->toBeGreaterThan(50);

    foreach ([1, intdiv(count($stops), 3), intdiv(count($stops), 2), count($stops) - 2] as $n) {
        UpgradeDatabase::put($stops[$n]);

        expect(Artisan::call('app:upgrade'))->toBe(0)
            ->and(UpgradeDatabase::contents() === $finished)->toBeTrue("killed after change {$n}, it ends up different");
    }
});

test('an upgrade killed during the data steps goes on when it is run again', function () {
    Artisan::call('migrate', ['--force' => true]);

    $company = Company::factory()->create();
    app()->instance('current_company', $company);
    $account = fn (AccountSubtype $subtype): Account => Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
    $customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $invoice = function (string $no, array $more = []) use ($customer, $account): Invoice {
        $invoice = Invoice::create($more + ['contact_id' => $customer->id, 'invoice_no' => $no, 'invoice_date' => '2026-02-01', 'due_date' => '2026-02-01']);
        $invoice->lines()->create([
            'account_id' => $account(AccountSubtype::Income)->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 1000,
            'line_subtotal_cents' => 1000, 'line_tax_cents' => 0, 'line_total_cents' => 1000, 'line_order' => 0,
        ]);

        return $invoice;
    };

    // Bank line memos: two deposits whose bank line says only "Deposit".
    foreach (['DEP-1', 'DEP-2'] as $no) {
        $deposit = Deposit::create(['bank_account_id' => $account(AccountSubtype::Bank)->id, 'deposit_no' => $no, 'deposit_date' => '2026-02-01', 'memo' => 'Rent']);
        $deposit->lines()->create(['account_id' => $account(AccountSubtype::Income)->id, 'description' => 'Rent', 'amount_cents' => 5000, 'line_order' => 0]);
        app(DepositPoster::class)->post($deposit->fresh('lines'));
        DB::table('journal_lines')->where('journal_entry_id', $deposit->fresh()->journal_entry_id)->where('account_id', $account(AccountSubtype::Bank)->id)->update(['memo' => 'Deposit']);
    }

    // Reconciliation stamps: a replaced service charge that kept its stamp.
    $charge = fn (int $cents): array => ['cents' => $cents, 'date' => now(), 'account_id' => Account::query()->where('code', '6010')->firstOrFail()->id];
    $reconciliations = app(BankReconciliationService::class);
    $reconciliation = $reconciliations->begin($account(AccountSubtype::Bank), now(), endingBalanceCents: -2000, serviceCharge: $charge(1500));
    $replaced = JournalEntry::with('lines')->findOrFail($reconciliation->service_charge_entry_id)->lines->firstWhere('account_id', $account(AccountSubtype::Bank)->id);
    $reconciliation = $reconciliations->updateDetails($reconciliation, now(), endingBalanceCents: -2000, beginningBalanceCents: 0, serviceCharge: $charge(2000));
    $reconciliation = $reconciliations->complete($reconciliation);
    $replaced->fresh()->forceFill(['cleared_at' => now(), 'bank_reconciliation_id' => $reconciliation->id])->save();

    // Encrypted columns: two SINs a restore stored as they were.
    foreach (['046454286', '130692544'] as $sin) {
        $employee = Contact::create(['display_name' => "Employee {$sin}", 'is_employee' => true]);
        $profile = EmployeePayrollProfile::factory()->create(['contact_id' => $employee->id]);
        DB::table('employee_payroll_profiles')->where('id', $profile->id)->update(['sin_encrypted' => $sin]);
    }

    // Reversal currency memos: a voided US dollar invoice whose reversal has none.
    app(EnableCompanyCurrency::class)->handle($company, 'USD');
    $american = Contact::create(['display_name' => 'US Co', 'is_customer' => true, 'currency_code' => 'USD']);
    $foreign = $invoice('INV-USD', ['contact_id' => $american->id, 'currency_code' => 'USD', 'fx_rate' => '1.35']);
    app(InvoicePoster::class)->post($foreign);
    app(InvoicePoster::class)->void($foreign->fresh());
    DB::table('journal_lines')->where('journal_entry_id', $foreign->fresh()->journalEntry->reversed_by_entry_id)
        ->update(['currency_code' => null, 'fx_rate' => null, 'foreign_debit_cents' => 0, 'foreign_credit_cents' => 0]);

    // Users and roles: members and an invitation from before there were roles.
    foreach ([[CompanyRole::Accountant, null], [CompanyRole::Custom, ['customers', 'reports']], [CompanyRole::Custom, ['inbox']]] as [$role, $sections]) {
        $company->memberships()->create(['user_id' => User::factory()->create()->id, 'role' => $role, 'sections' => $sections]);
    }

    $company->invitations()->create(['email' => 'ana@example.com', 'role' => CompanyRole::Custom, 'sections' => ['banking'], 'invited_by' => User::query()->value('id'), 'expires_at' => now()->addDay()]);
    DB::table('roles')->where('company_id', $company->id)->delete();

    // Soft-deleted records: a draft, two list records nothing uses and one in use.
    $invoice('INV-1')->delete();
    $invoice('INV-2');
    Contact::create(['display_name' => 'Ghost', 'is_customer' => true])->delete();
    Item::factory()->create(['company_id' => $company->id])->delete();
    $customer->delete();
    app()->forgetInstance('current_company');

    $upgrade = fn (): int => Artisan::call('app:upgrade');
    $stops = UpgradeDatabase::stops($upgrade);
    $finished = UpgradeDatabase::contents();

    expect(Artisan::call('integrity:check', ['--no-alert' => true]))->toBe(0)
        ->and(count($stops))->toBeGreaterThan(10);

    foreach ($stops as $n => $stop) {
        UpgradeDatabase::put($stop);

        expect($upgrade())->toBe(0)
            ->and(UpgradeDatabase::contents() === $finished)->toBeTrue("killed after change {$n}, it ends up different");
    }
});
