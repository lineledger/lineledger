<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\SaveAccount;
use App\Actions\Banking\SaveCheque;
use App\Actions\Purchasing\SaveBill;
use App\Actions\Purchasing\SaveBillPayment;
use App\Actions\Purchasing\SaveExpense;
use App\Actions\Purchasing\SaveVendorCredit;
use App\Actions\Sales\SaveCreditMemo;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\AccountSubtype;
use App\Enums\ReceiptStatus;
use App\Mcp\Tools\CustomerPaymentsTool;
use App\Mcp\Tools\SalesReportTool;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Cheque;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Member;
use App\Models\MembershipLevel;
use App\Models\TaxCode;
use App\Services\Assets\AssetSourcePrefiller;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Insights\Detectors\BillsDueSoonDetector;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Posting\SalesReceiptPoster;
use App\Services\Posting\VendorCreditPoster;
use App\Services\Reporting\CashflowForecaster;
use App\Services\Reporting\CustomerStatementBuilder;
use App\Services\Reporting\OpenDocumentAgingBuilder;
use App\Services\Reporting\ReportCalculator;
use App\Services\Reporting\SalesPurchaseReportBuilder;
use App\Services\Reporting\T4ASlipCalculator;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Livewire\Livewire;

/*
 * Every report that adds documents up, run on a Canadian-dollar organization
 * that also buys and sells in US dollars, and checked to the cent against the
 * general ledger, which holds Canadian dollars only.
 *
 * The rates and amounts are awkward on purpose: converted line by line, they
 * round differently than the ledger, which converts a document as a whole.
 */

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');

    $this->company = Company::factory()->create(['currency_code' => 'CAD', 'timezone' => 'UTC']);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->limit(2)->get();
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->limit(2)->get();
    [$this->sales, $this->service] = [$income[0], $income[1]];
    [$this->rent, $this->supplies] = [$expense[0], $expense[1]];
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $usdCard = app(SaveAccount::class)->handle(['code' => '2105', 'name' => 'US Card', 'subtype' => AccountSubtype::CreditCard->value, 'currency_code' => 'USD']);
    $gst = TaxCode::query()->where('code', 'GST')->firstOrFail();

    $this->usCustomer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $localCustomer = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);
    $this->usVendor = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);
    $localVendor = Contact::create(['display_name' => 'Local Vendor', 'is_vendor' => true]);
    $this->rep = Contact::create(['display_name' => 'Riley Rep', 'is_employee' => true]);
    $widget = Item::factory()->create(['company_id' => $this->company->id, 'name' => 'Widget']);

    $line = fn (Account $account, int $cents, ?Item $item = null, ?TaxCode $tax = null, string $qty = '1'): array => [
        'account_id' => $account->id, 'item_id' => $item?->id, 'description' => 'Line', 'quantity' => $qty,
        'unit_price_cents' => $cents, 'tax_code_id' => $tax?->id,
    ];

    $invoice = function (Contact $customer, array $lines, array $extra = []): Invoice {
        $invoice = app(SaveInvoice::class)->handle([
            'contact_id' => $customer->id, 'sales_rep_id' => $this->rep->id,
            'invoice_date' => '2026-06-01', 'due_date' => '2026-07-01', 'lines' => $lines, ...$extra,
        ]);
        app(InvoicePoster::class)->post($invoice);

        return $invoice->fresh();
    };

    $this->usInvoice = $invoice($this->usCustomer, [
        $line($this->sales, 333_33, $widget, $gst, '3'), $line($this->sales, 10_01, null, $gst),
        $line($this->service, 77_77, null, $gst), $line($this->sales, 5_55, $widget),
    ], ['fx_rate' => '1.37153', 'document_discount_pct' => '7.5']);
    $invoice($this->usCustomer, [$line($this->service, 250_25)], ['fx_rate' => '1.3327']);
    $invoice($localCustomer, [$line($this->sales, 100_10, $widget, $gst)], ['document_discount_cents' => 10_00]);

    // The US invoice is paid in two parts, so the ledger rounds each of them.
    foreach ([123_47, 67_89] as $cents) {
        $receipt = app(SaveReceipt::class)->handle([
            'contact_id' => $this->usCustomer->id, 'receipt_date' => '2026-06-05', 'deposit_to_account_id' => $bank->id,
            'amount_cents' => $cents, 'fx_rate' => '1.37153', 'applications' => [['invoice_id' => $this->usInvoice->id, 'amount_cents' => $cents]],
        ]);
        app(ReceiptPoster::class)->post($receipt);
    }

    $cashSale = app(SaveSalesReceipt::class)->handle([
        'contact_id' => $this->usCustomer->id, 'receipt_date' => '2026-06-03',
        'deposit_to_account_id' => $bank->id, 'fx_rate' => '1.3611', 'lines' => [$line($this->sales, 45_67, $widget), $line($this->service, 8_99)],
    ]);
    app(SalesReceiptPoster::class)->post($cashSale);

    $memo = app(SaveCreditMemo::class)->handle([
        'contact_id' => $this->usCustomer->id, 'sales_rep_id' => $this->rep->id, 'credit_memo_date' => '2026-06-08',
        'fx_rate' => '1.3593', 'lines' => [$line($this->sales, 21_21, $widget, $gst)],
    ]);
    app(CreditMemoPoster::class)->post($memo);

    $bill = function (Contact $vendor, array $lines, array $extra = []): Bill {
        $bill = app(SaveBill::class)->handle([
            'contact_id' => $vendor->id, 'bill_date' => '2026-06-02', 'due_date' => '2026-06-17', 'lines' => $lines, ...$extra,
        ]);
        app(BillPoster::class)->post($bill);

        return $bill->fresh();
    };

    $this->usBill = $bill($this->usVendor, [
        $line($this->rent, 199_99, $widget, $gst), $line($this->supplies, 33_33, null, $gst), $line($this->rent, 66_67),
    ], ['fx_rate' => '1.42371']);
    $bill($localVendor, [$line($this->supplies, 80_08, $widget, $gst)]);

    foreach ([40_42, 20_22] as $cents) {
        $payment = app(SaveBillPayment::class)->handle([
            'contact_id' => $this->usVendor->id, 'payment_date' => '2026-06-05', 'paid_from_account_id' => $bank->id,
            'amount_cents' => $cents, 'fx_rate' => '1.42371', 'applications' => [['bill_id' => $this->usBill->id, 'amount_cents' => $cents]],
        ]);
        app(BillPaymentPoster::class)->post($payment);
    }

    $credit = app(SaveVendorCredit::class)->handle([
        'contact_id' => $this->usVendor->id, 'vendor_credit_date' => '2026-06-08', 'fx_rate' => '1.4099',
        'lines' => [$line($this->rent, 12_34, $widget, $gst)],
    ]);
    app(VendorCreditPoster::class)->post($credit);

    $expense = app(SaveExpense::class)->handle([
        'payment_account_id' => $usdCard->id, 'expense_date' => '2026-06-09', 'payee_contact_id' => $this->usVendor->id, 'fx_rate' => '1.4011',
        'lines' => [
            ['account_id' => $this->supplies->id, 'description' => 'Cloud', 'amount_cents' => 19_95, 'tax_code_id' => $gst->id],
            ['account_id' => $this->supplies->id, 'description' => 'More', 'amount_cents' => 3_33],
        ],
    ]);
    app(ExpensePoster::class)->post($expense);

    $this->from = CarbonImmutable::parse('2026-06-01');
    $this->to = CarbonImmutable::parse('2026-06-30');
    $this->today = CarbonImmutable::parse('2026-06-15');
});

afterEach(fn () => app()->forgetInstance('current_company'));

/**
 * What the ledger booked to these accounts in June, net and positive; with
 * $documents, only what those documents' entries booked.
 */
function reportCurrencyLedger(array $accounts, ?string $documents = null): int
{
    return abs((int) DB::table('journal_lines as l')
        ->whereIn('l.account_id', collect($accounts)->pluck('id'))
        ->where('l.is_posted', true)
        ->whereBetween('l.entry_date', ['2026-06-01', '2026-06-30'])
        ->when($documents, fn ($q) => $q->whereIn('l.journal_entry_id', DB::table($documents)->select('journal_entry_id')))
        ->sum(DB::raw('l.debit_cents - l.credit_cents')));
}

/** What the ledger booked to this contact on receivables or payables: what they owe, or are owed. */
function reportCurrencyControl(string $kind, ?Contact $contact = null): int
{
    $subtype = $kind === 'ar' ? AccountSubtype::AccountsReceivable : AccountSubtype::AccountsPayable;

    return (int) DB::table('journal_lines as l')
        ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
        ->join('accounts as a', 'a.id', '=', 'l.account_id')
        ->where('e.company_id', test()->company->id)->where('e.is_posted', true)
        ->where('a.subtype', $subtype->value)
        ->when($contact, fn ($q) => $q->where('l.contact_id', $contact->id))
        ->sum(DB::raw($kind === 'ar' ? 'l.debit_cents - l.credit_cents' : 'l.credit_cents - l.debit_cents'));
}

function reportCurrencyPage(string $name): object
{
    return Livewire::test("pages::reports.{$name}", ['company' => test()->company])
        ->set('startDate', '2026-06-01')->set('endDate', '2026-06-30')->instance();
}

/** The whole period's sales as the ledger has them: income less Sales Discounts. */
function reportCurrencySales(): int
{
    $discounts = Account::query()->where('name', 'Sales Discounts')->firstOrFail();

    return reportCurrencyLedger([test()->sales, test()->service, $discounts]);
}

/** The same less pay-now sales receipts, which have no sales rep. */
function reportCurrencyRepSales(): int
{
    return reportCurrencySales() - reportCurrencyLedger([test()->sales, test()->service], 'sales_receipts');
}

dataset('reports that add up documents', [
    'Sales by Customer' => [
        fn (): int => reportCurrencyPage('sales-by-customer')->rows->sum('amountCents'),
        fn (): int => reportCurrencySales(),
    ],
    'Sales by Customer (Detail)' => [
        fn (): int => reportCurrencyPage('sales-by-customer-detail')->rows->sum('amount_cents'),
        fn (): int => reportCurrencySales(),
    ],
    'Sales by Item' => [
        fn (): int => reportCurrencyPage('sales-by-item')->rows->sum('amountCents'),
        fn (): int => reportCurrencySales(),
    ],
    'Sales by Rep' => [
        fn (): int => reportCurrencyPage('sales-by-rep')->rows->sum('amountCents'),
        fn (): int => reportCurrencyRepSales(),
    ],
    'Sales by Rep, one rep' => [
        fn (): int => app(SalesPurchaseReportBuilder::class)->salesByRepDetail(test()->company, test()->from, test()->to, test()->rep->id)->sum('amountCents'),
        fn (): int => reportCurrencyRepSales(),
    ],
    'Profit Insights, top customers' => [
        fn (): int => reportCurrencyPage('profit-insights')->insights['customer_movers']->sum('amountCents'),
        fn (): int => reportCurrencySales(),
    ],
    'Purchases by Vendor' => [
        fn (): int => reportCurrencyPage('purchases-by-vendor')->rows->sum('amountCents'),
        fn (): int => reportCurrencyLedger([test()->rent, test()->supplies]),
    ],
    'Purchases by Item' => [
        fn (): int => reportCurrencyPage('purchases-by-item')->rows->sum('amountCents'),
        // An expense's lines have no item, so this report leaves expenses out.
        fn (): int => reportCurrencyLedger([test()->rent, test()->supplies]) - reportCurrencyLedger([test()->rent, test()->supplies], 'expenses'),
    ],
    'Open Invoices' => [
        fn (): int => Livewire::test('pages::reports.open-invoices', ['company' => test()->company])->instance()->report['totals']['balance'],
        fn (): int => reportCurrencyControl('ar'),
    ],
    'Open Bills' => [
        fn (): int => Livewire::test('pages::reports.open-bills', ['company' => test()->company])->instance()->report['totals']['balance'],
        fn (): int => reportCurrencyControl('ap'),
    ],
    'AR aging' => [
        fn (): int => app(OpenDocumentAgingBuilder::class)->summary(test()->company, 'ar', test()->today, owingOnly: false)['totals']['total'],
        fn (): int => reportCurrencyControl('ar'),
    ],
    'AP aging' => [
        fn (): int => app(OpenDocumentAgingBuilder::class)->summary(test()->company, 'ap', test()->today, owingOnly: false)['totals']['total'],
        fn (): int => reportCurrencyControl('ap'),
    ],
    'Receive payment, net owing' => [
        fn (): int => Livewire::test('pages::receipts.form', ['company' => test()->company])->call('selectContact', test()->usCustomer->id)->instance()->creditSummary['net'],
        fn (): int => reportCurrencyControl('ar', test()->usCustomer),
    ],
    'Pay bills, net owing' => [
        fn (): int => Livewire::test('pages::bill-payments.form', ['company' => test()->company])->set('contact_id', test()->usVendor->id)->instance()->creditSummary['net'],
        fn (): int => reportCurrencyControl('ap', test()->usVendor),
    ],
    'Cash-flow forecast, money in' => [
        fn (): int => array_sum(array_column(app(CashflowForecaster::class)->forecast(test()->company, 'month', 3, 0, test()->today)['periods'], 'scheduled_in_cents')),
        // It counts what each invoice still owes, not the credit memo against them.
        fn (): int => reportCurrencyControl('ar') + reportCurrencyMemoHome('credit_memos'),
    ],
    'Cash-flow forecast, money out' => [
        fn (): int => array_sum(array_column(app(CashflowForecaster::class)->forecast(test()->company, 'month', 3, 0, test()->today)['periods'], 'scheduled_out_cents')),
        fn (): int => reportCurrencyControl('ap') + reportCurrencyMemoHome('vendor_credits'),
    ],
    'Customer statement' => [
        fn (): int => collect(app(CustomerStatementBuilder::class)->openInvoices(test()->company, test()->usCustomer, test()->today)['rows'])->where('kind', 'invoice')->sum('balance'),
        fn (): int => reportCurrencyControl('ar', test()->usCustomer) + reportCurrencyMemoHome('credit_memos'),
    ],
]);

/** A credit's control-account leg, as the ledger posted it. */
function reportCurrencyMemoHome(string $table): int
{
    $subtypes = [AccountSubtype::AccountsReceivable->value, AccountSubtype::AccountsPayable->value];

    return (int) DB::table("{$table} as d")
        ->join('journal_lines as l', 'l.journal_entry_id', '=', 'd.journal_entry_id')
        ->join('accounts as a', 'a.id', '=', 'l.account_id')
        ->where('d.company_id', test()->company->id)->whereIn('a.subtype', $subtypes)
        ->sum(DB::raw('l.debit_cents + l.credit_cents'));
}

it('ties to the ledger in home currency', function (Closure $report, Closure $ledger) {
    expect($report())->toBe($ledger());
})->with('reports that add up documents');

it('reports each document for what its journal entry booked', function () {
    $builder = app(SalesPurchaseReportBuilder::class);
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->pluck('id');

    foreach (['invoices' => -1, 'sales_receipts' => -1, 'credit_memos' => 1] as $table => $side) {
        $booked = DB::table("{$table} as d")
            ->join('journal_lines as l', 'l.journal_entry_id', '=', 'd.journal_entry_id')
            ->whereIn('l.account_id', $income)
            ->groupBy('d.id')
            ->selectRaw('d.id, SUM(l.debit_cents - l.credit_cents) as cents')
            ->pluck('cents', 'd.id')
            ->map(fn (mixed $cents): int => $side * (int) $cents)
            ->sortKeys()->all();

        $reported = $builder->salesByDocument($this->company, $this->from, $this->to, $table);
        ksort($reported);

        expect($reported)->toBe($booked)->not->toBeEmpty();
    }
});

it('gives whole-invoice discounts a row of their own by item, and takes them off the customer and rep', function () {
    $discount = reportCurrencyLedger([Account::query()->where('name', 'Sales Discounts')->firstOrFail()]);

    $byItem = reportCurrencyPage('sales-by-item')->rows;
    $row = $byItem->firstWhere('key', '===', SalesPurchaseReportBuilder::INVOICE_DISCOUNTS);

    expect($discount)->toBeGreaterThan(0)
        ->and($row->label)->toBe('Invoice discounts')
        ->and($row->amountCents)->toBe(-$discount)
        ->and($row->qty)->toBe(0.0);

    // The local customer's one invoice: 100.10 less 10.00 off the whole invoice.
    expect(reportCurrencyPage('sales-by-customer')->rows->firstWhere('label', 'Local Customer')->amountCents)->toBe(90_10);

    $perAccount = app(SalesPurchaseReportBuilder::class)
        ->salesByRepDetail($this->company, $this->from, $this->to, $this->rep->id)
        ->groupBy('accountName')->map->sum('amountCents');

    expect($perAccount['Sales Discounts'])->toBe(-$discount);
});

it('leaves the discount out of a report filtered by class, as the ledger does', function () {
    $class = Classification::create(['name' => 'East']);

    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->usCustomer->id, 'invoice_date' => '2026-06-04', 'fx_rate' => '1.4', 'document_discount_cents' => 10_00,
        'lines' => [['account_id' => $this->sales->id, 'description' => 'East sale', 'quantity' => '1', 'unit_price_cents' => 100_00, 'class_id' => $class->id]],
    ]);
    app(InvoicePoster::class)->post($invoice);

    $rows = app(SalesPurchaseReportBuilder::class)->salesByDimension($this->company, $this->from, $this->to, 'contact', $class->id);

    expect($rows->sum('amount_cents'))->toBe(140_00)
        ->and(app(ReportCalculator::class)->periodChange($this->sales, $this->from, $this->to, $class->id))->toBe(140_00);
});

it('shows no credit for a customer who holds none, whatever the rate', function () {
    // Below 1, a customer's balance in Canadian dollars is less than in their own.
    $customer = Contact::create(['display_name' => 'Weak Currency', 'is_customer' => true, 'currency_code' => 'USD']);
    paymentRateForeignInvoice($customer, 100_000, '0.75', '2026-06-01');

    $vendor = Contact::create(['display_name' => 'Weak Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);
    paymentRateForeignBill($vendor, 100_000, '0.75', '2026-06-01');

    $invoices = Livewire::test('pages::reports.open-invoices', ['company' => $this->company])->instance()->report;
    $bills = Livewire::test('pages::reports.open-bills', ['company' => $this->company])->instance()->report;

    expect(collect($invoices['rows'])->where('contact_id', $customer->id)->pluck('balance')->all())->toBe([75_000])
        ->and(collect($bills['rows'])->where('contact_id', $vendor->id)->pluck('balance')->all())->toBe([75_000]);

    expect(Livewire::test('pages::receipts.form', ['company' => $this->company])->call('selectContact', $customer->id)->instance()->creditSummary)->toBeNull()
        ->and(Livewire::test('pages::bill-payments.form', ['company' => $this->company])->set('contact_id', $vendor->id)->instance()->creditSummary)->toBeNull();
});

it('keeps Open Invoices adding up across a row, with what is owed in the invoice currency', function () {
    $report = Livewire::test('pages::reports.open-invoices', ['company' => $this->company])
        ->assertSee('Amounts in CAD')
        ->assertSeeHtml('data-test="open-invoice-foreign"');

    $row = collect($report->instance()->report['rows'])->firstWhere('id', $this->usInvoice->id);

    expect($row['total'])->toBe($row['paid'] + $row['balance'])
        ->and($row['total'])->toBe((int) $this->usInvoice->home_total_cents)
        ->and($row['foreign_balance'])->toBe(number_format($this->usInvoice->fresh()->balanceCents() / 100, 2).' USD');
});

it('says nothing about currency where the organization has only its own', function () {
    $company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $company);

    Livewire::actingAs(actAsCompanyOwner($company))
        ->test('pages::reports.sales-by-customer', ['company' => $company])
        ->assertDontSee('Amounts in');
});

it('shows recent transactions on the dashboard in home currency', function () {
    $recent = Livewire::test('pages::dashboard.index', ['company' => $this->company])->instance()->recentTransactions;

    expect(collect($recent)->first(fn (array $row): bool => str_contains($row['label'], $this->usBill->bill_no))['cents'])
        ->toBe((int) $this->usBill->home_total_cents);
});

it('counts bills due soon in home currency', function () {
    [$insight] = app(BillsDueSoonDetector::class)->detect($this->company, $this->today);

    // What both bills still owe, not the vendor credit against them.
    expect($insight->facts['total_cents'])->toBe(reportCurrencyControl('ap') + reportCurrencyMemoHome('vendor_credits'));
});

it('answers the sales report tool in home currency', function () {
    bindMcpTenant($this->company);

    $content = (string) (new SalesReportTool)->handle(new Request(['start' => '2026-06-01', 'end' => '2026-06-30', 'group_by' => 'customer']))->content();

    expect($content)->toContain(number_format(reportCurrencySales() / 100, 2));
});

it('counts a US invoice against a customer\'s credit limit in home currency', function () {
    $this->usCustomer->update(['credit_limit_cents' => 100_00]);

    $owing = (int) $this->usCustomer->fresh()->ar_balance_cents;
    $status = Livewire::test('pages::invoices.form', ['company' => $this->company])
        ->call('selectContact', $this->usCustomer->id)
        ->set('lines.0.account_id', $this->sales->id)
        ->set('lines.0.tax_code_id', null)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '100.00')
        ->set('fx_rate', '1.5')
        ->instance()->creditStatus();

    expect($status['projected'])->toBe($owing + 150_00);
});

it('totals a batch of bill payments by currency', function () {
    $page = Livewire::test('pages::bill-payments.batch', ['company' => $this->company]);

    foreach (array_keys($page->get('rows')) as $i) {
        $page->call('payInFull', $i);
    }

    $usd = $this->usBill->fresh()->balanceCents();

    expect($page->instance()->totalsApplied())->toBe(['' => (int) Bill::query()->whereNull('currency_code')->sum('total_cents'), 'USD' => $usd]);
    $page->assertSee(number_format($usd / 100, 2).' USD');
});

it('keeps a customer\'s unapplied credit apart by currency in the customer payments tool', function () {
    bindMcpTenant($this->company);

    // An earlier payment in Canadian dollars, before the customer was moved to US dollars.
    CustomerReceipt::create([
        'contact_id' => $this->usCustomer->id, 'receipt_no' => 'RCT-CAD', 'receipt_date' => '2026-05-01',
        'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->value('id'),
        'amount_cents' => 50_00, 'status' => ReceiptStatus::Posted,
    ]);
    CustomerReceipt::create([
        'contact_id' => $this->usCustomer->id, 'receipt_no' => 'RCT-USD', 'receipt_date' => '2026-06-10', 'currency_code' => 'USD', 'fx_rate' => '1.4',
        'deposit_to_account_id' => Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->value('id'),
        'amount_cents' => 20_00, 'status' => ReceiptStatus::Posted,
    ]);

    $content = (string) (new CustomerPaymentsTool)->handle(new Request(['customer' => (string) $this->usCustomer->id]))->content();

    expect($content)->toContain(Money::fromCents(50_00, 'CAD')->format().' and '.Money::fromCents(20_00, 'USD')->format().' in unapplied payments');
});

it('counts what a member owes on a US invoice in home currency', function () {
    $this->company->update(['features_membership' => true]);
    $level = MembershipLevel::factory()->create(['company_id' => $this->company->id, 'name' => 'Gold']);
    $member = Member::factory()->create(['company_id' => $this->company->id, 'contact_id' => $this->usCustomer->id, 'membership_level_id' => $level->id]);
    $invoice = paymentRateForeignInvoice($this->usCustomer, 100_00, '1.4', '2026-06-01');
    $invoice->update(['member_id' => $member->id]);

    $roster = Livewire::test('pages::reports.membership-roster', ['company' => $this->company])->instance();
    $list = Livewire::test('pages::members.index', ['company' => $this->company])->instance();
    $revenue = Livewire::test('pages::reports.membership-revenue-by-level', ['company' => $this->company])->set('from', '2026-06-01')->set('to', '2026-06-30')->instance();

    expect($roster->openDuesCents($roster->members->firstWhere('id', $member->id)))->toBe(140_00)
        ->and($list->openDuesCents($list->members->firstWhere('id', $member->id)))->toBe(140_00)
        ->and(collect($revenue->rows)->firstWhere('level', 'Gold')['total_cents'])->toBe(140_00);
});

it('fills in an asset\'s cost in home currency from a US bill', function () {
    $equipment = Account::query()->where('subtype', AccountSubtype::FixedAsset->value)->orderBy('code')->firstOrFail();
    $bill = app(SaveBill::class)->handle([
        'contact_id' => $this->usVendor->id, 'bill_date' => '2026-06-04', 'fx_rate' => '1.4',
        'lines' => [['account_id' => $equipment->id, 'description' => 'Server', 'quantity' => '1', 'unit_price_cents' => 1_000_00]],
    ]);

    expect(app(AssetSourcePrefiller::class)->resolve($this->company, 'bill_line', $bill->lines->first()->id)['cost_cents'])->toBe(1_400_00);
});

it('reports a cheque moved from a US to a Canadian account on a T4A at its Canadian amount', function () {
    $contractor = Contact::create(['display_name' => 'Contractor', 'is_vendor' => true, 'track_t4a' => true]);
    $usBank = app(SaveAccount::class)->handle(['code' => '1019', 'name' => 'US Chequing', 'subtype' => AccountSubtype::Bank->value, 'currency_code' => 'USD']);
    $home = Account::query()->where('subtype', AccountSubtype::Bank->value)->whereNull('currency_code')->orderBy('code')->firstOrFail();

    $save = fn (Account $bank, array $extra = [], ?Cheque $cheque = null): Cheque => app(SaveCheque::class)->handle([
        'bank_account_id' => $bank->id, 'cheque_no' => '77', 'cheque_date' => '2026-06-05', 'payee_contact_id' => $contractor->id,
        'lines' => [['account_id' => $this->supplies->id, 'description' => 'Work', 'amount_cents' => 1_000_00]], ...$extra,
    ], $cheque);

    $cheque = $save($usBank, ['fx_rate' => '1.4']);
    app(ChequePoster::class)->post($cheque);

    $slip = fn (): int => collect(app(T4ASlipCalculator::class)->rows($this->company, $this->from, $this->to))->firstWhere('contact_id', $contractor->id)['box048_cents'];
    expect($slip())->toBe(1_400_00);

    app(ChequePoster::class)->repost($save($home, [], $cheque->fresh()));
    expect($slip())->toBe(1_000_00);
});

it('shows the currency of a deleted US invoice on Voided/Deleted Transactions', function () {
    $invoice = paymentRateForeignInvoice($this->usCustomer, 123_00, '1.4', '2026-06-01');
    app(TransactionDeleter::class)->delete($invoice);

    Livewire::test('pages::reports.voided-deleted', ['company' => $this->company])
        ->set('startDate', '2026-06-01')->set('endDate', '2026-06-30')
        ->assertSee('123.00 USD');
});
