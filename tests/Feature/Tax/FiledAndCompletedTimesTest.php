<?php

use App\Enums\AccountSubtype;
use App\Enums\TaxReturnPaymentDirection;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\TaxReturnPayment;
use App\Services\Posting\TaxReturnPaymentPoster;
use App\Services\Reconciliation\BankReconciliationService;
use App\Services\Tax\TaxReturnFiler;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * Times are stored in UTC. What a page or a printout says about when a return
 * was filed or a reconciliation completed is the organization's own time:
 * 22:59 on 17 October in Vancouver, not 05:59 on the 18th.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-18 05:59:00', 'UTC'));
    $this->company = Company::factory()->create(['address_region' => 'BC', 'timezone' => 'America/Vancouver']);
    $this->actingAs(actAsCompanyOwner($this->company));
    app()->instance('current_company', $this->company);
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    $this->return = app(TaxReturnFiler::class)->file(TaxReturn::create([
        'tax_agency_id' => TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id,
        'tax_return_no' => 'TR-TZ', 'period_start' => '2026-07-01', 'period_end' => '2026-09-30', 'status' => TaxReturnStatus::Draft,
    ]));
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('prints when a return was filed and voided in the organization’s time zone', function () {
    $show = fn () => Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $this->return->fresh()]);

    $show()->assertSee('2026-10-17 22:59')->assertDontSee('2026-10-18 05:59');

    $this->travelTo(Carbon::parse('2026-10-19 01:30:00', 'UTC'));
    app(TaxReturnFiler::class)->void($this->return, 'Refile');

    $show()->assertSee('2026-10-18 18:30')->assertDontSee('2026-10-19 01:30');
});

it('prints when a tax payment was posted and voided in the organization’s time zone', function () {
    $payment = TaxReturnPayment::create([
        'tax_return_id' => $this->return->id, 'payment_no' => 'TRP-1', 'payment_date' => '2026-10-17', 'direction' => TaxReturnPaymentDirection::Outgoing->value,
        'bank_account_id' => $this->bank->id, 'net_amount_cents' => 5000,
    ]);
    app(TaxReturnPaymentPoster::class)->post($payment);
    $this->travelTo(Carbon::parse('2026-10-19 01:30:00', 'UTC'));
    app(TaxReturnPaymentPoster::class)->void($payment->fresh());

    Livewire::test('pages::tax-returns.payment-show', ['company' => $this->company, 'tax_return' => $this->return, 'payment' => $payment->fresh()])
        ->assertSee('2026-10-17 22:59')->assertDontSee('2026-10-18 05:59')
        ->assertSee('2026-10-18 18:30')->assertDontSee('2026-10-19 01:30');
});

it('prints when a reconciliation was completed in the organization’s time zone', function () {
    $service = app(BankReconciliationService::class);
    $rec = $service->complete($service->begin($this->bank, Carbon::parse('2026-09-30'), 0));
    expect($rec)->toBeInstanceOf(BankReconciliation::class)
        ->and($rec->completed_at->toDateTimeString())->toBe('2026-10-18 05:59:00');

    $show = Livewire::test('pages::banking.reconciliation-show', ['company' => $this->company, 'reconciliation' => $rec])
        ->assertSee('2026-10-17 22:59')->assertDontSee('2026-10-18 05:59');

    Livewire::test('pages::banking.reconcile', ['company' => $this->company, 'account' => $this->bank])
        ->assertSee('2026-10-17 22:59')->assertDontSee('2026-10-18 05:59');

    $csv = $show->call('exportCsv')->effects['download'];
    expect(base64_decode($csv['content']))->toContain('2026-10-17 22:59')->not->toContain('2026-10-18 05:59');

    $html = view('pdf.reconciliations.show', [
        'company' => $this->company, 'rec' => $rec->load('account', 'completedBy'), 'detail' => $show->instance()->detail,
        'clearedBalance' => 0, 'difference' => 0, 'currency' => null,
    ])->render();
    expect($html)->toContain('2026-10-17 22:59')->not->toContain('2026-10-18 05:59');
});
