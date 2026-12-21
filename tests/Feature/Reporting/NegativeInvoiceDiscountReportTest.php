<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\Country;
use App\Models\Company;
use App\Models\Contact;
use App\Models\TaxCode;
use App\Services\Posting\InvoicePoster;
use App\Services\Reporting\ReportCalculator;
use App\Services\Reporting\SalesPurchaseReportBuilder;
use Carbon\CarbonImmutable;
use Tests\Support\Reporting\ReportBooks;

/**
 * Where prices include tax, a discount on the whole invoice can come mostly off
 * the tax. What is left of it before tax is then below zero, and the ledger
 * credits Sales Discounts. The sales reports have to follow it there.
 */
it('counts a discount below zero in the sales reports as the ledger does', function () {
    $company = Company::factory()->forCountry(Country::UnitedKingdom)->create();
    app()->instance('current_company', $company);
    $this->actingAs(actAsCompanyOwner($company));

    $customer = Contact::create(['display_name' => 'Customer', 'is_customer' => true]);
    $income = ReportBooks::account(AccountSubtype::Income);
    $vat = TaxCode::query()->get()->firstOrFail(fn (TaxCode $code): bool => $code->taxFor(10000) === 2000);

    // 1,000.00 with 20% VAT in it, less 900.00 already invoiced without VAT, 10% off.
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $customer->id, 'invoice_date' => '2026-01-10', 'due_date' => '2026-02-10',
        'prices_include_tax' => true, 'document_discount_pct' => '10',
        'lines' => [
            ['account_id' => $income->id, 'description' => 'Work', 'quantity' => '1', 'unit_price_cents' => 100000, 'tax_code_id' => $vat->id],
            ['account_id' => $income->id, 'description' => 'Deposit', 'quantity' => '1', 'unit_price_cents' => -90000],
        ],
    ]);
    app(InvoicePoster::class)->post($invoice);

    [$start, $end] = [CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31')];
    $net = app(ReportCalculator::class)->totalForType($company, AccountType::Income, $start, $end);

    expect((int) $invoice->fresh()->total_cents)->toBe(9000)
        ->and((int) $invoice->fresh()->document_discount_cents)->toBe(-667)
        ->and($net)->toBe(-6000);

    foreach (['contact', 'sales_rep'] as $dimension) {
        expect((int) app(SalesPurchaseReportBuilder::class)->salesByDimension($company, $start, $end, $dimension)->sum('amount_cents'))->toBe($net, $dimension);
    }
});
