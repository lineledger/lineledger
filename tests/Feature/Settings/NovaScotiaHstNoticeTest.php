<?php

use App\Actions\Sales\SaveInvoice;
use App\Enums\AccountSubtype;
use App\Enums\Country;
use App\Enums\PredefinedRole;
use App\Enums\TaxAppliesTo;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\TaxCode;
use App\Services\Posting\InvoicePoster;
use Livewire\Livewire;

/*
 * Nova Scotia's HST has been 14% since April 1, 2025 (CRA, GST/HST Notice 342).
 * Organizations set up with the old 15% code are told so on the tax codes page
 * and can add a 14% code; nothing they already have is changed.
 */

beforeEach(function () {
    $this->company = Company::factory()->forCountry(Country::Canada, 'NS')->create();
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);

    // As an organization set up before 1.6.0 has it.
    $this->old = TaxCode::query()->where('code', 'HST-NS')->firstOrFail();
    $this->old->update(['name' => 'HST Nova Scotia (15%)', 'rate_basis_points' => 1500]);

    $this->page = fn () => Livewire::test('pages::settings.lists.tax-codes', ['company' => $this->company]);
    $this->notice = 'data-test="nova-scotia-hst-notice"';
    $this->button = 'data-test="add-nova-scotia-hst-code"';
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('says the rate is 14% and adds a 14% code beside the old one', function () {
    ($this->page)()
        ->assertSeeHtml($this->notice)
        ->assertSeeHtml($this->button)
        ->call('addNovaScotiaHstCode')
        ->assertHasNoErrors()
        ->assertDontSeeHtml($this->notice)
        ->assertSee('HST Nova Scotia (14%)');

    $new = TaxCode::query()->where('rate_basis_points', 1400)->sole();

    expect($new)
        ->code->toBe('HST-NS-14')
        ->name->toBe('HST Nova Scotia (14%)')
        ->agency_id->toBe($this->old->agency_id)
        ->applies_to->toBe(TaxAppliesTo::Both)
        ->is_recoverable->toBeTrue()
        ->is_active->toBeTrue()
        ->and($this->old->fresh()->only(['code', 'name', 'is_active']))->toBe(['code' => 'HST-NS', 'name' => 'HST Nova Scotia (15%)', 'is_active' => true])
        ->and((float) $this->old->fresh()->rate_basis_points)->toBe(1500.0);
});

it('leaves documents on the old code as they are', function () {
    $income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $customer = Contact::create(['display_name' => 'Halifax Customer', 'is_customer' => true]);
    $invoice = app(SaveInvoice::class)->handle([
        'contact_id' => $customer->id,
        'invoice_date' => '2025-03-15',
        'lines' => [['account_id' => $income->id, 'quantity' => '1', 'unit_price_cents' => 100000, 'tax_code_id' => $this->old->id]],
    ]);
    app(InvoicePoster::class)->post($invoice);

    ($this->page)()->call('addNovaScotiaHstCode')->assertHasNoErrors();

    $invoice = $invoice->fresh();

    expect($invoice->tax_cents)->toBe(15000)
        ->and($invoice->total_cents)->toBe(115000)
        ->and($invoice->lines()->firstOrFail()->tax_code_id)->toBe($this->old->id);
});

it('copies what the old code applies to and whether it is recoverable', function () {
    $this->old->update(['applies_to' => TaxAppliesTo::PurchaseOnly, 'is_recoverable' => false]);

    ($this->page)()->call('addNovaScotiaHstCode')->assertHasNoErrors();

    expect(TaxCode::query()->where('rate_basis_points', 1400)->sole())
        ->applies_to->toBe(TaxAppliesTo::PurchaseOnly)
        ->is_recoverable->toBeFalse();
});

it('adds one code however often the button is pressed', function () {
    ($this->page)()->call('addNovaScotiaHstCode')->call('addNovaScotiaHstCode')->assertHasNoErrors();

    expect(TaxCode::query()->where('rate_basis_points', 1400)->count())->toBe(1);
});

it('uses a free code when its own is taken', function () {
    TaxCode::query()->where('code', 'ZR')->firstOrFail()->update(['code' => 'HST-NS-14']);

    ($this->page)()->call('addNovaScotiaHstCode')->assertHasNoErrors();

    expect(TaxCode::query()->where('rate_basis_points', 1400)->sole()->code)->toBe('HST-NS-14-2');
});

it('finds the old code by its name when its code was changed', function (string $name) {
    $this->old->update(['code' => 'TAX15', 'name' => $name]);

    ($this->page)()->assertSeeHtml($this->notice)->call('addNovaScotiaHstCode')->assertHasNoErrors();

    expect(TaxCode::query()->where('rate_basis_points', 1400)->sole()->code)->toBe('HST-NS');
})->with(['HST nova scotia', 'TVH Nouvelle-Écosse']);

it('shows no notice when there is nothing to fix', function (Closure $change) {
    $change($this->old);

    ($this->page)()->assertDontSeeHtml($this->notice);
})->with([
    'the code already charges 14%' => [fn (TaxCode $old) => $old->update(['rate_basis_points' => 1400])],
    'another code charges 14%' => [fn (TaxCode $old) => TaxCode::create(['code' => 'NS14', 'name' => 'HST', 'rate_basis_points' => 1400, 'agency_id' => $old->agency_id])],
    'the old code is inactive' => [fn (TaxCode $old) => $old->update(['is_active' => false])],
    'the organization has no such code' => [fn (TaxCode $old) => $old->delete()],
]);

it('shows no notice where HST is still 15%, and adds nothing', function (string $region) {
    // Organizations here were given only the Nova Scotia code, at their own rate.
    $this->company->update(['address_region' => $region]);

    ($this->page)()->assertDontSeeHtml($this->notice)->call('addNovaScotiaHstCode')->assertHasNoErrors();

    expect(TaxCode::query()->where('rate_basis_points', 1400)->exists())->toBeFalse()
        ->and($this->old->fresh()->is_active)->toBeTrue();
})->with(['NB', 'NL', 'PE']);

it('shows no notice for a code renamed to a province where HST is still 15%', function (string $name) {
    $this->old->update(['name' => $name]);

    ($this->page)()->assertDontSeeHtml($this->notice);
})->with([
    'HST New Brunswick (15%)', 'TVH Nouveau-Brunswick (15 %)', 'HST NB',
    'HST Newfoundland and Labrador (15%)', 'HST Newfoundland', 'TVH Terre-Neuve-et-Labrador (15 %)', 'HST 15% NL',
    'HST Prince Edward Island (15%)', 'TVH Île-du-Prince-Édouard (15 %)', 'HST P.E.I. (15%)', 'HST PEI', 'HST PE',
    'HST Nova Scotia, New Brunswick and PEI (15%)',
]);

it('still shows the notice for a code whose name says no province', function (string $name) {
    $this->old->update(['name' => $name]);

    ($this->page)()->assertSeeHtml($this->notice);
})->with(['HST (15%)', 'HST on open orders', 'HST (nb: sales only)']);

it('says the old code is still right where HST is 15%', function () {
    $this->company->update(['address_region' => 'ON']);

    ($this->page)()
        ->assertSee('HST is still 15% in New Brunswick, Newfoundland and Labrador, and Prince Edward Island, so keep the old code if you use it there.')
        ->assertDontSee('If you have no sales or purchases in Nova Scotia');
});

it('shows no notice to a new organization or outside Canada', function (Country $country) {
    $company = Company::factory()->forCountry($country)->create();
    app()->instance('current_company', $company);
    actAsCompanyOwner($company);

    Livewire::test('pages::settings.lists.tax-codes', ['company' => $company])->assertDontSeeHtml($this->notice);
})->with([Country::Canada, Country::UnitedStates, Country::UnitedKingdom]);

it('lets only a member who may add tax codes add it', function () {
    // Accounts receivable can open the tax codes page but not change it.
    $member = predefinedRoleMember($this->company, PredefinedRole::AccountsReceivable);

    Livewire::actingAs($member)->test('pages::settings.lists.tax-codes', ['company' => $this->company])
        ->assertSeeHtml($this->notice)
        ->assertDontSeeHtml($this->button)
        ->call('addNovaScotiaHstCode')
        ->assertForbidden();

    expect(TaxCode::query()->where('rate_basis_points', 1400)->exists())->toBeFalse();
});

it('says why when the old code has no agency to copy', function () {
    $this->old->forceFill(['agency_id' => null])->save();

    ($this->page)()->call('addNovaScotiaHstCode')
        ->assertHasErrors('agency_id')
        ->assertSeeHtml($this->notice)
        ->assertSee('so it needs a tax agency');
});
