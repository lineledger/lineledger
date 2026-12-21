<?php

use App\Actions\Purchasing\SaveBill;
use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Services\Posting\BillPoster;
use App\Services\Posting\InvoicePoster;
use App\Services\Reporting\CashBasisCalculator;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Tests\Support\Reporting\ReportBooks;

/**
 * Editing or voiding a bill after some of its stock was sold changes what those
 * units cost. The correction sits on the bill's entry, but it belongs with the
 * cost of the sales: the cash basis counts it on its own date, paid or not.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));

    $this->company = Company::factory()->create(['fiscal_year_start_month' => 1, 'costing_method' => 'weighted_average']);
    app()->instance('current_company', $this->company);
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    $this->vendor = Contact::create(['display_name' => 'Vendor', 'is_vendor' => true]);
    $this->income = ReportBooks::account(AccountSubtype::Income);
    $this->stock = ReportBooks::account(AccountSubtype::Inventory);
    $this->cogs = ReportBooks::account(AccountSubtype::CostOfGoodsSold);
    $this->item = Item::factory()->tracked()->create([
        'income_account_id' => $this->income->id, 'inventory_asset_account_id' => $this->stock->id, 'cogs_account_id' => $this->cogs->id,
    ]);

    $this->bill = function (string $date, int $unitCents, ?Bill $existing = null): Bill {
        $bill = app(SaveBill::class)->handle(['contact_id' => $this->vendor->id, 'bill_date' => $date, 'due_date' => $date, 'lines' => [
            ['item_id' => $this->item->id, 'account_id' => $this->stock->id, 'quantity' => '10', 'unit_price_cents' => $unitCents],
        ]], $existing);
        $existing ? app(BillPoster::class)->repost($bill) : app(BillPoster::class)->post($bill);

        return $bill->fresh();
    };

    $this->sell = function (string $date): void {
        app(InvoicePoster::class)->post(app(SaveInvoice::class)->handle(['contact_id' => $this->customer->id, 'invoice_date' => $date, 'due_date' => $date, 'lines' => [
            ['item_id' => $this->item->id, 'account_id' => $this->income->id, 'quantity' => '10', 'unit_price_cents' => 5000],
        ]]));
    };

    $this->costs = function (string $start = '2026-01-01', string $end = '2026-12-31'): array {
        [$from, $to] = [CarbonImmutable::parse($start), CarbonImmutable::parse($end)];

        return [
            'accrual' => app(ReportCalculator::class)->periodChange(Account::findOrFail($this->cogs->id), $from, $to),
            'cash' => app(CashBasisCalculator::class)->periodChangesByAccount($this->company, $from, $to)[$this->cogs->id] ?? 0,
        ];
    };
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('counts what voiding a bill takes off the cost of units already sold', function () {
    ($this->bill)('2026-01-05', 1000);
    $second = ($this->bill)('2026-01-06', 2000);
    ($this->sell)('2026-01-10');

    expect(($this->costs)())->toBe(['accrual' => 15000, 'cash' => 15000]);

    app(BillPoster::class)->void($second, CarbonImmutable::parse('2026-02-20'));

    expect(($this->costs)())->toBe(['accrual' => 10000, 'cash' => 10000])
        ->and(($this->costs)('2026-01-01', '2026-01-31'))->toBe(['accrual' => 15000, 'cash' => 15000])
        ->and(($this->costs)('2026-02-01', '2026-02-28'))->toBe(['accrual' => -5000, 'cash' => -5000]);
});

it('counts what a new price on a bill adds to them, once, before and after the bill is paid', function () {
    $bill = ($this->bill)('2026-01-05', 1000);
    ($this->sell)('2026-01-10');
    $bill = ($this->bill)('2026-01-05', 1200, $bill);

    expect(($this->costs)())->toBe(['accrual' => 12000, 'cash' => 12000]);

    ReportBooks::pay($bill, '2026-03-10', 5000);
    expect(($this->costs)())->toBe(['accrual' => 12000, 'cash' => 12000]);

    ReportBooks::pay($bill, '2026-04-10', 7000);
    expect(($this->costs)())->toBe(['accrual' => 12000, 'cash' => 12000]);
});
