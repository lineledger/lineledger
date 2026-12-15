<?php

use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Transfer;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/*
| The list pages search the way global search does (DocumentSearchFields), so
| its "View all" link lands on the same records: by amount, by date, and by
| several words at once.
*/

beforeEach(function () {
    $this->company = Company::factory()->create(['address_country' => 'CA']);
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);
    URL::defaults(['company' => $this->company->slug]);
    $this->actingAs($this->user);

    $this->bank = Account::query()->where('code', '1000')->firstOrFail();
    $this->other = Account::query()->where('id', '!=', $this->bank->id)->where('type', 'asset')->firstOrFail();
    $this->contact = Contact::create(['display_name' => 'Fortis BC', 'is_customer' => true, 'is_vendor' => true]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * Two records per page: one for 4,405.44 dated 2026-10-27 (numbered …-HIT),
 * one for 87.37 dated 2026-09-27 (…-MISS).
 *
 * @return array<string, array{0: string, 1: Closure(string, int, string): mixed}>
 */
dataset('list pages', function () {
    return [
        'invoices' => ['invoices.index', fn (string $no, int $cents, string $date) => Invoice::create([
            'contact_id' => $this->contact->id, 'invoice_no' => $no, 'invoice_date' => $date, 'due_date' => $date,
            'total_cents' => $cents,
        ])],
        'bills' => ['bills.index', fn (string $no, int $cents, string $date) => Bill::create([
            'contact_id' => $this->contact->id, 'bill_type' => BillType::Vendor, 'bill_no' => $no,
            'bill_date' => $date, 'due_date' => $date, 'total_cents' => $cents,
        ])],
        'estimates' => ['estimates.index', fn (string $no, int $cents, string $date) => Estimate::create([
            'contact_id' => $this->contact->id, 'estimate_no' => $no, 'estimate_date' => $date, 'total_cents' => $cents,
        ])],
        'cheques' => ['cheques.index', fn (string $no, int $cents, string $date) => Cheque::create([
            'bank_account_id' => $this->bank->id, 'cheque_no' => $no, 'cheque_date' => $date,
            'payee_name' => 'Fortis BC', 'amount_cents' => $cents,
        ])],
        'expenses' => ['expenses.index', fn (string $no, int $cents, string $date) => Expense::create([
            'payment_account_id' => $this->bank->id, 'payee_name' => 'Fortis BC', 'reference' => $no,
            'expense_date' => $date, 'amount_cents' => $cents,
        ])],
        'deposits' => ['deposits.index', fn (string $no, int $cents, string $date) => Deposit::create([
            'bank_account_id' => $this->bank->id, 'deposit_no' => $no, 'deposit_date' => $date, 'amount_cents' => $cents, 'memo' => 'Fortis refund',
        ])],
        'transfers' => ['transfers.index', fn (string $no, int $cents, string $date) => Transfer::create([
            'from_account_id' => $this->bank->id, 'to_account_id' => $this->other->id, 'transfer_no' => $no,
            'transfer_date' => $date, 'from_amount_cents' => $cents, 'to_amount_cents' => $cents, 'memo' => 'Fortis float',
        ])],
        'journal' => ['journal.index', function (string $no, int $cents, string $date) {
            $entry = JournalEntry::create(['entry_no' => $no, 'entry_date' => $date, 'memo' => 'Fortis accrual']);
            $entry->lines()->create(['account_id' => $this->other->id, 'entry_date' => $date, 'debit_cents' => $cents, 'credit_cents' => 0]);
            $entry->lines()->create(['account_id' => $this->bank->id, 'entry_date' => $date, 'debit_cents' => 0, 'credit_cents' => $cents]);

            return $entry;
        }],
    ];
});

it('finds a record by amount, by date, and by several words', function (string $route, Closure $make) {
    $make->call($this, 'SRCH-HIT', 440544, '2026-10-27');
    $make->call($this, 'SRCH-MISS', 8737, '2026-09-27');

    foreach (['4405.44', '$4,405', '2026-10', 'fortis 2026-10-27'] as $term) {
        $this->get(route($route, ['q' => $term]))
            ->assertOk()
            ->assertSee('SRCH-HIT')
            ->assertDontSee('SRCH-MISS');
    }
})->with('list pages');
