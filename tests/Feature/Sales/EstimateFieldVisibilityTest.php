<?php

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\InvoiceSetting;
use App\Support\Access\Grant;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);
    $this->form = fn (array $params = []) => Livewire::test('pages::estimates.form', ['company' => $this->company->fresh(), ...$params]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('starts with the fields invoices show, and toggles them', function () {
    ($this->form)()
        ->assertSeeHtml('data-test="estimate-field-settings"')
        ->assertSeeHtml('data-test="line-item"')
        ->assertSeeHtml('data-test="line-account"')
        ->assertDontSeeHtml('data-test="line-tax"')
        ->assertDontSeeHtml('data-test="line-service-date"')
        ->assertDontSeeHtml('data-test="line-discount-pct"')
        ->assertDontSeeHtml('data-test="estimate-customer-po"')
        ->assertDontSeeHtml('data-test="estimate-contract-contact"')
        ->set('fieldVisibility.tax_column', true)
        ->set('fieldVisibility.customer_po', true)
        ->set('fieldVisibility.item_column', false)
        ->assertSeeHtml('data-test="line-tax"')
        ->assertSeeHtml('data-test="estimate-customer-po"')
        ->assertDontSeeHtml('data-test="line-item"')
        ->assertSeeHtml('data-test="line-unit-price"');
});

it('shares the layout with invoices, leaving invoice-only fields alone', function () {
    InvoiceSetting::create(['company_id' => $this->company->id, ...InvoiceSetting::defaults(), 'show_ship_via' => true]);

    ($this->form)()->set('fieldVisibility.qty_column', false);

    $settings = InvoiceSetting::query()->sole();
    expect($settings->show_qty_column)->toBeFalse()
        ->and($settings->show_item_column)->toBeTrue()
        ->and($settings->show_ship_via)->toBeTrue();

    ($this->form)()->assertDontSeeHtml('data-test="line-qty"');
    Livewire::test('pages::invoices.form', ['company' => $this->company->fresh()])->assertSet('fieldVisibility.qty_column', false);
});

it('keeps what is in a hidden field when the estimate is saved', function () {
    $estimate = emailableEstimate($this->company, data: ['customer_po' => 'PO-7', 'memo' => 'Keep me']);

    ($this->form)(['estimate' => $estimate])
        ->assertDontSeeHtml('data-test="estimate-customer-po"')
        ->set('fieldVisibility.memo', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($estimate->fresh()->customer_po)->toBe('PO-7')
        ->and($estimate->fresh()->memo)->toBe('Keep me');
});

it('shows a contract contact that is filled in even when the field is off', function () {
    $estimate = emailableEstimate($this->company, data: ['contract_contact' => 'Dana']);

    ($this->form)(['estimate' => $estimate])->assertSeeHtml('data-test="estimate-contract-contact"');
});

it('codes lines without an account only while the Account column is hidden', function () {
    $customer = Contact::create(['display_name' => 'Acme', 'is_customer' => true]);
    $form = fn () => ($this->form)()->set('contact_id', $customer->id)->set('lines.0.unit_price', '25.00');

    $form()->call('save')->assertHasErrors(['lines.0.account_id']);

    $form()->set('fieldVisibility.account_column', false)->call('save')->assertHasNoErrors();
    $first = Account::query()->selectableForItemAccount()->where('type', 'income')->where('is_active', true)->orderBy('code')->value('id');
    expect(Estimate::query()->latest('id')->first()->lines->sole()->account_id)->toBe($first);

    $chosen = Account::query()->selectableForItemAccount()->where('type', 'income')->where('is_active', true)->orderByDesc('code')->value('id');
    InvoiceSetting::query()->sole()->update(['default_sales_account_id' => $chosen]);
    $form()->call('save')->assertHasNoErrors();
    expect($chosen)->not->toBe($first)
        ->and(Estimate::query()->latest('id')->first()->lines->sole()->account_id)->toBe($chosen);
});

it('toggles columns on the estimate page, for the company only when the member may modify', function () {
    $estimate = emailableEstimate($this->company);
    $page = fn () => Livewire::test('pages::estimates.show', ['company' => $this->company->fresh(), 'estimate' => $estimate]);
    $qty = '<th class="px-4 py-2 text-right">Qty</th>';

    $this->actingAs(grantedMember($this->company, [Activity::Estimates->value => Grant::partial(PermissionAction::View)]));
    $page()->assertSeeHtml($qty)->set('fieldVisibility.qty_column', false)->assertDontSeeHtml($qty);
    expect(InvoiceSetting::query()->count())->toBe(0);

    $this->actingAs($this->owner);
    $page()->assertSeeHtml($qty)->set('fieldVisibility.qty_column', false)->assertDontSeeHtml($qty);
    expect(InvoiceSetting::query()->sole()->show_qty_column)->toBeFalse();
});
