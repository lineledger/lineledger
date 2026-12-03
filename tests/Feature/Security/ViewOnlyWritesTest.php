<?php

use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\InvoiceSetting;
use App\Models\TaxAgency;
use App\Models\TaxReturn;
use App\Services\Reconciliation\BankReconciliationService;
use App\Support\Access\Grant;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * Page methods that write need more than View, including the ones a property
 * update reaches.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = actAsCompanyOwner($this->company);
    app()->instance('current_company', $this->company);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('refuses reconciliation writes to a member who may only view', function (string $method, array $params) {
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();
    $rec = app(BankReconciliationService::class)->begin($bank, Carbon::parse('2026-01-31'), 0);

    $viewer = grantedMember($this->company, [Activity::Reconciliation->value => Grant::partial(PermissionAction::View)]);

    Livewire::actingAs($viewer)->test('pages::banking.reconcile', ['company' => $this->company])
        ->call($method, ...$params)
        ->assertForbidden();

    expect(BankReconciliation::query()->whereKey($rec->id)->exists())->toBeTrue();
})->with([
    'toggleMark' => ['toggleMark', [1]],
    'cancelReconciliation' => ['cancelReconciliation', []],
    'undoLast' => ['undoLast', []],
]);

it('refuses filing a tax return to a member who may only view it', function () {
    $return = TaxReturn::create([
        'tax_agency_id' => TaxAgency::query()->firstOrFail()->id,
        'tax_return_no' => 'TR-1', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Draft->value,
    ]);

    $viewer = grantedMember($this->company, [Activity::TaxReturns->value => Grant::partial(PermissionAction::View)]);

    Livewire::actingAs($viewer)->test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $return])
        ->assertDontSee('data-test="file-return-button"', false)
        ->call('file')
        ->assertForbidden();

    expect($return->refresh()->status)->toBe(TaxReturnStatus::Draft);
});

it('leaves the company\'s invoice columns alone for a member who may only view', function () {
    $invoice = editLockDraftInvoice($this->company);
    $viewer = grantedMember($this->company, [Activity::Invoices->value => Grant::partial(PermissionAction::View)]);

    Livewire::actingAs($viewer)->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])
        ->set('fieldVisibility.account_column', false)
        ->assertOk();

    expect(InvoiceSetting::query()->count())->toBe(0);

    Livewire::actingAs($this->owner)->test('pages::invoices.show', ['company' => $this->company, 'invoice' => $invoice])
        ->set('fieldVisibility.account_column', false);

    expect(InvoiceSetting::query()->count())->toBe(1);
});
