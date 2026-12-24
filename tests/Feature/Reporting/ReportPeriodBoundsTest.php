<?php

use App\Actions\Banking\SaveCheque;
use App\Actions\Budgeting\BuildBudgetFromActuals;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\InvoiceStatus;
use App\Mcp\Tools\ListInvoicesTool;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Member;
use App\Models\TaxAgency;
use App\Services\Charity\T3010Calculator;
use App\Services\Insights\Detectors\BillsDueSoonDetector;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Reporting\CashBasisCalculator;
use App\Services\Reporting\ContactStatementBuilder;
use App\Services\Reporting\Form1099Calculator;
use App\Services\Reporting\GifiStatementBuilder;
use App\Services\Reporting\ReportCalculator;
use App\Services\Reporting\Reports\InvoiceLineSearch;
use App\Services\Reporting\T4ASlipCalculator;
use App\Support\Reporting\DateBounds;
use App\Support\Reporting\ReportCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Livewire\Livewire;
use Tests\Support\Reporting\ReportBooks;
use Tests\Support\Reporting\TimedDateBounds;

/**
 * A period includes its first and its last day, on both databases: SQLite
 * compares a date column with a Carbon value as text, and used to drop the
 * first day.
 */
beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'charity_registration_number' => '123456789RR0001',
        'fiscal_year_start_month' => 3,
    ]);
    app()->instance('current_company', $this->company);
    $this->user = actAsCompanyOwner($this->company);
    $this->actingAs($this->user);

    $this->bank = ReportBooks::account(AccountSubtype::Bank);
    $this->income = ReportBooks::account(AccountSubtype::Income);

    // $1 the day before March, $10 on its first day, $100 on its last, $1,000 the day after.
    foreach (['2026-02-28' => 100, '2026-03-01' => 1000, '2026-03-31' => 10000, '2026-04-01' => 100000] as $date => $cents) {
        ReportBooks::journal($date, $this->bank, $this->income, $cents);
    }

    $this->start = CarbonImmutable::parse('2026-03-01');
    $this->end = CarbonImmutable::parse('2026-03-31');
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('counts the first and last day in period totals', function () {
    $calc = app(ReportCalculator::class);

    expect($calc->totalForType($this->company, AccountType::Income, $this->start, $this->end))->toBe(11000)
        ->and($calc->periodChange($this->income, $this->start, $this->end))->toBe(11000)
        ->and($calc->netIncomeYtd($this->company, $this->end))->toBe(11000)
        ->and(app(CashBasisCalculator::class)->periodChangesByAccount($this->company, $this->start, $this->end)[$this->income->id])->toBe(11000);
});

it('reconciles the cash flow statement', function () {
    expect(app(ReportCalculator::class)->cashFlow($this->company, $this->start, $this->end))->toMatchArray([
        'net_income' => 11000, 'cash_beginning' => 100, 'cash_ending' => 11100, 'reconciles' => true,
    ]);
});

it('balances the trial balance on the first day of the fiscal year', function () {
    $rows = app(ReportCalculator::class)->trialBalance($this->company, $this->start)
        ->mapWithKeys(fn (array $row): array => [$row['account']->id => $row['balance']]);

    expect($rows[$this->income->id])->toBe(1000)
        ->and($rows[$this->bank->id])->toBe(1100);
});

it('lists the first and last day in every form of the general ledger', function () {
    $calc = app(ReportCalculator::class);
    $dates = ['2026-03-01', '2026-03-31'];

    $ledger = $calc->generalLedger($this->bank, $this->start, $this->end);
    expect($ledger['opening'])->toBe(100)
        ->and($ledger['lines']->pluck('date')->all())->toBe($dates)
        ->and($ledger['closing'])->toBe(11100);

    $page = $calc->generalLedgerPaginated($this->bank, $this->start, $this->end, 50);
    expect($page['lines']->pluck('date')->all())->toBe($dates)
        ->and($page['closing'])->toBe(11100);

    $stream = $calc->generalLedgerStreamReport($this->bank, $this->start, $this->end);
    expect(array_column(iterator_to_array($stream['lines'], false), 'date'))->toBe($dates)
        ->and($stream['closing'])->toBe(11100);

    expect($calc->generalLedgerAllAccounts($this->start, $this->end)['entries']->pluck('date')->all())->toBe($dates)
        ->and($calc->generalLedgerAllAccountsPaginated($this->start, $this->end, 50)['total_debit'])->toBe(11000)
        ->and($calc->generalLedgerAllAccountsStreamReport($this->start, $this->end)['entry_count'])->toBe(2);
});

it('puts the first day in a statement\'s activity, not its opening balance', function () {
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    ReportBooks::invoice($customer, '2026-03-01', '2026-03-31', 5000);

    $statement = app(ContactStatementBuilder::class)->build($this->company, $customer, AccountSubtype::AccountsReceivable, $this->start, $this->end);

    expect($statement)->toMatchArray(['opening' => 0, 'period_debit' => 5000, 'closing' => 5000]);
});

it('counts the first and last day in budgets and year-end returns', function () {
    $months = app(BuildBudgetFromActuals::class)->handle($this->company, 2027)[$this->income->id];
    $yearEnd = CarbonImmutable::parse('2027-02-28');

    expect($months[1])->toBe(11000)
        ->and($months[2])->toBe(100000)
        ->and(app(T3010Calculator::class)->summary($this->company, $this->start, $yearEnd)['total_revenue_cents'])->toBe(111000)
        ->and(app(GifiStatementBuilder::class)->build($this->company, $this->start, $yearEnd)['is']['net_income'])->toBe(111000);
});

it('gives bounds that hold however a date was stored', function () {
    DB::table('journal_entries')->where('entry_date', '2026-03-31')->update(['entry_date' => '2026-03-31 00:00:00']);

    expect(DB::table('journal_entries')->whereBetween('entry_date', DateBounds::between($this->start, $this->end))->count())->toBe(2)
        ->and(DB::table('journal_entries')->where('entry_date', '<', DateBounds::from($this->start))->count())->toBe(1)
        ->and(DB::table('journal_entries')->where('entry_date', '>', DateBounds::through($this->end))->count())->toBe(1);
});

it('bounds dates the same way on both databases in every report', function (array $attributes) {
    $company = Company::factory()->create($attributes + [
        'features_inventory' => true, 'features_purchase_orders' => true, 'features_membership' => true,
        'features_fundraising' => true, 'features_funds' => true, 'features_payroll' => true, 'features_budgets' => true,
    ]);
    app()->instance('current_company', $company);
    $user = actAsCompanyOwner($company);
    $this->actingAs($user);

    // Something for the reports to read: a sale, a purchase, a credit.
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    $vendor = Contact::create(['display_name' => 'Vendor', 'is_vendor' => true]);
    ReportBooks::receive(ReportBooks::invoice($customer, '2026-03-01', '2026-03-31', 5000), '2026-03-31', 2000);
    ReportBooks::pay(ReportBooks::bill($vendor, '2026-03-01', '2026-03-31', 5000), '2026-03-31', 2000);
    ReportBooks::creditMemo($customer, '2026-03-31', 1000);

    $reports = array_filter(
        array_keys(ReportCatalog::flatten($company->fresh(), $user)),
        fn (string $key): bool => str_contains($key, 'reports.'),
    );
    $watch = TimedDateBounds::watch();

    foreach ($reports as $key) {
        $page = Livewire::test('pages::'.$key, ['company' => $company->fresh()])->assertOk();

        foreach (['startDate' => '2026-03-01', 'endDate' => '2026-03-31', 'asOf' => '2026-03-31', 'reportBasis' => 'cash'] as $property => $value) {
            if (property_exists($page->instance(), $property)) {
                $page->set($property, $value);
            }
        }
    }

    expect(count($reports))->toBeGreaterThan(30)
        ->and(array_values(array_unique($watch->found)))->toBe([]);
})->with([
    'a charity' => [['address_country' => 'CA', 'organization_type' => 'charity', 'charity_registration_number' => '123456789RR0001']],
    'a Canadian corporation' => [['address_country' => 'CA', 'organization_type' => 'corporation']],
    'a Canadian sole proprietor' => [['address_country' => 'CA', 'organization_type' => 'sole_proprietorship']],
    'a Canadian partnership' => [['address_country' => 'CA', 'organization_type' => 'partnership']],
    'a UK company' => [['address_country' => 'GB', 'organization_type' => 'corporation']],
    'a US company' => [['address_country' => 'US', 'organization_type' => 'corporation']],
]);

it('notices a bound that reads differently on the two databases', function () {
    $watch = TimedDateBounds::watch();

    // A first day with a time of day, and a last day without one.
    DB::table('journal_entries')->whereBetween('entry_date', [$this->start, $this->end])->count();
    DB::table('journal_entries')->where('entry_date', '<', $this->start->toDateTimeString())->count();
    expect($watch->found)->toHaveCount(2);

    DB::table('journal_entries')->whereBetween('entry_date', ['2026-03-01', '2026-03-31'])->count();
    DB::table('journal_entries')->where('entry_date', '<=', '2026-03-31')->count();
    DB::table('journal_entries')->where('entry_date', '>', '2026-03-31')->count();
    expect($watch->found)->toHaveCount(5);

    // Bounds that hold for both, not a date column, or a date written by an update.
    DB::table('journal_entries')->whereBetween('entry_date', DateBounds::between($this->start, '2026-03-31'))->count();
    DB::table('journal_entries')->where('entry_date', '<=', $this->end)->where('posted_at', '>=', $this->start)->count();
    DB::table('journal_entries')->where('id', 0)->update(['entry_date' => $this->start]);
    expect($watch->found)->toHaveCount(5);
});

/** Give a date column a time of day, as a date object did on SQLite. MySQL keeps the date. */
function reportBoundsTimed(string $table, string $column, string $date, ?int $every = null): void
{
    DB::table($table)->whereDate($column, $date)
        ->when($every !== null, fn ($q) => $q->whereRaw("id % {$every} = 0"))
        ->update([$column => $date.' 00:00:00']);
}

it('counts the last day of the period for documents whose date was stored with a time', function () {
    $this->company->update(['features_membership' => true]);
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    $vendor = Contact::create(['display_name' => 'Contractor', 'is_vendor' => true, 'track_t4a' => true, 'track_1099' => true]);
    $expense = ReportBooks::account(AccountSubtype::Expense);
    $member = Member::factory()->create(['company_id' => $this->company->id, 'contact_id' => $customer->id]);

    $invoice = ReportBooks::invoice($customer, '2026-03-31', '2026-03-31', 5000);
    $invoice->update(['member_id' => $member->id]);
    ReportBooks::creditMemo($customer, '2026-03-31', 700);
    $sale = app(SaveSalesReceipt::class)->handle(['contact_id' => $customer->id, 'receipt_date' => '2026-03-31', 'deposit_to_account_id' => $this->bank->id, 'lines' => [['account_id' => $this->income->id, 'description' => 'Sale', 'quantity' => '1', 'unit_price_cents' => 300]]]);
    app(SalesReceiptPoster::class)->post($sale);

    $bill = ReportBooks::bill($vendor, '2026-03-31', '2026-03-31', 80000);
    ReportBooks::pay($bill, '2026-03-31', 80000);
    $cheque = app(SaveCheque::class)->handle(['bank_account_id' => $this->bank->id, 'cheque_no' => '7', 'cheque_date' => '2026-03-31', 'payee_contact_id' => $vendor->id, 'lines' => [['account_id' => $expense->id, 'description' => 'Work', 'amount_cents' => 9000]]]);
    app(ChequePoster::class)->post($cheque);
    $spent = app(SaveExpense::class)->handle(['payment_account_id' => $this->bank->id, 'expense_date' => '2026-03-31', 'payee_contact_id' => $vendor->id, 'lines' => [['account_id' => $expense->id, 'description' => 'Work', 'amount_cents' => 600]]]);
    app(ExpensePoster::class)->post($spent);

    foreach (['invoices' => 'invoice_date', 'credit_memos' => 'credit_memo_date', 'sales_receipts' => 'receipt_date', 'bills' => 'bill_date', 'bill_payments' => 'payment_date', 'cheques' => 'cheque_date', 'expenses' => 'expense_date', 'journal_entries' => 'entry_date'] as $table => $column) {
        reportBoundsTimed($table, $column, '2026-03-31');
    }
    DB::table('bills')->update(['due_date' => '2026-04-07 00:00:00', 'status' => 'posted', 'amount_paid_cents' => 0]);

    $page = fn (string $name): object => Livewire::test("pages::reports.{$name}", ['company' => $this->company->fresh()])
        ->set('startDate', '2026-03-01')->set('endDate', '2026-03-31')->instance();

    expect($page('sales-by-customer')->rows->sum('amountCents'))->toBe(4600)
        ->and($page('sales-by-customer-detail')->rows->sum('amount_cents'))->toBe(4600)
        ->and($page('purchases-by-vendor')->rows->sum('amountCents'))->toBe(80600) // not the cheque
        ->and(app(T4ASlipCalculator::class)->rows($this->company, $this->start, $this->end)[0]['box048_cents'])->toBe(89600)
        ->and(app(Form1099Calculator::class)->rows($this->company, $this->start, $this->end)[0]['total_cents'])->toBe(89600);

    $dues = Livewire::test('pages::reports.membership-revenue-by-level', ['company' => $this->company->fresh()])
        ->set('from', '2026-03-01')->set('to', '2026-03-31')->instance();
    expect(array_sum(array_column($dues->rows, 'total_cents')))->toBe(5000)
        ->and((new InvoiceLineSearch)->query([], InvoiceStatus::cases(), ['start' => '2026-03-01', 'end' => '2026-03-31'])->count())->toBe(1);

    // Dated today and due on the last day of the week ahead.
    [$dueSoon] = app(BillsDueSoonDetector::class)->detect($this->company, $this->end);
    expect($dueSoon->facts['bill_count'])->toBe(1);

    bindMcpTenant($this->company->fresh());
    expect((string) (new ListInvoicesTool)->handle(new Request(['start' => '2026-03-01', 'end' => '2026-03-31']))->content())->toContain($invoice->invoice_no);
});

it('counts sales tax on the first and last day of the period', function () {
    $agency = TaxAgency::query()->whereNotNull('payable_account_id')->firstOrFail();
    foreach (['2026-02-28' => 1, '2026-03-01' => 10, '2026-03-31' => 100, '2026-04-01' => 1000] as $date => $cents) {
        ReportBooks::journal($date, $this->income, Account::query()->findOrFail($agency->payable_account_id), $cents);
    }
    $calc = app(ReportCalculator::class);

    expect($calc->salesTaxOpeningBalance($agency, $this->start))->toBe(1)
        ->and($calc->salesTaxForAgency($agency, $this->start, $this->end)['collected'])->toBe(110)
        ->and($calc->salesTaxClosingBalance($agency, $this->end))->toBe(111);
});

it('exports every ledger entry once and in order, however its date was stored', function () {
    $entries = [];

    // More than two chunks on one day, then a few the day after.
    for ($i = 1; $i <= 650; $i++) {
        $entries[] = ['company_id' => $this->company->id, 'entry_no' => "BULK-{$i}", 'entry_date' => $i <= 640 ? '2026-03-10' : '2026-03-11', 'is_posted' => true, 'created_at' => now(), 'updated_at' => now()];
    }

    DB::table('journal_entries')->insert($entries);
    DB::table('journal_lines')->insertUsing(
        ['journal_entry_id', 'account_id', 'debit_cents', 'credit_cents', 'line_order', 'is_posted', 'entry_date'],
        DB::table('journal_entries')->where('entry_no', 'like', 'BULK-%')->selectRaw("id, {$this->bank->id}, 100, 0, 0, 1, entry_date"),
    );
    reportBoundsTimed('journal_entries', 'entry_date', '2026-03-10', every: 2);

    $report = app(ReportCalculator::class)->generalLedgerAllAccountsStreamReport($this->start, $this->end);
    $exported = [];

    foreach ($report['entries'] as $entry) {
        $exported[] = $entry['entry_no'];

        if (count($exported) > 1000) {
            break; // repeating itself, perhaps without end
        }
    }

    $expected = JournalEntry::query()->whereDate('entry_date', '>=', '2026-03-01')->whereDate('entry_date', '<=', '2026-03-31')->get()
        ->sortBy([fn ($a, $b): int => [$a->entry_date->toDateString(), $a->id] <=> [$b->entry_date->toDateString(), $b->id]])->pluck('entry_no')->values()->all();

    expect($exported)->toHaveCount($report['entry_count'])
        ->and($exported)->toBe($expected);

    // The pages on screen are in the same order.
    expect(app(ReportCalculator::class)->generalLedgerAllAccountsPaginated($this->start, $this->end, 1000)['entries']->pluck('entry_no')->all())->toBe($expected);
});

it('stores a posted entry\'s date without a time of day', function () {
    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    $invoice = ReportBooks::invoice($customer, '2026-03-31', '2026-03-31', 5000);
    $stored = fn (): string => DB::table('journal_entries')->where('id', $invoice->journal_entry_id)->value('entry_date');

    expect($stored())->toBe('2026-03-31');

    $invoice->update(['invoice_date' => '2026-03-30']);
    app(InvoicePoster::class)->repost($invoice->fresh());

    expect($stored())->toBe('2026-03-30');
});
