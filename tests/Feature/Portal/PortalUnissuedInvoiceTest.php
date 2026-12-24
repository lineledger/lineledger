<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Posting\InvoicePoster;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->customer = Contact::create(['display_name' => 'Portal customer', 'email' => 'p@x.test', 'is_customer' => true]);
    $this->invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $this->customer->id,
        'invoice_date' => '2026-10-20',
        'lines' => [['account_id' => Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail()->id, 'description' => 'Services', 'quantity' => '1', 'unit_price_cents' => 99900]],
    ]);
    $this->pages = fn (): array => [
        route('portal.invoices.show', ['company' => $this->company->slug, 'invoice' => $this->invoice->id]),
        route('portal.invoices.pdf', ['company' => $this->company->slug, 'invoice' => $this->invoice->id]),
    ];
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('answers not found for an invoice that has not been issued, and opens it once it is', function () {
    $this->actingAs($this->customer, 'customer');
    foreach (($this->pages)() as $page) {
        $this->get($page)->assertNotFound();
    }

    app()->instance('current_company', $this->company);
    auth()->shouldUse('web');
    app(InvoicePoster::class)->post($this->invoice->fresh());

    $this->actingAs($this->customer, 'customer');
    foreach (($this->pages)() as $page) {
        $this->get($page)->assertOk();
    }
});

it('does not list an unissued invoice on the dashboard', function () {
    $this->actingAs($this->customer, 'customer');

    Livewire::test('pages::portal.dashboard', ['company' => $this->company])
        ->assertDontSee($this->invoice->invoice_no)
        ->assertSee('You have no open invoices');
});

it('says a cancelled invoice asks for nothing', function () {
    $this->company->forceFill(['stripe_account_id' => 'acct_test'])->save();
    $this->company->invoiceSettingsOrNew()->fill(['payment_instructions' => 'E-transfer to us'])->save();
    app(InvoicePoster::class)->post($this->invoice->fresh());
    app(InvoicePoster::class)->void($this->invoice->fresh());
    expect($this->invoice->fresh()->status)->toBe(InvoiceStatus::Void);
    $this->actingAs($this->customer, 'customer');

    Livewire::test('pages::portal.invoice', ['company' => $this->company, 'invoice' => $this->invoice->fresh()])
        ->assertSee('Nothing is owed on it')
        ->assertSeeInOrder(['Balance due', '0.00'])
        ->assertDontSee('E-transfer to us')
        ->assertDontSeeHtml('portal-invoice-pay');
});
