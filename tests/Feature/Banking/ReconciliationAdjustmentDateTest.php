<?php

use App\Enums\AccountSubtype;
use App\Enums\TaxReturnStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Exceptions\Posting\TaxPeriodFiledException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Services\Reconciliation\BankReconciliationService;
use App\Services\Reporting\ReportCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * March's statement is reconciled on April 5. Whatever happens to its service
 * charge or interest after that, March shows what the bank really charged.
 */

beforeEach(function () {
    $this->travelTo('2026-04-05 10:00:00');

    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->charges = Account::query()->where('code', '6010')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->service = app(BankReconciliationService::class);
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** March with a service charge and interest; the amounts are what differs between edits. */
function reconciliationAdjustmentAmounts(int $charge, int $interest): array
{
    $date = Carbon::parse('2026-03-31');

    return [
        'serviceCharge' => $charge > 0 ? ['cents' => $charge, 'date' => $date, 'account_id' => test()->charges->id] : null,
        'interestEarned' => $interest > 0 ? ['cents' => $interest, 'date' => $date, 'account_id' => test()->income->id] : null,
    ];
}

function reconciliationAdjustmentBegin(int $charge = 1500, int $interest = 200): BankReconciliation
{
    return test()->service->begin(test()->bank, Carbon::parse('2026-03-31'), $interest - $charge, ...reconciliationAdjustmentAmounts($charge, $interest));
}

/** @return array{charges: int, interest: int, bank: int, april: int} */
function reconciliationAdjustmentMonth(): array
{
    $reports = app(ReportCalculator::class);
    [$start, $end] = [CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31')];

    return [
        'charges' => $reports->periodChange(test()->charges, $start, $end),
        'interest' => abs($reports->periodChange(test()->income, $start, $end)),
        'bank' => $reports->balanceAsOf(test()->bank, $end),
        'april' => $reports->periodChange(test()->charges, $end->addDay(), $end->addMonth()),
    ];
}

it('keeps the statement’s month at the corrected figures when they are edited later', function () {
    $rec = reconciliationAdjustmentBegin();

    $this->service->updateDetails($rec, Carbon::parse('2026-03-31'), -1350, 0, ...reconciliationAdjustmentAmounts(1600, 250));

    expect(reconciliationAdjustmentMonth())->toBe(['charges' => 1600, 'interest' => 250, 'bank' => -1350, 'april' => 0]);
});

it('leaves nothing in the statement’s month when the reconciliation is cancelled or undone', function (bool $completed) {
    $rec = reconciliationAdjustmentBegin();
    $completed ? $this->service->undo($this->service->complete($rec)) : $this->service->cancel($rec);

    expect(reconciliationAdjustmentMonth())->toBe(['charges' => 0, 'interest' => 0, 'bank' => 0, 'april' => 0])
        ->and(BankReconciliation::count())->toBe(0);
})->with(['cancelled' => false, 'undone' => true]);

it('reverses a moved charge on the date it was posted', function () {
    $rec = reconciliationAdjustmentBegin(interest: 0);
    JournalEntry::query()->whereKey($rec->service_charge_entry_id)->update(['entry_date' => '2026-03-30']);

    $this->service->cancel($rec);

    expect(JournalEntry::query()->whereNotNull('reverses_entry_id')->sole()->entry_date->toDateString())->toBe('2026-03-30');
});

it('refuses to change the charge of a closed month, and leaves everything as it was', function () {
    actAsCompanyOwner($this->company);
    $rec = reconciliationAdjustmentBegin();
    $this->company->forceFill(['lock_date' => '2026-03-31'])->save();
    $this->company->refresh();

    $edit = fn () => $this->service->updateDetails($rec, Carbon::parse('2026-03-31'), -1600, 0, ...reconciliationAdjustmentAmounts(1600, 200));

    expect($edit)->toThrow(PeriodLockedException::class, 'closed period')
        ->and(fn () => $this->service->cancel($rec))->toThrow(PeriodLockedException::class)
        ->and(JournalEntry::count())->toBe(2)
        ->and($rec->fresh()->service_charge_cents)->toBe(1500);

    Livewire::test('pages::banking.reconcile', ['company' => $this->company])
        ->set('account_id', $this->bank->id)
        ->call('cancelReconciliation')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains(json_encode($params), '2026-03-31'));
    expect(BankReconciliation::count())->toBe(1);

    // Saving the details with the charge untouched needs nothing reversed.
    $this->service->updateDetails($rec, Carbon::parse('2026-03-31'), -1400, 100, ...reconciliationAdjustmentAmounts(1500, 200));
    expect($rec->fresh()->beginning_balance_cents)->toBe(100);

    // A finished reconciliation is undone once the month is open again.
    $done = $this->service->complete($this->service->updateDetails($rec, Carbon::parse('2026-03-31'), -1300, 0, ...reconciliationAdjustmentAmounts(1500, 200)));
    expect(fn () => $this->service->undo($done))->toThrow(PeriodLockedException::class);
    $this->company->forceFill(['lock_date' => null])->save();
    $this->company->refresh();
    $this->service->undo($done->fresh());
    expect(BankReconciliation::count())->toBe(0);
});

it('refuses to change a charge that is on a filed tax return, and no other', function () {
    $code = TaxCode::query()->whereNotNull('agency_id')->firstOrFail();
    $agency = $code->agency;
    $file = fn () => TaxReturn::create([
        'tax_agency_id' => $agency->id, 'tax_return_no' => 'TR-Q1', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Filed,
    ]);

    // The bank's fee posted to a plain expense account is on no return.
    $file();
    $this->service->cancel(reconciliationAdjustmentBegin());

    TaxReturn::query()->forceDelete();
    $this->charges = Account::query()->findOrFail($agency->payable_account_id);
    $rec = reconciliationAdjustmentBegin(interest: 0);
    $file();

    expect(fn () => $this->service->cancel($rec))->toThrow(TaxPeriodFiledException::class)
        ->and($rec->fresh()->isInProgress())->toBeTrue();
});
