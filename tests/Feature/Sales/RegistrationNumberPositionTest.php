<?php

use App\Actions\Sales\SaveEstimate;
use App\Actions\Sales\SaveFormStyle;
use App\Actions\Sales\SaveInvoice;
use App\Actions\Sales\SaveSalesOrder;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceLayout;
use App\Enums\RegistrationNumberPosition;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\InvoiceSetting;
use App\Services\Reporting\InvoicePdfRenderer;
use Livewire\Livewire;

/*
 * Settings → Invoices → Where registration numbers print: in the footer, as
 * before, or under the document title. Each sales document prints the
 * numbers (GST/HST and QST) exactly once, in the place chosen.
 */

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_region' => 'QC',
        'tax_number' => '123456789 RT0001',
    ]);
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);
    $this->actingAs($this->owner);

    $this->company->provincialTaxAgency()?->update(['registration_number' => '1234567890 TQ 0001']);

    $this->customer = Contact::create(['display_name' => 'Harbour Supply Co.', 'is_customer' => true]);
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->first();
    $this->line = ['account_id' => $this->income->id, 'description' => 'Strategy workshop', 'quantity' => '1', 'unit_price_cents' => 10_000];

    $this->position = function (RegistrationNumberPosition $position): void {
        InvoiceSetting::updateOrCreate(['company_id' => $this->company->id], [
            ...InvoiceSetting::defaults(),
            'tax_number_position' => $position,
        ]);
        $this->company->unsetRelation('invoiceSettings');
    };

    // Where the numbers sit relative to the title and the lines.
    $this->assertPlacement = function (string $html, string $title, RegistrationNumberPosition $position): void {
        foreach (['123456789 RT0001', '1234567890 TQ 0001'] as $number) {
            expect(substr_count($html, $number))->toBe(1);

            $before = strpos($html, $number) < strpos($html, 'Strategy workshop');
            expect($before)->toBe($position === RegistrationNumberPosition::UnderTitle);
            expect(strpos($html, $number) > strpos($html, '>'.$title.'<'))->toBeTrue();
        }
    };
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

$positions = fn () => collect(RegistrationNumberPosition::cases())->mapWithKeys(fn ($p) => [$p->value => [$p]])->all();

it('prints the footer by default', function () {
    expect($this->company->invoiceSettingsOrNew()->registrationNumberPosition())->toBe(RegistrationNumberPosition::Footer);
});

it('prints the numbers once, :dataset, on both invoice layouts', function (RegistrationNumberPosition $position) {
    ($this->position)($position);
    $invoice = app(SaveInvoice::class)->handle(['contact_id' => $this->customer->id, 'invoice_date' => '2026-05-24', 'lines' => [$this->line]]);

    foreach (InvoiceLayout::cases() as $layout) {
        app(SaveFormStyle::class)->handle(['name' => $layout->value, 'layout' => $layout, 'is_default' => true, 'is_active' => true]);
        $html = app(InvoicePdfRenderer::class)->html($this->company->fresh(), $invoice->fresh());

        ($this->assertPlacement)($html, 'INVOICE', $position);
    }
})->with($positions);

it('prints the numbers once, :dataset, on estimates and sales orders', function (RegistrationNumberPosition $position) {
    ($this->position)($position);
    $settings = $this->company->fresh()->invoiceSettingsOrNew();

    $estimate = app(SaveEstimate::class)->handle(['contact_id' => $this->customer->id, 'estimate_date' => '2026-05-24', 'lines' => [$this->line]]);
    $html = view('pdf.estimates.estimate', [
        'company' => $this->company, 'estimate' => $estimate->load('lines'), 'settings' => $settings, 'taxSummary' => [],
    ])->render();
    ($this->assertPlacement)($html, 'ESTIMATE', $position);

    $order = app(SaveSalesOrder::class)->handle(['contact_id' => $this->customer->id, 'order_date' => '2026-05-24', 'lines' => [$this->line]]);
    $html = view('pdf.sales-orders.sales-order', [
        'company' => $this->company, 'salesOrder' => $order->load('lines'), 'settings' => $settings, 'taxSummary' => [],
    ])->render();
    ($this->assertPlacement)($html, 'SALES ORDER', $position);
})->with($positions);

it('saves the position from Settings → Invoices', function () {
    Livewire::actingAs($this->owner)
        ->test('pages::settings.invoices', ['company' => $this->company])
        ->assertSet('taxNumberPosition', 'footer')
        ->set('taxNumberPosition', 'under_title')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->company->fresh()->invoiceSettings->tax_number_position)->toBe(RegistrationNumberPosition::UnderTitle);

    Livewire::actingAs($this->owner)
        ->test('pages::settings.invoices', ['company' => $this->company->fresh()])
        ->assertSet('taxNumberPosition', 'under_title')
        ->set('taxNumberPosition', 'sideways')
        ->call('save')
        ->assertHasErrors('taxNumberPosition');
});
