<?php

use App\Actions\Accounting\SaveRecurringJournalEntry;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Payroll\SaveTimeEntry;
use App\Actions\Sales\SaveInvoiceTemplate;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Services\Posting\JournalPoster;
use App\Services\Reporting\VendorActivityBuilder;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * A line may name a contact, class, item or fund only of its own organization:
 * reports join lines to those records and print their names.
 */

beforeEach(function () {
    $this->other = Company::factory()->create();
    $this->foreignContact = CurrentCompany::during($this->other, fn () => Contact::factory()->vendor()->create(['display_name' => 'Someone Else\'s Vendor', 'ar_balance_cents' => 4321]));

    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('refuses another organization\'s contact on the deposit form', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::deposits.form', ['company' => $this->company])
        ->set('bank_account_id', $this->bank->id)
        ->set('deposit_date', '2026-06-01')
        ->call('addOtherLine')
        ->set('otherLines.0.account_id', $this->income->id)
        ->set('otherLines.0.contact_id', $this->foreignContact->id)
        ->set('otherLines.0.amount', '10.00')
        ->call('save')
        ->assertHasErrors('otherLines.0.contact_id');

    expect(Deposit::query()->count())->toBe(0);
});

it('refuses it in the action behind the form and the API', function () {
    app(SaveDeposit::class)->handle([
        'bank_account_id' => $this->bank->id,
        'deposit_date' => '2026-06-01',
        'lines' => [['account_id' => $this->income->id, 'contact_id' => $this->foreignContact->id, 'amount_cents' => 1000]],
    ]);
})->throws(ValidationException::class);

it('refuses it on a recurring journal entry', function () {
    app(SaveRecurringJournalEntry::class)->handle([
        'frequency' => 'monthly', 'start_date' => '2026-06-01', 'day_of_month' => 1, 'end_type' => 'never',
        'lines' => [
            ['account_id' => $this->bank->id, 'debit_cents' => 100, 'credit_cents' => 0, 'contact_id' => $this->foreignContact->id],
            ['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 100],
        ],
    ]);
})->throws(ValidationException::class);

it('refuses another organization\'s account on an invoice template', function () {
    app(SaveInvoiceTemplate::class)->handle([
        'name' => 'T',
        'lines' => [['account_id' => acctOfType($this->other, AccountType::Income)->id, 'quantity' => 1, 'unit_price_cents' => 100]],
    ]);
})->throws(ValidationException::class);

it('refuses another organization\'s employee or customer on a time entry', function (string $column) {
    $employee = Contact::factory()->create(['is_employee' => true]);

    app(SaveTimeEntry::class)->handle([
        'contact_id' => $employee->id, 'date_worked' => '2026-06-01', 'hours' => 1, 'billable' => true,
        $column => $this->foreignContact->id,
    ]);
})->with(['contact_id', 'customer_id'])->throws(ValidationException::class);

it('refuses to post a line that names another organization\'s contact', function () {
    $entry = JournalEntry::create(['entry_no' => 'JE-1', 'entry_date' => '2026-06-01', 'memo' => 'x']);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 100, 'credit_cents' => 0, 'line_order' => 0, 'contact_id' => $this->foreignContact->id]);
    $entry->lines()->create(['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 100, 'line_order' => 1]);

    app(JournalPoster::class)->post($entry);
})->throws(PostingValidationException::class);

it('still posts a line whose contact has been deleted', function () {
    $entry = JournalEntry::create(['entry_no' => 'JE-1', 'entry_date' => '2026-06-01', 'memo' => 'x']);
    $entry->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 100, 'credit_cents' => 0, 'line_order' => 0, 'contact_id' => 99999999]);
    $entry->lines()->create(['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => 100, 'line_order' => 1]);

    app(JournalPoster::class)->post($entry);

    expect($entry->refresh()->is_posted)->toBeTrue();
});

it('does not name another organization\'s contact even where a line already does', function () {
    postEntry($this->company, '2026-06-01', [['account' => $this->bank, 'debit' => 100], ['account' => $this->income, 'credit' => 100]]);
    $entry = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->firstOrFail();
    DB::table('journal_lines')->where('journal_entry_id', $entry->id)->update(['contact_id' => $this->foreignContact->id]);

    app()->instance('current_company', $this->company);
    $rows = app(VendorActivityBuilder::class)
        ->query($this->company, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'), $this->foreignContact->id)
        ->get();

    expect($rows)->toBeEmpty();
});
