<?php

use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\BillType;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A bill's total can't be edited below what payments have applied to it, as an
 * invoice's can't go below its receipts.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);

    $this->vendor = Contact::create(['display_name' => 'Paid Vendor', 'is_vendor' => true]);
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    $this->data = fn (int $cents, string $memo = ''): array => [
        'contact_id' => $this->vendor->id, 'bill_date' => '2026-03-01', 'memo' => $memo,
        'lines' => [['account_id' => $this->expense->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => $cents]],
    ];

    $this->bill = app(SaveBill::class)->handle(($this->data)(10000));
    app(BillPoster::class)->post($this->bill);

    $this->payment = app(SaveBillPayment::class)->handle([
        'contact_id' => $this->vendor->id, 'payment_date' => '2026-03-10', 'paid_from_account_id' => $this->bank->id, 'amount_cents' => 8000,
        'applications' => [['bill_id' => $this->bill->id, 'amount_cents' => 8000]],
    ]);
    app(BillPaymentPoster::class)->post($this->payment);

    $this->edit = fn (int $cents, string $memo = '') => DB::transaction(function () use ($cents, $memo): void {
        app(BillPoster::class)->repost(app(SaveBill::class)->handle(($this->data)($cents, $memo), $this->bill->fresh()));
    });
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('refuses an edit that takes a bill below the payments applied to it, and takes one down to them', function () {
    expect(fn () => ($this->edit)(7999))->toThrow(PostingValidationException::class, '80.00')
        ->and((int) $this->bill->fresh()->total_cents)->toBe(10000);

    ($this->edit)(8000);

    expect((int) $this->bill->fresh()->total_cents)->toBe(8000)
        ->and($this->bill->fresh()->status)->toBe(BillStatus::Paid)
        ->and(app(BillPaymentPoster::class)->overAppliedBillRows($this->company->id))->toBeEmpty();
});

it('refuses to repost a bill whose total went below its payments some other way', function () {
    $bill = $this->bill->fresh('lines');
    $bill->lines->first()->update(['unit_price_cents' => 6000, 'line_subtotal_cents' => 6000, 'line_total_cents' => 6000]);

    expect(fn () => app(BillPoster::class)->repost($bill->fresh()))->toThrow(PostingValidationException::class, '80.00');
});

it('tells the person on the bill form, and the API client with a 422', function () {
    config(['edit_locks.enabled' => false]);

    Livewire::test('pages::bills.form', ['company' => $this->company, 'bill' => $this->bill->fresh()])
        ->set('lines.0.unit_price', '60.00')
        ->call('postBill')
        ->assertHasErrors('lines')
        ->assertSet('lines.0.unit_price', '60.00');

    ['plaintext' => $key] = CompanyApiKey::mint($this->company, 'Test');
    app()->forgetInstance('current_company');

    $this->putJson("/api/v1/bills/{$this->bill->id}", ($this->data)(6000), ['Authorization' => "Bearer {$key}"])
        ->assertStatus(422)
        ->assertJsonFragment(['detail' => 'Payments have already applied 80.00 to this bill, so its total can\'t go below that. Reduce the amount applied on the payment first, or enter a vendor credit for the difference.']);

    expect((int) Bill::withoutGlobalScopes()->findOrFail($this->bill->id)->total_cents)->toBe(10000);
});

it('still edits a bill an older version let below its payments, as long as it goes no lower', function () {
    // As it was left then: the bill and its entry at 60.00, 80.00 applied.
    DB::table('bill_payment_applications')->where('bill_id', $this->bill->id)->update(['amount_cents' => 5000]);
    ($this->edit)(6000);
    DB::table('bill_payment_applications')->where('bill_id', $this->bill->id)->update(['amount_cents' => 8000]);

    ($this->edit)(6000, 'Reworded');
    expect($this->bill->fresh()->memo)->toBe('Reworded');

    ($this->edit)(7000);
    expect((int) $this->bill->fresh()->total_cents)->toBe(7000)
        ->and(fn () => ($this->edit)(6500))->toThrow(PostingValidationException::class);
});

it('lets a bill go down once its payment is voided', function () {
    app(BillPaymentPoster::class)->void($this->payment->fresh());
    ($this->edit)(2000);

    expect((int) $this->bill->fresh()->total_cents)->toBe(2000)
        ->and($this->bill->fresh()->status)->toBe(BillStatus::Posted);
});

it('makes no allowance for a bill whose entry has no line on accounts payable', function () {
    DB::table('journal_lines')->where('journal_entry_id', $this->bill->fresh()->journal_entry_id)->where('credit_cents', '>', 0)
        ->update(['account_id' => $this->expense->id]);

    expect(fn () => ($this->edit)(7999))->toThrow(PostingValidationException::class, '80.00');
});

it('covers employee reimbursements, which are owed on their own account', function () {
    $employee = Contact::create(['display_name' => 'Paid Employee', 'is_employee' => true]);
    $data = fn (int $cents): array => ['contact_id' => $employee->id, 'bill_type' => BillType::Reimbursement->value] + ($this->data)($cents);
    $claim = app(SaveBill::class)->handle($data(10000));
    app(BillPoster::class)->post($claim);
    $edit = fn (int $cents) => DB::transaction(fn () => app(BillPoster::class)->repost(app(SaveBill::class)->handle($data($cents), $claim->fresh())));

    $payment = app(SaveBillPayment::class)->handle([
        'contact_id' => $employee->id, 'payment_type' => BillType::Reimbursement->value, 'payment_date' => '2026-03-10', 'paid_from_account_id' => $this->bank->id, 'amount_cents' => 8000,
        'applications' => [['bill_id' => $claim->id, 'amount_cents' => 8000]],
    ]);
    app(BillPaymentPoster::class)->post($payment);

    expect(fn () => $edit(7999))->toThrow(PostingValidationException::class, '80.00');
    $edit(9000);

    // Left over-applied by an older version: still edited, but no lower.
    DB::table('bill_payment_applications')->where('bill_id', $claim->id)->update(['amount_cents' => 9500]);
    $edit(9000);
    expect((int) $claim->fresh()->total_cents)->toBe(9000)
        ->and(fn () => $edit(8999))->toThrow(PostingValidationException::class, '95.00');
});

it('says what is wrong with an unpaid bill that comes to less than zero', function () {
    app(BillPaymentPoster::class)->void($this->payment->fresh());

    expect(fn () => ($this->edit)(-500))->toThrow(RuntimeException::class, 'Bill has no lines or zero total');
});
