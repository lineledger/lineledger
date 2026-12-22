<?php

use App\Enums\AccountSubtype;
use App\Enums\BillPaymentStatus;
use App\Enums\BillType;
use App\Enums\PredefinedRole;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\JournalPoster;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->actingAs(actAsCompanyOwner($this->company));
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->employee = Contact::create(['display_name' => 'Dana Employee', 'is_employee' => true]);

    $this->owe = function (Contact $contact, int $cents, BillType $type = BillType::Reimbursement): Bill {
        $bill = Bill::create([
            'contact_id' => $contact->id,
            'bill_type' => $type,
            'bill_no' => 'DOC-'.(Bill::query()->count() + 1),
            'bill_date' => now()->toDateString(),
            'due_date' => now()->toDateString(),
        ]);
        $bill->lines()->create([
            'account_id' => $this->expense->id,
            'description' => 'Mileage',
            'quantity' => '1',
            'unit_price_cents' => $cents,
            'line_subtotal_cents' => $cents,
            'line_tax_cents' => 0,
            'line_total_cents' => $cents,
            'line_order' => 0,
        ]);
        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    };

    $this->pay = function (Bill $bill, int $applied, ?int $amount = null): BillPayment {
        $payment = BillPayment::create([
            'contact_id' => $bill->contact_id,
            'payment_type' => $bill->bill_type,
            'payment_no' => 'PAY-'.(BillPayment::query()->count() + 1),
            'payment_date' => now()->toDateString(),
            'paid_from_account_id' => $this->bank->id,
            'amount_cents' => $amount ?? $applied,
        ]);
        $payment->applications()->create(['bill_id' => $bill->id, 'amount_cents' => $applied]);
        app(BillPaymentPoster::class)->post($payment->fresh('applications'));

        return $payment->fresh();
    };

    $this->owed = fn (?Contact $contact = null): int => Livewire::test('pages::employees.index', ['company' => $this->company])
        ->instance()->owedCents[($contact ?? $this->employee)->id];

    $this->credit = fn (string $role, Contact $contact): ?array => Livewire::test('pages::bill-payments.form', ['company' => $this->company])
        ->set('contactRole', $role)
        ->set('contact_id', $contact->id)
        ->instance()->creditSummary;
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('shows an unpaid reimbursement as owed until it is paid', function () {
    $claim = ($this->owe)($this->employee, 123450);

    Livewire::test('pages::employees.index', ['company' => $this->company])->assertSee('1,234.50');
    expect(($this->owed)())->toBe(123450);

    ($this->pay)($claim, 23450);
    expect(($this->owed)())->toBe(100000);

    $rest = ($this->pay)($claim->fresh(), 100000);
    expect(($this->owed)())->toBe(0);

    app(BillPaymentPoster::class)->void($rest);
    expect($rest->fresh()->status)->toBe(BillPaymentStatus::Void)
        ->and(($this->owed)())->toBe(100000);
});

it('owes nothing for a voided reimbursement', function () {
    app(BillPoster::class)->void(($this->owe)($this->employee, 5000));

    expect(($this->owed)())->toBe(0);
});

it('still finds the reimbursements after the payable account is renumbered', function () {
    Account::query()->employeeReimbursementsPayable()->firstOrFail()->update(['code' => '2999']);
    ($this->owe)($this->employee, 5000);

    expect(($this->owed)())->toBe(5000);
});

it('adds the ordinary bills of an employee who is a vendor too, and leaves accounts payable alone', function () {
    $both = Contact::create(['display_name' => 'Robin Both', 'is_employee' => true, 'is_vendor' => true]);
    ($this->owe)($both, 7000, BillType::Vendor);
    ($this->owe)($both, 3000);

    expect(($this->owed)($both))->toBe(10000)
        ->and((int) $both->fresh()->ap_balance_cents)->toBe(7000)
        ->and(($this->owed)())->toBe(0)
        ->and(($this->credit)('vendor', $both))->toBeNull()
        ->and(($this->credit)('employee', $both))->toBeNull();
});

it('leaves other liabilities to the employee, such as pay, out of what is owed', function () {
    $wages = Account::query()->where('subtype', AccountSubtype::CurrentLiability->value)
        ->where('name', '!=', 'Employee Reimbursements Payable')->firstOrFail();

    $entry = JournalEntry::create(['entry_no' => 'JE-PAY', 'entry_date' => now()->toDateString(), 'memo' => 'Accrued pay']);
    $entry->lines()->create(['account_id' => $this->expense->id, 'debit_cents' => 90000, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => $wages->id, 'contact_id' => $this->employee->id, 'debit_cents' => 0, 'credit_cents' => 90000, 'line_order' => 1]);
    app(JournalPoster::class)->post($entry->fresh());

    expect(($this->owed)())->toBe(0);
});

it('works out what a page of employees is owed without a query per employee', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test('pages::employees.index', ['company' => $this->company]);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    ($this->owe)($this->employee, 5000);
    $count();
    $one = $count();

    foreach (range(1, 5) as $i) {
        ($this->owe)(Contact::create(['display_name' => "Employee {$i}", 'is_employee' => true]), 1000);
    }

    expect($count())->toBe($one);
});

it('shows no credit on Pay bills for an employee who has none', function () {
    $claim = ($this->owe)($this->employee, 5000);
    expect(($this->credit)('employee', $this->employee))->toBeNull();

    ($this->pay)($claim, 2000);
    expect(($this->credit)('employee', $this->employee))->toBeNull();
});

it('shows an employee the credit an overpayment left, without the accounts payable statement', function () {
    ($this->pay)(($this->owe)($this->employee, 5000), 5000, 6000);
    ($this->owe)($this->employee, 4000);

    expect(($this->owed)())->toBe(3000)
        ->and(($this->credit)('employee', $this->employee))->toBe(['credit' => 1000, 'open_bills' => 4000, 'net' => 3000]);

    Livewire::test('pages::bill-payments.form', ['company' => $this->company])
        ->set('contactRole', 'employee')
        ->set('contact_id', $this->employee->id)
        ->assertSeeHtml('data-test="payment-credit-summary"')
        ->assertDontSeeHtml('data-test="payment-credit-statement-link"');
});

it('does not take the payment being edited for credit the employee has', function () {
    $payment = ($this->pay)(($this->owe)($this->employee, 5000), 5000);

    expect(Livewire::test('pages::bill-payments.form', ['company' => $this->company, 'payment' => $payment])->instance()->creditSummary)->toBeNull();
});

test('a member who may not view balances sees the employees without what they are owed', function () {
    ($this->owe)($this->employee, 6050);

    Livewire::test('pages::employees.index', ['company' => $this->company])
        ->assertSee('Owed to employee')
        ->assertSee('60.50');

    $this->actingAs(predefinedRoleMember($this->company, PredefinedRole::Bookkeeper));

    Livewire::test('pages::employees.index', ['company' => $this->company])
        ->assertSee('Dana Employee')
        ->assertDontSee('Owed to employee')
        ->assertDontSee('60.50');
});
