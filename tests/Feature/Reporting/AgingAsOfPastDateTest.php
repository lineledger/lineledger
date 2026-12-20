<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\BillPoster;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\CreditMemoPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Posting\ReceiptPoster;
use App\Services\Reporting\CashBasisCalculator;
use App\Services\Reporting\CustomerStatementBuilder;
use App\Services\Reporting\OpenDocumentAgingBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\Support\Reporting\ReportBooks;

/**
 * Aging, open-document lists and statements as of a past date: each document's
 * balance is what was owed that day, whatever has happened to it since.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));

    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver']);
    app()->instance('current_company', $this->company);
    $this->user = actAsCompanyOwner($this->company);
    $this->actingAs($this->user);

    $this->customer = Contact::create(['display_name' => 'Slow Payer', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Paper Supply', 'is_vendor' => true]);

    $this->aging = fn (string $date, string $kind = 'ar'): array => app(OpenDocumentAgingBuilder::class)
        ->summary($this->company, $kind, CarbonImmutable::parse($date), owingOnly: false)['totals'];

    $this->detail = fn (string $date, string $kind = 'ar'): array => app(OpenDocumentAgingBuilder::class)
        ->detail($this->company, $kind, CarbonImmutable::parse($date), owingOnly: false);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('ages an invoice by its due date as of a date before it was paid', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::receive($invoice, '2026-10-15', 100000);

    expect(($this->aging)('2026-09-30'))->toMatchArray(['current' => 0, 'b1_30' => 100000, 'total' => 100000]);

    $detail = ($this->detail)('2026-09-30');
    expect(array_column($detail['buckets']['b1_30']['rows'], 'doc_no'))->toBe([$invoice->invoice_no])
        ->and($detail['buckets']['b1_30']['rows'][0]['days_overdue'])->toBe(30)
        ->and($detail['adjustments'])->toBe([]);

    // On the day it was paid, nothing is left.
    expect(($this->aging)('2026-10-14')['b31_60'])->toBe(100000)
        ->and(($this->aging)('2026-10-15')['total'])->toBe(0);
});

it('counts only the payments dated on or before the date', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::receive($invoice, '2026-09-10', 30000);
    ReportBooks::receive($invoice, '2026-10-15', 20000);

    expect(($this->aging)('2026-09-09')['b1_30'])->toBe(100000)
        ->and(($this->aging)('2026-09-10')['b1_30'])->toBe(70000)
        ->and(($this->aging)('2026-10-31')['b61_90'])->toBe(50000)
        ->and($invoice->fresh()->balanceCents())->toBe(50000);
});

it('keeps an invoice open until the date its void is recorded on', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    app(InvoicePoster::class)->void($invoice, CarbonImmutable::parse('2026-10-05'));

    $detail = ($this->detail)('2026-09-30');

    expect(array_column($detail['buckets']['b1_30']['rows'], 'doc_no'))->toBe([$invoice->invoice_no])
        ->and($detail['adjustments'])->toBe([])
        ->and(($this->aging)('2026-10-05')['total'])->toBe(0);
});

it('counts a payment until the date its void is recorded on', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    $receipt = ReportBooks::receive($invoice, '2026-09-10', 100000);
    app(ReceiptPoster::class)->void($receipt, CarbonImmutable::parse('2026-10-20'));

    expect(($this->detail)('2026-09-30'))->toMatchArray(['adjustments' => [], 'grand_total' => 0])
        ->and(($this->aging)('2026-10-20')['b31_60'])->toBe(100000);
});

it('undoes a close against a credit that came after the date', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::creditMemo($this->customer, '2026-10-05', 20000);
    app(InvoiceReconciler::class)->reconcileInvoice($invoice);

    expect($invoice->fresh()->balanceCents())->toBe(80000)
        ->and(($this->aging)('2026-09-30'))->toMatchArray(['current' => 0, 'b1_30' => 100000, 'total' => 100000])
        ->and(($this->aging)('2026-10-31'))->toMatchArray(['current' => 0, 'b61_90' => 80000, 'total' => 80000]);
});

it('keeps a close against a credit the ledger already carried on the date', function () {
    // The credit is September's; someone closes the invoice with it in December.
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::creditMemo($this->customer, '2026-09-20', 100000);
    app(InvoiceReconciler::class)->reconcileInvoice($invoice);

    expect(($this->detail)('2026-09-30'))->toMatchArray(['adjustments' => [], 'grand_total' => 0])
        ->and(($this->aging)('2026-09-19')['b1_30'])->toBe(100000);
});

it('undoes the close that came later, not the one already made', function () {
    $older = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    $newer = ReportBooks::invoice($this->customer, '2026-09-01', '2026-09-30', 50000);

    $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00:00', 'UTC'));
    ReportBooks::creditMemo($this->customer, '2026-10-10', 30000);
    app(InvoiceReconciler::class)->reconcileInvoice($newer);

    $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'UTC'));
    ReportBooks::creditMemo($this->customer, '2026-11-10', 20000);
    app(InvoiceReconciler::class)->reconcileInvoice($older);

    $balances = collect(($this->detail)('2026-10-31')['buckets'])->flatMap(fn (array $bucket) => $bucket['rows'])->pluck('balance', 'doc_no');

    expect($balances->all())->toEqual([$older->invoice_no => 100000, $newer->invoice_no => 20000]);
});

it('keeps an invoice closed as of a date before its credit memo was voided', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);

    $this->travelTo(CarbonImmutable::parse('2026-09-12 12:00:00', 'UTC'));
    $memo = ReportBooks::creditMemo($this->customer, '2026-09-12', 100000);
    app(InvoiceReconciler::class)->reconcileInvoice($invoice);

    $this->travelTo(CarbonImmutable::parse('2026-11-03 12:00:00', 'UTC'));
    app(CreditMemoPoster::class)->void($memo, CarbonImmutable::parse('2026-11-03'));

    expect($invoice->fresh()->balanceCents())->toBe(100000)
        ->and(($this->detail)('2026-09-30'))->toMatchArray(['adjustments' => [], 'grand_total' => 0])
        ->and(($this->aging)('2026-11-03')['b61_90'])->toBe(100000);
});

it('reads the day a balance was closed on the organization\'s calendar', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);

    // 8 pm on Sep 30 in Vancouver, already October in UTC.
    $this->travelTo(CarbonImmutable::parse('2026-10-01 03:00:00', 'UTC'));
    ReportBooks::creditMemo($this->customer, '2026-09-30', 40000);
    app(InvoiceReconciler::class)->reconcileInvoice($invoice);

    // A debit entry the same day leaves the ledger above the open invoice, so
    // only the audit trail can say the close was already made.
    ReportBooks::journal('2026-09-30', ReportBooks::account(AccountSubtype::AccountsReceivable), ReportBooks::account(AccountSubtype::Income), 5000, $this->customer);

    expect(($this->aging)('2026-09-30'))->toMatchArray(['current' => 5000, 'b1_30' => 60000, 'total' => 65000]);
});

it('ages vendor bills the same way', function () {
    $paidLater = ReportBooks::bill($this->vendor, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::pay($paidLater, '2026-10-15', 100000);

    $voidedLater = ReportBooks::bill($this->vendor, '2026-07-01', '2026-07-31', 40000);
    app(BillPoster::class)->void($voidedLater, CarbonImmutable::parse('2026-10-05'));

    $paymentVoided = ReportBooks::bill($this->vendor, '2026-08-05', '2026-09-04', 25000);
    $payment = ReportBooks::pay($paymentVoided, '2026-09-10', 25000);
    app(BillPaymentPoster::class)->void($payment, CarbonImmutable::parse('2026-10-20'));

    $credited = ReportBooks::bill($this->vendor, '2026-06-01', '2026-06-30', 60000);
    ReportBooks::vendorCredit($this->vendor, '2026-11-02', 10000);
    app(BillReconciler::class)->reconcileBill($credited);

    expect($credited->fresh()->balanceCents())->toBe(50000)
        ->and(($this->aging)('2026-09-30', 'ap'))->toMatchArray([
            'current' => 0, 'b1_30' => 100000, 'b31_60' => 0, 'b61_90' => 40000, 'b90_plus' => 60000, 'total' => 200000,
        ])
        ->and(($this->detail)('2026-09-30', 'ap')['adjustments'])->toBe([]);
});

it('ties to the control account with no unexplained difference on any day', function () {
    $first = ReportBooks::invoice($this->customer, '2026-07-01', '2026-07-31', 90000);
    $second = ReportBooks::invoice($this->customer, '2026-08-15', '2026-09-14', 45000);
    $third = ReportBooks::invoice($this->customer, '2026-09-01', '2026-10-01', 20000);

    ReportBooks::receive($first, '2026-08-20', 30000);
    ReportBooks::receive($first, '2026-11-01', 60000);
    $bounced = ReportBooks::receive($second, '2026-09-20', 45000);
    app(ReceiptPoster::class)->void($bounced, CarbonImmutable::parse('2026-10-03'));
    app(InvoicePoster::class)->void($third, CarbonImmutable::parse('2026-10-10'));
    ReportBooks::creditMemo($this->customer, '2026-11-20', 45000);
    app(InvoiceReconciler::class)->reconcileInvoice($second->fresh());

    $builder = app(OpenDocumentAgingBuilder::class);

    for ($day = CarbonImmutable::parse('2026-06-30'); $day->toDateString() <= '2026-12-15'; $day = $day->addDays(3)) {
        $detail = $builder->detail($this->company, 'ar', $day, owingOnly: false);
        $summary = $builder->summary($this->company, 'ar', $day, owingOnly: false);

        expect($detail['adjustments'])->toBe([], $day->toDateString())
            ->and($detail['grand_total'])->toBe($builder->controlBalance($this->company, 'ar', $day), $day->toDateString())
            ->and($summary['totals']['total'])->toBe($detail['grand_total'], $day->toDateString());
    }
});

it('shows today exactly what the documents carry', function () {
    // A debit entry the open invoices don't explain: it stays in Current rather
    // than re-opening the closed part of the invoice.
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::creditMemo($this->customer, '2026-09-20', 20000);
    app(InvoiceReconciler::class)->reconcileInvoice($invoice);
    ReportBooks::journal('2026-10-01', ReportBooks::account(AccountSubtype::AccountsReceivable), ReportBooks::account(AccountSubtype::Income), 7000, $this->customer);

    expect(($this->aging)('2026-12-15'))->toMatchArray(['current' => 7000, 'b90_plus' => 80000, 'total' => 87000])
        ->and($invoice->fresh()->balanceCents())->toBe(80000);
});

it('compares a foreign customer\'s closes in their own currency', function () {
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->customer->update(['currency_code' => 'USD']);

    $foreign = ['currency_code' => 'USD', 'fx_rate' => '1.40'];
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000, $foreign);
    ReportBooks::receive($invoice, '2026-10-15', 100000, $foreign);

    expect(($this->detail)('2026-09-30'))->toMatchArray(['adjustments' => [], 'grand_total' => 140000])
        ->and(($this->aging)('2026-09-30')['b1_30'])->toBe(140000)
        ->and(($this->aging)('2026-10-15')['total'])->toBe(0);
});

it('lists the invoices that were open on a statement for a past date', function () {
    $paidLater = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::receive($paidLater, '2026-09-10', 25000);
    ReportBooks::receive($paidLater, '2026-10-15', 75000);
    $customer = $this->customer;

    // Statements are also built by queued mail, where no company is bound.
    app()->forgetInstance('current_company');

    $statement = app(CustomerStatementBuilder::class)->openInvoices($this->company, $customer, CarbonImmutable::parse('2026-09-30'));

    expect($statement['rows'])->toHaveCount(1)
        ->and($statement['rows'][0])->toMatchArray([
            'kind' => 'invoice', 'invoice_no' => $paidLater->invoice_no,
            'total' => 100000, 'paid' => 25000, 'balance' => 75000, 'days_past_due' => 30,
        ])
        ->and($statement['total_due'])->toBe(75000)
        ->and($statement['aging']['b1_30'])->toBe(75000);
});

it('lists the invoices and bills that were open on a past date', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 100000);
    ReportBooks::receive($invoice, '2026-09-10', 25000);
    ReportBooks::receive($invoice, '2026-10-15', 75000);

    $bill = ReportBooks::bill($this->vendor, '2026-08-01', '2026-08-31', 60000);
    ReportBooks::pay($bill, '2026-10-15', 60000);

    $report = fn (string $page): array => Livewire::test("pages::reports.{$page}", ['company' => $this->company])
        ->set('asOf', '2026-09-30')
        ->instance()
        ->report;

    $invoices = $report('open-invoices');
    $bills = $report('open-bills');

    expect($invoices['rows'])->toHaveCount(1)
        ->and($invoices['rows'][0])->toMatchArray(['invoice_no' => $invoice->invoice_no, 'paid' => 25000, 'balance' => 75000, 'days_overdue' => 30])
        ->and($invoices['totals'])->toMatchArray(['count' => 1, 'balance' => 75000, 'credits' => 0])
        ->and($bills['rows'])->toHaveCount(1)
        ->and($bills['rows'][0])->toMatchArray(['bill_no' => $bill->bill_no, 'paid' => 0, 'balance' => 60000, 'days_overdue' => 30]);
});

it('loads only the documents that were open, not every one closed since', function () {
    foreach (range(1, 5) as $i) {
        ReportBooks::invoice($this->customer, '2026-08-01', '2026-08-31', 1000 * $i);
    }
    ReportBooks::creditMemo($this->customer, '2026-08-15', 1000 + 2000 + 3000 + 4000);
    expect(app(InvoiceReconciler::class)->reconcileCompany($this->company)['invoices'])->toBe(4);

    $loaded = [];
    Event::listen('eloquent.retrieved: '.Invoice::class, function (Invoice $invoice) use (&$loaded): void {
        $loaded[] = (int) $invoice->total_cents;
    });

    // Closed in December; the credit was on the ledger by September.
    expect(($this->aging)('2026-09-30')['total'])->toBe(5000)
        ->and($loaded)->toBe([5000]);

    $loaded = [];
    app(CashBasisCalculator::class)->periodChangesByAccount($this->company, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
    expect($loaded)->toBe([]);
});
