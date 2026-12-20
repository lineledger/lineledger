<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\TaxCode;
use App\Services\Posting\BillReconciler;
use App\Services\Posting\InvoiceReconciler;
use App\Services\Reporting\CashBasisCalculator;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Tests\Support\Reporting\ReportBooks;

/**
 * The cash basis only moves income and expense in time. Once every invoice and
 * bill is settled, however it was settled, it reports what the accrual basis does.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));

    $this->company = Company::factory()->create(['fiscal_year_start_month' => 1]);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Vendor', 'is_vendor' => true]);
    $this->income = ReportBooks::account(AccountSubtype::Income);
    $this->expense = ReportBooks::account(AccountSubtype::Expense);

    $this->cash = fn (string $start, string $end): array => app(CashBasisCalculator::class)
        ->periodChangesByAccount($this->company, CarbonImmutable::parse($start), CarbonImmutable::parse($end));

    $this->cashNet = function (string $start, string $end): int {
        $types = Account::query()->pluck('type', 'id');

        return collect(($this->cash)($start, $end))
            ->map(fn (int $cents, int $id): int => $types[$id] === AccountType::Income ? $cents : -$cents)
            ->sum();
    };

    $this->accrualNet = function (string $start, string $end): int {
        $calc = app(ReportCalculator::class);
        [$from, $to] = [CarbonImmutable::parse($start), CarbonImmutable::parse($end)];

        return $calc->totalForType($this->company, AccountType::Income, $from, $to)
            - $calc->totalForType($this->company, AccountType::Expense, $from, $to);
    };
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('takes a whole-document discount off as the invoice is paid', function () {
    // $1,000 less $100 = $900 owed; a third of it is paid in April.
    $invoice = ReportBooks::invoice($this->customer, '2026-03-05', '2026-04-04', 100000, ['document_discount_cents' => 10000]);
    ReportBooks::receive($invoice, '2026-04-10', 30000);
    ReportBooks::receive($invoice, '2026-05-10', 60000);

    $discounts = Account::query()->where('name', 'Sales Discounts')->firstOrFail();

    expect(($this->cashNet)('2026-03-01', '2026-03-31'))->toBe(0)
        ->and(($this->cashNet)('2026-04-01', '2026-04-30'))->toBe(30000)
        ->and(($this->cash)('2026-04-01', '2026-04-30'))->toMatchArray([$this->income->id => 33333, $discounts->id => -3333])
        ->and(($this->cashNet)('2026-05-01', '2026-05-31'))->toBe(60000)
        ->and(($this->cashNet)('2026-01-01', '2026-12-31'))->toBe(90000);
});

it('counts a credit memo once when it settles part of an invoice', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-03-05', '2026-04-04', 100000);
    ReportBooks::creditMemo($this->customer, '2026-03-10', 20000);
    app(InvoiceReconciler::class)->reconcileInvoice($invoice);
    ReportBooks::receive($invoice->fresh(), '2026-04-10', 80000);

    // The credit and the share of the invoice it settled cancel in March, where
    // the ledger has them, though the close itself was recorded in December.
    expect(($this->cashNet)('2026-03-01', '2026-03-31'))->toBe(0)
        ->and(($this->cashNet)('2026-04-01', '2026-04-30'))->toBe(80000)
        ->and(($this->cashNet)('2026-12-01', '2026-12-31'))->toBe(0)
        ->and(($this->accrualNet)('2026-01-01', '2026-12-31'))->toBe(80000);
});

it('counts a vendor credit once when it settles part of a bill', function () {
    $bill = ReportBooks::bill($this->vendor, '2026-03-05', '2026-04-04', 100000);
    ReportBooks::vendorCredit($this->vendor, '2026-03-10', 20000);
    app(BillReconciler::class)->reconcileBill($bill);
    ReportBooks::pay($bill->fresh(), '2026-04-10', 80000);

    expect(($this->cash)('2026-03-01', '2026-03-31')[$this->expense->id] ?? 0)->toBe(0)
        ->and(($this->cash)('2026-04-01', '2026-04-30')[$this->expense->id] ?? 0)->toBe(80000)
        ->and(($this->cash)('2026-01-01', '2026-12-31')[$this->expense->id] ?? 0)->toBe(80000);
});

it('nets a write-off entry against the invoice it closed', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-03-05', '2026-04-04', 50000);
    ReportBooks::journal('2026-06-30', $this->expense, ReportBooks::account(AccountSubtype::AccountsReceivable), 50000, $this->customer);
    app(InvoiceReconciler::class)->reconcileInvoice($invoice);

    // Nothing was ever collected.
    expect(($this->cashNet)('2026-06-01', '2026-06-30'))->toBe(0)
        ->and(($this->cashNet)('2026-01-01', '2026-12-31'))->toBe(0);
});

it('recognizes the tax a purchase cannot claim back with the expense', function () {
    // $100 of supplies plus $7 of provincial sales tax, which is part of the cost.
    $pst = TaxCode::query()->where('is_recoverable', false)->whereNotNull('agency_id')->firstOrFail();
    $bill = ReportBooks::bill($this->vendor, '2026-03-05', '2026-04-04', 10000, lines: [['tax_code_id' => $pst->id, 'line_tax_cents' => 700]]);
    ReportBooks::pay($bill, '2026-04-10', 10700);

    expect(($this->cash)('2026-04-01', '2026-04-30')[$this->expense->id] ?? 0)->toBe(10700)
        ->and(($this->cashNet)('2026-01-01', '2026-12-31'))->toBe(($this->accrualNet)('2026-01-01', '2026-12-31'));
});

it('counts a line once when an invoice is coded to an expense account, or a bill to income', function () {
    $invoice = ReportBooks::invoice($this->customer, '2026-03-05', '2026-04-04', 20000, lines: [['account_id' => $this->expense->id]]);
    ReportBooks::receive($invoice, '2026-04-10', 20000);
    $bill = ReportBooks::bill($this->vendor, '2026-03-05', '2026-04-04', 5000, lines: [['account_id' => $this->income->id]]);
    ReportBooks::pay($bill, '2026-04-10', 5000);

    expect(($this->cashNet)('2026-01-01', '2026-12-31'))->toBe(15000)
        ->and(($this->accrualNet)('2026-01-01', '2026-12-31'))->toBe(15000);
});

it('equals the accrual basis once everything is settled', function (int $seed) {
    mt_srand($seed);
    $pick = fn (int $from, int $to): int => mt_rand($from, $to);
    $day = fn (string $from, int $offset): string => CarbonImmutable::parse($from)->addDays($offset)->toDateString();

    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $abroad = Contact::create(['display_name' => 'Abroad', 'is_customer' => true, 'currency_code' => 'USD']);
    $second = Account::create(['code' => '4988', 'name' => 'Second income', 'type' => 'income', 'subtype' => 'income', 'normal_balance' => 'credit']);

    for ($i = 0; $i < 12; $i++) {
        $date = $day('2026-01-01', $pick(0, 150));
        $kind = $pick(0, 4);

        if ($kind <= 2) {
            // Uneven amounts, so every partial payment leaves cents to round.
            $lines = array_map(fn (): array => [
                'account_id' => $pick(0, 1) === 0 ? $this->income->id : $second->id,
                'line_subtotal_cents' => $pick(1001, 99999),
            ], range(1, $pick(1, 4)));
            $foreign = $kind === 2 ? ['currency_code' => 'USD', 'fx_rate' => '1.3'.$pick(1, 99)] : [];
            $customer = $foreign === [] ? $this->customer : $abroad;
            $invoice = ReportBooks::invoice($customer, $date, $day($date, 30), 0, [
                'document_discount_cents' => $pick(0, 1) * $pick(1, 999), ...$foreign,
            ], $lines);

            if ($foreign === [] && $pick(0, 1) === 1) {
                ReportBooks::creditMemo($customer, $day($date, $pick(0, 40)), intdiv($invoice->balanceCents(), $pick(2, 5)));
                app(InvoiceReconciler::class)->reconcileInvoice($invoice);
            }

            while (($open = $invoice->fresh()->balanceCents()) > 0) {
                ReportBooks::receive($invoice, $day($date, $pick(0, 180)), $open > 500 ? $pick(intdiv($open, 3), $open) : $open, $foreign === [] ? [] : ['currency_code' => 'USD', 'fx_rate' => '1.3'.$pick(1, 99)]);
            }
        } else {
            $lines = array_map(fn (): array => ['line_subtotal_cents' => $pick(1001, 99999)], range(1, $pick(1, 4)));
            $bill = ReportBooks::bill($this->vendor, $date, $day($date, 30), 0, lines: $lines);

            if ($pick(0, 1) === 1) {
                ReportBooks::vendorCredit($this->vendor, $day($date, $pick(0, 40)), intdiv($bill->balanceCents(), $pick(2, 5)));
                app(BillReconciler::class)->reconcileBill($bill);
            }

            while (($open = $bill->fresh()->balanceCents()) > 0) {
                ReportBooks::pay($bill, $day($date, $pick(0, 180)), $open > 500 ? $pick(intdiv($open, 3), $open) : $open);
            }
        }
    }

    expect(Invoice::query()->get()->sum(fn (Invoice $invoice) => $invoice->balanceCents()))->toBe(0)
        ->and(Bill::query()->get()->sum(fn (Bill $bill) => $bill->balanceCents()))->toBe(0);

    // To the cent, per account, over the whole year…
    $cash = ($this->cash)('2026-01-01', '2026-12-31');
    $calc = app(ReportCalculator::class);
    foreach (Account::query()->whereIn('type', ['income', 'expense'])->get() as $account) {
        expect($cash[$account->id] ?? 0)
            ->toBe($calc->periodChange($account, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31')), $account->name);
    }

    // …and month by month, the cash basis adds up to the same year.
    $months = 0;
    for ($month = 1; $month <= 12; $month++) {
        $start = CarbonImmutable::create(2026, $month, 1);
        $months += ($this->cashNet)($start->toDateString(), $start->endOfMonth()->toDateString());
    }

    expect($months)->toBe(($this->accrualNet)('2026-01-01', '2026-12-31'));
})->with([1, 2, 3, 4, 5]);
