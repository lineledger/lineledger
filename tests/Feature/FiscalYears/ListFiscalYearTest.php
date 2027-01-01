<?php

use App\Enums\AccountSubtype;
use App\Enums\BillType;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CreditMemo;
use App\Models\CustomerReceipt;
use App\Models\Deposit;
use App\Models\Donation;
use App\Models\Estimate;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesReceipt;
use App\Models\Transfer;
use App\Models\VendorCredit;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Reporting\ReportBooks;

/*
| The document lists can be narrowed to a fiscal year. They open on all years until
| somebody picks one, and the choice follows that person from page to page.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 15:00:00'));
    $this->company = Company::factory()->create([
        'address_country' => 'CA', 'timezone' => 'America/Toronto', 'fiscal_year_start_month' => 1, 'features_fundraising' => true,
    ]);
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);
    $this->contact = Contact::create(['display_name' => 'Fortis BC', 'is_customer' => true, 'is_vendor' => true]);
    $this->bank = ReportBooks::account(AccountSubtype::Bank);
    $this->undeposited = ReportBooks::account(AccountSubtype::UndepositedFunds);

    // An entry in each of two years, so that both are offered.
    ReportBooks::journal('2026-06-01', $this->bank, ReportBooks::account(AccountSubtype::Income), 100);
});

afterEach(fn () => app()->forgetInstance('current_company'));

function fiscalList(string $page, array $query = []): Testable
{
    return Livewire::withQueryParams($query)->test("pages::{$page}.index", ['company' => test()->company]);
}

function fiscalInvoice(string $no, string $date): Invoice
{
    return Invoice::create(['contact_id' => test()->contact->id, 'invoice_no' => $no, 'invoice_date' => $date, 'due_date' => $date, 'total_cents' => 100]);
}

dataset('lists with a fiscal year', function () {
    $contact = fn (): array => ['contact_id' => test()->contact->id];

    return [
        'invoices' => ['invoices', fn (string $no, string $date) => fiscalInvoice($no, $date)],
        'sales receipts' => ['sales-receipts', fn (string $no, string $date) => SalesReceipt::create([...$contact(), 'sales_receipt_no' => $no, 'receipt_date' => $date, 'deposit_to_account_id' => test()->bank->id])],
        'estimates' => ['estimates', fn (string $no, string $date) => Estimate::create([...$contact(), 'estimate_no' => $no, 'estimate_date' => $date])],
        'sales orders' => ['sales-orders', fn (string $no, string $date) => SalesOrder::create([...$contact(), 'order_no' => $no, 'order_date' => $date])],
        'credit memos' => ['credit-memos', fn (string $no, string $date) => CreditMemo::create([...$contact(), 'credit_memo_no' => $no, 'credit_memo_date' => $date])],
        'receipts' => ['receipts', fn (string $no, string $date) => CustomerReceipt::create([...$contact(), 'receipt_no' => $no, 'receipt_date' => $date, 'amount_cents' => 100, 'deposit_to_account_id' => test()->undeposited->id])],
        'bills' => ['bills', fn (string $no, string $date) => Bill::create([...$contact(), 'bill_type' => BillType::Vendor, 'bill_no' => $no, 'bill_date' => $date, 'due_date' => $date])],
        'reimbursements' => ['reimbursements', fn (string $no, string $date) => Bill::create([...$contact(), 'bill_type' => BillType::Reimbursement, 'bill_no' => $no, 'bill_date' => $date, 'due_date' => $date])],
        'bill payments' => ['bill-payments', fn (string $no, string $date) => BillPayment::create([...$contact(), 'payment_no' => $no, 'payment_date' => $date, 'amount_cents' => 100, 'paid_from_account_id' => test()->bank->id])],
        'vendor credits' => ['vendor-credits', fn (string $no, string $date) => VendorCredit::create([...$contact(), 'vendor_credit_no' => $no, 'vendor_credit_date' => $date])],
        'purchase orders' => ['purchase-orders', fn (string $no, string $date) => PurchaseOrder::create([...$contact(), 'po_no' => $no, 'po_date' => $date])],
        'expenses' => ['expenses', fn (string $no, string $date) => Expense::create(['payment_account_id' => test()->bank->id, 'payee_name' => 'Fortis BC', 'reference' => $no, 'expense_date' => $date, 'amount_cents' => 100])],
        'cheques' => ['cheques', fn (string $no, string $date) => Cheque::create(['bank_account_id' => test()->bank->id, 'cheque_no' => $no, 'cheque_date' => $date, 'payee_name' => 'Fortis BC', 'amount_cents' => 100])],
        'deposits' => ['deposits', fn (string $no, string $date) => Deposit::create(['bank_account_id' => test()->bank->id, 'deposit_no' => $no, 'deposit_date' => $date, 'amount_cents' => 100])],
        'transfers' => ['transfers', fn (string $no, string $date) => Transfer::create(['from_account_id' => test()->bank->id, 'to_account_id' => test()->undeposited->id, 'transfer_no' => $no, 'transfer_date' => $date, 'from_amount_cents' => 100, 'to_amount_cents' => 100])],
        'donations' => ['donations', fn (string $no, string $date) => Donation::factory()->create(['donation_no' => $no, 'donation_date' => $date])],
    ];
});

it('shows all years until one is picked, then that year only', function (string $page, Closure $make) {
    $make('FY-OLD-LAST', '2026-12-31');
    $make('FY-NEW-FIRST', '2027-01-01');

    fiscalList($page)
        ->assertSet('fiscalYear', 'all')
        ->assertSee('FY-OLD-LAST')->assertSee('FY-NEW-FIRST')
        ->set('fiscalYear', '2026')
        ->assertSee('FY-OLD-LAST')->assertDontSee('FY-NEW-FIRST')
        ->set('fiscalYear', '2027')
        ->assertDontSee('FY-OLD-LAST')->assertSee('FY-NEW-FIRST');
})->with('lists with a fiscal year');

it('says which year came up empty and offers every year', function (string $page, Closure $make) {
    $make('FY-OLD', '2026-12-31');

    fiscalList($page)
        ->set('fiscalYear', '2027')
        ->assertDontSee('FY-OLD')
        ->assertSee('Nothing here for fiscal year 2027.')
        ->assertSee('Show all years')
        ->set('fiscalYear', 'all')
        ->assertSee('FY-OLD')
        ->assertDontSee('Nothing here for');
})->with('lists with a fiscal year');

it('carries the choice between the dashboard and the lists', function () {
    fiscalInvoice('FY-OLD', '2026-12-31');

    // The dashboard opens on the current year without that being a choice.
    Livewire::test('pages::dashboard.index', ['company' => $this->company])->assertSet('fiscalYear', '2027');
    fiscalList('invoices')->assertSet('fiscalYear', 'all');

    Livewire::test('pages::dashboard.index', ['company' => $this->company])->set('fiscalYear', '2026');
    fiscalList('invoices')->assertSet('fiscalYear', '2026');

    fiscalList('bills')->set('fiscalYear', 'all');
    Livewire::test('pages::dashboard.index', ['company' => $this->company])->assertSet('fiscalYear', 'all');
});

it('keeps each organization’s choice apart', function () {
    fiscalList('invoices')->set('fiscalYear', '2026');

    $other = Company::factory()->create(['fiscal_year_start_month' => 1]);
    app()->instance('current_company', $other);
    actAsCompanyOwner($other, auth()->user());
    ReportBooks::journal('2026-06-01', ReportBooks::account(AccountSubtype::Bank), ReportBooks::account(AccountSubtype::Income), 100);

    Livewire::test('pages::invoices.index', ['company' => $other])->assertSet('fiscalYear', 'all');
});

it('drops the choice when a new fiscal year begins', function () {
    fiscalList('invoices')->set('fiscalYear', '2027');
    fiscalList('invoices')->assertSet('fiscalYear', '2027');

    $this->travelTo(CarbonImmutable::parse('2028-01-01 15:00:00'));

    fiscalList('invoices')->assertSet('fiscalYear', 'all');
    Livewire::test('pages::dashboard.index', ['company' => $this->company])->assertSet('fiscalYear', '2028');
});

it('lets a link name the year without changing the choice', function () {
    fiscalList('invoices')->set('fiscalYear', '2026');

    fiscalList('invoices', ['fy' => 'all'])->assertSet('fiscalYear', 'all');
    fiscalList('invoices')->assertSet('fiscalYear', '2026');
});

it('goes back to the first page when the year changes', function (string $page, Closure $make) {
    foreach (range(1, 26) as $i) {
        $make(sprintf('FY-OLD-%02d', $i), '2026-12-31');
    }
    $make('FY-NEW', '2027-01-01');

    fiscalList($page)
        ->call('gotoPage', 2)
        ->assertSee('FY-OLD-01')->assertDontSee('FY-NEW')
        ->set('fiscalYear', '2027')
        ->assertSee('FY-NEW');
})->with(fn () => [
    'invoices' => ['invoices', fn (string $no, string $date) => fiscalInvoice($no, $date)],
    'cheques' => ['cheques', fn (string $no, string $date) => Cheque::create(['bank_account_id' => test()->bank->id, 'cheque_no' => $no, 'cheque_date' => $date, 'payee_name' => 'Fortis BC', 'amount_cents' => 100])],
]);
