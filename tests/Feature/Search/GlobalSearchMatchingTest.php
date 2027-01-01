<?php

use App\Enums\CompanyRole;
use App\Enums\PayBasis;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PayrollCheque;
use App\Models\PayrollSchedule;
use App\Models\PayRun;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesReceipt;
use App\Models\Transfer;
use App\Models\User;
use App\Models\VendorCredit;
use App\Services\GlobalSearch;
use App\Support\GlobalSearchResult;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
| Global search beyond plain text: amounts, dates, several words, the fields
| behind a document (bank account, payee contact, lines), and rows with
| enough detail to tell documents apart.
*/

beforeEach(function () {
    $this->company = Company::factory()->create(['address_country' => 'CA', 'features_payroll' => true]);
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->user->forceFill(['current_company_id' => $this->company->id])->save();

    app()->instance('current_company', $this->company);
    URL::defaults(['company' => $this->company->slug]);

    $this->bank = Account::query()->where('code', '1000')->firstOrFail();
    $this->bank->forceFill(['name' => 'BMO - Operating Chequing'])->save();
    $this->utilities = Account::query()->where('type', 'expense')->firstOrFail();

    $this->fortis = Contact::create(['display_name' => 'Fortis BC', 'is_vendor' => true]);

    // A posted cheque with its two lines, like the one in the bug report.
    $this->cheque = function (string $no, string $date, int $cents, array $attributes = []): Cheque {
        $cheque = Cheque::create([
            'bank_account_id' => $this->bank->id,
            'cheque_no' => $no,
            'cheque_date' => $date,
            'payee_contact_id' => $this->fortis->id,
            'payee_name' => 'Fortis BC',
            'amount_cents' => $cents,
            'status' => 'posted',
            ...$attributes,
        ]);

        $cheque->lines()->create(['account_id' => $this->utilities->id, 'description' => 'Gas service', 'amount_cents' => $cents - 19597]);
        $cheque->lines()->create(['account_id' => $this->utilities->id, 'amount_cents' => 19597]);

        return $cheque;
    };

    $this->search = fn (string $term): array => app(GlobalSearch::class)->search($term);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('finds a cheque by its exact amount, typed any usual way', function (string $term) {
    ($this->cheque)('DD', '2026-10-27', 440544);
    ($this->cheque)('DD', '2026-09-27', 8737);

    $cheques = ($this->search)($term)['cheques'];

    expect($cheques)->toHaveCount(1)
        ->and($cheques->first()->amountCents)->toBe(440544);
})->with(['4405.44', '$4,405.44', '4,405.44']);

it('finds a whole-dollar search anywhere in that dollar', function () {
    ($this->cheque)('DD', '2026-10-27', 440544);
    ($this->cheque)('DD', '2026-09-27', 440600);

    expect(($this->search)('4405')['cheques']->pluck('amountCents')->all())->toBe([440544]);
});

it('finds a cheque by a line amount and a line description', function () {
    ($this->cheque)('DD', '2026-10-27', 440544);

    expect(($this->search)('4209.47')['cheques'])->toHaveCount(1)
        ->and(($this->search)('gas service')['cheques'])->toHaveCount(1);
});

it('finds a cheque by its bank account and by its linked payee contact', function () {
    ($this->cheque)('1042', '2026-10-27', 10000, ['payee_name' => 'Free text name']);

    expect(($this->search)('Operating Chequing')['cheques'])->toHaveCount(1)
        ->and(($this->search)('Fortis')['cheques'])->toHaveCount(1);
});

it('requires every word to match somewhere, including a date', function () {
    ($this->cheque)('DD', '2026-10-27', 440544);
    ($this->cheque)('DD', '2026-09-27', 8737);

    expect(($this->search)('fortis 2026-10')['cheques']->pluck('date')->all())->toBe(['2026-10-27'])
        ->and(($this->search)('fortis 2026-09-27')['cheques']->pluck('date')->all())->toBe(['2026-09-27'])
        ->and(($this->search)('fortis dd 8737')['cheques'])->toBeEmpty()
        ->and(($this->search)('fortis dd 87.37')['cheques'])->toHaveCount(1)
        ->and(($this->search)('fortis nowhere')['cheques'])->toBeEmpty();
});

it('gives each row its date, translated status, account and memo', function () {
    ($this->cheque)('DD', '2026-10-27', 440544, ['memo' => '945614 Sep 4 - Oct 5 2026']);

    $row = ($this->search)('fortis')['cheques']->first();

    expect($row)->toBeInstanceOf(GlobalSearchResult::class)
        ->and($row->label)->toBe('DD')
        ->and($row->date)->toBe('2026-10-27')
        ->and($row->secondary)->toBe('Fortis BC')
        ->and($row->meta)->toBe(__('Posted'))
        ->and($row->metaColor)->toBe('green')
        ->and($row->context)->toBe('BMO - Operating Chequing · 945614 Sep 4 - Oct 5 2026')
        ->and($row->typeLabel)->toBe(__('Cheque'));
});

it('matches a document-posted journal entry only by its entry number', function () {
    $cheque = ($this->cheque)('DD', '2026-10-27', 440544);

    $entry = JournalEntry::create([
        'entry_no' => 'JE-001324',
        'entry_date' => '2026-10-27',
        'memo' => 'Cheque DD — Fortis BC',
        'source_type' => Cheque::class,
        'source_id' => $cheque->id,
    ]);
    $entry->lines()->create(['account_id' => $this->utilities->id, 'entry_date' => '2026-10-27', 'debit_cents' => 440544, 'credit_cents' => 0]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'entry_date' => '2026-10-27', 'debit_cents' => 0, 'credit_cents' => 440544]);

    expect(($this->search)('fortis')['journal_entries'])->toBeEmpty()
        ->and(($this->search)('4405.44')['journal_entries'])->toBeEmpty();

    $row = ($this->search)('JE-001324')['journal_entries']->first();

    expect($row->label)->toBe('JE-001324')
        ->and($row->date)->toBe('2026-10-27')
        ->and($row->amountCents)->toBe(440544)
        ->and($row->context)->toBe(__('from :document', ['document' => 'Cheque DD']));
});

it('matches a manual journal entry by memo, line amount and date', function () {
    $entry = JournalEntry::create(['entry_no' => 'JE-000050', 'entry_date' => '2026-03-31', 'memo' => 'Accrue Fortis gas']);
    $entry->lines()->create(['account_id' => $this->utilities->id, 'entry_date' => '2026-03-31', 'debit_cents' => 31250, 'credit_cents' => 0]);
    $entry->lines()->create(['account_id' => $this->bank->id, 'entry_date' => '2026-03-31', 'debit_cents' => 0, 'credit_cents' => 31250]);

    expect(($this->search)('accrue fortis')['journal_entries'])->toHaveCount(1)
        ->and(($this->search)('312.50')['journal_entries'])->toHaveCount(1)
        ->and(($this->search)('accrue 2026-03')['journal_entries'])->toHaveCount(1)
        ->and(($this->search)('accrue 2026-04')['journal_entries'])->toBeEmpty();
});

it('searches the document types it used to miss', function () {
    $customer = Contact::create(['display_name' => 'Wombat Ltd', 'is_customer' => true, 'is_vendor' => true]);
    $savings = Account::query()->where('id', '!=', $this->bank->id)->where('type', 'asset')->firstOrFail();

    Expense::create(['payment_account_id' => $this->bank->id, 'payee_name' => 'Wombat Ltd', 'reference' => 'EXP-1', 'expense_date' => '2026-05-01', 'amount_cents' => 1000]);
    SalesReceipt::create(['contact_id' => $customer->id, 'sales_receipt_no' => 'SR-1', 'receipt_date' => '2026-05-01', 'deposit_to_account_id' => $this->bank->id]);
    Estimate::create(['contact_id' => $customer->id, 'estimate_no' => 'EST-1', 'estimate_date' => '2026-05-01']);
    SalesOrder::create(['contact_id' => $customer->id, 'order_no' => 'SO-1', 'order_date' => '2026-05-01']);
    PurchaseOrder::create(['contact_id' => $customer->id, 'po_no' => 'PO-1', 'po_date' => '2026-05-01']);
    VendorCredit::create(['contact_id' => $customer->id, 'vendor_credit_no' => 'VC-1', 'vendor_credit_date' => '2026-05-01']);
    Transfer::create(['from_account_id' => $this->bank->id, 'to_account_id' => $savings->id, 'transfer_no' => 'TR-1', 'transfer_date' => '2026-05-01', 'memo' => 'Wombat float', 'from_amount_cents' => 500, 'to_amount_cents' => 500]);

    $results = ($this->search)('wombat');

    foreach (['expenses', 'sales_receipts', 'estimates', 'sales_orders', 'purchase_orders', 'vendor_credits', 'transfers'] as $group) {
        expect($results[$group])->toHaveCount(1, "{$group} should find the Wombat record");
    }
});

it('finds payroll cheques and opens their pay run', function () {
    $schedule = PayrollSchedule::factory()->create();
    $employee = Contact::create(['display_name' => 'Paye Roll', 'is_employee' => true, 'is_active' => true]);
    $profile = EmployeePayrollProfile::factory()->create([
        'contact_id' => $employee->id, 'province_of_employment' => 'AB',
        'pay_basis' => PayBasis::Hourly->value, 'hourly_rate_cents' => 3000,
        'payroll_schedule_id' => $schedule->id, 'is_active' => true,
    ]);
    $run = PayRun::create([
        'payroll_schedule_id' => $schedule->id, 'run_no' => 'PR-000077', 'status' => 'draft',
        'period_start_date' => '2026-05-24', 'period_end_date' => '2026-06-06', 'pay_date' => '2026-06-07',
        'bank_account_id' => $this->bank->id,
    ]);
    $line = $run->lines()->create([
        'company_id' => $run->company_id, 'contact_id' => $employee->id,
        'employee_payroll_profile_id' => $profile->id, 'province_of_employment' => 'AB',
        'pay_basis' => PayBasis::Hourly->value,
    ]);
    PayrollCheque::create([
        'pay_run_id' => $run->id, 'pay_run_line_id' => $line->id, 'bank_account_id' => $this->bank->id,
        'cheque_no' => '9001', 'cheque_date' => '2026-06-07', 'payee_contact_id' => $employee->id,
        'payee_name' => 'Paye Roll', 'amount_cents' => 196304, 'status' => 'posted',
    ]);

    $row = ($this->search)('1963.04')['payroll_cheques']->first();

    expect($row->label)->toBe('9001')
        ->and($row->url)->toBe(route('pay-runs.show', ['payRun' => $run->id]))
        ->and($row->context)->toContain('PR-000077');
});

it('lifts the one document whose number is the search to Best match, without repeating it', function () {
    Invoice::create(['contact_id' => $this->fortis->id, 'invoice_no' => 'INV-1042', 'invoice_date' => '2026-05-01', 'due_date' => '2026-05-31']);
    Invoice::create(['contact_id' => $this->fortis->id, 'invoice_no' => 'INV-10420', 'invoice_date' => '2026-05-02', 'due_date' => '2026-06-01']);

    $results = app(GlobalSearch::class)->lookup('inv-1042');

    expect($results->bestMatches->pluck('label')->all())->toBe(['INV-1042'])
        ->and($results->groups['invoices']->pluck('label')->all())->toBe(['INV-10420']);
});

it('lifts no best match for a number several documents share', function () {
    ($this->cheque)('DD', '2026-10-27', 440544);
    ($this->cheque)('DD', '2026-09-27', 8737);

    expect(app(GlobalSearch::class)->lookup('DD')->bestMatches)->toBeEmpty();
});

it('lifts the documents for an exact amount to Best match', function () {
    ($this->cheque)('DD', '2026-10-27', 440544);

    $results = app(GlobalSearch::class)->lookup('4405.44');

    expect($results->bestMatches->pluck('amountCents')->all())->toBe([440544])
        ->and($results->groups['cheques'])->toBeEmpty();
});

it('links a group with more rows than it shows to its list page, filtered the same way', function () {
    foreach (range(1, 7) as $day) {
        ($this->cheque)('DD', sprintf('2026-10-%02d', $day), 1000 + $day);
    }

    $results = app(GlobalSearch::class)->lookup('fortis');

    expect($results->groups['cheques'])->toHaveCount(5)
        ->and($results->viewAll['cheques'])->toBe(route('cheques.index', ['q' => 'fortis', 'fy' => 'all']))
        ->and($results->viewAll)->not->toHaveKey('invoices');
});

it('renders best match, rows with dates, and View all in the search box', function () {
    $this->actingAs($this->user);

    foreach (range(1, 7) as $day) {
        ($this->cheque)('DD', sprintf('2026-10-%02d', $day), 1000 + $day);
    }

    Livewire::test('global-search')
        ->set('query', 'fortis')
        ->assertSeeHtml('data-test="global-search-view-all"')
        ->assertSee('2026-10-07')
        ->assertSee('BMO - Operating Chequing')
        ->assertSeeHtml('data-index="0"')
        ->set('query', '10.07')
        ->assertSeeHtml('data-test="global-search-best-match"')
        ->assertSee(__('Best match'));
});

it('numbers the rows 0, 1, 2… across groups, so ↑/↓ visit every row', function () {
    $this->actingAs($this->user);

    foreach (range(1, 3) as $day) {
        ($this->cheque)('DD', sprintf('2026-10-%02d', $day), 1000 + $day);
    }

    $html = Livewire::test('global-search')->set('query', 'fortis')->html();
    preg_match_all('/data-index="(\d+)"/', $html, $matches);

    // Three cheques and the Fortis BC contact.
    expect(array_map('intval', $matches[1]))->toBe([0, 1, 2, 3]);
});
