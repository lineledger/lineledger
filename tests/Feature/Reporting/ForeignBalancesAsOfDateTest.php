<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Insights\Detectors\BillsDueSoonDetector;
use App\Services\Insights\Detectors\OverdueReceivablesDetector;
use App\Services\Posting\BillPaymentPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Posting\ReceiptPoster;
use App\Services\Reporting\CashBasisCalculator;
use App\Services\Reporting\CashflowForecaster;
use App\Services\Reporting\ContactStatementBuilder;
use App\Services\Reporting\CustomerStatementBuilder;
use App\Services\Reporting\OpenDocumentAgingBuilder;
use App\Services\Reporting\OpenDocumentHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\Reporting\ReportBooks;

/**
 * A US-dollar invoice and bill in a Canadian organization, each paid in parts:
 * every report shows what was owed on the date it is asked for, in Canadian
 * dollars, to the cent the ledger held on that date.
 *
 * The amounts are awkward on purpose: converting the open balance in one go is
 * a cent away from the ledger, which converts the total and each payment.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));

    $this->company = Company::factory()->create(['currency_code' => 'CAD', 'timezone' => 'America/Vancouver']);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();

    $this->customer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->vendor = Contact::create(['display_name' => 'US Vendor', 'is_vendor' => true, 'currency_code' => 'USD']);

    // 990.00 USD: 1,000.00 less 10.00 off the whole invoice.
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id, 'invoice_date' => '2026-03-01', 'due_date' => '2026-03-31',
        'fx_rate' => '1.37153', 'document_discount_cents' => 1000,
        'lines' => [['account_id' => ReportBooks::account(AccountSubtype::Income)->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 100000]],
    ]);
    app(InvoicePoster::class)->post($invoice);
    $this->invoice = $invoice->fresh();
    $this->bill = ReportBooks::bill($this->vendor, '2026-03-01', '2026-03-31', 45678, ['currency_code' => 'USD', 'fx_rate' => '1.42371']);

    // Paid at other rates than the documents were booked at.
    $this->paidAt = ['currency_code' => 'USD', 'fx_rate' => '1.39'];
    $this->receipts = [
        ReportBooks::receive($this->invoice, '2026-04-15', 12348, $this->paidAt),
        ReportBooks::receive($this->invoice, '2026-05-20', 6790, $this->paidAt),
    ];
    $this->payments = [
        ReportBooks::pay($this->bill, '2026-04-15', 4042, $this->paidAt),
        ReportBooks::pay($this->bill, '2026-05-20', 2022, $this->paidAt),
    ];
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** The receivable or payable on the ledger at the end of a day, in Canadian cents. */
function reportDatesControl(string $kind, string $asOf): int
{
    $subtype = $kind === 'ar' ? AccountSubtype::AccountsReceivable : AccountSubtype::AccountsPayable;

    return (int) DB::table('journal_lines as l')
        ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
        ->join('accounts as a', 'a.id', '=', 'l.account_id')
        ->where('e.company_id', test()->company->id)->where('e.is_posted', true)
        ->where('a.subtype', $subtype->value)
        ->where('e.entry_date', '<=', $asOf.' 23:59:59')
        ->sum(DB::raw($kind === 'ar' ? 'l.debit_cents - l.credit_cents' : 'l.credit_cents - l.debit_cents'));
}

/** Open Invoices or Open Bills as of a date. */
function reportDatesOpenList(string $kind, string $asOf): array
{
    return Livewire::test('pages::reports.'.($kind === 'ar' ? 'open-invoices' : 'open-bills'), ['company' => test()->company])
        ->set('asOf', $asOf)
        ->instance()
        ->report;
}

dataset('days around the payments', [
    'before the documents' => ['2026-02-28', 'current', null, null],
    'the day they are dated' => ['2026-03-01', 'current', '990.00 USD', '456.78 USD'],
    'the day they are due' => ['2026-03-31', 'current', '990.00 USD', '456.78 USD'],
    'the day before the first payment' => ['2026-04-14', 'b1_30', '990.00 USD', '456.78 USD'],
    'the day of the first payment' => ['2026-04-15', 'b1_30', '866.52 USD', '416.36 USD'],
    'between the payments' => ['2026-05-10', 'b31_60', '866.52 USD', '416.36 USD'],
    'after both payments' => ['2026-06-15', 'b61_90', '798.62 USD', '396.14 USD'],
]);

it('lists what was owed on the date, in both currencies', function (string $asOf, string $bucket, ?string $invoiceOwing, ?string $billOwing) {
    foreach (['ar' => $invoiceOwing, 'ap' => $billOwing] as $kind => $owing) {
        $report = reportDatesOpenList($kind, $asOf);

        if ($owing === null) {
            expect($report['rows'])->toBe([]);

            continue;
        }

        $control = reportDatesControl($kind, $asOf);
        $row = $report['rows'][0];

        expect($report['rows'])->toHaveCount(1)
            ->and($row['balance'])->toBe($control)
            ->and($row['foreign_balance'])->toBe($owing)
            ->and($row['total'])->toBe($kind === 'ar' ? 135781 : 65032)
            ->and($row['paid'] + $row['balance'])->toBe($row['total'])
            ->and($report['totals'])->toMatchArray(['balance' => $control, 'credits' => 0, 'count' => 1]);
    }
})->with('days around the payments');

it('ages what was owed on the date by the due date', function (string $asOf, string $bucket, ?string $owing) {
    $aging = app(OpenDocumentAgingBuilder::class);

    foreach (['ar', 'ap'] as $kind) {
        $control = reportDatesControl($kind, $asOf);
        $summary = $aging->summary($this->company, $kind, CarbonImmutable::parse($asOf), owingOnly: false)['totals'];
        $detail = $aging->detail($this->company, $kind, CarbonImmutable::parse($asOf), owingOnly: false);

        // Nothing is left over for an adjustment to explain.
        expect($summary['total'])->toBe($control)
            ->and($summary[$bucket])->toBe($control)
            ->and($detail['grand_total'])->toBe($control)
            ->and($detail['adjustments'])->toBe([])
            ->and(count($detail['buckets'][$bucket]['rows']))->toBe($owing === null ? 0 : 1);
    }
})->with('days around the payments');

it('states what was owed on the date', function (string $asOf, string $bucket, ?string $owing) {
    $control = reportDatesControl('ar', $asOf);
    $day = CarbonImmutable::parse($asOf);
    $builder = app(CustomerStatementBuilder::class);

    $open = $builder->openInvoices($this->company, $this->customer, $day);
    $activity = $builder->activity($this->company, $this->customer, CarbonImmutable::parse('2026-01-01'), $day);
    $vendor = app(ContactStatementBuilder::class)->build($this->company, $this->vendor, AccountSubtype::AccountsPayable, CarbonImmutable::parse('2026-01-01'), $day);

    expect(array_column($open['rows'], 'kind'))->toBe($owing === null ? [] : ['invoice'])
        ->and(array_sum(array_column($open['rows'], 'balance')))->toBe($control)
        ->and($open['total_due'])->toBe($control)
        ->and($open['aging'][$bucket])->toBe($control)
        ->and($activity['statement']['closing'])->toBe($control)
        ->and($activity['aging'][$bucket])->toBe($control)
        ->and(abs($vendor['closing']))->toBe(reportDatesControl('ap', $asOf));
})->with('days around the payments');

it('counts a payment that was voided later until the day of its void', function () {
    app(ReceiptPoster::class)->void($this->receipts[0], CarbonImmutable::parse('2026-05-25'));
    app(BillPaymentPoster::class)->void($this->payments[0], CarbonImmutable::parse('2026-05-25'));

    foreach (['2026-05-10', '2026-05-24', '2026-05-25', '2026-06-15'] as $asOf) {
        foreach (['ar' => ['866.52 USD', '798.62 USD', '922.10 USD', '922.10 USD'], 'ap' => ['416.36 USD', '396.14 USD', '436.56 USD', '436.56 USD']] as $kind => $owing) {
            $report = reportDatesOpenList($kind, $asOf);

            expect($report['rows'][0]['balance'])->toBe(reportDatesControl($kind, $asOf))
                ->and($report['rows'][0]['foreign_balance'])->toBe($owing[array_search($asOf, ['2026-05-10', '2026-05-24', '2026-05-25', '2026-06-15'], true)])
                ->and($report['totals']['credits'])->toBe(0);
        }
    }
});

it('gives today what the documents themselves give', function () {
    foreach (['ar' => $this->invoice, 'ap' => $this->bill] as $kind => $document) {
        $open = app(OpenDocumentHistory::class)->open($this->company, $kind, CarbonImmutable::parse('2026-06-15'));

        expect($open)->toHaveCount(1)
            ->and($open[0]['balance'])->toBe($document->fresh()->balanceCents())
            ->and($open[0]['home']['balance'])->toBe(reportDatesControl($kind, '2026-06-15'));
    }
});

it('counts what was closed without a payment apart from what was paid', function () {
    // A credit for the rest of the invoice, at the invoice's own rate, then closed.
    $arAccount = Account::query()->where('id', DB::table('journal_lines')
        ->where('journal_entry_id', $this->invoice->journal_entry_id)->where('contact_id', $this->customer->id)->value('account_id'))->firstOrFail();
    $entry = ReportBooks::journal('2026-06-01', ReportBooks::account(AccountSubtype::Expense), $arAccount, 1000, $this->customer);
    DB::table('journal_lines')->where('journal_entry_id', $entry->id)->where('account_id', $arAccount->id)
        ->update(['currency_code' => 'USD', 'fx_rate' => '1.37153', 'foreign_debit_cents' => 0, 'foreign_credit_cents' => 729]);
    expect(app(InvoiceReconciler::class)->reconcileInvoice($this->invoice->fresh()))->toBe(729);

    $today = reportDatesOpenList('ar', '2026-06-15')['rows'][0];
    $before = reportDatesOpenList('ar', '2026-05-31')['rows'][0];

    expect($today['foreign_balance'])->toBe('791.33 USD')
        ->and($today['balance'])->toBe(reportDatesControl('ar', '2026-06-15'))
        ->and($today['total'] - $today['paid'] - $today['balance'])->toBe(1000)
        ->and($before['foreign_balance'])->toBe('798.62 USD')
        ->and($before['balance'])->toBe(reportDatesControl('ar', '2026-05-31'))
        ->and($before['total'] - $before['paid'] - $before['balance'])->toBe(0);
});

it('leaves a payment dated ahead out of what is owed today, and counts it once in the forecast', function () {
    // The rest of both, paid next month with entries already posted.
    ReportBooks::receive($this->invoice, '2026-07-10', 79862, $this->paidAt);
    ReportBooks::pay($this->bill, '2026-07-10', 39614, $this->paidAt);

    expect(reportDatesOpenList('ar', '2026-06-15')['totals']['balance'])->toBe(reportDatesControl('ar', '2026-06-15'))
        ->and(reportDatesOpenList('ap', '2026-06-15')['totals']['balance'])->toBe(reportDatesControl('ap', '2026-06-15'))
        ->and(reportDatesOpenList('ar', '2026-07-10')['rows'])->toBe([])
        ->and(reportDatesOpenList('ap', '2026-07-10')['rows'])->toBe([]);

    // The forecast takes the money on the day it is booked, at the payment's
    // rate, and no longer expects it from the invoice or the bill.
    $periods = app(CashflowForecaster::class)->forecast($this->company, 'month', 3)['periods'];

    expect(array_sum(array_column($periods, 'scheduled_in_cents')))->toBe((int) round(79862 * 1.39))
        ->and(array_sum(array_column($periods, 'scheduled_out_cents')))->toBe((int) round(39614 * 1.39));

    // No credit on the payment forms either: the ledger there has the same payments.
    expect(Livewire::test('pages::receipts.form', ['company' => $this->company])->call('selectContact', $this->customer->id)->instance()->creditSummary)->toBeNull()
        ->and(Livewire::test('pages::bill-payments.form', ['company' => $this->company])->set('contact_id', $this->vendor->id)->instance()->creditSummary)->toBeNull();
});

it('forecasts and flags what is still owed today in home currency', function () {
    $periods = app(CashflowForecaster::class)->forecast($this->company, 'month', 3)['periods'];
    $today = $this->company->currentDateTime();

    expect(array_sum(array_column($periods, 'scheduled_in_cents')))->toBe(reportDatesControl('ar', '2026-06-15'))
        ->and(array_sum(array_column($periods, 'scheduled_out_cents')))->toBe(reportDatesControl('ap', '2026-06-15'));

    [$overdue] = app(OverdueReceivablesDetector::class)->detect($this->company, $today);
    expect($overdue->facts['overdue_cents'])->toBe(reportDatesControl('ar', '2026-06-15'));

    $this->bill->fresh()->forceFill(['due_date' => '2026-06-17'])->save();
    [$dueSoon] = app(BillsDueSoonDetector::class)->detect($this->company, $today);
    expect($dueSoon->facts['total_cents'])->toBe(reportDatesControl('ap', '2026-06-15'));
});

it('reports the sale and the purchase on the first day, net of the discount, whatever was paid', function () {
    $page = fn (string $name): object => Livewire::test("pages::reports.{$name}", ['company' => $this->company])
        ->set('startDate', '2026-03-01')->set('endDate', '2026-03-31')->instance();

    foreach (['sales-by-customer', 'sales-by-item', 'sales-by-rep'] as $name) {
        expect($page($name)->rows->sum('amountCents'))->toBe(135781);
    }

    expect($page('purchases-by-vendor')->rows->sum('amountCents'))->toBe(65032)
        ->and($page('purchases-by-item')->rows->sum('amountCents'))->toBe(65032);

    // On the cash basis the same net sale arrives with each payment.
    $income = Account::query()->whereIn('id', DB::table('journal_lines')->where('journal_entry_id', $this->invoice->journal_entry_id)->whereNull('contact_id')->pluck('account_id'))->pluck('id');
    $cash = function (string $from, string $through) use ($income): int {
        $map = app(CashBasisCalculator::class)->periodChangesByAccount($this->company, CarbonImmutable::parse($from), CarbonImmutable::parse($through));
        $natural = Account::query()->whereIn('id', $income)->get()->mapWithKeys(fn (Account $a): array => [$a->id => $a->normal_balance->value === 'credit' ? 1 : -1]);

        return (int) $natural->map(fn (int $side, int $id): int => $side * ($map[$id] ?? 0))->sum();
    };

    expect($cash('2026-03-01', '2026-03-31'))->toBe(0)
        ->and($cash('2026-04-01', '2026-04-30'))->toEqualWithDelta(135781 * 12348 / 99000, 1)
        ->and($cash('2026-05-01', '2026-05-31'))->toEqualWithDelta(135781 * 6790 / 99000, 1);

    ReportBooks::receive($this->invoice, '2026-06-10', 79862, $this->paidAt);
    expect($cash('2026-03-01', '2026-06-30'))->toBe(135781);
});

it('ties to the ledger on every day, whatever order the payments were entered in', function (int $seed) {
    mt_srand($seed);
    $usd = fn (): array => ['currency_code' => 'USD', 'fx_rate' => '1.'.mt_rand(20000, 49999)];

    // Four payments entered out of date order, some of them voided in September.
    foreach (['ar' => $this->invoice, 'ap' => $this->bill] as $kind => $document) {
        $dates = ['2026-04-10', '2026-05-10', '2026-06-10', '2026-07-10'];
        shuffle($dates);

        foreach ($dates as $date) {
            $cents = mt_rand(1, 5000);
            $payment = $kind === 'ar'
                ? ReportBooks::receive($document->fresh(), $date, $cents, $usd())
                : ReportBooks::pay($document->fresh(), $date, $cents, $usd());

            if (mt_rand(0, 2) === 0) {
                app($kind === 'ar' ? ReceiptPoster::class : BillPaymentPoster::class)->void($payment, CarbonImmutable::parse('2026-09-15'));
            }
        }

        foreach (['2026-03-15', '2026-04-10', '2026-05-15', '2026-06-20', '2026-08-20', '2026-09-14', '2026-09-15'] as $asOf) {
            $detail = app(OpenDocumentAgingBuilder::class)->detail($this->company, $kind, CarbonImmutable::parse($asOf), owingOnly: false);

            expect([$asOf, $detail['adjustments'], $detail['grand_total']])->toBe([$asOf, [], reportDatesControl($kind, $asOf)]);
        }
    }
})->with([1, 2, 3, 4, 5, 6]);
