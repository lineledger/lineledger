<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Sales\SaveFormStyle;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveReceipt;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceLayout;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\Providers\NullExchangeRateProvider;
use App\Services\Posting\InvoicePoster;
use App\Services\Posting\ReceiptPoster;
use App\Services\Reporting\InvoicePdfRenderer;

/*
 * A paid foreign-currency invoice prints, in grey under its totals, the
 * home-currency total it was recorded at and what its payments brought in at
 * their own rates; an invoice the customer still has to pay prints only the
 * amounts in its own currency.
 *
 * The invoice is 1,000.00 USD at 1.40 (1,400.00 CAD recorded); the payment
 * arrives at 1.35, so the bank receives 1,350.00 CAD and the difference is a
 * realized loss. The PDF shows both figures and no rate.
 */

beforeEach(function () {
    app()->instance(ExchangeRateProvider::class, new NullExchangeRateProvider);

    $this->company = Company::factory()->create(['currency_code' => 'CAD']);
    app()->instance('current_company', $this->company);
    app(EnableCompanyCurrency::class)->handle($this->company, 'USD');
    $this->company->refresh();
    $this->actingAs(actAsCompanyOwner($this->company));

    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->usCustomer = Contact::create(['display_name' => 'US Customer', 'is_customer' => true, 'currency_code' => 'USD']);
    $this->localCustomer = Contact::create(['display_name' => 'Local Customer', 'is_customer' => true]);

    $this->postedInvoice = function (Contact $customer, ?string $rate = '1.40'): Invoice {
        $invoice = app(SaveInvoice::class)->handle(array_filter([
            'contact_id' => $customer->id,
            'invoice_date' => '2026-04-01',
            'fx_rate' => $rate,
            'lines' => [[
                'account_id' => $this->income->id,
                'description' => 'Export sale',
                'quantity' => '1',
                'unit_price_cents' => 100_000,
            ]],
        ], fn ($value) => $value !== null));
        app(InvoicePoster::class)->post($invoice);

        return $invoice->fresh();
    };

    $this->pay = function (Invoice $invoice, int $cents, ?string $rate = '1.35'): Invoice {
        $receipt = app(SaveReceipt::class)->handle(array_filter([
            'contact_id' => $invoice->contact_id,
            'receipt_date' => '2026-04-10',
            'deposit_to_account_id' => $this->bank->id,
            'amount_cents' => $cents,
            'fx_rate' => $rate,
            'applications' => [['invoice_id' => $invoice->id, 'amount_cents' => $cents]],
        ], fn ($value) => $value !== null));
        app(ReceiptPoster::class)->post($receipt);

        return $invoice->fresh();
    };

    $this->html = function (Invoice $invoice, InvoiceLayout $layout): string {
        app(SaveFormStyle::class)->handle(['name' => 'Style', 'layout' => $layout, 'is_default' => true, 'is_active' => true]);

        return app(InvoicePdfRenderer::class)->html($this->company->fresh(), $invoice);
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

$layouts = fn () => collect(InvoiceLayout::cases())->mapWithKeys(fn (InvoiceLayout $l) => [$l->value => [$l]])->all();

it('prints the recorded and received home-currency totals on a paid foreign invoice in the :dataset layout', function (InvoiceLayout $layout) {
    $invoice = ($this->pay)(($this->postedInvoice)($this->usCustomer), 100_000);

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->paidHomeTotalCents())->toBe(140_000)
        ->and($invoice->paidReceivedHomeCents())->toBe(135_000);

    $html = ($this->html)($invoice, $layout);

    expect($html)
        ->toContain('Recorded in CAD')
        ->toContain('1,400.00')
        ->toContain('Received in CAD')
        ->toContain('1,350.00')
        // No exchange rate and no gain/loss line is printed.
        ->not->toContain('1.40')
        ->not->toContain('1.35')
        ->not->toContain('xchange');
    expect(strpos($html, 'Recorded in CAD'))->toBeLessThan(strpos($html, 'Received in CAD'));
})->with($layouts);

it('adds up payments received at different rates', function () {
    $invoice = ($this->postedInvoice)($this->usCustomer);
    ($this->pay)($invoice, 40_000, '1.35');      // 540.00 CAD
    $invoice = ($this->pay)($invoice, 60_000, '1.50'); // 900.00 CAD

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->paidReceivedHomeCents())->toBe(144_000)
        ->and(($this->html)($invoice, InvoiceLayout::Classic))->toContain('1,440.00');
});

it('prints no received figure when a credit settled part of the invoice', function () {
    $invoice = ($this->pay)(($this->postedInvoice)($this->usCustomer), 100_000);
    $invoice->forceFill(['reconciled_cents' => 100])->save();

    expect($invoice->fresh()->paidHomeTotalCents())->toBe(140_000)
        ->and($invoice->fresh()->paidReceivedHomeCents())->toBeNull();
});

it('prints only the document currency on a foreign invoice not yet paid in full, in the :dataset layout', function (InvoiceLayout $layout) {
    $issued = ($this->postedInvoice)($this->usCustomer);
    expect(($this->html)($issued, $layout))->not->toContain('Recorded in')->not->toContain('Received in');

    $partial = ($this->pay)(($this->postedInvoice)($this->usCustomer), 40_000);
    expect($partial->status)->toBe(InvoiceStatus::Partial)
        ->and($partial->paidHomeTotalCents())->toBeNull()
        ->and($partial->paidReceivedHomeCents())->toBeNull()
        ->and(($this->html)($partial, $layout))->not->toContain('Recorded in')->not->toContain('Received in');
})->with($layouts);

it('prints no home-currency line on a paid home-currency invoice', function () {
    $invoice = ($this->pay)(($this->postedInvoice)($this->localCustomer, null), 100_000, null);

    expect($invoice->status)->toBe(InvoiceStatus::Paid)
        ->and($invoice->paidHomeTotalCents())->toBeNull()
        ->and($invoice->paidReceivedHomeCents())->toBeNull()
        ->and(($this->html)($invoice, InvoiceLayout::Classic))->not->toContain('Recorded in')->not->toContain('Received in');
});
