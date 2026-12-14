<?php

use App\Actions\Sales\ConvertEstimateToInvoice;
use App\Actions\Sales\ConvertEstimateToSalesOrder;
use App\Actions\Sales\FulfillSalesOrder;
use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveFormStyle;
use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceLayout;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Services\Reporting\InvoicePdfRenderer;
use Livewire\Livewire;

/*
 * "Contract signed with": who at the customer the contract was signed with,
 * kept beside the customer's P.O. number on estimates, sales orders and
 * invoices, carried from an estimate to what it converts into, and printed
 * next to the P.O. number.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);
    $this->actingAs($this->owner);

    $this->customer = Contact::create(['display_name' => 'Harbour Supply Co.', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
    $this->line = ['account_id' => $this->income->id, 'description' => 'Strategy workshop', 'quantity' => '1', 'unit_price_cents' => 10_000];
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

it('carries the contract contact from an estimate to the invoice and sales order made from it', function () {
    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id, 'estimate_date' => '2026-05-24',
        'customer_po' => 'PO-7781', 'contract_contact' => 'Marie Tremblay', 'lines' => [$this->line],
    ]);

    expect($estimate->contract_contact)->toBe('Marie Tremblay')
        ->and(app(ConvertEstimateToInvoice::class)->handle($estimate)->contract_contact)->toBe('Marie Tremblay');

    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id, 'estimate_date' => '2026-05-24',
        'contract_contact' => 'Marie Tremblay', 'lines' => [$this->line],
    ]);
    $order = app(ConvertEstimateToSalesOrder::class)->handle($estimate);
    expect($order->contract_contact)->toBe('Marie Tremblay');
});

it('carries the P.O. number and contract contact from a sales order to its invoice', function () {
    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id, 'estimate_date' => '2026-05-24',
        'customer_po' => 'PO-7781', 'contract_contact' => 'Marie Tremblay', 'lines' => [$this->line],
    ]);
    $order = app(ConvertEstimateToSalesOrder::class)->handle($estimate)->load('lines');

    $invoice = app(FulfillSalesOrder::class)->handle($order, [$order->lines->first()->id => 1]);

    expect($invoice->customer_po)->toBe('PO-7781')
        ->and($invoice->contract_contact)->toBe('Marie Tremblay');
});

it('prints the contract contact next to the P.O. number in the :dataset invoice layout', function (InvoiceLayout $layout) {
    app(SaveFormStyle::class)->handle(['name' => 'Style', 'layout' => $layout, 'is_default' => true, 'is_active' => true]);

    $with = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id, 'invoice_date' => '2026-05-24',
        'customer_po' => 'PO-7781', 'contract_contact' => 'Marie Tremblay', 'lines' => [$this->line],
    ]);
    $without = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id, 'invoice_date' => '2026-05-24', 'lines' => [$this->line],
    ]);

    $renderer = app(InvoicePdfRenderer::class);
    expect($renderer->html($this->company->fresh(), $with->fresh()))
        ->toContain('Contract with')
        ->toContain('Marie Tremblay');
    expect($renderer->html($this->company->fresh(), $without->fresh()))->not->toContain('Contract with');
})->with(fn () => collect(InvoiceLayout::cases())->mapWithKeys(fn (InvoiceLayout $l) => [$l->value => [$l]])->all());

it('prints the contract contact on estimate and sales order PDFs', function () {
    $settings = $this->company->invoiceSettingsOrNew();

    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id, 'estimate_date' => '2026-05-24',
        'contract_contact' => 'Marie Tremblay', 'lines' => [$this->line],
    ]);
    expect(view('pdf.estimates.estimate', ['company' => $this->company, 'estimate' => $estimate->load('lines'), 'settings' => $settings, 'taxSummary' => []])->render())
        ->toContain('Contract with')->toContain('Marie Tremblay');

    $order = app(ConvertEstimateToSalesOrder::class)->handle($estimate);
    expect(view('pdf.sales-orders.sales-order', ['company' => $this->company, 'salesOrder' => $order->load('lines'), 'settings' => $settings, 'taxSummary' => []])->render())
        ->toContain('Contract with')->toContain('Marie Tremblay');
});

it('saves the contract contact from the invoice, estimate and sales order forms', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::invoices.form', ['company' => $this->company])
        ->set('invoice_date', '2026-05-24')
        ->call('selectContact', $this->customer->id)
        ->set('fieldVisibility.contract_contact', true)
        ->set('lines.0.account_id', $this->income->id)
        ->set('lines.0.description', 'Strategy workshop')
        ->set('lines.0.tax_code_id', null)
        ->set('lines.0.quantity', '1')
        ->set('lines.0.unit_price', '100.00')
        ->assertSeeHtml('data-test="invoice-contract-contact"')
        ->set('contract_contact', '  Marie Tremblay ')
        ->call('saveDraft')
        ->assertHasNoErrors();
    expect(Invoice::query()->latest('id')->value('contract_contact'))->toBe('Marie Tremblay');

    $estimate = app(SaveEstimate::class)->handle([
        'contact_id' => $this->customer->id, 'estimate_date' => '2026-05-24', 'lines' => [$this->line],
    ]);
    Livewire::actingAs($this->owner)
        ->test('pages::estimates.form', ['company' => $this->company, 'estimate' => $estimate])
        ->set('contract_contact', 'Jean Roy')
        ->call('save')
        ->assertHasNoErrors();
    expect(Estimate::query()->find($estimate->id)->contract_contact)->toBe('Jean Roy');

    $order = app(ConvertEstimateToSalesOrder::class)->handle($estimate->fresh());
    Livewire::actingAs($this->owner)
        ->test('pages::sales-orders.form', ['company' => $this->company, 'salesOrder' => $order])
        ->assertSet('contract_contact', 'Jean Roy')
        ->set('contract_contact', '')
        ->call('save')
        ->assertHasNoErrors();
    expect(SalesOrder::query()->find($order->id)->contract_contact)->toBeNull();
});

it('shows the field on the invoice form when the invoice already has one, even with the field hidden', function () {
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id, 'invoice_date' => '2026-05-24',
        'contract_contact' => 'Marie Tremblay', 'lines' => [$this->line],
    ]);

    Livewire::actingAs($this->owner)
        ->test('pages::invoices.form', ['company' => $this->company, 'invoice' => $invoice])
        ->assertSet('fieldVisibility.contract_contact', false)
        ->assertSeeHtml('data-test="invoice-contract-contact"');
});

it('writes and reads the contract contact through the API', function () {
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    app()->forgetInstance('current_company');

    $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'customer_po' => 'PO-7781',
        'contract_contact' => 'Marie Tremblay',
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], ['Authorization' => "Bearer {$plain}"])
        ->assertStatus(201)
        ->assertJsonPath('data.contract_contact', 'Marie Tremblay');

    $this->postJson('/api/v1/invoices', [
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-05-20',
        'contract_contact' => str_repeat('x', 101),
        'lines' => [['description' => 'Consulting', 'quantity' => '1', 'unit_price_cents' => 5000, 'account_id' => $this->income->id]],
    ], ['Authorization' => "Bearer {$plain}"])
        ->assertStatus(422);
});
